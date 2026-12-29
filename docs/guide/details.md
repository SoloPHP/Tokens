# Behavior in detail

## What a store owns

The client receives a random secret. The store indexes the token by the secret's SHA-256 hash and keeps its subject, JSON data and expiry. Anyone who can read the stored values can read the subject and the data. Keep passwords, raw tokens and other credentials out of those fields.

A store handles one purpose. Separate reset links, invitations and sessions by Redis prefix or in-memory instance. The application chooses a subject and uses it consistently for issuance and revocation. The store treats a subject as an opaque, nonempty string.

## Storage on Redis

`RedisTokenStore` uses two kinds of keys. The effective prefix combines the client's `Redis::OPT_PREFIX` with the prefix passed to the store.

| Key | Type | Contents | Expiry |
|---|---|---|---|
| `{prefix}token:{sha256 of the secret}` | Hash | `subject`, `data` and `expires` in Unix milliseconds | Token expiry |
| `{prefix}subject:{sha1 of the subject}` | Sorted set | Secret hashes scored by expiry | Latest expiry for this subject |

`issue()` removes expired index entries. An `extend()` that moves the expiry forward also removes expired entries, updates the token and its score, and sets the expiry of both keys. A shorter renewal leaves the index untouched.

When `consume()` or `revoke()` removes a token, the index expires with the longest remaining token. Redis removes the index when it becomes empty.

`find()`, `extend()` and `consume()` check that the subject index contains the token with the same expiry. If Redis evicts an index, the old tokens are rejected even if another `issue()` later creates a new index. During `revokeAll()` the script checks each token's subject so a stray entry cannot revoke a different subject's token.

### Deployment and permissions

Use a connected phpredis client on a single Redis 5.0+ server, optionally with replicas. The scripts derive keys from stored subjects at runtime. Redis Cluster is unsupported. Use a connection outside `MULTI` and pipelines with `OPT_SERIALIZER` and `OPT_COMPRESSION` disabled.

If you restrict commands with ACLs, grant access to the token and subject keys for the effective prefix. The full store uses the following commands.

| Purpose | Commands |
|---|---|
| Scripts and time | `EVAL`, `TIME` |
| Read and validate | `TYPE`, `HMGET`, `HGET`, `PTTL`, `ZSCORE`, `ZRANGE` |
| Change records and indexes | `HSET`, `PEXPIREAT`, `ZADD`, `ZREM`, `ZREMRANGEBYSCORE`, `DEL` |

The application does not need `ACL` or `CONFIG` administration privileges.

## Atomicity

Redis runs each [Lua script](https://redis.io/docs/latest/develop/programmability/eval-intro/) without interleaving other clients' commands. `consume()` reads and removes the token in one script. A concurrent consumer can only see the token before removal or find it gone.

A successful `extend()` makes two Redis calls.

1. Read the live record. PHP decodes its JSON using the same rules as `find()`.
2. In one script, recheck the token's existence, expiry and index entry. Compare its subject and raw JSON with the record validated in step 1. Only then can the script move the expiry forward.

If another client changes the subject or data between calls, renewal fails with `TokenStoreException`. Concurrent changes to the expiry are allowed. The script keeps the later expiry.

| Event between the two calls | Result of `extend()` |
|---|---|
| The token expires or another request revokes or consumes it | `null` |
| Another request extends it further | The token with the later expiry |
| The index entry disappears while the token is still live | `TokenStoreException` |
| The stored data changes | `TokenStoreException` |

Revocation after the update still removes the token. A returned `Token` describes the record at the time of the operation. It cannot guarantee that the token is still valid when the response reaches the client.

`revokeAll()` followed by `issue()` is a pair of operations. Two overlapping pairs for the same subject can leave both new tokens valid.

## Expiry and time

The lifetime is measured from the store's current time. `extend()` never adds the requested lifetime to the old expiry. A token is expired as soon as the store's clock reaches `expiresAt`.

Redis uses server time and sets an absolute expiry on the token key. The returned timestamp is independent of network delay. A record past its deadline is treated as gone even if Redis has yet to delete the key.

In memory, the PSR-20 clock decides. Lifetimes count elapsed seconds across daylight-saving changes. Each store instance keeps its own records. Long-running processes can use `purgeExpired()` to free expired entries between the periodic sweeps triggered by `issue()`.

## Data

Both stores use JSON with `JSON_PRESERVE_ZERO_FRACTION`, so `1.0` stays a float. Objects come back as arrays. `issue()` rejects invalid UTF-8, unsupported values and data nested more than 512 levels deep.

## Damaged records

A record is damaged if its key has the wrong Redis type, a field is missing, the subject is empty, the expiry is malformed, the token key never expires or the data cannot be decoded into an array. A live token also needs a valid subject index entry with a matching expiry.

| Operation | Effect on a damaged record |
|---|---|
| `find()`, `extend()` | Throw `TokenStoreException` and leave the record and its expiry in place. |
| `consume()` | Remove the record, then throw `TokenStoreException`. |
| `revoke()` | Remove the record without an error for the damage itself. |

## Failures

Use `null` to handle an absent token. Handle `TokenStoreException` separately for a damaged record, a refused client mode, an unexpected reply or a failed Redis operation. When phpredis throws `RedisException`, the exception is available through `getPrevious()`.

A Redis script does not roll back earlier writes after a command fails. On Redis 7+, renewal [checks permissions](https://redis.io/docs/latest/develop/programmability/lua-api/) before changing either expiry. Older Redis versions probe writes with the existing values. A denied renewal command leaves the token and its key deadlines unchanged.

A lost response is different. The server may already have applied the operation. For example, a caller that loses the response to `consume()` cannot assume the link is still usable. Deny access when a session cannot be verified, and report sign-out as complete only after the store confirms revocation.

## Testing

Both stores share a contract suite. The Redis tests cover real key expiries, damaged records, command permissions, concurrent consumption and concurrent renewal during revocation. CI runs the suite on PHP 8.3, 8.4 and 8.5 with Redis 7.4.

Use a disposable Redis server with `maxmemory-policy noeviction` for integration tests. They briefly adjust the global memory limit and create temporary ACL users. The [repository's development instructions](https://github.com/SoloPHP/Tokens#development) include a Docker Compose setup.
