# P1 audit handoff · 13 December 2026

Review in order, [checks and references #3](https://github.com/erajt571/inverno-website/pull/3), [runtime #4](https://github.com/erajt571/inverno-website/pull/4), [access #5](https://github.com/erajt571/inverno-website/pull/5). Each draft targets the preceding branch. Use the last head against main for a complete audit. Require independent review and explicit approval for promotion. Retarget and rerun checks against the actual destination after each approved merge. No deployment workflow.

## P1 corrections · 13 December 2026

Review the three unchanged drafts and the corrective draft in order. All target their immediate predecessor starting at main `53df1ce39dec742351bcc2ad60cfdb2099b8c069`. The [reconciled audits](https://github.com/erajt571/inverno-website/blob/90d41a92e0aa88155a3e6b8df4e6b7d0c1a4ce2a/docs/context/planning.md) and the subsequent owner-input checkpoint preserve v1.2. The shop caption correction remains at P2.

| Review | Head |
|---|---|
| #3 checks | `cf85352fa717477ea8c5692def15919f6e1c87ba` |
| #4 foundation | `d32191c2f9b010e73f9caa3db9053dda7fff7e58` |
| #5 access | `f3a90c2780317da77d80ef7c6ac3e94eca0ca940` |
| Corrective implementation on #5 | `b19ea06903c8b58a1c13ad816e88b5fbfd5cdba0` |

The following audit commit changes only this file. Use the corrective draft's Checks tab and the matching development.md entry for the exact final head and hosted job. Require fresh checks at each future retarget.

### Verification

Local pinned Compose passed on PHP 8.4.28, Composer 2.11.3, Node 24.24.0, npm 11.21.3 and MariaDB 11.4.14 InnoDB. All four migrations applied, rolled back and reapplied. PHPUnit 13.5.2 passed 50 tests with 2,088 assertions. The intentional assertion failed with exit 1. Pint, PHPStan level 6, strict vue-tsc, Vite, platform checks and both locked dependency audits passed. Gitleaks 8.30.1 found no matches in the staged implementation or five commits from main through the implementation. The synthetic stdin probe returned 42.

| Request and finding | Disposition and evidence |
|---|---|
| R1 · C01 / P1-A03 | ConcurrencyTest uses two PHP processes, pipe barriers, real database sessions and the same signed assertion with a zero counter. With blocking, the competing request reached the session lock and returned 419 after rotation. With blocking disabled only in test workers after boot, both loaded the session and returned 204 and 403. Each race produced one verification event and one owner session. |
| R1 · authority | At the login owner read, a concurrent revocation with zero lock wait got SQL error 1205. After login commit, revocation purged sessions before the delayed login response saved a physical row. Its cookie received 401. Revocation first yielded 403 for the pending assertion. AccessTest separately checks middleware, transactional writes, epoch advance, physical purge, duplicate credentials, ceremony mismatch and copied cookies after logout, rotation and revocation. IntegrityTest covers addition, subtraction and multiplication overflow. |
| R2 · C02 / P1-A02 | Explicit shared MariaDB cache, rate limiter and session lock store with blocking. SecurityConfigTest checks real boot refusal with CACHE_STORE=array and five unsafe configuration overrides. The replay and sign-in tests exercise independent connections. |
| R3 · C05 / P1-A01 | The pinned Laravel Passkeys 0.3.0 verifier wraps invalid assertions in InvalidPasskeyException. Registration can also propagate WebauthnException from WebAuthn 5.3.19. Invalid credentials receive 403. Only client deserialization maps malformed data to 400. AccessTest and ProtocolTest verify 429 with Retry-After and limit, remaining and reset headers, 405 with Allow, and a SQL trigger failure during login with private generic 500 and rollback. SafeLog still discards exception text, context and extras. |
| R4 · C04 | The pull_request base filter now includes main and `codex/**`. Local glob checks on the workflow matched main, codex/p1-access, codex/p2-catalogue and codex/studio/stock, excluding context/live and other. Only the actual stack base was requested for hosted verification. |
| R5 · C06 | StudioEntry runs before StartSession. SecurityConfigTest admitted 20 cookieless sign-in visits per IP per minute. Another process and five more visits received 429. The count stayed at 20 rows, including after a cookieless assertion-options refusal. Sign-in resumed after expiry. Enrolment has a separate 12-request budget per IP per minute. Validate shared mobile networks, host limits, bounded anonymous cleanup and production abuse behaviour before staging. |
| R6 · C03 | EnrolmentTest verifies grant expiry at both steps, reissue including pending ceremonies, CSRF, origin, size, session binding, two consumers with one winner, reuse, wrong RP, wrong origin, missing UV, wrong challenge, expiry, replay, response type and duplicate bootstrap. A forced error after inserting the credential left zero users, passkeys and enrolment events. Actual CLI refusal and all three closed routes verified after initial setup. No grant authenticates a session. |

### Disposable controls

Each mutation changed one safeguard in an isolated application copy. The unmodified focused tests passed. Each mutated test failed once with PHPUnit exit 1. The application copy was restored and compared after the probes. No mutation is shipped.

| Control removed | Observed failure |
|---|---|
| M1 atomic spent claim | Both concurrent assertions returned 204 with session blocking off. |
| M2 transactional epoch check | The stale revocation committed. |
| M5 OwnerOnly epoch check | A stale session returned 200 instead of 401. |
| M6 login owner lock | Revocation passed the uncommitted owner read. |
| M9 epoch increment | Epoch remained 1 instead of 2. |
| M10 session purge | One owner row remained instead of zero. |
| M11 checked addition | An unchecked integer cast suppressed the required OverflowException. |

### Retained gates

- C07 requires bounded readable redacted logs before staging and host qualification. Failed-sign-in security events and owner alerts remain at P4.
- C08 requires emergency owner-session revocation and a restore runbook before staging recovery tests and launch.
- C09 requires selective public SEO, cache and media headers at P2 while retaining private protections.
- C10 requires transactional epoch checks on subsequent owner writes, consistent lock order, retry-safe pure database work and an appropriate outbox lifecycle. No new commerce operations here.

## Evidence and reproduction

See [checks](checks.md) for the synthetic Compose command. The latest runner invokes dev/test.sh with a fresh application key. It refuses an app .env or cached configuration. The command tests migration up/down/up in the disposable database. Keep real data and keys outside this environment. The application is in application/, the only future web root is public/. No server port is exposed. CI and local development use the same container images and locks. OS packages come from Debian repositories during build, so builds are not bit-identical snapshots.

For the extra browser check, after Compose checks and before teardown, use a host with desktop Edge and Node 24. Use an isolated test workspace. The browser test resets synthetic accounts, sessions and cache. CI uses installed Chrome and the pinned Node binary.

```sh
docker compose run --rm -d --name inverno-p1-dev check sleep 180
docker cp inverno-p1-dev:/app/node_modules/playwright-core application/node_modules/
node application/tests/browser.mjs
docker stop inverno-p1-dev
```

The browser launches a fresh profile, intercepts the test origin and passes requests to Laravel's HTTP kernel in a CLI-only test bridge. No real listener, device or credentials. Local Edge at 390×844 used the actual console command on a fresh synthetic database and entered the grant through the page. GET /enrol 200, POST /enrol/options 200, POST /enrol 204, GET /sign-in 200, POST /assertion/options 200, POST /assertion 204, GET /session 200, POST /logout 204, GET /sign-in 200. The bridge resets fixtures and transports HTTP requests. It no longer creates registration options or stores a credential directly. This does not exercise a TLS terminator, a physical authenticator, Safari or an Instagram webview.

| Baseline | Evidence and observed result |
|---|---|
| B01, B08, F22 | Repaired helper on main 53df1ce. First PR established the job before routes. Staged and history Gitleaks 8.30.1 clean. GitHub-shaped synthetic pattern blocked the hook and returned 42 in CI's controlled probe. A sequential AWS-shaped example was missed, so manual review remains essential. Intentional PHPUnit failure returned 1. |
| B02/B07/B11, IA-01/08/12 | [Reference inventory](creative-manifest.md), identical 58 embedded media and four font payloads between studies. No visual implementation or public media in P1. |
| A01, A04, E07 | BoundaryTest checks Blade without session or Studio script, wrong hosts, HTTP, closed checkout, private errors and redacted logging. Vite and vue-tsc check separate public and Studio entries. Browser tests exercise the Vue session UI. |
| A02, B03–04, IA-03/04/05/06 | EngineTest checks MariaDB 11.4.14, rollback, NOWAIT refusal and release across independent connections. IntegrityTest checks signed poisha, overflow, rollback on CHECK violation, two-process retry returning the same result, different browser scope and changed payload rejection. No business transaction implemented. |
| B05, S11, IA-09, SEC-01 | AccessTest runs actual WebAuthn verification using synthetic ES256 signatures. Wrong RP, origin, missing UV, expired and replayed assertion, cross-origin POST, missing authorization, bad CSRF, password and recovery bypass fail. Throttling returns 429. Verified backup key revokes old key and sessions. Five-minute reauth, 14-day idle and 30-day absolute expiry enforced. Session payload encrypted, no IP or user agent stored. |
| B05, IA-02, TRACK-01 | GuestSecretTest verifies 32 random bytes, URL-safe presentation, HMAC verifier and separately keyed authenticated encryption, scope and epoch mismatch, swapped ciphertext and replacement. No public token endpoint. |

## Decisions and limits

[Laravel 13 support](https://laravel.com/php/docs/13.x/releases) covers PHP 8.4. Check [PHP](https://www.php.net/supported-versions.php), [MariaDB](https://mariadb.org/about/#maintenance-policy) and [Node LTS](https://nodejs.org/en/about/previous-releases) policies on each patch refresh. Use the [first-party passkey library wrapped by Fortify](https://laravel.com/php/docs/13.x/fortify#passkeys) directly to avoid password routes and unrelated authentication flows. No runtime Node, Redis or external identity service.

A technical custodian must independently verify owner identity before confirming `studio:enrol` in a private, unrecorded console. Transfer the 32-byte random grant privately to the owner for body-only submission at the exact Studio HTTPS origin on /enrol. No grant in links or command arguments. A single database row serializes issuance, exchange and completion. The SHA-256 verifier expires after ten minutes. Exchange consumes it and binds the rotated session ID and challenge for at most 60 seconds, capped by the original deadline. Cancellation or loss of the response requires reissue, which also invalidates any pending binding. The first user, verified passkey and event commit together. Setup ends signed out and closes when the owner exists. Before real enrollment qualify final HTTPS origin, owner custody, independent backup authenticator, actual iPhone support, revocation and recovery notification. If both authenticators are lost, access stays closed. There is no code-only reset. A separately reviewed total-loss procedure including independent proof, single-use hashed offline material if needed, session/key revocation, audit and notice is a launch gate. Trusted-device management and owner-facing security alerts remain part of complete Studio.

For later writes authorize and check current revision inside the service boundary. Bind the operation to a stable actor or authenticated browser proof, independent random operation key and exact request bytes. Acquire the operation first, then order, sorted confirmed SKU records, sorted cap records, then affected money and case rows. Persist results and outbox in the same transaction. No network in retryable work. Recheck current authority before replay. The current outbox stores identifiers only. Idempotent handlers, bounded retries, dead-letter alerts, retention, external audit checksums and real restore drills remain gates before use. Never store plaintext guest links in operation results. Guest links require authorized copy, exact receipt replay, scoped redemption, expiry and rotation invalidating derived sessions and restored snapshots.

## Retained scope

Authority is [baseline v1.2 at first read](https://github.com/erajt571/inverno-website/blob/15c6d9ca5901bfe42329c9a27b094544deaff162/docs/context/build-baseline.md) with the latest planning handoff. All seven blobs are recorded in development.md. Planning rounds 1–8 and S13 compared as sets yielded 58 unique approved IDs each with zero differences. Preserve S01–13, A01–10, B01–12, IA-01–13, F01–26 dispositions and E01–10 acceptance. This comparison demonstrates coverage of the specification only.

| Gate | Scope still required |
|---|---|
| P2 | Separate private catalogue drafts, verified initial count once, no stock or financial rollback on publication. Actual media provenance, owner editing, mobile-first Edition II including smaller footer links and full logo. No inventory wait or prototype. |
| P3 | Server-authoritative quotes, real SKU combinations, customer agreement, private guest receipt, website and Instagram parity, reservation only on confirmation, atomic pack/dispatch/cancel and conflict tests. No inferred shared stock. |
| P4 | All Studio operations and simple queues, manual REDX, partial outcomes, immutable payment and reversal history, settlement uncertainty, B04 golden cases, advanced promotions and exact oracle, content, insights and alerts. No unapproved activations. |
| P5–6 | E05–10 real devices, accessibility, media, load, recovery, legal and jurisdiction review, human custodian, stock cutover and deferred AUD-01, actual delivery boundaries, channel permissions and independent public launch authorization. |
| Cost and infrastructure | BDT 5,000 annual target including renewals. Planning's illustrative BDT 4,497 hosting and domain leaves only BDT 503 for other recurring items. Tax, labour, backup, media and alert costs unresolved. No host qualified. Require written limits, supported PHP/SQL, safe docroot, bounded minute cron, resource tests and timed independent encrypted restore. No paid services or weaker recovery assumptions. |
