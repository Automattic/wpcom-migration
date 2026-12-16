# Migrate to WordPress.com

Source for the [Migrate to WordPress.com](https://wordpress.org/plugins/wpcom-migration/) plugin. This repository is the source of record. The tree that ships is built from it.

## Layout

- `plugin/` — the plugin. Most of it is the upstream BlogVault tree.
- `plugin/reprint/` — the Reprint exporter, its screens, and the REST routes WordPress.com sets it up through.
- `plugin/connection/` — the Jetpack connection to WordPress.com and its part of the screen.
- `client/` — the screen's scripts, in TypeScript, built with [`@wordpress/build`](https://www.npmjs.com/package/@wordpress/build) into the plugin's `build/`.
- `bin/` — the build and the release tooling.
- `tests/e2e/` — Playground scenarios that boot the built plugin and drive the exporter, the screens, the routes and the connection.
- `tests/release/` — tests for the release tooling.

## Build

Needs PHP 8.2+, Composer, Node 22.13+ with npm, `rsync`, `zip`.

```sh
composer install      # PHPCS, WPCS
bin/build.sh
```

The build writes `build/wpcom-migration/` and `build/wpcom-migration.zip`. It builds `client/` into the plugin's `build/` directory, which only the built plugin has: nothing generated is committed. `composer test:client` type-checks `client/` and runs its tests, once `npm ci --prefix client --ignore-scripts` has installed its packages. The plugin itself runs on PHP 7.4 or newer, the floor of the Jetpack packages it uses. To activate a source checkout without building, run `composer install --no-dev --working-dir=plugin` first.

## How a migration works

WordPress.com copies sites with [Reprint](https://github.com/WordPress/reprint). This plugin implements Reprint's server module to spec, which is what WordPress.com exports the site through. It also adds REST API endpoints that set up the credential Reprint signs its requests with: a public key where the host has OpenSSL, a shared HMAC secret elsewhere. WordPress.com calls those endpoints with an application password or a Jetpack user token.

Where application passwords are unavailable, the administrator connects the site to WordPress.com from the *Connection* screen, or the plugin shares the connection of a site that already runs Jetpack. As a manual fallback, the administrator can paste the migration key WordPress.com shows into the *Migration Key* screen.

Deactivating the plugin disconnects it and discards the credentials.

## The screens

- *Connection* (`admin.php?page=wpcom-migration-status`) — connects the site to WordPress.com, then sends the user on to the migration there.
- *Migration Key* (`admin.php?page=wpcom-migration-key`) — where an administrator pastes the migration key.
- `admin.php?page=wpcom-migration-manual` — a debugging screen for setting up the credential by hand. Nothing links to it.
- `admin.php?page=wpcom-migration` — the BlogVault screen the plugin had before Reprint, kept as a fallback. Nothing links to it, on a single site or in a network's admin.

On a network, each site has its own Reprint screens and sidebar row, shown to super admins only, since one site is migrated at a time. The plugin is network-only, so it is activated from the network admin, not a site's dashboard. The next admin screen to load after activation sends the user on to a migration screen: that site's, or the main site's from the network admin, which has none. The Settings link a super admin sees in a site's plugin list leads to that site's screen. Migrating also takes the administrator role on the site: the export carries only the site's own users, so the person migrating has to be one of them. A super admin without it is told how to add themselves.

## Releasing

Run *Tag release* from the Actions tab with `minor`, `major` or a custom version. It commits the new version and its changelog to trunk and tags the commit. *Release* then builds and tests the tag and publishes a GitHub release, and *Deploy to WordPress.org* commits that release to the plugin directory. Each step can be retried by dispatching it with the tag.

The changelog is made from the titles of the pull requests merged since the last release. [AGENTS.md](AGENTS.md) says how to write them.

## Known limitations

- The reprint client appends `&reprint-api` to any URL that lacks it. If `reprint-server-wp`, the canonical Reprint WordPress plugin from the [Reprint repository](https://github.com/WordPress/reprint), is active and loads first, it answers on `reprint-api` before this plugin runs.

## Security

Need to report a security vulnerability? Go to [https://automattic.com/security/](https://automattic.com/security/) or directly to our security bug bounty site [https://hackerone.com/automattic](https://hackerone.com/automattic).
