# iWorks Test Plugin

A premium-style WordPress test plugin built on the [iWorks License Gate](../dev-iworks-license-gate) client. It shows a dismissible message on every admin dashboard screen with the plugin name and its current version, and registers itself with the shared **iWorks Licenses** screen for license key management.

## Features

- Dashboard notice with the plugin name and version (dismissable)
- Pro-flavor marker: the presence of `inc/class-iworks-license-gate-client.php`
- License-gated updates via the iWorks License Gate client
- Shows a non-dismissible admin notice while no valid license key is set, with a link to **Settings → iWorks Licenses**

## Requirements

- WordPress 6.0+
- PHP 7.4+

## Installation

1. Upload the `iworks-test-plugin` folder to `/wp-content/plugins/`, or install the zip through **Plugins → Add New → Upload Plugin**.
2. Activate **iWorks Test Plugin** on the Plugins screen.
3. Enter a license key under **Settings → iWorks Licenses** to unlock updates and support.

## License gate client

The plugin embeds the iWorks License Gate client (`inc/class-iworks-license-gate-client.php`). In development the license server points to `https://wordpress.test/`; release builds replace it with `https://premium.iworks.pl` (see `build.ts`).

## Development

```sh
bun install        # install build dependencies
bun build.ts       # build all release zips into dist/
```

Release zips are named `iworks-test-plugin.<version>.zip` and contain the `iworks-test-plugin/` folder. The build verifies that no development files leak into a release.

## License

GPL v2 or later.
