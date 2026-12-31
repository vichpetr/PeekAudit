# Connecting an MCP client

The plugin serves its own MCP server at `https://<site>/wp-json/audit-reader/mcp` (Streamable HTTP transport, answers as plain JSON, no sessions). The server is part of the plugin; no other plugin is needed. It lists exactly these read-only tools:

| Tool | Purpose |
|------|---------|
| `wp-audit-reader-self-check` | plugin version, tree hash of its files, role, abilities, settings change (call first; compare `tree_hash` with the release) |
| `wp-audit-reader-environment` | versions, PHP directives, security constants, pending core updates |
| `wp-audit-reader-plugins-themes` | inventory of plugins, mu-plugins, drop-ins and themes with WordPress.org status and risk flags (batched) |
| `wp-audit-reader-core-integrity` | core files against official checksums (batched) |
| `wp-audit-reader-plugin-integrity` | plugins against WordPress.org checksums, hashes for the rest (batched) |
| `wp-audit-reader-suspicious-files` | PHP in uploads, double extensions, hidden files, code patterns (batched) |
| `wp-audit-reader-content-scan` | injected links, embeds and hidden spam in content (batched) |
| `wp-audit-reader-configuration` | .htaccess and robots.txt (redacted), permissions, exposed leftovers, REST/XML-RPC, Site Health, consent managers |
| `wp-audit-reader-users-access` | users, roles, last logins, sessions, access risks (no hashes, e-mail only if enabled) |
| `wp-audit-reader-cron` | WP-Cron events: orphaned hooks, very short intervals, overdue events (no arguments) |
| `wp-audit-reader-database` | table sizes, foreign tables, revisions, transients, autoload size (names and sizes only) |
| `wp-audit-reader-debug-log` | existence, size and last lines of `debug.log`, redacted |

Every tool is annotated read-only and non-destructive. If the MCP Adapter plugin is installed for another purpose, both work side by side: its servers do not offer these tools, and this plugin does not touch them.

## Prerequisites

1. WordPress 6.9 or newer.
2. Access enabled by an administrator (it is off by default).
3. A user with the `audit_reader` role and an Application Password, see `audit-reader-user.md`.

## Claude Code

```bash
claude mcp add --transport http wp-audit-reader https://example.org/wp-json/audit-reader/mcp --header "Authorization: Basic $(printf '%s' 'audit-agent:APPLICATION PASSWORD' | base64)"
```

## ChatGPT and other connectors that need OAuth

Some AI services (ChatGPT) cannot send a fixed Authorization header and sign in with OAuth instead. This is off by default.

1. In Tools, Audit Reader, tick **Allow AI connectors to sign in with OAuth** and save. Access must be on too.
2. Click **Check that the discovery document is reachable**. AI services fetch `/.well-known/oauth-authorization-server` from the root of the site; a web server rule or redirect for `/.well-known/` can block it. WordPress installed in a subdirectory cannot serve it.
3. Create a user with the `audit_reader` role (no Application Password is needed for this route).
4. In the AI service, add a custom connector with the server URL shown on the page (`https://example.org/wp-json/audit-reader/mcp`) and choose OAuth. The service registers itself and opens a WordPress screen; sign in as an administrator, choose the audit reader account and press Allow.
5. Authorizations are listed on the same page and can be revoked one by one or all at once. Switching OAuth or access off revokes all of them; deleting the account revokes its authorizations.

What it does: access tokens last one hour, refresh tokens 30 days and work once (reusing one revokes the authorization). Only the hashes of tokens are stored. A token works on the MCP endpoint only and acts as the chosen audit reader account, with the same single capability, rate limits, IP allowlist and kill switch as an Application Password. Redirect addresses are limited to chatgpt.com, chat.openai.com, platform.openai.com, claude.ai, claude.com, loopback addresses for local clients and the hosts you add.

Another application, such as your own monitoring service, can connect the same way after you add its host name (`hub.example.org`, no `https://`) to **Other applications allowed to sign in with OAuth**. Add only hosts you trust: codes are sent there after you approve. Removing the host stops new approvals; revoke an existing authorization in the list.

## Cloud task

Store `user:application-password` in the task environment variable `WP_AUDIT_<site>` and build the header `Authorization: Basic <base64>` from it at run time. Never put it in a repository or in Notion.

## Batched tools

Tools that report `truncated: true` return a `next_cursor`. Call the same tool again with `cursor` set to that value until `truncated` is false.

## Notes

- Only HTTPS is accepted (HTTP only when `WP_ENVIRONMENT_TYPE` is `local`).
- Denials keep their status: 401 unauthenticated, 403 refused (disabled, wrong user, cookie session, address), 429 rate limited.
- Protocol revisions 2024-11-05 to 2025-11-25 (with `initialize`) and 2026-07-28 (stateless) are supported. Batches and event streams are not; `GET` and `DELETE` answer 405.
- A browser page may connect only from the site itself, a loopback address or the AI services listed above; any other `Origin` gets 403.
