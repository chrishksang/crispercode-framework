<?php

declare(strict_types=1);

namespace CrisperCode\Service;

use CrisperCode\Entity\RememberToken;
use CrisperCode\Entity\User;
use CrisperCode\EntityFactory;
use CrisperCode\EntityManager\LoginAttemptManager;
use CrisperCode\EntityManager\RememberTokenManager;
use CrisperCode\Utils\IpAddressHelper;
use Psr\Log\LoggerInterface;

/**
 * Authentication service for managing user sessions.
 *
 * Handles login, logout, password hashing, session management,
 * rate limiting, remember me tokens, and security logging.
 *
 * @package CrisperCode\Service
 */
class AuthService
{
    private const SESSION_USER_ID_KEY = 'auth_user_id';
    private const SESSION_CREATED_AT_KEY = 'auth_session_created_at';
    private const SESSION_SERIES_KEY = 'auth_remember_series';
    private const SESSION_ENCRYPTION_KEY = 'auth_encryption_key';

    /**
     * Session keys that survive logout and session timeout.
     *
     * slim/csrf's Guard holds a reference to $_SESSION['csrf'], so that entry must stay in place.
     */
    private const SESSION_PRESERVED_KEYS = ['csrf'];

    /**
     * Valid bcrypt hash of a discarded random string, at the PASSWORD_DEFAULT cost.
     *
     * Verified against when there is no stored hash, so a login for an unknown email takes as long as
     * one for a real account. It must be regenerated whenever PHP's default cost changes; a test fails
     * when it no longer matches. Never replace it with a password_hash() call per request: hashing
     * costs more than verifying and would make the unknown path the slower one.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$lovgOBLnFtWzXSGRZw6rB.qWBfu6rW5sMxWJKwYgERfikI2BWvqIS';

    /** Makes code without a UserKeyService refuse the hash, instead of encrypting under another key. */
    private const USER_KEY_HASH_PREFIX = 'uk1$';

    /**
     * Session timeout in seconds (24 hours).
     */
    private const SESSION_TIMEOUT_SECONDS = 86400;

    /**
     * The longest an address can be, in characters; the email columns hold 255.
     */
    private const EMAIL_MAX_LENGTH = 254;

    private EntityFactory $entityFactory;
    private LoginAttemptManager $loginAttemptManager;
    private RememberTokenManager $rememberTokenManager;
    private LoggerInterface $logger;
    private bool $requireVerifiedEmail = false;
    private ?UserKeyService $userKeys;

    /** This request's cookie once replaced: used again it would look like theft, or expire the newer one. */
    private ?string $spentCookie = null;

    /**
     * Cached user instance for the current request.
     */
    private ?User $currentUser = null;

    /**
     * Whether the user has been loaded for this request.
     */
    private bool $userLoaded = false;

