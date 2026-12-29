# Solo Tokens

Issue one-time links and renewable session tokens in PHP. A client receives a random secret. Redis or an in-memory store keeps its SHA-256 hash, the subject, optional data and the expiry.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/solophp/tokens.svg)](https://packagist.org/packages/solophp/tokens)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-8892BF.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

[Getting started](https://solophp.github.io/Tokens/guide/) · [API](https://solophp.github.io/Tokens/guide/api) · [Redis and failure handling](https://solophp.github.io/Tokens/guide/details) · [Changelog](CHANGELOG.md)

## Installation

```sh
composer require "solophp/tokens:^2.0"
```

Requires PHP 8.3+. Composer installs `psr/clock`. For `RedisTokenStore`, enable the `redis` PHP extension and use a single Redis server running 5.0 or later.

**Upgrading from 1.x** — The two built-in stores work with your existing calls and Redis data. Keep the same key prefix. Custom implementations of `TokenStore`, including decorators and test doubles, must add `extend(string $secret, int $ttlSeconds): ?Token`. See the [upgrade guide](https://solophp.github.io/Tokens/guide/#upgrade).

## Choose an operation

| Method | Effect |
|---|---|
| `issue($subject, $ttlSeconds, $data = [])` | Store a token and return a new 64-character secret. |
| `find($secret)` | Read the live token without changing its expiry. |
| `extend($secret, $ttlSeconds)` | Keep the same secret and move the expiry forward if necessary. |
| `consume($secret)` | Return and remove the token atomically. Only one concurrent request can consume it. |
| `revoke($secret)` | End one token. A missing token is harmless. |
| `revokeAll($subject)` | End all tokens for the subject in this store. |

`find()`, `extend()` and `consume()` return a `Token` with `subject`, `data` and `expiresAt`, or `null` for a malformed secret or a missing, expired, consumed or revoked token. Store failures and damaged records raise `Solo\Tokens\Exception\TokenStoreException`.

Use a nonempty subject and a lifetime of 1 to 2,147,483,647 seconds. The data must be a JSON-encodable array. Invalid arguments to `issue()` or an invalid lifetime passed to `extend()` raise `InvalidArgumentException`.

## Send a password-reset link

```php
use Solo\Tokens\RedisTokenStore;

$redis = new Redis();
$redis->connect('127.0.0.1', 6379);
$resets = new RedisTokenStore($redis, 'app:password-reset:');

$resets->revokeAll($email);
$secret = $resets->issue($email, ttlSeconds: 3600);
$mailer->send($email, "https://example.com/reset?token={$secret}");
```

Consume the token when the user submits a valid new password.

```php
$token = $resets->consume($submittedToken) ?? throw new InvalidResetLink();
$users->setPassword($token->subject, $newPassword);
```

The link is spent even if saving the password fails. Two overlapping `revokeAll()` and `issue()` pairs can issue two valid links. Each link still works only once.

## Renew a session on activity

Use separate Redis prefixes for each purpose. A secret from the reset store must never open a session.

```php
$sessions = new RedisTokenStore($redis, 'app:session:');
$secret = $sessions->issue((string) $user->id, ttlSeconds: 1800);
setcookie('session', $secret, [
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
]);
```

On a later request, let the application decide which actions count as activity. Background polling can use `find()`.

```php
$secret = $_COOKIE['session'] ?? '';
$session = $isUserActivity
    ? $sessions->extend($secret, ttlSeconds: 1800)
    : $sessions->find($secret);

if ($session === null) {
    throw new SignInRequired();
}
```

With a 30-minute idle period, activity at 10:20 moves a 10:30 expiry to 10:50. A shorter requested lifetime never shortens the token. A concurrent revocation cannot be undone by renewal.

The application manages cookies, authorization and any absolute session limit. The [session example](https://solophp.github.io/Tokens/guide/#keep-a-session) covers sign-out and the distinction between browser and server expiry.

## Use your own table

```php
use Solo\Tokens\Secret;

$secret = Secret::generate();
$accounts->update($accountId, [
    'invitation_hash' => Secret::hash($secret),
    'invitation_expires_at' => new DateTimeImmutable('+72 hours'),
]);
```

`Secret::generate()` accepts 32 to 64 random bytes and returns lowercase hex. `Secret::hash($submitted)` returns the SHA-256 hash or `null` for an invalid secret. Check expiry and enforce single use in the same database transaction as the protected change.

## Storage

- **Redis** — Pass a connected phpredis client outside transactions and pipelines with serialization and compression disabled. A client `OPT_PREFIX` precedes the store prefix. Redis Cluster is unsupported. See [keys, permissions and atomicity](https://solophp.github.io/Tokens/guide/details#storage-on-redis).
- **In memory** — Each `new Solo\Tokens\InMemoryTokenStore()` has independent state. Pass a PSR-20 clock to control time in tests. The store periodically removes expired records. `purgeExpired()` does so immediately and returns the count.
- **Token data** — Both stores round-trip arrays through JSON. Objects become arrays. The subject and data are readable in Redis. Keep credentials out of both fields.

## Development

Run the checks in Docker with an isolated Redis server.

```sh
docker compose -f compose.test.yaml --profile test run --build --rm tests
docker compose -f compose.test.yaml --profile test down --volumes
```

For a local run, use a **dedicated, disposable Redis 7.4 server** with `maxmemory-policy noeviction`. The integration tests create temporary ACL users and briefly change the server-wide memory limit. They need permission to run `ACL` and `CONFIG`. These permissions are only for the tests.

```sh
composer install
composer test
REDIS_TEST_HOST=127.0.0.1 REDIS_TEST_PORT=6379 composer test-integration
```

`composer test` validates the package, checks PSR-12, runs PHPStan at maximum level and executes the unit suite. Enable phpredis for the Redis tests. To build the documentation, run `npm ci` and `npm run build` in `docs/` with Node.js 22.12 or later.

## License

[MIT](LICENSE)
