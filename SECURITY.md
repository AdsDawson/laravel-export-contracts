# Security policy

Security fixes target the latest 1.x release. Report suspected vulnerabilities privately through [GitHub's private reporting form](https://github.com/AdsDawson/laravel-export-contracts/security/advisories/new). If unavailable, use the contact form at [dawsony.com](https://dawsony.com) to request a private reporting channel. Do not post sensitive details to a public issue.

Include the affected package, PHP and framework versions, reproduction steps and a minimal synthetic example. Omit credentials, actual exports and private customer data.

## Working with export files

Use local fixtures from a trusted source. Never pass user-controlled file paths to these APIs. Treat contracts as trusted configuration. Enforce file size, runtime and storage quotas when processing external feeds. XML input rejects document types and external entities. Keep PHP and its XML libraries patched.

The report omits row contents and identity values. Logical field names, row positions and state changes remain visible. Application logs, debug traces and CI artifacts can expose more. Protect temporary storage used by SQLite and response body comparisons. Approve only reviewed fictional baselines. Never publish production records as test fixtures.
