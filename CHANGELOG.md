# Changelog

## Unreleased

### Fixed

- Redis rejects tokens with missing or inconsistent subject index entries. A stale entry for another subject no longer causes `revokeAll()` to delete that subject's token.
- A wrong-type Redis index now stops `issue()` before it writes a token. Removing the longest-lived token updates the index expiry.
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
