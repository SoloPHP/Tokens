# Getting started

Use a one-time token for a reset link or invitation and a renewable token for a session. A token has a **subject** (the account or resource it belongs to), optional **data** and an **expiry**. The client only needs the secret.

## Install

Solo Tokens 2.0 requires PHP 8.3 or later. Composer installs `psr/clock`. The in-memory store has no other dependencies.

```sh
composer require "solophp/tokens:^2.0"
```

## Upgrading from 1.x {#upgrade}

If you use the built-in stores, update the Composer constraint to `^2.0`. Existing calls keep their behavior. Keep the same Redis database and prefix. Existing tokens remain usable until they expire, are consumed or are revoked. No data migration or forced sign-in is required.

If you implement `Solo\Tokens\TokenStore`, add this method to each implementation, decorator and test double before switching versions.

```php
public function extend(#[\SensitiveParameter] string $secret, int $ttlSeconds): ?Token
```

Use `Solo\Tokens\Token` as the return type. A decorator can delegate directly to the wrapped store. A custom store must check liveness and update the expiry atomically. An implementation that calls `find()` and then unconditionally writes a record can restore a token revoked between those steps.

- Validate the lifetime even when the secret is missing or malformed.
- Return `null` for a missing, expired, consumed or revoked token.
- Preserve the secret, subject and data. Return the later of the current expiry and the store's current time plus `$ttlSeconds` as `expiresAt`.
- Report storage failures and damaged records with `TokenStoreException`. Leave a damaged record's expiry unchanged.

See the [full contract](./api.md#extend) and [Redis behavior](./details.md#atomicity).

## Create a store

With Redis 5.0 or later and the `redis` PHP extension, pass a connected phpredis client.

```php
use Solo\Tokens\RedisTokenStore;

$redis = new Redis();
$redis->connect('127.0.0.1', 6379);

$resets = new RedisTokenStore($redis, 'app:password-reset:');
$sessions = new RedisTokenStore($redis, 'app:session:');
$invitations = new RedisTokenStore($redis, 'app:invitation:');
```

Use a separate prefix for each purpose. A store treats all its tokens alike, so a reset link kept in the session store could open a session. With the in-memory store, use separate instances.

In a multi-tenant application, make the subject unique within its store. For example, if account IDs are local to a tenant, use a subject such as `"{$tenantId}:{$userId}"` for both `issue()` and `revokeAll()`.

The Redis client must use immediate execution with serialization and compression disabled. See [Redis requirements and permissions](./details.md#storage-on-redis).

## Send a password-reset link

```php
$resets->revokeAll($email);
$secret = $resets->issue($email, ttlSeconds: 3600);
$mailer->send($email, "https://example.com/reset?token={$secret}");
```

`issue()` returns a secret of 64 hex characters. The store keeps the hash of the secret. Two concurrent requests can each issue a valid link because `revokeAll()` and `issue()` are separate operations.

## Spend it once

Consume the link when the user submits the new password, after checking the password policy.

```php
$token = $resets->consume($submittedToken) ?? throw new InvalidResetLink();
$users->setPassword($token->subject, $newPassword);
```

If two requests consume the same token, one gets the token and the other gets `null`. If saving the password fails, the user needs a fresh link.

## Keep a session

The following examples run in separate request handlers. Configure the cookie name and options once in your application. The example uses HTTPS and a 30-minute server-side idle timeout.

```php
$cookieOptions = [
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
];
$idleSeconds = 1800;
```

### Sign in

After authenticating the user, issue a fresh token.

```php
$secret = $sessions->issue((string) $user->id, $idleSeconds);
setcookie('session', $secret, $cookieOptions);
```

This sets a [browser session cookie](https://www.php.net/manual/en/function.setcookie.php). The server checks the token's expiry independently. Extending the token keeps the same secret and leaves the cookie unchanged.

### Check a request

Decide which requests count as activity in your application. For example, let a saved edit renew the session and let a background counter update read it without renewal.

```php
$secret = $_COOKIE['session'] ?? '';
$session = $isUserActivity
    ? $sessions->extend($secret, $idleSeconds)
    : $sessions->find($secret);

if ($session === null) {
    throw new SignInRequired();
}

$userId = $session->subject;
```

| Request | Operation | Server expiry |
|---|---|---|
| 10:00 sign-in | `issue($id, 1800)` | 10:30 |
| 10:10 background poll | `find($secret)` | 10:30 |
| 10:20 user action | `extend($secret, 1800)` | 10:50 |
| 10:25 shorter renewal | `extend($secret, 300)` | 10:50 |
| 10:50 next request | `extend($secret, 1800)` | Expired, returns `null` |

The lifetime is measured from the current time. Repeated activity can keep a token alive indefinitely. If your application requires an [absolute session limit](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html#absolute-timeout), store the start time and enforce the limit on every request, including background checks. The application also checks current account status and permissions.

### Sign out

Revoke the token on the server and clear the browser cookie using the original path and domain.

```php
$sessions->revoke($_COOKIE['session'] ?? '');
setcookie('session', '', ['expires' => time() - 3600] + $cookieOptions);
```

For sign-out on all devices call `$sessions->revokeAll((string) $user->id)` instead of `revoke()` and clear the local cookie. If the store reports an error, server-side revocation is unconfirmed. See [failure handling](./details.md#failures).

## Carry data with a token

```php
$secret = $invitations->issue($email, ttlSeconds: 72 * 3600, data: [
    'role' => 'manager',
    'invitedBy' => $admin->id,
]);

// When the invitation is accepted
$token = $invitations->consume($submitted);
$role = $token?->data['role'];
```

The data must encode as JSON within 512 levels. Objects come back as arrays. Keep sensitive credentials out of the subject and data.

## Keep a token in your own table

When the token belongs in an existing database row, use `Secret` directly.

```php
use Solo\Tokens\Secret;

$secret = Secret::generate();
$accounts->update($accountId, [
    'invitation_hash' => Secret::hash($secret),
    'invitation_expires_at' => new DateTimeImmutable('+72 hours'),
]);

// When the link comes back
$hash = Secret::hash($submitted);
$account = $hash === null ? null : $accounts->findOneBy(['invitation_hash' => $hash]);
```

`Secret::hash()` returns `null` for malformed input. Check the expiry and enforce single use in the same transaction as the protected database change.

## Test with the in-memory store

```php
use Solo\Tokens\InMemoryTokenStore;

$store = new InMemoryTokenStore();
$secret = $store->issue('user-1', ttlSeconds: 60);
$token = $store->extend($secret, ttlSeconds: 600);

assert($token?->subject === 'user-1');
$store->revoke($secret);
assert($store->extend($secret, ttlSeconds: 600) === null);
```

Pass a PSR-20 clock to control time in tests. Each store instance has its own tokens and follows the same [expiry rules](./details.md#expiry-and-time) as Redis.
