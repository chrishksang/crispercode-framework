<?php

declare(strict_types=1);

namespace CrisperCode\EntityManager;

use CrisperCode\Attribute\EntityManagerAttribute;
use CrisperCode\Entity\LoginAttempt;

/**
 * Manager for login attempt tracking and rate limiting.
 *
 * Provides methods to record attempts, check rate limits, and cleanup old records.
 *
 * Everything here uses the login_attempts table only, so logging in keeps working when this code
 * is deployed before schema:sync has run. That holds for the login path alone: throttling of
 * registration and similar actions lives in ThrottleEventManager, whose table must exist before
 * an app calls it.
 *
 * @extends EntityManagerBase<LoginAttempt>
 * @package CrisperCode\EntityManager
 */
#[EntityManagerAttribute(entityClass: LoginAttempt::class)]
class LoginAttemptManager extends EntityManagerBase implements EntityManagerInterface
{
    /**
     * Rate limiting thresholds: [max_attempts => lockout_minutes]
     */
    private const LOCKOUT_THRESHOLDS = [
        5 => 1,    // After 5 failures: 1 minute lockout
        10 => 5,   // After 10 failures: 5 minute lockout
        20 => 30,  // After 20 failures: 30 minute lockout
    ];

    /**
     * Factor applied to LOCKOUT_THRESHOLDS when counting failures for an email across all IP addresses.
     *
     * Above 1, someone guessing from elsewhere needs that many times more failures to lock the
     * account's owner out everywhere, at the price of allowing a distributed guesser that many times
     * more attempts. 1 applies the same thresholds as for a single IP.
     */
    public const EMAIL_SCOPE_MULTIPLIER = 2;

    /**
     * Records a login attempt.
     *
     * @param string $email The email address attempted.
     * @param string $ipAddress The client IP address.
     * @param bool $successful Whether the attempt was successful.
     * @return LoginAttempt The recorded attempt.
     */
    public function recordAttempt(string $email, string $ipAddress, bool $successful): LoginAttempt
    {
        /** @var LoginAttempt $attempt */
        $attempt = $this->entityFactory->create(LoginAttempt::class);
        $attempt->email = strtolower(trim($email));
        $attempt->ipAddress = $ipAddress;
        $attempt->successful = $successful ? 1 : 0;
        $attempt->setAttemptedAtNow();
        $attempt->save();

        return $attempt;
    }

