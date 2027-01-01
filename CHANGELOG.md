# Changelog

All notable changes are documented here. Format: [Keep a Changelog](https://keepachangelog.com/).

## [Unreleased]

## [0.4.0] - 2027-01-01

### Changed
- The plugin is now called **PeekAudit** (formerly WP Audit Reader). Its folder is `peekaudit`, its page is Tools, PeekAudit, and the tools are named `peekaudit-*`. The address `/wp-json/audit-reader/mcp`, the `audit_reader` role and the settings stay. Tools called by their former names `wp-audit-reader-*` keep working.
- WordPress takes it for a new plugin, so 0.3.1 does not update to it. Delete WP Audit Reader first, then install PeekAudit and set it up again: deleting the old plugin also deletes the settings, the OAuth connections and the role.

### Removed
- The optional lookup of known vulnerabilities through WPScan. The terms of its API forbid caching the data and limit free keys to non-commercial use. In `plugins-themes` the field `vulnerabilities` stays, with the status `not_configured`.

### Added
- New versions are published in the WordPress.org directory automatically from the release tag.

## [0.3.1] - 2027-01-01

### Fixed
- `suspicious-files` no longer takes the second argument of `preg_replace` for the `e` modifier (a false critical finding in mPDF and TCPDF), and recognizes the modifier with any pattern delimiter.
- `suspicious-files` no longer reports the generated translation files of WordPress (`*.l10n.php`) as a very long compact line when they hold nothing but data. Every other pattern still applies to them.
- `core-integrity` no longer reports an updated translation (`wp-content/languages/`) as a modified core file.

### Added
- `readme.txt` and a build for the WordPress.org directory (`dist/wporg/`), without the updates from GitHub.

## [0.3.0] - 2026-12-31

### Added
- Setting **Other applications allowed to sign in with OAuth**: host names of further applications, such as your own monitoring service, that may connect with OAuth. Empty by default.

## [0.2.0] - 2026-12-31

### Changed
- The plugin no longer needs the MCP Adapter plugin: it has its own MCP server at the same address (`/wp-json/audit-reader/mcp`) with the same tool names, so connected clients keep working. After updating, the MCP Adapter can be removed unless something else on the site uses it.
- The default server of an installed MCP Adapter is no longer switched off, and the audit abilities are not offered through it (`mcp_public` in `self-check` is now `false`).
- The server keeps no sessions and writes nothing for a connection.

### Added
- Support for the stateless protocol revision 2026-07-28 next to the older ones with `initialize`.
- **Settings** link in the list of plugins.
- Requests from a foreign browser origin are refused.
- The administration page, the OAuth approval page and the messages in Czech, Slovak, German, Polish, Spanish, French, Italian, Brazilian Portuguese and Dutch, by the language of the signed-in user. Results for the agent stay in English.
- A short description of each tool in the administration instead of the long one meant for the agent.

## [0.1.0] - 2026-12-31

First public version. Requires WordPress 6.9 or newer, PHP 7.4 or newer and the [MCP Adapter](https://github.com/WordPress/mcp-adapter/releases) plugin. Access is off after installation until an administrator enables it.

### Added
- MCP server with twelve read-only tools: `self-check`, `environment`, `plugins-themes`, `core-integrity`, `plugin-integrity`, `suspicious-files`, `content-scan`, `users-access`, `configuration`, `cron`, `database` and `debug-log`. No tool can change the site.
- Separate `audit_reader` role with a single capability, signed in with an Application Password over HTTPS.
- Administration page (Tools, Audit Reader): switching access on and off, IP allowlist, trusted proxies, rate limit and a log of the last requests.
- One redaction of secrets for every output (in `debug-log` also of e-mail and IP addresses), and `finding_key` identifiers that stay the same between runs.
- Optional sign-in with OAuth for AI connectors that cannot send a fixed header (off by default): administrator consent, PKCE, one-hour access tokens, revocation from the administration page.
- Optional read-only REST routes `GET /wp-json/audit-reader/v1/<tool>` (off by default).
- Optional known-vulnerability lookup through WPScan (off until an API key is set); only the slug and version are sent.
- Optional updates from GitHub Releases (off by default, always started by an administrator): a release is offered only with a valid Ed25519 signature and installed only when the SHA-256 of its ZIP matches.

### Known limitations
- Sign-in with OAuth has automated tests, but has not yet been tried with the real Claude and ChatGPT connectors.
- Results from a site that is already compromised cannot be trusted: malicious code on the site can hide itself from any plugin.