    /**
     * @param bool $requireVerifiedEmail Refuse unverified users at login, at remember-me login and in
     *   existing sessions.
     * @param UserKeyService|null $userKeys Use stored random keys; accounts made without it cannot log in.
     */
    public function __construct(
        EntityFactory $entityFactory,
        LoginAttemptManager $loginAttemptManager,
        RememberTokenManager $rememberTokenManager,
        LoggerInterface $logger,
        bool $requireVerifiedEmail = false,
        ?UserKeyService $userKeys = null
    ) {
        $this->entityFactory = $entityFactory;
        $this->loginAttemptManager = $loginAttemptManager;
        $this->rememberTokenManager = $rememberTokenManager;
        $this->logger = $logger;
        $this->requireVerifiedEmail = $requireVerifiedEmail;
        $this->userKeys = $userKeys;

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    /**
     * Attempts to authenticate a user with email and password.
     *
     * Includes rate limiting, attempt logging, and optional remember me.
     *
     * A success replaces any earlier login in this browser; a refusal leaves it alone. If this throws,
     * nobody is logged in.
     *
     * @param string $email The email address.
     * @param string $password The password.
     * @param string $ipAddress The client IP address, from IpAddressHelper::getClientIp().
     * @param bool $rememberMe Whether to create a remember me token.
     * @param string|null $userAgent The browser user agent.
     * @return array{success: bool, user?: User, error?: string, lockoutSeconds?: int, emailNotVerified?: true, keyUnavailable?: true}
     *   emailNotVerified and keyUnavailable are set only when the password was right.
     */
    public function attemptLogin(
        string $email,
        #[\SensitiveParameter] string $password,
        string $ipAddress,
        bool $rememberMe = false,
        ?string $userAgent = null
    ): array {
        $earlierSeries = $this->heldRememberSeries();

        try {
            return $this->loginWithPassword($email, $password, $ipAddress, $rememberMe, $userAgent, $earlierSeries);
        } catch (\Throwable $e) {
            $this->abandonLogin($earlierSeries);

            throw $e;
        }
    }

    /**
     * @param list<string> $earlierSeries
     * @return array{success: bool, user?: User, error?: string, lockoutSeconds?: int, emailNotVerified?: true, keyUnavailable?: true}
     */
    private function loginWithPassword(
        string $email,
        #[\SensitiveParameter] string $password,
        string $ipAddress,
        bool $rememberMe,
        ?string $userAgent,
        array $earlierSeries
    ): array {
        $ipAddress = $this->storableIpAddress($ipAddress);
        [$email, $user] = $this->resolveLoginEmail($email);

        // Check rate limiting
        $lockoutSeconds = $this->loginAttemptManager->getLockoutSecondsRemaining($email, $ipAddress);
        if ($lockoutSeconds > 0) {
            $this->logger->warning('Login blocked due to rate limiting', [
                'email' => $email,
                'ip' => $ipAddress,
                'lockout_seconds' => $lockoutSeconds,
            ]);

            return [
                'success' => false,
                'error' => 'Too many failed attempts. Please try again later.',
                'lockoutSeconds' => $lockoutSeconds,
            ];
        }

        // Use timing-safe comparison to prevent user enumeration
        // Always verify against a dummy hash even if user not found
        $passwordHash = ($user instanceof \CrisperCode\Entity\User && $user->passwordHash !== null)
            ? $user->passwordHash
            : self::DUMMY_PASSWORD_HASH;

        // Always verify password (even if user not found) to maintain constant time
        $passwordValid = $this->verifyPassword($password, $passwordHash);

        // Check if user exists and password is valid
        if (!$user instanceof \CrisperCode\Entity\User || $user->passwordHash === null || !$passwordValid) {
            $this->loginAttemptManager->recordAttempt($email, $ipAddress, false);
            $this->logger->warning('Login failed: invalid credentials', [
                'email' => $email,
                'ip' => $ipAddress,
            ]);

            return [
                'success' => false,
                'error' => 'Invalid email or password.',
            ];
        }

        // Checked after the password, or the answer would reveal that the account exists.
        // Not recorded as an attempt: it would count towards the owner's lockout.
        if ($this->requireVerifiedEmail && !$user->emailVerified) {
            $this->logger->info('Login refused: email not verified', [
                'user_id' => $user->id,
                'ip' => $ipAddress,
            ]);

            return [
                'success' => false,
                'error' => 'Please verify your email address before logging in.',
                'emailNotVerified' => true,
            ];
        }

        try {
            $encryptionKey = $this->userKeys instanceof UserKeyService
                ? $this->userKeys->unlock($user->id, $password)
                : $this->deriveEncryptionKey($password, $user->id);
        } catch (UserKeyUnavailable $e) {
            $this->logger->critical('Login refused: encryption key unavailable', [
                'user_id' => $user->id,
                'ip' => $ipAddress,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => 'Your encryption key could not be unlocked.',
                'keyUnavailable' => true,
            ];
        }

        // Successful login
        $this->loginAttemptManager->recordAttempt($email, $ipAddress, true);
        $this->loginAttemptManager->clearFailedAttempts($email, $ipAddress);

        // Keep stored hashes at the default cost, so they take as long to verify as the dummy hash
        if (password_needs_rehash((string) $this->bareHash($user->passwordHash), PASSWORD_DEFAULT)) {
            $this->upgradePasswordHash($user, $password);
        }

        $tokenData = $this->startSession($user, $rememberMe, $userAgent, $ipAddress, $encryptionKey);
        $this->revokeSeries($earlierSeries);

        $this->logger->info('Login successful', [
            'user_id' => $user->id,
            'email' => $email,
            'ip' => $ipAddress,
            'remember_me' => $rememberMe,
        ]);

        // Last, so that nothing after it can fail and leave the browser a cookie for an abandoned login.
        $this->replaceRememberCookie($tokenData, $earlierSeries);

        return [
            'success' => true,
            'user' => $user,
        ];
    }

    /**
     * Logs in a user by storing their ID in the session.
     *
     * Any earlier login is replaced, so without $rememberMe the browser is no longer remembered. If this
     * throws, nobody is logged in.
     *
     * @param User $user The user to log in.
     * @param bool $rememberMe Whether to create a remember me token.
     * @param string|null $userAgent The browser user agent.
     * @param string|null $ipAddress The client IP.
     * @throws UserKeyUnavailable If there is a UserKeyService and the session does not hold the user's key.
     */
    public function login(
        User $user,
        bool $rememberMe = false,
        ?string $userAgent = null,
        ?string $ipAddress = null
    ): void {
        $earlierSeries = $this->heldRememberSeries();

        try {
            $encryptionKey = $this->encryptionKeyFor($user);
            if (!$this->mayUseKey($user, $encryptionKey)) {
                throw new UserKeyUnavailable(
                    "The session does not hold the encryption key of user {$user->id}: use attemptLogin()."
                );
            }

            $tokenData = $this->startSession(
                $user,
                $rememberMe,
                $userAgent,
                $ipAddress !== null ? $this->storableIpAddress($ipAddress) : null,
                $encryptionKey
            );
            $this->revokeSeries($earlierSeries);
            $this->replaceRememberCookie($tokenData, $earlierSeries);
        } catch (\Throwable $e) {
            $this->abandonLogin($earlierSeries);

            throw $e;
        }
    }

    /** With nobody logged in, a key in the session was put there by the app for this login. */
    private function encryptionKeyFor(User $user): ?string
    {
        $sessionUserId = $_SESSION[self::SESSION_USER_ID_KEY] ?? null;

        return $sessionUserId === null || (int) $sessionUserId === $user->id
            ? $_SESSION[self::SESSION_ENCRYPTION_KEY] ?? null
            : null;
    }

    private function mayUseKey(User $user, #[\SensitiveParameter] ?string $encryptionKey): bool
    {
        return !$this->userKeys instanceof UserKeyService
            || ($this->bareHash($user->passwordHash ?? '') !== null
                && $this->userKeys->isCurrent($user->id, $encryptionKey));
    }

    /**
     * The token is stored before the session is touched because storing it is the step that can
     * fail. The caller sends the cookie as its last step, and must call abandonLogin() if this or
     * anything after it throws.
     *
     * @return array{series: string, token: string, expires: int}|null The token to send, if one was created.
     */
    private function startSession(
        User $user,
        bool $rememberMe,
        ?string $userAgent,
        ?string $ipAddress,
        #[\SensitiveParameter] ?string $encryptionKey
    ): ?array {
        $tokenData = $rememberMe
            ? $this->rememberTokenManager->createToken($user->id, $userAgent, $ipAddress, $encryptionKey)
            : null;
        $this->writeLogin($user, $tokenData['series'] ?? null, $encryptionKey);

        return $tokenData;
    }

    private function writeLogin(User $user, ?string $series, #[\SensitiveParameter] ?string $encryptionKey): void
    {
        $this->clearLogin();

        $_SESSION[self::SESSION_USER_ID_KEY] = $user->id;
        $_SESSION[self::SESSION_CREATED_AT_KEY] = time();
        if ($series !== null) {
            $_SESSION[self::SESSION_SERIES_KEY] = $series;
        }
        if ($encryptionKey !== null) {
            $_SESSION[self::SESSION_ENCRYPTION_KEY] = $encryptionKey;
        }
        $this->currentUser = $user;

        // Regenerate session ID to prevent session fixation attacks
        session_regenerate_id(true);
    }

    /**
     * The cookie's token needs no check: a series is as hard to guess.
     *
     * @return list<string>
     */
    private function heldRememberSeries(): array
    {
        $presented = RememberTokenManager::parseCookieValue($this->presentedCookie() ?? '');

        return array_values(array_unique(array_filter(
            [$_SESSION[self::SESSION_SERIES_KEY] ?? null, $presented['series'] ?? null],
            is_string(...)
        )));
    }

    /** A cookie named remember_me[] arrives as an array. */
    private function presentedCookie(): ?string
    {
        $cookieValue = $_COOKIE[RememberTokenManager::COOKIE_NAME] ?? null;

        return is_string($cookieValue) ? $cookieValue : null;
    }

    /**
     * @param list<string> $seriesToRevoke
     */
    private function revokeSeries(array $seriesToRevoke): void
    {
        foreach ($seriesToRevoke as $series) {
            $this->rememberTokenManager->revokeToken($series);
        }
    }

    /**
     * @param array{series: string, token: string, expires: int}|null $tokenData
     * @param list<string> $earlierSeries
     */
    private function replaceRememberCookie(#[\SensitiveParameter] ?array $tokenData, array $earlierSeries): void
    {
        $this->spentCookie = $this->presentedCookie();

        if ($tokenData !== null) {
            $this->sendRememberCookie(
                RememberTokenManager::formatCookieValue($tokenData['series'], $tokenData['token']),
                $tokenData['expires']
            );
        } elseif ($earlierSeries !== [] || isset($_COOKIE[RememberTokenManager::COOKIE_NAME])) {
            // isset() because an array can hide a real cookie sent beside it
            $this->expireRememberCookie();
        }
    }

    /**
     * Fails closed: an earlier login goes too.
     *
     * @param list<string> $earlierSeries
     */
    private function abandonLogin(array $earlierSeries): void
    {
        $seriesToRevoke = array_unique([...$earlierSeries, ...$this->heldRememberSeries()]);
        $this->clearLogin();

        // Failures are ignored: the login's own exception is the one to report.
        try {
            $this->replaceRememberCookie(null, $earlierSeries);
        } catch (\Throwable) {
        }
        foreach ($seriesToRevoke as $series) {
            try {
                $this->rememberTokenManager->revokeToken($series);
            } catch (\Throwable) {
            }
        }
    }

    private function clearLogin(): void
    {
        unset(
            $_SESSION[self::SESSION_USER_ID_KEY],
            $_SESSION[self::SESSION_CREATED_AT_KEY],
            $_SESSION[self::SESSION_SERIES_KEY],
            $_SESSION[self::SESSION_ENCRYPTION_KEY]
        );
        $this->currentUser = null;
        $this->userLoaded = true;
    }

    /**
     * Logs out the current user.
     *
     * Needs an active session: after session_write_close() the next request is still logged in. If this
     * throws, the browser is logged out but tokens may not have been revoked.
     *
     * @param bool $everywhere If true, revokes all remember me tokens; sessions open elsewhere continue.
     */
    public function logout(bool $everywhere = false): void
    {
        $userId = $_SESSION[self::SESSION_USER_ID_KEY] ?? null;
        $heldSeries = $this->heldRememberSeries();

        $this->clearSessionData();
        $this->currentUser = null;
        $this->userLoaded = true;
        $this->spentCookie = $this->presentedCookie();

        try {
            $this->expireRememberCookie();
            $this->regenerateSessionId();
        } finally {
            if ($everywhere && $userId !== null) {
                $this->rememberTokenManager->revokeAllForUser((int) $userId);
            }
            $this->revokeSeries($heldSeries);
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->logger->warning('Logout without an active session: the session was not ended', [
                'user_id' => $userId,
            ]);
        }

        if ($userId !== null) {
            $this->logger->info('User logged out', [
                'user_id' => $userId,
                'everywhere' => $everywhere,
            ]);
        }
    }

    /**
     * Attempts to authenticate using the remember me cookie.
     *
     * @param string|null $userAgent Current user agent.
     * @param string|null $ipAddress Current IP address.
     * @return bool True if successfully authenticated.
     */
    public function attemptRememberMeLogin(?string $userAgent = null, ?string $ipAddress = null): bool
    {
        $cookieValue = $this->presentedCookie();
        if ($cookieValue === null || $cookieValue === $this->spentCookie) {
            return false;
        }

        $parsed = RememberTokenManager::parseCookieValue($cookieValue);
        if ($parsed === null) {
            return false;
        }

        $ipAddress = $ipAddress !== null ? $this->storableIpAddress($ipAddress) : null;

        $result = $this->rememberTokenManager->validateAndRotateToken(
            $parsed['series'],
            $parsed['token'],
            $userAgent,
            $ipAddress
        );

        if ($result === null) {
            // Invalid token - clear the cookie
            $this->expireRememberCookie();
            return false;
        }

        $this->spentCookie = $cookieValue;

        // Sent before anything else can throw: the stored token has already changed, and a browser
        // left holding the old one would look like a thief on its next visit.
        $this->sendRememberCookie(
            RememberTokenManager::formatCookieValue($parsed['series'], $result['newToken']),
            time() + (30 * 86400)
        );

        // Load the user
        $user = $this->entityFactory->findById(User::class, $result['userId']);
        if (!$user instanceof User) {
            // Nobody to log in: without this the token would be rotated again on every request.
            $this->rememberTokenManager->revokeToken($parsed['series']);
            $this->expireRememberCookie();

            return false;
        }

        if ($this->requireVerifiedEmail && !$user->emailVerified) {
            $this->rememberTokenManager->revokeToken($parsed['series']);
            $this->expireRememberCookie();
            $this->logger->info('Remember me login refused: email not verified', [
                'user_id' => $user->id,
                'ip' => $ipAddress,
            ]);

            return false;
        }

        if (!$this->mayUseKey($user, $result['encryptionKey'])) {
            $this->rememberTokenManager->revokeToken($parsed['series']);
            $this->expireRememberCookie();
            $this->logger->info('Remember me login refused: encryption key not current', [
                'user_id' => $user->id,
                'ip' => $ipAddress,
            ]);

            return false;
        }

        try {
            $this->writeLogin($user, $parsed['series'], $result['encryptionKey']);

            $this->logger->info('Remember me login successful', [
                'user_id' => $user->id,
                'ip' => $ipAddress,
            ]);
        } catch (\Throwable $e) {
            // The token stays: it was valid and its rotated cookie has already been sent.
            $this->clearLogin();

            throw $e;
        }

        return true;
    }

    /**
     * The logged-in user. With requireVerifiedEmail on, a user whose email is not verified is logged out
     * here, so no caller can get one. With a UserKeyService, so is one whose session holds another key.
     */
    public function getUser(): ?User
    {
        $user = $this->loadUser();
        if (!$user instanceof User || !$this->requireVerifiedEmail || $user->emailVerified) {
            return $user;
        }

        // Before anything else, which may ask for the user again
        $this->currentUser = null;

        $this->logout();
        $this->logger->info('Session ended: email not verified', ['user_id' => $user->id]);

        return null;
    }

    private function loadUser(): ?User
    {
        if ($this->userLoaded) {
            return $this->currentUser;
        }

        $this->userLoaded = true;

        if (!isset($_SESSION[self::SESSION_USER_ID_KEY])) {
            return null;
        }

        // Check session timeout (24 hours)
        $sessionCreatedAt = $_SESSION[self::SESSION_CREATED_AT_KEY] ?? 0;
        if (time() - $sessionCreatedAt > self::SESSION_TIMEOUT_SECONDS) {
            $userId = $_SESSION[self::SESSION_USER_ID_KEY];

            // Don't call logout() as it would log to the user - just clear session
            $this->discardSession();

            $this->logger->info('Session expired due to timeout', [
                'user_id' => $userId,
            ]);

            return null;
        }

        $userId = (int) $_SESSION[self::SESSION_USER_ID_KEY];
        $user = $this->entityFactory->findById(User::class, $userId);

        if (!$user instanceof User) {
            // The account is gone; its session must not keep the encryption key or anything else
            $this->discardSession();

            $this->logger->info('Session refers to a user that no longer exists', [
                'user_id' => $userId,
            ]);

            return null;
        }

        if (!$this->mayUseKey($user, $_SESSION[self::SESSION_ENCRYPTION_KEY] ?? null)) {
            // Or this request could continue as whoever the remember-me cookie belongs to
            $this->spentCookie = $this->presentedCookie();
            $this->discardSession();

            $this->logger->info('Session ended: encryption key not current', ['user_id' => $userId]);

            return null;
        }

        $this->currentUser = $user;

        return $this->currentUser;
    }

    /**
     * Gets active sessions for the current user.
     *
     * @return array<RememberToken> Active remember tokens.
     */
    public function getActiveSessions(): array
    {
        $user = $this->getUser();
        if (!$user instanceof \CrisperCode\Entity\User) {
            return [];
        }

        return $this->rememberTokenManager->getActiveSessionsForUser($user->id);
    }

    /**
     * Gets the series identifier of the current session's remember token.
     *
     * @return string|null The series, or null if not using remember me.
     */
    public function getCurrentSessionSeries(): ?string
    {
        return $_SESSION[self::SESSION_SERIES_KEY] ?? null;
    }

    /**
     * Revokes a specific session by series.
     *
     * @param string $series The series identifier.
     * @return bool True if revoked, false if not allowed.
     */
    public function revokeSession(string $series): bool
    {
        $user = $this->getUser();
        if (!$user instanceof \CrisperCode\Entity\User) {
            return false;
        }

        // Verify this session belongs to the current user
        $sessions = $this->getActiveSessions();
        foreach ($sessions as $session) {
            if ($session->series === $series && $session->userId === $user->id) {
                $this->rememberTokenManager->revokeToken($series);

                $this->logger->info('Session revoked', [
                    'user_id' => $user->id,
                    'series' => $series,
                ]);

                return true;
            }
        }

        return false;
    }

    /**
     * Checks if a user is currently logged in.
     *
     * @return bool True if logged in.
     */
    public function isLoggedIn(): bool
    {
        return $this->getUser() instanceof \CrisperCode\Entity\User;
    }

    /**
     * Hashes a password for storage.
     *
     * @param string $password The plain text password.
     * @return string The hashed password.
     */
    public function hashPassword(#[\SensitiveParameter] string $password): string
    {
        return $this->userKeys instanceof UserKeyService
            ? self::USER_KEY_HASH_PREFIX . password_hash($this->userKeys->normalize($password), PASSWORD_DEFAULT)
            : password_hash($password, PASSWORD_DEFAULT);
    }

    /**
     * Verifies a password against a hash.
     *
     * @param string $password The plain text password.
     * @param string $hash The stored hash.
     * @return bool True if password matches.
     */
    public function verifyPassword(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $hash): bool
    {
        $password = $this->userKeys?->normalize($password) ?? $password;
        $bareHash = $this->bareHash($hash);

        // The dummy, or accounts without the prefix would answer faster than unknown emails
        return password_verify($password, $bareHash ?? self::DUMMY_PASSWORD_HASH) && $bareHash !== null;
    }

    /** Null if there is a UserKeyService and the hash was made without one. */
    private function bareHash(#[\SensitiveParameter] string $hash): ?string
    {
        if (!$this->userKeys instanceof UserKeyService) {
            return $hash;
        }

        return str_starts_with($hash, self::USER_KEY_HASH_PREFIX)
            ? substr($hash, strlen(self::USER_KEY_HASH_PREFIX))
            : null;
    }

    /**
     * Finds a user by email address.
     *
     * Null does not mean the address is free unless its format was checked first: a malformed one is
     * not looked up, though the database might match it to an account.
     *
     * @param string $email The email to search for.
     * @return User|null The user if found.
     */
    public function findUserByEmail(string $email): ?User
    {
        $email = strtolower(trim($email));
        if (!self::isStorableEmail($email)) {
            return null;
        }

        return $this->entityFactory->findOneBy(User::class, ['email' => $email]);
    }

    /**
     * Gets the remaining lockout time for a login attempt.
     *
     * @param string $email The email address.
     * @param string $ipAddress The IP address.
     * @return int Seconds remaining, or 0 if not locked.
     */
    public function getLockoutSeconds(string $email, string $ipAddress): int
    {
        [$email] = $this->resolveLoginEmail($email);

        return $this->loginAttemptManager->getLockoutSecondsRemaining(
            $email,
            $this->storableIpAddress($ipAddress)
        );
    }

    /**
     * The email a login's attempts are counted under, and the account if there is one.
     *
     * The database may match several spellings to one account. Counting under the stored one keeps
     * guesses from being spread across them.
     *
     * @return array{string, User|null}
     */
    private function resolveLoginEmail(string $email): array
    {
        $email = strtolower(trim($email));
        if (!self::isStorableEmail($email)) {
            return [self::unstorableEmailStandIn($email), null];
        }

        $user = $this->findUserByEmail($email);

        return [$user instanceof User ? strtolower(trim($user->email)) : $email, $user];
    }

    /**
     * A utf8mb4 VARCHAR refuses invalid UTF-8 and over-long values. Control characters would fit, but
     * no address has them.
     */
    private static function isStorableEmail(string $email): bool
    {
        return mb_check_encoding($email, 'UTF-8')
            && mb_strlen($email, 'UTF-8') <= self::EMAIL_MAX_LENGTH
            && preg_match('/\p{Cc}/u', $email) !== 1;
    }

    /**
     * Derived from the email so that repeats of one value lock out, while different values stay apart.
     */
    private static function unstorableEmailStandIn(string $email): string
    {
        return 'unstorable:' . substr(hash('sha256', $email), 0, 32);
    }

    /**
     * The warning is there to explain a lockout shared by unrelated clients.
     */
    private function storableIpAddress(string $ipAddress): string
    {
        $address = IpAddressHelper::normalise($ipAddress);
        if ($address !== null) {
            return $address;
        }

        $this->logger->warning('Client address is not an IP address or network key; placeholder recorded', [
            'length' => strlen($ipAddress),
            'recorded_as' => IpAddressHelper::UNKNOWN_IP,
        ]);

        return IpAddressHelper::UNKNOWN_IP;
    }

    /**
     * Derives a 32-byte encryption key from password and user ID using PBKDF2.
     *
     * Security notes:
     * - Uses user ID as salt (predictable but acceptable here)
     * - PBKDF2 with 100,000 iterations provides protection against brute force
     * - Key is derived from password, so changing password invalidates all encrypted data
     * - This is intentional: notes are user-encrypted and tied to the password
     *
     * @param string $password The user's password.
     * @param int $userId The user's ID.
     * @return string The derived binary key.
     */
    private function deriveEncryptionKey(#[\SensitiveParameter] string $password, int $userId): string
    {
        return hash_pbkdf2('sha256', $password, (string) $userId, 100000, 32, true);
    }

    /**
     * Re-hashes a just-verified password with the current default algorithm and cost.
     *
     * Best effort: the credentials were valid, so a failed save must not fail the login.
     */
    private function upgradePasswordHash(User $user, #[\SensitiveParameter] string $password): void
    {
        $previousHash = $user->passwordHash;

        try {
            $user->passwordHash = $this->hashPassword($password);
            $user->save();
        } catch (\Throwable $e) {
            $user->passwordHash = $previousHash;
            $this->logger->warning('Password hash upgrade failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Once output has started a cookie only causes a warning; callers revoke the token as well. */
    private function expireRememberCookie(): void
    {
        if (!headers_sent()) {
            $this->sendRememberCookie('', time() - 3600);
        }
    }

    /**
     * An empty value with a past expiry removes the cookie.
     */
    protected function sendRememberCookie(#[\SensitiveParameter] string $value, int $expires): void
    {
        setcookie(
            RememberTokenManager::COOKIE_NAME,
            $value,
            [
                'expires' => $expires,
                'path' => '/',
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]
        );
    }

    /**
     * Removes everything from the session except the preserved keys.
     *
     * Unsets key by key rather than reassigning $_SESSION, which would detach
     * references held on preserved entries.
     */
    private function clearSessionData(): void
    {
        foreach (array_keys($_SESSION ?? []) as $key) {
            if (!in_array($key, self::SESSION_PRESERVED_KEYS, true)) {
                unset($_SESSION[$key]);
            }
        }
    }

    private function discardSession(): void
    {
        $this->clearSessionData();
        $this->regenerateSessionId();
    }

    /** getUser() can run with no active session or after output has started. */
    private function regenerateSessionId(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
    }

    /**
     * Gets the encryption key from the session.
     *
     * @return string|null The encryption key, or null if not available.
     */
    public function getEncryptionKey(): ?string
    {
        if ($this->userKeys instanceof UserKeyService && !$this->getUser() instanceof User) {
            return null;
        }

        return $_SESSION[self::SESSION_ENCRYPTION_KEY] ?? null;
    }

    /**
     * Resets the service state for the next request.
     * Crucial for long-running processes like FrankenPHP.
     */
    public function resetState(): void
    {
        $this->currentUser = null;
        $this->userLoaded = false;
        $this->spentCookie = null;
    }
}
