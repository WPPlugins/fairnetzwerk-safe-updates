=== Fairnetzwerk Safe Updates ===
Contributors: heimundmobil
Tags: updates, rollback, backup, recovery, maintenance
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Backs up every plugin and theme before it is updated and rolls the update back automatically if your site breaks afterwards.

== Description ==

An update that breaks your site is every site owner's nightmare: a white screen, "There has been a critical error on this website", a checkout that stops working.

Fairnetzwerk Safe Updates protects you without any external service:

* **Backup before every update** – plugins and themes, manual, bulk, automatic and "replace with uploaded version".
* **Check after every update** – the plugin asks your own site whether the front page and the dashboard still work.
* **Automatic rollback** – HTTP 500, PHP fatal errors or an empty page put the previous version back within seconds. In bulk updates it rolls back one item after the other until the site works again.
* **Watch window** – for a few minutes after every update, a PHP fatal error caused by the new version triggers the rollback immediately. This also covers servers whose PHP cache keeps running the old code for a while after an update.
* **1-click restore** – the last two versions of every plugin and theme are kept under Tools > Safe Updates.
* **Log and email** – you see what was updated, checked and rolled back.

= Fair by design =

* No external connections, no account, no tracking, no cookies.
* Everything runs on your own server.
* No upsell notices in your dashboard.

= Emergency protection (optional) =

Switch it on under Tools > Safe Updates. It adds two safety nets:

* Early guard: a small file in wp-content/mu-plugins loads the update guard before all other plugins, so a fatal error in a freshly updated plugin is rolled back whatever the load order.
* Emergency page: a secret link that opens before plugins and the theme load. When a broken plugin or theme takes down your site and the dashboard, you can switch off a plugin, restore the previous version of an update, switch off the theme or end a stuck maintenance mode there.

Security model of the emergency page:

* It exists only while emergency protection is on. It is part of the plugin itself and opens through the early guard; no file is written outside the plugin folder and mu-plugins.
* Every request needs a 64-character secret key. Only its SHA-256 hash is stored; the link is shown once and can be replaced at any time, which makes the old link stop working at once.
* Five wrong keys from one IP address within 15 minutes lock the page for that address.
* It offers only a fixed list of actions. Every target is checked against the real folder listing or the stored backup list; archives are checked against path traversal. No uploads, no code execution, no shell commands.
* The page sends noindex, no-referrer, no-store, frame-deny and a strict content security policy.
* Switching emergency protection off or deactivating the plugin removes the early guard file from mu-plugins; uninstalling removes all data.

= How the check works =

After an update the plugin sends a request to your own site (a "loopback" request, the same technique WordPress Site Health uses). A daily self-test makes sure this works on your server. If loopback requests are blocked, backups are still made, but nothing is rolled back automatically – the plugin never rolls back on a mere suspicion.

= Limits =

* Database changes made by an update (for example by WooCommerce or page builders) cannot be undone by restoring files.
* If PHP on your server stops completely, no plugin can help – only an external monitor.

== Installation ==

1. Install and activate the plugin.
2. Open Tools > Safe Updates and check that the self-test shows "Protection active".
3. Update as usual – backups and checks happen automatically.

== Frequently Asked Questions ==

= Where are the backups stored? =

In a folder with a random name inside wp-content/uploads, protected against web access. They are deleted when you uninstall the plugin.

= Does it work with automatic updates? =

Yes. Automatic updates are backed up and checked like manual ones.

= Does it replace a full backup? =

No. It protects updates of plugins and themes. Keep a regular backup of files and database.

== Changelog ==

= 0.5.2 =
* The plugins folder is now taken from WP_PLUGIN_DIR instead of being derived from the plugin's own location (works with symlinked plugins).
* Author URI updated.

= 0.5.1 =
* Plugin and theme folders are determined from the plugin's own location and get_theme_root() instead of fixed constants; the uploads folder comes from wp_upload_dir().
* The early guard loader gets the real plugin path written in when it is installed.

= 0.5.0 =
* The emergency page is now part of the plugin and opens through the early guard, before other plugins and the theme load. No copy of it is written into the uploads folder any more, and it no longer depends on PHP being allowed there.
* Emergency page log and lockout are kept in the database.
* Files are moved and restored through the WordPress file system API.

= 0.4.0 =
* New: optional emergency protection with early guard (mu-plugin) and an emergency page that works without WordPress.
* New: log texts of rollbacks during very early fatal errors are translated too.
* Translations: German (informal and formal, Austria, Switzerland), Spanish, French (France, Belgium) and Dutch (Netherlands, Belgium). The emergency page speaks these languages too.

= 0.3.0 =
* The fatal error handler now identifies exactly which updated plugin or theme caused an error; bulk updates no longer roll back innocent items.
* Rolling back because of an error in other code only happens for typical compatibility errors.
* Safer restore: the current version is moved aside first and only deleted after the backup is in place.
* Fresh self-test before updates when the last one is older than an hour; no rollbacks on a baseline older than two days.
* Correct folder detection for updates whose package folder has a different name.
* Unguessable backup file names, extra protection for IIS servers, notice when WordPress has no direct file access.

= 0.2.0 =
* New: watch window after updates – fatal errors that appear only after the PHP opcode cache refreshes are rolled back at once.
* Restored files get fresh timestamps so every PHP process picks them up.
* Fix: pruning old backups could remove the newest backup.
* Fix: aborted "replace with uploaded version" installs no longer leave log entries.

= 0.1.0 =
* First version: backup before update, loopback check, automatic and manual rollback, log, email.
