# AeonComposerRegistry

Install and update Shopware 6.7 extensions from your own Composer registries (e.g. a Gitea package
registry) right in the Administration: **Settings → Extensions → Composer Registries**.

## How it works

- Registries are plain `type: composer` entries in the project `composer.json`; tokens go to the
  project `auth.json`. What you see in the admin is exactly what `composer` on the CLI sees.
- The package list uses Composer's own repository classes and shows only `shopware-platform-plugin`
  packages, with the newest stable version whose `shopware/core` constraint fits the running shop.
- Install/Update = `composer require <package>:^<version>` (core's `CommandExecutor`, same as plugins
  with `executeComposerCommands()`), then core's `/api/_action/extension/{install,update,activate}`.

## Requirements

- The web server user can write `composer.json`, `composer.lock`, `auth.json`, `vendor/` and
  `var/cache/composer` (used as `COMPOSER_HOME` when none is set).
- ACL: `aeon_composer_registry.viewer` to look, `aeon_composer_registry.editor` +
  `system.plugin_maintain` to change registries and install.

## Installation

```bash
composer require arthurerlich/aeon-composer-registry
bin/console plugin:refresh
bin/console plugin:install --activate AeonComposerRegistry
```

## License

MIT

## Versioning

[Semantic Versioning](https://semver.org/). A change of the supported Shopware version (the
`shopware/core` constraint in `composer.json`, e.g. `~6.7.0` → `~6.8.0`) is always a **MAJOR** bump.
Every bump needs a matching `CHANGELOG.md` entry.
