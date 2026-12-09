# Security Baseline

## Mandatory Practices

- **Input Validation**: Validate and sanitize all external inputs at HTTP/CLI boundaries.
- **Database Queries**: Use prepared statements and parameter bindings; never concatenate untrusted values into SQL.
- **Secrets**: Never hardcode or log API keys, database passwords, tokens, or `.env` secrets.
- **Exceptions & Errors**: Never swallow exceptions silently; preserve original causes (`$previous`); never leak stack traces or internal secrets in production responses.
- **Worker Isolation**: Reset authentication, user context, sessions, and temporary buffers between requests in persistent workers (FrankenPHP) to prevent cross-request data leaks.
- **Administrative Surfaces**: Never expose monitoring, diagnostics, or admin routes publicly without explicit authentication and authorization.
- **Supply Chain**: Verify third-party package licenses and integrity before adding dependencies. Never copy unvetted binaries or credentials from `.old/`.

## Reporting

Report security issues through [GitHub private vulnerability reporting](https://github.com/mammuio/framework/security/advisories/new).
Do not open public issues with exploit details, credentials or sensitive reproduction data. Include the affected version,
a minimal reproduction and the potential impact. Do not run destructive tests against systems you do not own.
