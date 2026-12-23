=== SnapSafe Updates ===
Tags: updates, rollback, backup, snapshot, safe update
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Safe WordPress updates. Snapshot first, update, health-check, and restore manually if the site breaks. Free, no tracking.

== Description ==

Every WordPress owner dreads clicking Update. A plugin or theme update can break your layout, your forms, or your checkout — and WordPress only auto-rolls back on a PHP fatal error, not on a broken page.

SnapSafe Updates fixes that:

* **Snapshot before every update** — the plugin/theme files stored as a zip archive (never loose executable files) plus a full database dump, kept under `wp-content/uploads/snapsafe-updates/snapshots/`.
* **Safe Update** — one click on the SnapSafe Updates dashboard: snapshot, update, then health-check the site.
* **Health checks (advisory)** — homepage, login page, and your key pages must return HTTP 200 with no fatal-error markers and no empty body; the error log is also checked for new fatals. If a check fails, SnapSafe Updates warns you and emails you. It never rolls anything back on its own — you decide, and you restore manually.
* **One-click Restore** — roll back to any snapshot from the Snapshots tab, any time.
* **Auto-snapshot** — when enabled, SnapSafe Updates also snapshots before updates started from Dashboard > Updates, so you are protected even if you update elsewhere.
* **Update log** — every snapshot, update, check, and restore is recorded.
* **Email alerts** — on a failed health check, so you know to review the site.

No external service, no SaaS backend, no tracking, no licensing system, no payment code. Everything runs on your own site. The only admin notice about Pro is a single box on the SnapSafe Updates dashboard.

> **Important:** restoring a snapshot also restores the database to the snapshot moment. Posts, orders, comments and settings changed after the snapshot will be lost. That is the right trade-off for a broken update — but do not restore casually.

== Installation ==

1. Upload the `snapsafe-updates` folder to `/wp-content/plugins/` (or install the zip from Plugins > Add New > Upload Plugin).
2. Activate the plugin through the Plugins menu.
3. Go to **SnapSafe Updates** in the admin menu.
4. Click **Safe Update** next to any pending plugin or theme update.
5. Optional: in Settings, add the key pages you want health-checked and confirm the alert email.

== Frequently Asked Questions ==

= Does it roll back automatically if an update breaks the site? =

No — not in the free version. The health check is advisory: it flags the failure, logs it, and emails you. You click Restore on the snapshot yourself. Automatic rollback is planned for a future Pro version.

= Does it work for WordPress core updates? =

Not in 1.0.0. Core updates are shown on the dashboard, but Safe Update covers plugins and themes. Core snapshots are database-only in this version. Core support is planned for a later release.

= What does the health check actually check? =

It fetches your homepage and login page (plus any key pages you configure) with the WordPress HTTP API and requires HTTP 200, a non-empty body, and no fatal-error markers such as "There has been a critical error" or "Fatal error". It also checks the error log for a new fatal in the last 2 minutes. It does not take screenshots and does not call any external service — the checks run against your own site only.

= Where are snapshots stored? =

Under `wp-content/uploads/snapsafe-updates/snapshots/`. A `.htaccess` file denies direct web access. Snapshots are capped (default: keep the last 10); older ones are pruned automatically.

= Will restoring a snapshot lose my recent content? =

Yes, for content changed after the snapshot was taken — the database is restored to the snapshot moment. Take a snapshot right before updating (Safe Update does this automatically) so the window is minutes, not days.

= What if the update itself fails halfway? =

Safe Update reports the upgrader error and tells you the snapshot number, so you can restore it manually from SnapSafe Updates > Snapshots if the site is left half-updated. Nothing is restored automatically.

= Does it need FTP credentials? =

If your server requires FTP credentials for updates, Safe Update will fail cleanly with that message. Update from Dashboard > Updates in that case — auto-snapshot still protects you there.

= Does it phone home or track anything? =

No. SnapSafe Updates makes no external calls except the health-check requests to your own site and WordPress's own update checks. There is no analytics, no licensing server, and no Freemius SDK.

== Changelog ==

= 1.0.0 =
* Initial free release for WordPress.org.
* Renamed pre-release from slug `updateguard` (already taken on
  WordPress.org) to `shoaibuddon-update-snapshots`; no released installs affected.
* Renamed again during WordPress.org review to `shoaibuddon-update-snapshots`
  (display name Shoaibuddon Update Snapshots) to avoid confusion with the
  existing UpdateGuard plugin; code prefix became `sbus_` (was `ug_`).
* Renamed again at the author's request to `snapsafe-updates`
  (display name SnapSafe Updates); code prefix is now `snaps_` (was `sbus_`).
* Snapshots are stored as zip archives with a 32-character random folder
  suffix; slugs are validated and restore paths are contained to the
  plugins/themes directories. On multisite, updates and restores require
  network-admin capability.
* Snapshot before update (files + full database dump, capped at 10).
* Safe Update for plugins and themes, with bulk Safe Update All.
* Requires WordPress 6.2 or higher (uses the %i identifier placeholder in $wpdb->prepare() for table names in the database dump).
* All Plugin Check warnings addressed: table names in the database dump are validated and passed via %i placeholders; database-restore statements are validated against a strict allowlist before execution; uninstall variables are prefixed; schema removal stays in uninstall only.
* Advisory HTTP health checks (homepage, login, key pages, error log) — failure warns and emails, never auto-rolls back.
* One-click manual Restore and snapshot delete.
* Auto-snapshot for updates started outside SnapSafe Updates.
* Email alerts on failed health check.
* Dashboard, Snapshots, Update Log, and Settings pages.
* Single Pro placeholder box on the dashboard; no other upsell.

== Upgrade Notice ==

= 1.0.0 =
First release — no upgrade path needed.