    /**
     * Gets the count of recent failed login attempts for the email or the IP address, combined.
     *
     * Lockouts are no longer decided from this combined count; see getLockoutSecondsRemaining().
     *
     * @param string $email The email address to check.
     * @param string $ipAddress The IP address to check.
     * @param int $minutes How far back to look (in minutes).
     * @return int The number of failed attempts.
     */
    public function getRecentFailedCount(string $email, string $ipAddress, int $minutes = 60): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - ($minutes * 60));
        $email = strtolower(trim($email));

        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM login_attempts
             WHERE (email = %s OR ip_address = %s)
             AND successful = 0
             AND attempted_at > %s",
            $email,
            $ipAddress,
            $cutoff
        );
    }

    /**
     * Checks if further login attempts should be blocked.
     *
     * Failures are counted separately for three scopes, and the longest resulting lockout applies:
     *  - this email from this IP, at LOCKOUT_THRESHOLDS;
     *  - any email from this IP, at LOCKOUT_THRESHOLDS;
     *  - this email from any IP, at LOCKOUT_THRESHOLDS x EMAIL_SCOPE_MULTIPLIER.
     *
     * As configured, the first scope never decides the result: its failures are a subset of the
     * second scope's and both use the same thresholds, so whenever it locks, the IP scope locks for
     * at least as long. It is kept because it is the rule that has to survive if the IP thresholds
     * are ever raised above the per-email ones (for example to be gentler on shared addresses); it
     * starts to matter at that point without further changes here.
     *
     * Returns the number of seconds until the lockout expires, or 0 if not locked out.
     *
     * @param string $email The email address to check.
     * @param string $ipAddress The IP address to check.
     * @return int Seconds remaining in lockout, or 0 if not locked.
     */
    public function getLockoutSecondsRemaining(string $email, string $ipAddress): int
    {
        $email = strtolower(trim($email));
        $now = time();

        // The WHERE fragments are fixed strings; values only ever travel as query parameters.
        // Each entry is [condition, values, threshold multiplier]. The first is redundant while it
        // shares the second's multiplier (see the docblock).
        $scopes = [
            ['email = %s AND ip_address = %s', [$email, $ipAddress], 1],
            ['ip_address = %s', [$ipAddress], 1],
            ['email = %s', [$email], self::EMAIL_SCOPE_MULTIPLIER],
        ];

        $remaining = 0;
        foreach ($scopes as [$where, $params, $multiplier]) {
            $failureTimes = $this->getRecentFailureTimes($where, $params, $multiplier, $now);
            $remaining = max($remaining, $this->getLockoutSecondsForFailures($failureTimes, $multiplier, $now));
        }

        return $remaining;
    }

    /**
     * Loads the times of the most recent failures in one scope, newest first.
     *
     * One query serves every threshold: it reaches back as far as the longest lockout and returns no
     * more rows than the highest threshold needs, however many failures the scope has.
     *
     * @param string $where SQL condition selecting the scope. Must be a fixed string, never built from input.
     * @param list<string> $params Values for the placeholders in $where.
     * @param int $multiplier Factor applied to the thresholds for this scope.
     * @param int $now Current Unix time.
     * @return list<int> Unix times of the failures, newest first.
     */
    private function getRecentFailureTimes(string $where, array $params, int $multiplier, int $now): array
    {
        $cutoff = date('Y-m-d H:i:s', $now - (max(self::LOCKOUT_THRESHOLDS) * 60));
        $limit = max(array_keys(self::LOCKOUT_THRESHOLDS)) * $multiplier;

        $rows = $this->db->queryFirstColumn(
            "SELECT attempted_at FROM login_attempts
             WHERE {$where}
             AND successful = 0
             AND attempted_at > %s
             ORDER BY attempted_at DESC
             LIMIT %i",
            ...[...$params, $cutoff, $limit]
        );

        $times = [];
        foreach ($rows as $attemptedAt) {
            $time = strtotime((string) $attemptedAt);
            if ($time !== false) {
                $times[] = $time;
            }
        }

        return $times;
    }

    /**
     * Works out the lockout for one scope from its recent failures.
     *
     * A threshold applies when that many failures fall inside its own lockout period; the lockout
     * then runs for that period from the most recent failure.
     *
     * @param list<int> $failureTimes Unix times of the failures, newest first.
     * @param int $multiplier Factor applied to the thresholds for this scope.
     * @param int $now Current Unix time.
     * @return int Seconds remaining in lockout, or 0 if not locked.
     */
    private function getLockoutSecondsForFailures(array $failureTimes, int $multiplier, int $now): int
    {
        $remaining = 0;

        foreach (self::LOCKOUT_THRESHOLDS as $maxAttempts => $lockoutMinutes) {
            $needed = $maxAttempts * $multiplier;
            $lockoutSeconds = $lockoutMinutes * 60;

            // Newest first, so the $needed-th entry being inside the period means at least that many are.
            if (!isset($failureTimes[$needed - 1]) || $failureTimes[$needed - 1] <= $now - $lockoutSeconds) {
                continue;
            }

            $remaining = max($remaining, $failureTimes[0] + $lockoutSeconds - $now);
        }

        return $remaining;
    }

    /**
     * Checks if login is currently allowed.
     *
     * @param string $email The email address to check.
     * @param string $ipAddress The IP address to check.
     * @return bool True if login is allowed.
     */
    public function isLoginAllowed(string $email, string $ipAddress): bool
    {
        return $this->getLockoutSecondsRemaining($email, $ipAddress) === 0;
    }

    /**
     * Gets the count of recent login attempts from an IP.
     *
     * @deprecated Despite its name this does not count registrations. It counts every login attempt
     *             recorded from the IP address, successful or not, so people simply logging in use
     *             up the limit. Use ThrottleEventManager::getRecentCount() with
     *             ThrottleEventManager::KIND_REGISTRATION, which counts only events recorded as
     *             registrations.
     *
     * @param string $ipAddress The IP address to check.
     * @param int $minutes How far back to look (in minutes).
     * @return int The number of registration attempts.
     */
    public function getRecentRegistrationCount(string $ipAddress, int $minutes = 60): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - ($minutes * 60));

        return (int) $this->db->queryFirstField(
            "SELECT COUNT(*) FROM login_attempts 
             WHERE ip_address = %s 
             AND attempted_at > %s",
            $ipAddress,
            $cutoff
        );
    }

    /**
     * Checks if registration is allowed from this IP address.
     *
     * Allowed while fewer than 5 login attempts were recorded from the IP in the last hour.
     *
     * @deprecated Despite its name this does not count registrations. It counts every login attempt
     *             recorded from the IP address, successful or not, so five ordinary logins from an
     *             address block registration there for an hour. Use
     *             ThrottleEventManager::recordIfAllowed() with ThrottleEventManager::KIND_REGISTRATION,
     *             which checks and records registrations on their own.
     *
     * @param string $ipAddress The IP address to check.
     * @return bool True if registration is allowed.
     */
    public function isRegistrationAllowed(string $ipAddress): bool
    {
        return $this->getRecentRegistrationCount($ipAddress, 60) < 5;
    }

    /**
     * Clears failed attempts after a successful login.
     *
     * Only failures for this email from this IP are removed. A successful login says nothing about
     * failures recorded against other emails from the same IP, or against this email from elsewhere.
     *
     * @param string $email The email address.
     * @param string $ipAddress The IP address.
     */
    public function clearFailedAttempts(string $email, string $ipAddress): void
    {
        $email = strtolower(trim($email));

        $this->db->query(
            "DELETE FROM login_attempts
             WHERE email = %s AND ip_address = %s
             AND successful = 0",
            $email,
            $ipAddress
        );
    }

    /**
     * Removes old login attempts from the database.
     *
     * @param int $olderThanHours Remove attempts older than this many hours.
     * @return int Number of records deleted.
     */
    public function cleanupOldAttempts(int $olderThanHours = 24): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - ($olderThanHours * 3600));

        $this->db->query(
            "DELETE FROM login_attempts WHERE attempted_at < %s",
            $cutoff
        );

        return $this->db->affectedRows();
    }
}
