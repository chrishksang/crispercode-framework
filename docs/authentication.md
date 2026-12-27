# Authentication and rate limits

`AuthService` handles logins, sessions, remember-me tokens and login lockouts. `AuthMiddleware` redirects anyone who is not logged in to `/login`.

```php
$ip = $ipAddressHelper->getClientIp($request);
$result = $authService->attemptLogin($email, $password, $ip, $rememberMe, $userAgent);
```

Behind a proxy, [configure it as trusted](configuration.md#trusted-proxies) first, or one visitor's failed logins lock everyone out.

An IPv6 client is counted by its /64 network, because one subscriber can use any address in it. Visitors who arrive through a NAT64 translator (`64:ff9b::/96`) all share one count.

`findUserByEmail()` returns `null` for a malformed address, so validate the format before using it to check whether an address is taken.

PHP does not inherit `#[\SensitiveParameter]`: repeat it when you override a method that has it or implement `EmailServiceInterface`.

## Earlier logins in the same browser

A successful login, `login()` included, replaces any login the browser had. Pass `$rememberMe` again for a user who should stay remembered.

Call `logout()` before `session_write_close()`, or the next request is still logged in. `logout(true)` revokes the user's remember-me tokens on every device, but sessions already open elsewhere last up to 24 hours after their login.

## Requiring a verified email

By default an unverified user can log in. To refuse them:

```php
AuthService::class => \DI\autowire()   // or TracedAuthService::class
    ->constructorParameter('requireVerifiedEmail', true),
```

A login with the right password then fails with `emailNotVerified` set in the result, remember-me logins are refused, and `getUser()` logs out a user who is not, or no longer, verified.

- **Limit resends** as shown below, and do not send one automatically on `emailNotVerified`. Each resend invalidates the link before it.
- **Do not verify on a GET if the password was set before the address was verified.** Anyone can register someone else's address, and one click by its owner would verify an account whose password they do not hold. Ask for the password, or set a new one, in the confirm step.

## Stored encryption keys

`AuthService::getEncryptionKey()` returns a key derived from the password. With a `UserKeyService`, it is instead a random key that is kept in `user_keys`, encrypted under the password:

```php
AuthService::class => \DI\autowire()   // or TracedAuthService::class
    ->constructorParameter('userKeys', \DI\get(UserKeyService::class)),
```

It needs the `sodium` and `intl` extensions, and `schema:sync` first.

- **Existing accounts cannot log in until the app converts them.** In one transaction: call `create()`, re-encrypt the user's data under the key it returns, and store a new hash from `hashPassword()`.
- **Losing a user's row in `user_keys` loses their data.** Keep a backup off the host.
- **Empty the session store and `remember_tokens`** when switching on, before running older code again, and after restoring a database. Older code does not check the keys they hold.
- To register a user, save the hash from `hashPassword()` and call `create()` in one transaction.
- Do not offer password changes yet: they lock the user out of their data.
- Limit new passwords to 72 bytes after `UserKeyService::normalize()`. The hash ignores the rest and the key does not.

`attemptLogin()` sets `keyUnavailable` when the password was right but the key could not be unlocked. It is logged as critical and not counted as a failed login. `login()` throws `UserKeyUnavailable` unless the session already holds the user's key, so users without a password cannot log in.

## Limiting other actions

`ThrottleEventManager` limits actions such as registering. Its counts are separate from login lockouts:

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

If the action looks up an account, pass that and not the typed address, which can match an account in many spellings. To resend a verification email:

```php
$user = $authService->findUserByEmail($email);
$allowed = $throttleEvents->recordIfAllowed(
    ThrottleEventManager::KIND_VERIFICATION_RESEND,
    $ip,
    $user ?? $email,
    maxEventsPerSubject: 3,
);
if ($allowed && $user !== null && !$user->emailVerified) {
    $emailVerification->sendVerificationEmail($user);
}
// Same answer to the visitor in every case.
```

`user+tag@` addresses are counted separately.

- Simultaneous requests cannot overshoot a limit on MySQL and MariaDB, where a named lock is held for each kind of action. On SQLite and PostgreSQL they can.
- A request that waits more than two seconds for the lock is refused, and a warning is logged.
- It cannot be used inside a transaction, or on a connection with autocommit off.
- Emails are stored as a plain SHA-256 digest, so anyone who can read the table can test guesses against it. To prevent that, pass `hash_hmac('sha256', strtolower(trim($user?->email ?? $email)), $key)` as the subject, with `$user` found as above.

## Cleaning up

Nothing deletes old rows by itself. Schedule:

- `LoginAttemptManager::cleanupOldAttempts()` and `ThrottleEventManager::cleanupOldEvents()`, keeping rows at least as long as the longest window the app checks;
- `RememberTokenManager::cleanupExpired()` and `EmailVerificationTokenManager::cleanupExpired()`.
