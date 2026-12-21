# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-12-21

### Added

- Dashboard notice showing the plugin name and version.
- iWorks License Gate client (`inc/class-iworks-license-gate-client.php`) with:
  - shared "iWorks Licenses" settings screen for license key entry,
  - per-product admin notice while no valid license key is set,
  - license-gated updates (`pre_set_site_transient_update_plugins`, `plugins_api`).
- Release build (`build.ts`) generating versioned zips with the production
  license server URL substituted for the development one.

[Unreleased]: https://example.com/iworks-test-plugin/compare/1.0.0...HEAD
[1.0.0]: https://example.com/iworks-test-plugin/releases/tag/1.0.0
