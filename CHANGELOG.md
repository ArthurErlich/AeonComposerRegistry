# Changelog

All notable changes to AeonComposerRegistry will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.1] - 2026-12-09

### Added

- Renovate configuration (`renovate.json`): composer manager, Shopware group rule pinned to `~6.7.0`, automerge for minor/patch gated by CI, grouped major updates for review.

### Changed

- README: versioning rule (Shopware compatibility change = MAJOR bump).

## [0.2.0] - 2026-12-06

### Added

- "Management" tab: fuzzy search by extension name, select several extensions and install them in one go. Only versions compatible with the running Shopware are listed.

### Changed

- Registries moved to their own "Registries" tab.
- Shopware's conflicts repository (`shopware.github.io/conflicts`) is no longer listed.
- Self-update: the plugin offers Update for itself when installed via Composer (`vendor/`). A `custom/plugins` checkout of it is shown as present locally, without actions.

- Detail page per extension (click a row): logo, localized name and description, versions, release / install / update dates, authors, license, homepage, and the changelog of the offered version (`CHANGELOG.<locale>.md`, falling back to `CHANGELOG.md`).
- "Convert" for plugins in `custom/plugins` that the registry also offers: a ZIP backup of the local folder goes to the plugin's private file storage (`replaced-plugins/`), the folder is removed (restored if Composer fails), the registry version is required via Composer and Shopware's update runs if the version changed.

### Fixed

- A plugin in `custom/plugins` is no longer offered a plain Install/Update from the registry, which left Shopware on the local folder while Composer's autoloader pointed at the vendor copy (broken classes).

## [0.1.0] - 2026-12-06

### Added

- Settings → Extensions → "Composer Registries": add/remove Composer repositories (stored in the project `composer.json`, credentials in `auth.json`).
- Lists Shopware plugins from those registries with the newest version compatible with the running Shopware, and installs or updates them via `composer require` plus Shopware's own extension lifecycle.
