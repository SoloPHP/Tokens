# Changelog

## 1.0.0 — 2026-11-04

### Added

- `TokenStore` interface: `issue()`, `find()`, `consume()`, `revoke()` and `revokeAll()`.
- `RedisTokenStore`: one Lua script per operation, so `consume()` hands a token to one of concurrent callers. Stores only the SHA-256 of each secret.
- `InMemoryTokenStore`: the same contract in process memory, with a PSR-20 clock and `purgeExpired()`.
- `Secret`: random hex secrets and their hashes, for tokens kept in the application's own tables.
- `Token`: the subject, data and expiry of a live token.

### Internal

- One contract test suite runs against both stores, including data at the deepest JSON nesting. The Redis suite also covers stored hashes, key expiry against the Redis clock, the subject index dropping ended tokens, damaged records, the client key prefix and 20 processes consuming one token at once.
