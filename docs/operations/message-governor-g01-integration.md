# Message Governor G0.1 — integration record

This branch starts from `c53cfe7f686295b3263faff3def5b92e68762c27` (`origin/main` verified on 2026-10-14). The original `codex/conversation-follow-up-infinite-list` checkout and its uncommitted work were not modified. Governor policies remain disabled by default. This record concerns local integration, not production activation or provider homologation.

## Scope and overlap resolution

- Carried the Phase 1–3 intent, dispatch, policy, retry, uncertain-delivery, event and provider-boundary changes; Governor-specific migrations, configuration, tests and architecture/rollout documentation accompany them.
- `ConversationController`: merged the Governor outbound/handoff changes onto the newer scheduling-enabled main version. Kept scheduling code from main. Excluded source-side follow queries, sidebar pagination and follow statistics.
- `ConversationMessageController`: retained canonical intent/idempotency/handoff changes. Excluded source-side follow state used only to render the message bubble.
- Conversation view: brought only the form's idempotency key lifecycle. Excluded follow controls, infinite-list handling, navigation and unrelated visual changes.
- `DepartmentSettingsController` and `DepartmentPaymentSettingsTest`: used main's PR #20 payment validation hotfix; excluded the older local copy.
- Excluded `ConversationFollowController`, `ConversationFollow`, its migration and tests; `ConversationSyncController`, follow/navigational Blade/CSS changes, routes, `Conversation` follow relationship, and unrelated UI.
- `ConversationSchedulingController` and scheduling services/views are inherited from main, not replaced by the older source checkout.

## Migration review

`2026_10_07_000001` adds nullable classification/decision columns and an organization/conversation/status index. `2026_10_07_000002` adds nullable idempotency and fingerprint columns, attempt data, a scoped unique key and lookup index. The second migration depends on `governed_at` created by the first. Existing rows remain nullable and default attempt count is zero. The unique key is `(organization_id, whatsapp_instance_id, idempotency_key)`; MySQL permits multiple NULL idempotency keys. No existing column is removed during `up`. Deployment must run migrations before serving this code, with rollback of code/flags only after release; automatic schema rollback is not the operational plan.

On 2026-10-14, the complete migration chain applied successfully to a newly initialized, standalone MySQL 8.4.3 instance on `127.0.0.1:33070` using a task-only database. `information_schema` confirmed both lookup indexes and the three-column unique key. Three synthetic rows demonstrated two NULL keys coexist and duplicate non-NULL keys are rejected with MySQL error 1062. The isolated server was shut down after validation. This does not measure `ALTER TABLE` duration or locking on production-scale data.

## G0.2 risk register — intentionally not implemented here

1. Activation remains global (`MESSAGE_GOVERNOR_ENABLED`, shadow and subflags): add tenant/instance/policy scope and a safe emergency off switch before a production canary.
2. Duplicate policy queries prior sends; concurrent equivalent messages with distinct IDs need an atomic exclusion mechanism and race test.
3. Governor evaluation exceptions currently fail open for all sources. Define class-specific safe behavior without blocking legitimate human replies.
4. `high`/`critical` and integration-origin messages are exempt from human precedence; review purpose-based exceptions while preserving mandatory access/provider checks.
5. Dynamic department menus are classified as routing and excluded from current duplicate suppression; add contextual repetition protection without replacing `DepartmentSelectionService`.

The operational rollout document is a Phase 1–3 reference. Its global-flag activation sequence must not be used as a tenant canary on shared production before G0.2 scope controls exist.

## Local validation

All commands below ran in the isolated worktree. PHP was `C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe`; PHPUnit used the repository's in-memory SQLite test configuration and a process-only test key. No provider calls or production services were used.

| Check | Result |
| --- | --- |
| PHP `-l` on the 64 PHP files in the initial transfer | 64 passed, 0 failures |
| `composer validate --strict --no-check-publish` | Passed |
| PHPUnit `--filter MessageGovernor --no-progress` | 45 passed, 214 assertions |
| PHPUnit focused messaging/events/webhooks/tenant/department/scheduling filter | 154 passed, 886 assertions |
| PHPUnit full suite `--no-progress` | 737 passed, 4,041 assertions |
| `npm run build` | Passed, Vite 8.2.2 |
| `git diff --check` | Passed |

The first attempted `composer install` was stopped because this PHP installation lacks ZIP/unzip and Composer fell back to downloading each package from source. The worktree instead received a mechanical copy of the original checkout's already installed `vendor` and `node_modules`, which are ignored dependencies, not tracked source changes. These local test results do not establish live Meta/Evolution delivery, worker concurrency, staging readiness or production rollout safety.
