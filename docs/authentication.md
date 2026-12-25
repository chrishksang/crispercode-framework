# Authentication and rate limits

`AuthService` handles logins, sessions, remember-me tokens and login lockouts. `AuthMiddleware` redirects anyone who is not logged in to `/login`.

```php
$ip = $ipAddressHelper->getClientIp($request);
$result = $authService->attemptLogin($email, $password, $ip, $rememberMe, $userAgent);
```

Behind a proxy, [configure it as trusted](configuration.md#trusted-proxies) first, or one visitor's failed logins lock everyone out.

An IPv6 client is counted by its /64 network, because one subscriber can use any address in it. Visitors who arrive through a NAT64 translator (`64:ff9b::/96`) all share one count.

`findUserByEmail()` returns `null` for a malformed address, so validate the format before using it to check whether an address is taken.

Keep `zend.exception_ignore_args` on in production. Secrets are marked `#[\SensitiveParameter]`, but that hides them only in the marked method's own stack frame, and PHP does not inherit it: repeat it when you override such a method or implement `EmailServiceInterface`.

## Requiring a verified email

By default an unverified user can log in. To refuse them:

```php
AuthService::class => \DI\autowire()   // or TracedAuthService::class
    ->constructorParameter('requireVerifiedEmail', true),
```

A login with the right password then fails with `emailNotVerified` set in the result, remember-me logins are refused, and `AuthMiddleware` ends the session of a user who is not, or no longer, verified.

- Routes outside `AuthMiddleware` that call `getUser()` or `isLoggedIn()` are not covered. Call `logoutIfEmailUnverified()` there, before any output.
- `login()` does not check either; `AuthMiddleware` ends that session at the next request.
- **Limit resends** as shown below, and do not send one automatically on `emailNotVerified`. Each resend invalidates the link before it.
- **Do not verify on a GET if the password was set before the address was verified.** Anyone can register someone else's address, and one click by its owner would verify an account whose password they do not hold. Ask for the password, or set a new one, in the confirm step.

## Limiting other actions

`ThrottleEventManager` limits actions such as registering. Its counts are separate from login lockouts. Act only when `recordIfAllowed()` returns `true`:

```php
$allowed = $throttleEvents->recordIfAllowed(
    ThrottleEventManager::KIND_REGISTRATION,   // or a name of the app's own
    $ipAddressHelper->getClientIp($request),
    $email,
    maxEvents: 5,            // from this client
    minutes: 60,
    maxEventsPerSubject: 3,  // for this address, from anywhere
    maxEventsTotal: 30,      // for the whole site
);
```

A refused request is not counted. Someone can still keep a limit reached, for an address or for the whole site, by taking each place as it frees.

**If the action looks up an account, count under the email stored for it.** MySQL matches `víctim@example.com` to `victim@example.com`, so counting what was typed gives each spelling its own limit. To resend a verification email:

```php
$user = $authService->findUserByEmail($email);
$allowed = $throttleEvents->recordIfAllowed(
    ThrottleEventManager::KIND_VERIFICATION_RESEND,
    $ip,
    $user?->email ?? $email,
    maxEventsPerSubject: 3,
);
if ($allowed && $user !== null) {
    $emailVerification->resendVerificationEmail($user->email);
}
// Same answer to the visitor in every case.
```

`user+tag@` addresses are counted separately.

- Simultaneous requests cannot overshoot a limit on MySQL and MariaDB, where a named lock is held for each kind of action. On SQLite and PostgreSQL they can.
- A request that waits more than two seconds for the lock is refused. Autowiring leaves the manager's logger out: to be told, set `->constructorParameter('logger', \DI\get(LoggerInterface::class))`.
- It cannot be used inside a transaction, or on a connection with autocommit off.
- Emails are stored as a plain SHA-256 digest, so anyone who can read the table can test guesses against it. To prevent that, pass `hash_hmac('sha256', strtolower(trim($email)), $key)` in place of the email.

## Cleaning up

Nothing deletes old rows by itself. Schedule:

- `LoginAttemptManager::cleanupOldAttempts()` and `ThrottleEventManager::cleanupOldEvents()`, keeping rows at least as long as the longest window the app checks;
- `RememberTokenManager::cleanupExpired()` and `EmailVerificationTokenManager::cleanupExpired()`.
