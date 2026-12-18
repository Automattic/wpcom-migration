# Fake WordPress.com answers

`fake-wpcom-answers.php` is a must-use plugin for testing by hand. It answers the plugin's migration requests to WordPress.com with canned replies, so you can walk through every migration screen on a test site without a real migration. It is for test sites only. The build never copies anything from `tests/` into the plugin or its zip.

## Install

1. Copy or symlink the file into the test site's `wp-content/mu-plugins/`:

   ```sh
   ln -s "$PWD/tests/manual/fake-wpcom-answers.php" /path/to/site/wp-content/mu-plugins/
   ```

2. Turn it on in `wp-config.php`. Without this line it does nothing:

   ```php
   define( 'WPCOM_MIGRATION_FAKE_WPCOM', true );
   ```

The site also needs:

- the start left on, as it is by default: no `wpcom_migration_start_enabled` filter returning false;
- a user connected to WordPress.com through the plugin. The connection is real; the tool lets it through;
- OpenSSL, and no migration key stored.

## What it fakes

It answers only `POST wpcom/v2/migration-plugin/start`, `GET .../status` and `GET .../destination`. Every other request goes through, including the Jetpack connection. Faked runs never install a key on the site or export anything: nothing on WordPress.com is involved.

The answers carry English messages and labels, as WordPress.com's do, but the screens never show them. They show the plugin's own translated wording, from the codes and step numbers alone.

## Choosing a scenario

Use the **Fake WP.com** menu in the admin bar, which only administrators see. **Restart** starts the current scenario again. Or use WP-CLI:

```sh
wp option update wpcom_migration_fake_scenario failed_live_preview
```

Switching scenario clears the tool's own state and what the plugin stored: the status and destination answers, the record of a start, and the record that WordPress.com's start is switched off. The next screen then asks again. The migration screen shows a notice, "Fake WordPress.com answers: <scenario>".

## Scenarios

| Scenario | Screen | What happens next |
| --- | --- | --- |
| `none` | Start: Migrate | Migrate runs like `flow` |
| `destination_waiting` | Continue on WordPress.com | |
| `destination_failed` | Continue (no answer from `/destination`, 500) | |
| `cancelled` | Start: Migrate | Migrate runs like `flow` |
| `flow` | Start: Migrate | 201, then creating the site, running through the 4 steps, and completed with a live preview, about 75 seconds after Migrate |
| `ready_live_preview` | Ready, with Start migration | 200, then running and completed |
| `ready_no_preview` | Ready, continue on WordPress.com | |
| `not_queued` | Ready, with Start migration | 503 `site_migration_not_queued` |
| `failed_live_preview` | Needs attention, with Try again | 200 with the new attempt, then running and completed |
| `failed_retry_spent` | Needs attention, with Try again | 200 with `state: failed`, so no retry is left |
| `failed_retry_refails` | Needs attention, with Try again | 200 running, then `/status` reports failed with a newer `started_at`, so the failure shows again at once |
| `assisted_failed`, `assisted_ready` | The migration team has it | |
| `assisted_completed` | Preview your site | |
| `preview_expired` | Preview expired | |
| `kept` | Connect your domain | |
| `start_completed` | Start: Migrate | 200 with `state: completed`: nothing new starts, and the screen shows the completed migration's preview |
| `preview_site_limit_reached`, `preview_site_unavailable`, `preview_site_blocked`, `preview_site_rate_limited`, `preview_site_busy`, `migration_plugin_start_in_progress` | Start: Migrate | `/start` refuses with that code and its HTTP status (409, 403, 403, 429, 409, 409) |
| `start_timeout` | Start: Migrate | `/start` fails as a timeout |
| `start_unauthorized` | Start: Migrate | `/start` answers 401 `invalid_token`: a failure worth trying again |
| `start_clock_wrong` | Start: Migrate | `/start` answers 401 with a `Date` header an hour behind: the screen says to check the site's clock |
| `source_mismatch` | Old address | 403 on `/status`, 409 on `/start` |
| `routes_disabled` | Set up on WordPress.com first, as with the start off | 503 `migration_plugin_routes_disabled` on `/status` and `/start`. The plugin then shows the start-off screens for 5 minutes, without Migrate or the browser script, and asks nothing until then. Switching scenario clears that |
| `routes_missing` | Set up on WordPress.com first, as with the start off | 404 `rest_no_route` on `/status` and `/start`, as before WordPress.com has the routes. The same as `routes_disabled` |
| `status_error` | Set up on WordPress.com first | 500 on `/status` |
| `clock_wrong` | Continue on WordPress.com, saying to check the site's clock | 401 `invalid_signature` "The timestamp is too old." on every request, with no `Date` header |

The e2e scenario `fake-wpcom` checks each scenario's first screen from this table.
