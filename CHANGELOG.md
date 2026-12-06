# Changelog

All notable changes to AeonComposerRegistry will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - 2026-12-06

### Added

- Settings → Extensions → "Composer Registries": add/remove Composer repositories (stored in the project `composer.json`, credentials in `auth.json`).
- Lists Shopware plugins from those registries with the newest version compatible with the running Shopware, and installs or updates them via `composer require` plus Shopware's own extension lifecycle.
