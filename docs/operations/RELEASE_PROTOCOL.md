# Staging release and reversible migration protocol

USYD-T0034 / [USYD-77](https://mykholy.atlassian.net/browse/USYD-77), S02. Staging is live, and its normal release path is automatic after merge to `main`, as confirmed by the owner on 2026-12-07. Production rollout and operational acceptance are separate; this runbook does not grant production authorization.

## Environment matrix

| Setting | Local | CI | Staging | Production |
|---|---|---|---|---|
| APP_ENV | local | testing (production for smoke) | staging | production |
| APP_DEBUG | optional, synthetic data only | false for readiness | false | false |
| Database | dedicated MySQL 8.4 | disposable MySQL 8.4 | isolated MySQL 8.4 | isolated MySQL 8.4 |
| Redis | dedicated | disposable Redis 7.4 | isolated Redis | isolated Redis |
| Private objects | local private | loopback S3-compatible | approved private `staging/` prefix | separate approved `production/` prefix and distinct credentials |
| Credentials | untracked local config | disposable fixtures | workload identity / secret manager | separate workload identity / secret manager |
| User data | synthetic | synthetic | synthetic or approved anonymized | approved purposes only |
| Recording / AI | off unless isolated fixture | off unless isolated fixture | off | off pending approval |

Never copy production data or keys into lower environments. Do not regenerate an existing environment APP_KEY; signed links and encryption depend on it. Scope runtime database permissions separately from migration permissions. Keep payment, minor enrollment and recording/AI flags gated by the decision register. Do not expose test harness routes.

## Infrastructure decision (2026-11-26)

AWS Frankfurt (eu-central-1) is a provisional candidate, not a provisioned region or approval to transfer user data. AWS Health reports extended Bahrain/UAE disruptions. Revalidate at provisioning: current AWS Health, service/instance availability, latency and packet loss from Egypt and each launch market, a workload-specific AWS Pricing Calculator estimate, and legal/DPO cross-border processing permission. If lawful residency cannot be satisfied, do not activate the affected market. Keep region configurable; do not hard-code production region. No cross-region backup or replication without approved residency and retention policy.

Sources: [AWS region list](https://docs.aws.amazon.com/global-infrastructure/latest/regions/aws-regions.html), [AWS Health](https://health.aws.amazon.com/health/status), [AWS data privacy](https://aws.amazon.com/compliance/data-privacy-faq/), [AWS Pricing Calculator](https://calculator.aws/).

## Verify the automatic staging release

1. Classify the change before merge. Routine changes that do not require a migration, traffic switch, runtime/configuration change or data recovery can use the normal automatic staging path. If the change needs a controlled rollout, complete the pre-merge gates below and confirm the deployment system can honor the rollout gates at the right time. If either condition cannot be met, hold the merge to the auto-deploy branch. After an eligible merge, record its `main` SHA and timestamp and let the configured deploy run without starting a duplicate manual deploy.
2. Correlate the SHA with the deployment result or the active release's commit from an authorized read-only source. A green CI run or an HTTP 200 on its own can be from the previous release and is not evidence of the deployed SHA. If no deployment identity is visible, record “deployed SHA unverified”.
3. Run the read-only contract smoke against `https://usayd-api-staging.mavvix.com` after the deploy. Save the expected SHA, observed SHA or unknown state, CI/deployment links if available, UTC timestamp, exit status, and AR/EN checkpoint counts in USYD-77. On failure, the verifier prints the first failing method, path, language and a safe reason (including expected/received HTTP status when they differ); it never prints the response body, raw exception or arbitrary headers. Preserve the prior known-good SHA.
4. If staging is unhealthy or the expected SHA is not serving after the normal deployment window, report the failing checkpoint and inspect deployment evidence before any action. Do not force migrations, restore data, change permissions or initiate a second deployment from a health response alone.

Latest verified public staging evidence (2026-12-07): 10/10 credential-free AR/EN contract checkpoints passed, recorded in [USYD-77](https://mykholy.atlassian.net/browse/USYD-77?focusedCommentId=10336). This does not verify the deployed Git SHA, authenticated browser sessions, object-level storage permissions, or restore/rollback.

## Controlled release checklist (staging and production)

Use this checklist for staging changes involving migrations, stateful infrastructure or a controlled traffic switch, and for production rollout. Routine documentation-only staging syncs do not require a new restore drill. Restore and rollback evidence remains necessary to accept USYD-77.

### Before merge or rollout approval

1. Record exact commit/artifact digest, migration plan, operator/checker, expected health, backout triggers, previous release and approved change window. Require green CI for that SHA; preserve lockfiles and API compatibility. Use immutable release artifact and environment-specific configuration.
2. Verify backups (encrypted DB snapshot or backup/PITR, approved private object backup, config inventory); record recovery point, retention, access policy, and restore proof on isolated environment. Set RPO/RTO with owner; do not invent values. No release if restore proof or backup is missing.
3. Rehearse migrations on isolated representative MySQL 8.4 dataset. Inspect locks, runtime, table size and query plans; use expand/backfill/contract. Add compatible schema first, then deploy code compatible with both versions, backfill in bounded idempotent batches and validate counts/invariants. Destructive contract changes are separate later reviewed release; do not assume ALTER is lock-free. Do not claim zero downtime until measured.
### During rollout, after the pre-merge gates

4. Before switching traffic, verify configuration, private S3 and scanner signature freshness, queue/scheduler ownership and flags, and readiness. Migration is a single authorized operator step using `php artisan migrate --force --isolated=1` only after backup, rehearsal and lock support confirmed. A nonzero exit (including lock contention) stops the release; resolve contention rather than bypassing the lock. Verify `php artisan migrate:status` shows no pending migrations before switching traffic. Never run `migrate:fresh`, `db:wipe` or automatic destructive rollback against shared environments.
5. Switch traffic gradually using approved infrastructure. Monitor error rates, latency, DB/Redis connectivity, queue backlog, failed jobs and trace IDs. Run the baseline smoke before the traffic switch and the acceptance smoke after it (neither is a pre-merge prerequisite): `python3 scripts/verify_release_health.py https://<approved-api-origin>`. The script fails for non-200, non-JSON, degraded, disconnected DB/Redis, or exposed diagnostics. It sends no credentials and does not follow redirects. Run authenticated journey checks with synthetic accounts separately. No raw health payload or secrets in logs.
6. On failure stop rollout, restore previous application artifact and compatible config, drain/restart workers against compatible schema, and re-run smoke. Prefer forward-fix when new schema is backwards compatible. A migration down is permitted only after tested data-preserving behavior, explicit approval and backup; never blindly roll back a production migration. A restore can lose later writes: use incident command, preserve evidence, reconcile transactions and obtain explicit authorization before restore. Record recovery and affected consumers.

## Verification evidence required

- `python3 -m unittest discover -s scripts/tests -p test_release_health.py`
- `python3 scripts/verify_release_health.py http://127.0.0.1:8000` against production-mode API with disposable MySQL/Redis.
- Existing CI: Composer, Pint, architecture, migration, MySQL/Redis/S3/ClamAV, PHP and OpenAPI checks.
- Before a controlled rollout, collect backup/restore rehearsal, migration timing and concurrent traffic proof as applicable, authenticated smoke, backout proof, health/metrics and operator/checker approval. These operational acceptance checks remain separate from a routine automatic deployment; CI alone proves neither recovery readiness nor zero downtime.

## Credential-free deployed contract smoke (USYD-77)

After deploying the reviewed SHA, run `python3 scripts/verify_staging_contract_readonly.py https://<approved-api-origin>`. Ten GET checks cover strict readiness, the public Cairo timezone, invalid country (422 RFC7807), and anonymous denial of profile/preferences (401 RFC7807), in Arabic and English. No credentials, mutations, cookies, redirects or response-body logging. The same probe runs against the isolated real API in CI. Operator records deployed SHA, time, exit code and PASS checkpoints. A pass does not prove authenticated sessions, staging IAM/restore, mobile compatibility, zero downtime, or production approval. Failure blocks acceptance; do not bypass it.

## Isolated first-party session/CSRF smoke (USYD-77)

CI starts a production-mode loopback API with a disposable database, explicit CI cookie name and allowed frontend origin. `verify_web_session_http.py http://127.0.0.1:8000 --disposable-database` provisions a synthetic fixture and exercises the real Sanctum CSRF-cookie endpoint, credentialed CORS, HttpOnly session cookie, missing/wrong CSRF, invalid credentials, cookie-only login, profile isolation, denied and successful preference mutations, denied logout and successful logout. It accepts numeric loopback only; never use it with live data or shared staging. No tokens or cookie values logged. HTTP cookies are deliberately non-Secure for this loopback CI process only; actual HTTPS cookie domain/Secure/SameSite, frontend browser integration, MFA, guardian gates and deployed rollback remain separate acceptance evidence. No runtime API or production settings changed.

The production-mode HTTP child process receives a fresh randomly generated, masked APP_KEY for the isolated run only. PHPUnit and prior stateless readiness checks do not establish that the child process can encrypt session cookies; no deployed key is read or changed.
