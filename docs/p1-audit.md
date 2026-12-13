# P1 audit handoff · 13 December 2026

Review in order, [checks and references #3](https://github.com/erajt571/inverno-website/pull/3), [runtime #4](https://github.com/erajt571/inverno-website/pull/4), [access #5](https://github.com/erajt571/inverno-website/pull/5). Each draft targets the preceding branch. Use the last head against main for a complete audit. Require independent review and explicit approval for promotion. Retarget and rerun checks against the actual destination after each approved merge. No deployment workflow.

## Evidence and reproduction

See [checks](checks.md) for the synthetic Compose command. The latest runner invokes dev/test.sh with a fresh application key. It refuses an app .env or cached configuration. The command tests migration up/down/up in the disposable database. Keep real data and keys outside this environment. The application is in application/, the only future web root is public/. No server port is exposed. CI and local development use the same container images and locks. OS packages come from Debian repositories during build, so builds are not bit-identical snapshots.

For the extra browser check, after Compose checks and before teardown, use a host with desktop Edge and Node 24. Use an isolated test workspace. The browser test resets synthetic accounts, sessions and cache. CI uses installed Chrome and the pinned Node binary.

```sh
docker compose run --rm -d --name inverno-p1-dev check sleep 180
docker cp inverno-p1-dev:/app/node_modules/playwright-core application/node_modules/
node application/tests/browser.mjs
docker stop inverno-p1-dev
```

The browser launches a fresh profile, intercepts the test origin and passes requests to Laravel's HTTP kernel in a CLI-only test bridge. No real listener, device or credentials. Local Edge 159 at 390×844 returned 200 for sign-in, 200 for options, 204 for successful verification, 200 for protected session, 204 for logout and 200 for the sign-in page. Resolved an initial fixture clearing the session mid-flow and disabled injected progress styles to preserve CSP. This does not exercise a TLS terminator, a physical authenticator, Safari or an Instagram webview.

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

The console studio:enrol command accepts the first registration response only after operator confirmation. The ceremony requires an independent identity check, a controlled client at the exact RP and a trusted operator. No production client handoff or live enrollment was attempted. Before enrollment qualify final HTTPS origin, owner custody, independent backup authenticator, actual iPhone support, revocation and recovery notification. If both authenticators are lost, access stays closed. There is no code-only reset. A separately reviewed total-loss procedure including independent proof, single-use hashed offline material if needed, session/key revocation, audit and notice is a launch gate. Trusted-device management and owner-facing security alerts remain part of complete Studio.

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
