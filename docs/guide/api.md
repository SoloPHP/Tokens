# Public API reference

Solo Tokens 2.0 requires PHP 8.3+ and `psr/clock` 1.x. All types below live under `Solo\Tokens`. See [Getting started](index.md) for examples and [Upgrading from 1.x](index.md#upgrade) for the interface change.

The built-in stores and `Token` are `final`. Implement `TokenStore` to supply your own storage. The built-in stores mark secret parameters with `#[\SensitiveParameter]`. Use exception types for error handling. Messages may change.

| Type | Role |
|---|---|
| `TokenStore` | Tokens of one kind: issue, find, extend, consume and revoke |
| `RedisTokenStore` | The store every process shares, on Redis through phpredis |
| `InMemoryTokenStore` | The same contract in process memory, for tests and single-process tools |
| `Token` | What a store knows about a live token |
| `Secret` | Makes and hashes secrets, for tokens kept in your own tables |
| `Exception\TokenStoreException` | Thrown when a store fails or a stored record is damaged |

## TokenStore

### issue()

```php
/** @param array<mixed> $data */
public function issue(string $subject, int $ttlSeconds, array $data = []): string
```

Stores a token for `$subject` that lives `$ttlSeconds`, and returns its secret: 64 lowercase hex characters, 32 random bytes. Only the secret's SHA-256 is stored, with the subject, the data and the moment the token ends.

Throws `InvalidArgumentException`, before storing anything, when the subject is empty, the lifetime is outside `1` to `2_147_483_647` seconds, or the data does not encode as JSON within 512 levels. Throws `TokenStoreException` when the store fails.

### find()

```php
public function find(string $secret): ?Token
```

The live token behind `$secret`, which stays usable, or `null` when there is none or the value cannot be a secret. Throws `TokenStoreException` when the store fails or the token's record is damaged; a damaged record stays in place.

### extend() {#extend}

```php
public function extend(string $secret, int $ttlSeconds): ?Token
```

Added in 2.0. For a live token, returns a token with `expiresAt = max(current expiry, store time + ttlSeconds)`. The secret, subject and data stay the same. Calling `extend()` with a shorter lifetime leaves the later expiry intact.

Returns `null` for a malformed secret or if the token is already missing, expired, consumed or revoked when the store checks it for renewal. If renewal completes first, a later revocation still removes the token. See [concurrent operations](details.md#atomicity).

The lifetime must be between `1` and `2_147_483_647` seconds. The store validates it before looking up the secret and throws `InvalidArgumentException` for an invalid value. A failed store operation or damaged record raises `TokenStoreException`. A damaged record keeps its expiry.

### consume()

```php
public function consume(string $secret): ?Token
```

The live token behind `$secret`, removed in the same step, or `null`. Of concurrent calls with the same secret, exactly one gets the token. A damaged record is removed as well, then reported with `TokenStoreException`.

### revoke()

```php
public function revoke(string $secret): void
```

Ends the token behind `$secret`, a damaged one included. A missing token or a value that cannot be a secret is ignored. Throws `TokenStoreException` when the store fails.

### revokeAll()

```php
public function revokeAll(string $subject): void
```

Ends every token issued for `$subject`. A subject without tokens is ignored. Throws `InvalidArgumentException` for an empty subject and `TokenStoreException` when the store fails.

## RedisTokenStore

```php
public function __construct(\Redis $redis, string $prefix)
```

Uses phpredis and the Redis clock. A successful `extend()` uses one read for JSON validation and one atomic update. All other operations take at most one Lua call. Use immediate execution with serialization and compression disabled. The client `OPT_PREFIX` comes before `$prefix`. Requires a single Redis 5.0+ server, optionally with replicas. Redis Cluster is unsupported. See [Storage on Redis](details.md#storage-on-redis).

## InMemoryTokenStore

```php
public function __construct(ClockInterface $clock = new SystemClock())

public function purgeExpired(): int
```

Keeps tokens per instance. The clock decides when a token ends; omit it to use system time. `issue()` drops expired tokens periodically, and `purgeExpired()` drops them at once and returns how many it removed.

## Token

```php
final readonly class Token
{
    /** @param array<mixed> $data */
    public function __construct(
        public string $subject,
        public array $data,
        public \DateTimeImmutable $expiresAt,
    ) {}
}
```

`expiresAt` is the moment the token ends. On Redis it comes from the Redis clock, in PHP's default time zone; in memory it comes from the store's clock, in that clock's time zone.

## Secret

```php
public const int MIN_BYTES = 32;
public const int MAX_BYTES = 64;

public static function generate(int $bytes = self::MIN_BYTES): string
public static function hash(string $secret): ?string
```

`generate()` returns `$bytes` random bytes in lowercase hex, so 64 to 128 characters; another length throws `InvalidArgumentException`. `hash()` returns the SHA-256 in hex, or `null` when the value is not a secret `generate()` could have made: a wrong length, an odd number of characters, upper case or anything but hex. The stores use both.

## TokenStoreException

`Solo\Tokens\Exception\TokenStoreException` extends `RuntimeException`. It is thrown when Redis fails, when the connection is in a mode the store refuses, when a script replies with something unexpected, and when a stored record is damaged. If phpredis threw `RedisException`, it is available via `getPrevious()`. The secret never appears in its message.
