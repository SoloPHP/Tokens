---
layout: home

hero:
  name: Solo Tokens
  text: Hand out the secret. Keep only the hash.
  tagline: One-time links and renewable sessions for PHP, backed by Redis or an in-memory store.
  image:
    src: /logo.svg
    alt: Solo Tokens
  actions:
    - theme: brand
      text: Get started
      link: /guide/
    - theme: alt
      text: API reference
      link: /guide/api

features:
  - icon: 🔒
    title: Only the hash is stored
    details: The client receives a random secret. The store keeps its SHA-256 hash alongside the subject, data and expiry.
  - icon: ☝️
    title: Single use under load
    details: consume() finds and removes a token in one step, so two clicks on one reset link at the same moment cannot both pass. On Redis that step is one Lua script.
  - icon: 🧹
    title: Revoke one or all
    details: End one token, or every token issued for a subject, such as all sessions after a password change.
  - icon: ⏱️
    title: Renew on activity
    details: extend() moves a live token's expiry forward without changing its secret. Use find() for background requests that should leave the expiry alone.
  - icon: 🙈
    title: Redacted parameters
    details: PHP redacts secret arguments in stack traces. Malformed secrets return early without a trip to Redis.
  - icon: 🧪
    title: Test with a clock
    details: InMemoryTokenStore passes the same contract tests as the Redis store and takes a PSR-20 clock, so tests can move time.
---

<style>
:root {
  --vp-home-hero-name-color: transparent;
  --vp-home-hero-name-background: linear-gradient(135deg, #10b981 0%, #3b82f6 100%);
  --vp-home-hero-image-background-image: linear-gradient(135deg, #10b98130 0%, #3b82f630 100%);
  --vp-home-hero-image-filter: blur(44px);
}

.VPHero .VPImage {
  max-width: 200px;
  max-height: 200px;
}
</style>

## Send a reset link and spend it once

```php
use Solo\Tokens\RedisTokenStore;

$redis = new Redis();
$redis->connect('127.0.0.1', 6379);
$resets = new RedisTokenStore($redis, 'app:password-reset:');

$secret = $resets->issue($email, ttlSeconds: 3600);
$mailer->send($email, "https://example.com/reset?token={$secret}");

// Later, when the link comes back:
$token = $resets->consume($submittedToken) ?? throw new InvalidResetLink();
$users->setPassword($token->subject, $newPassword);
```

The store keeps only the hash of `$secret`. `consume()` returns the token once and `null` ever after. Read the
[getting-started guide](./guide/index.md) for sessions, revoking and tokens kept in your own tables.

## Installation

PHP **8.3+** is required. Composer installs `psr/clock` **^1.0** with the package. `RedisTokenStore` needs the
`redis` extension and Redis 5.0 or later.

```sh
composer require "solophp/tokens:^2.0"
```

Read the [getting-started guide](./guide/index.md) or [upgrade from 1.x](./guide/index.md#upgrade).
