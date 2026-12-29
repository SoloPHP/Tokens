# Changelog

## 2.0.0 — 2026-12-29

### Breaking change

- `TokenStore` now requires `extend(string $secret, int $ttlSeconds): ?Token`. Add it to custom stores, decorators and test doubles before upgrading. Both built-in stores implement it.

### Added

- `extend()` renews a live token under the same secret. Its expiry becomes the later of the current expiry and the store's current time plus the requested lifetime.
- A missing, expired, consumed or revoked token returns `null`. A concurrent extension cannot undo a revocation. Use `find()` for checks that should leave the expiry unchanged.

### Compatibility

- Existing calls to `issue()`, `find()`, `consume()`, `revoke()` and `revokeAll()` keep their behavior.
- Redis keys and stored values retain the 1.x format. Keep the same prefix to continue using existing tokens without migration.
- A successful Redis extension uses two calls. PHP validates the stored JSON, then one Lua script checks the live record and updates the expiry. The script uses the same Redis permissions as 1.0.1.

## 1.0.1 — 2026-12-18

### Fixed

- Redis rejects tokens with missing or inconsistent subject index entries. `consume()` removes a damaged token even when its index key has the wrong Redis type.
- A malformed index or a Redis permission error during validation stops `issue()` before it writes the new token. Removing the longest-lived token updates the index expiry.
- `revokeAll()` checks each token's subject before deleting it and reports Redis permission errors. Revocation reads only the subject from each token.
- Concurrent in-memory consumers can safely share a clock that suspends a PHP fiber.

### Internal

- Both stores use the same typed record and JSON conversion. Public signatures and Redis keys and values are unchanged.
- Redis scripts now also use `ZSCORE` and `HGET`. Include both commands if your Redis ACL restricts script access.
- Updated PHP_CodeSniffer, the test container's Redis extension and Vite for the documentation site.

## 1.0.0 — 2026-11-04

### Added

- `TokenStore` interface: `issue()`, `find()`, `consume()`, `revoke()` and `revokeAll()`.
- `RedisTokenStore`: one Lua script per operation, so `consume()` hands a token to one of concurrent callers. Stores only the SHA-256 of each secret.
- `InMemoryTokenStore`: the same contract in process memory, with a PSR-20 clock and `purgeExpired()`.
- `Secret`: random hex secrets and their hashes, for tokens kept in the application's own tables.
- `Token`: the subject, data and expiry of a live token.

### Internal

- One contract test suite runs against both stores, including data at the deepest JSON nesting. The Redis suite also covers stored hashes, key expiry against the Redis clock, the subject index dropping ended tokens, damaged records, the client key prefix and 20 processes consuming one token at once.
