=== WP Audit Reader ===
Contributors: vichpetr
Tags: security, audit, mcp, malware, monitoring
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lets an AI agent or a script audit your site over MCP. Twelve read-only tools, no way to change anything.

== Description ==

WP Audit Reader gives an AI agent (or your own script) a safe look into a WordPress site: versions, plugins, file integrity, suspicious files, hidden spam, users and configuration. It has no tool, setting or code path that lets the agent change the site.

The plugin contains its own MCP (Model Context Protocol) server at `/wp-json/audit-reader/mcp`. No other plugin is needed. Access is off until an administrator switches it on.

= What it checks =

* **Environment**: versions, PHP directives, security constants, pending core updates.
* **Plugins and themes**: inventory, available updates, items closed or abandoned in the directory, known vulnerabilities (optional, needs your WPScan key).
* **Core and plugin integrity**: files compared with the official WordPress.org checksums.
* **Suspicious files**: PHP in uploads and inside images, double extensions, malicious code patterns, recent changes.
* **Content**: injected links, embeds and hidden spam.
* **Users and access**: roles, sessions, Application Passwords and risky accounts.
* **Configuration, cron, database, debug log**: permissions, leftovers, orphaned events, table sizes, redacted last lines of the log.

= Built to be read only =

* A separate `audit_reader` role with one capability. The connected account cannot edit, publish or install anything.
* Every answer passes through one filter that masks passwords, keys, tokens and salts. Content of `wp-config.php` is never returned.
* The agent gets paths, line numbers and names of patterns, never lines of code.
* Optional list of allowed IP addresses, a rate limit and a log of requests.

= Signing in =

The client signs in with an Application Password of the audit user over HTTPS, or with OAuth if you switch it on. OAuth always asks an administrator for approval and can be revoked in Tools > Audit Reader.

The administration is available in English, Czech, Slovak, German, Polish, Spanish, French, Italian, Brazilian Portuguese and Dutch.

== Installation ==

1. Install and activate the plugin.
2. Open Tools > Audit Reader and press **Enable access**.
3. Create a user with the **Audit Reader** role and an Application Password for it.
4. Connect your MCP client to `https://your-site.example/wp-json/audit-reader/mcp`. The page in Tools shows the address.

Guides: [audit user](https://github.com/vichpetr/wp-audit-reader/blob/main/docs/audit-reader-user.md), [connecting clients](https://github.com/vichpetr/wp-audit-reader/blob/main/docs/connecting.md).

== Frequently Asked Questions ==

= Can the agent change anything on my site? =

No. The plugin offers only read tools and the audit account has a single capability made for them. The plugin itself stores only its settings, its role, the approved OAuth connections, a short log of requests and caches.

= What data leaves my site? =

Only the answers to the client you connected yourself. What each tool reads and what it never returns is listed in [the data overview](https://github.com/vichpetr/wp-audit-reader/blob/main/docs/data-read.md). Remember that the answers are then processed by the AI service you use.

= Does it remove malware? =

No. It reports findings with their location. Repairs are up to you.

= Can I trust the result on a hacked site? =

Not fully. Malicious code running on the site can hide itself from any plugin.

= Do I need the MCP Adapter plugin? =

No. Both can be active at the same time.

== External services ==

The plugin contacts these services from your server. It sends no data about your visitors and no content of the site.

= WordPress.org =

Used when a connected client runs the integrity and inventory tools, to get official checksums and directory information. It sends the WordPress version and language, and the slugs and versions of installed plugins and themes. Answers are cached. [Privacy policy](https://wordpress.org/about/privacy/).

= WPScan =

Optional and off by default. The [WPScan](https://wpscan.com/) API is used to look up known vulnerabilities only after an administrator enters their own WPScan API key. It sends the key and the slugs of installed plugins and themes. [Terms of service](https://wpscan.com/terms), [privacy policy](https://automattic.com/privacy/).

== Changelog ==

= 0.3.1 =
* Fewer false findings: translation files of WordPress, and `preg_replace` calls that do not use the e modifier.
* Package for the WordPress.org directory.

= 0.3.0 =
* Setting for other applications allowed to sign in with OAuth.

= 0.2.0 =
* Own MCP server; the MCP Adapter plugin is no longer needed.
* Administration translated to nine languages.

= 0.1.0 =
* First version.

[Full changelog](https://github.com/vichpetr/wp-audit-reader/blob/main/CHANGELOG.md)
