# Publication gate — operational checklist

The application is proprietary source-available, not open source. Keep the development repository private until the owner approves publication after all gates are verified.

## Administrative gates (not enforced by this file)

- Require pull requests and passing checks on main; prevent deletion and force pushes. Include Publication path guard / tracked-paths and the full integration CI check. If unavailable on the private plan, do not change visibility to work around the restriction; upgrade or use a separate audited repository.
- Disconnect repository and organization self-hosted runners from any public repository. A private-only workflow guard is defense in depth, not an administrative runner restriction.
- Restrict Actions permissions to read, approve all untrusted external contributor workflows, deny unneeded Actions and keep actions pinned. Never introduce pull_request_target execution of untrusted code.
- Restrict Prod to main, require independent deployment approval where supported, use environment-scoped secrets and least-privilege deployment credentials. Verify a validation-only run does not deploy. Do not put production credentials into PR jobs.
- Enable secret scanning, push protection and Dependabot where supported; confirm alerts and permissions.
- Review the complete public surface: issues, comments, PR diffs and review comments, releases, artifacts, logs, documentation, assets, historical refs and metadata. Obtain confirmation from the hosting provider that affected historical objects are no longer accessible.
- Independently clone the repository after provider remediation and scan all reachable refs with redaction enabled; review findings privately. Review ownership and third-party licenses. Record evidence privately, not in public issue comments.
- Obtain explicit final approval before changing visibility. Never publish to make security controls available.

## Repository-side checks

The Publication path guard rejects common tracked credential, backup, archive and internal document filename classes; the one reviewed read-only SQL script and environment examples are allowed. This is a filename gate, not secret scanning, DLP, or a historical audit. Do not add broad exceptions or assume a passed check proves safety.

The Windows local workflow is private-only. The production workflow never trusts local validation to skip tests when the repository is public, and validation-only runs do not package or upload deployment artifacts. Administrative runner disconnection and environment protections remain mandatory. Preserve the private workflow while the repository is private.

Run locally: node --test tests/js/publication-paths.test.cjs ; node scripts/ci/check-publication-paths.cjs. Complete PHP/JS CI separately. Do not run test suites against a production database.
