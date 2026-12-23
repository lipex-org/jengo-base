<p align="center">
  <a href="https://lipex-org.github.io/jengophp.com/">
    <img src="https://raw.githubusercontent.com/lipex-org/jengophp.com/main/public/logo-full.png" width="220" alt="Jengo Logo">
  </a>
</p>

<h1 align="center">Jengo Base</h1>

<p align="center">
  <strong>The foundational core of the Jengo Framework providing dynamic command variants, package installers, ID obfuscation (Sqids), form handlers, response modifiers, and dependency injection.</strong>
</p>

<p align="center">
  <a href="https://lipex-org.github.io/jengophp.com/packages/base"><strong>Documentation</strong></a> •
  <a href="https://github.com/lipex-org/base/blob/main/LICENSE"><strong>License</strong></a> •
  <a href="https://github.com/lipex-org/base/issues"><strong>Issues</strong></a>
</p>

---

## Installation

```bash
composer require jengo/base
```

## Quick Start

```php
// Use the global Jengo helpers
page('dashboard/index', ['stats' => $stats]);
str('jengo_powerhouse')->headline(); // "Jengo Powerhouse"
arr([1, 2, 3])->map(fn($v) => $v * 2)->toArray(); // [2, 4, 6]
```

## Package Manager Flags

`jengo:install` and `jengo:setup` accept extra flags for the package managers they call:

```bash
php spark jengo:install vite --pm=pnpm --pkg:pnpm:shamefully-hoist
php spark jengo:install pest --pkg:composer:ignore-platform-req=php
php spark jengo:setup auth --pkg:composer:ignore-platform-req=ext-gd
```

- Form: `--pkg:<manager>:<flag>[=<value>]`. Managers: `composer`, `npm`, `pnpm`, `yarn`, `bun`.
- Give the flags after the other arguments. CodeIgniter CLI parses an unknown option and takes the next word as its value.
- Direct flags win over the environment variables. When no direct flag is given for a manager, `JENGO_COMPOSER_FLAGS` (composer) or `JENGO_PM_FLAGS` (Node manager) is used.
- The flags reach every package manager call made through `PackageManager`, plus installers and setups that use it. Tools built on `PackageManager` get the environment fallback without extra code.

## Documentation

For full guides, CLI command variants, and architectural blueprints, see the documentation at https://lipex-org.github.io/jengophp.com/packages/base.

## License

Released under the MIT License.