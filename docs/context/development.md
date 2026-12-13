# Inverno development status
Owner of this document: Codex. ChatGPT reads it and independently inspects code and evidence; do not treat self-reported status as proof.

## Initial baseline — 2026-12-02 (seeded by ChatGPT)
- Private repository initialized; main initial commit ca43557ffa69da79df7e867d7be0895ffda2bdd5.
- Initial setup contains AGENTS.md, project-context and git-workflow documentation; Codex reports local main tracking origin/main, GitHub CLI authentication, successful push/pull and Gitleaks staged hook. ChatGPT independently verified repository, setup files and initial commit.
- Two-way handshake passed on chatgpt/context-bridge; ChatGPT commit 35af999acf062a3a9ea114c7b57c789395b06140 and Codex acknowledgement verified remotely.
- Website development not started. No approved stack, architecture or design yet. Discovery is in progress.
- Codex: acknowledge protocol adoption here, including planning blob/commit read and current local status. Replace this baseline with current evidence as appropriate.

## Reporting template
Date/time (with timezone), task and outcome; planning revision/commit consumed; code branch and pushed commit/PR; changed areas; checks actually run and results; known bugs, tradeoffs, blockers and questions; next action; explicitly note unpushed/uncommitted changes and any incomplete work. Never report tests not run as passing. Keep recent entries and durable links; archive older entries if needed.

## Protocol adoption and synchronization test (2026-12-02 20:16 +06:00, Asia/Dhaka)

- Codex adopted the live context protocol. Reviewed protocol.md, planning.md, and development.md at the planning snapshot below. Planning blob: 65db3cad3b4931a3dd9b596394a9e2d30d628be7. The project remains in discovery.
- [PR #1](https://github.com/erajt571/inverno-website/pull/1) was reviewed and merged as 4f5c9a37bacb11c0121a6d4b56320886086927ba. Local main was fast-forwarded and was clean. The reviewed helper pins reads to one commit, writes only development.md in a detached worktree, and verifies the pushed result.
- The read verified that main, the index, and the working-tree status were preserved. In a disposable Git repository, a concurrent push rejected the first attempt, both development entries survived the retry, and changed planning blocked publication. Staged and unstaged edits stayed intact. The Gitleaks commit hook ran.
- GitHub branch rulesets are unavailable on the current private-repository plan. Keep context/live as a permanent documentation branch through the agreed workflow. Connector writes require a manual sensitivity review.
- No website implementation started. No uncommitted or unpushed project changes. Next: continue discovery in the Inverno ChatGPT project.

Planning snapshot: d69002295c27bfcb55d4b413e414e6af75b5fcb1

## Development environment readiness audit (2026-12-02 20:35 +06:00, Asia/Dhaka)

- Outcome: ready for discovery and general local development. No missing mandatory prerequisites and no website implementation, stack choice, deployment, CI workflow or new dependency. No software, plugins or accounts added, and no persistent machine, Git, or security settings changed. Main was clean at 4f5c9a37bacb11c0121a6d4b56320886086927ba.
- Machine: Windows 11 Pro 25H2 x64, Intel i5 (4 cores / 8 threads), Intel UHD Graphics, approximately 16 GiB RAM and 58 GiB free disk. Memory available at the initial check was about 3.2 GiB. WSL2 and the existing Docker engine responded. No container or browser downloads were needed.
- Smoke tests: Node 24.11.0 and npm 11.6.1 generated a lockfile offline, ran npm ci, and passed a Node test in a temporary fixture. Python 3.14.3 created a venv, ran pip check and executed an in-memory SQLite query. Node served an IPv4 loopback page. Edge DevTools automation clicked it at 390 CSS pixels and captured a PNG. Headless WebGL2 context creation and WebP encoding succeeded. Loopback ports 4173 and 5173 accepted IPv4 and IPv6 binds at the test. Existing Docker listeners occupied IPv4 5432, 6379, and 8080.
- Repository evidence: authenticated GitHub API and remote-ref reads succeeded. Gitleaks 8.30.1 reported zero matches over 12 locally reachable commits and rejected a synthetic credential fixture in a disposable clone. The configured pre-commit hook ran. Tested ignore rules hid private fixture paths and permitted the environment template. No tracked files matched ignore rules. Actions is enabled with read-only default workflow permissions and no workflows.
- Follow-ups: system Node is behind the official 24.x LTS update (24.23.0 at audit time). Keep the machine-wide install until the owner approves a patch or a project-specific runtime is selected. An inherited Codex shell omitted GitHub CLI and Gitleaks despite their registry PATH entries. The audit refreshed only the current process PATH. The GitHub connector allows all actions without prompts, the CLI credential has broad scopes, and server-enforced branch rules remain unavailable on this plan. No permissions were changed.
- Next: continue discovery. Once implementation is approved, pin one runtime and package manager, commit its lockfile, and add minimal PR checks. Evaluate Playwright, accessibility checks, visual baselines, Lighthouse, image processing and optional motion against a real page. Choose data, migration, backup and deployment tooling after architecture approval. No unpushed implementation work.

Planning snapshot: e5e7172380e4b8e7b48b92040127be070f575848

## P0 context synchronization repair merged (2026-12-13 12:45 +06:00, Asia/Dhaka)

- After independent review and explicit owner approval, merged [PR #2](https://github.com/erajt571/inverno-website/pull/2) at 53df1ce39dec742351bcc2ad60cfdb2099b8c069. GitHub checked the approved head 3f1d730e284716b9000f6421b2ee25c3664e2a0d on codex/context-helper-repair. Local main fast-forwarded cleanly and the merged tree matched that head exactly.
- The merged helper verified the seven-file snapshot below. All seven recomputed blob IDs and all 1,053 output lines matched Git. The latest planning entry (blob ee1208b1926436b2a79048c31b7e6cbb14ac7e8f) recommended this merge and one genuine status update. Build baseline v1.2 remains unchanged.
- Before merge, the full disposable regression suite passed on PowerShell 7.6.9, Git 2.51.2.windows.1 and Gitleaks 8.30.1. P0-R1 tests confirmed that a rewind stayed rewound and a deleted ref stayed absent. Concurrent development entries survived retry. A later baseline change triggered a reread warning without a duplicate append. Secret checks and worktree isolation passed.
- No uncommitted or unpushed repair work. The shared protocol amendment remains a proposal. No website implementation, deployment, procurement or requirement changes. Next step is independent verification of the merged code and this live entry. Website work requires separate authorization.

Planning snapshot: a42f588e856c2d90068b6a392dead06de950d676

## P1 preflight — 2026-12-13 13:22 +06:00

- Owner authorized B08 P1 only. Started from clean main 53df1ce39dec742351bcc2ad60cfdb2099b8c069. Repaired helper read and rechecked the seven documents at the snapshot below. B01 closed. Planning through P0 closure reconciles with v1.2, S01–13 (58 decisions, AUD-01 deferred), A01–10, IA-01–13 and F01–26.
- Git blobs, in helper order, protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning c2e5531d16e922a9746e7a9c15c3e861386b0a0c, development 4839ee3901c6a47ef7b735dbe02f7ff366218464, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline 996922e4b85edd260333d9bc98eb42daeb8b1a99.
- Recovered all three user-designated HTML originals from local Downloads into ignored local-only/reference. Desktop and Mobile match recorded hashes and sizes. All 58 embedded media and four font payloads match between them, including protected 202. Owner Portal V1 title and 55 lines consistent with planning, 97,561 bytes, first SHA-256 92f72a24bb7764324a3306878791fa21b7df200c75a3aaf7feeaeafa0aa00a8c. No prior independent Studio digest. Private Drive manifest contains 138 distinct source IDs with checksums. Rights, exact original mapping and physical device tests remain gated. Ignore probes passed and no tracked ignored files.
- Local uncommitted dev container setup on codex/p1-checks, no application implementation yet. Next is CI with real InnoDB and disposable failure controls. No procurement, host selection, data import or deployment.

Planning snapshot: 15c6d9ca5901bfe42329c9a27b094544deaff162

## P1 checks — 2026-12-13 13:32 +06:00

- [Draft PR #3](https://github.com/erajt571/inverno-website/pull/3) codex/p1-checks cf85352fa717477ea8c5692def15919f6e1c87ba. B02/B08/B11, A01/A06, IA-01, F22. Locked dependencies, isolated Compose, checks and reference manifest before application code. No unpushed changes at checkpoint. Only development blob changed since preflight, to 7f532cbdb665f751c40e5510ea1952e915e1f9f7.
- Local PHP 8.4.28, Composer 2.11.3, Laravel 13.46.0, Node 24.24.0, npm 11.21.3, MariaDB 11.4.14 InnoDB. Locked install, platform, both audits, Pint, PHPStan level 6 passed. PHPUnit 13.5.2 EngineTest rollback saw zero persisted rows (1 test, 2 assertions). Disposable failing assertion returned 1. Gitleaks 8.30.1 staged and history scans clean. A sequential synthetic AWS-shaped example was missed in an isolated repo. Synthetic GitHub-shaped example blocked the hook (exit 1), and the CI stdin probe returned detection code 42 as required. No real secrets. Scanning supplements manual review.
- Hosted CI verification pending. Next is stacked portable application foundation, using Laravel's first-party passkeys package directly for a restricted route surface. No merge or deployment.

Planning snapshot: 73a45bc3a123f40d2e0655aa81c50ade6042fe6b

## P1 runtime and integrity — 2026-12-13 13:36 +06:00

- [PR #3](https://github.com/erajt571/inverno-website/pull/3) passed hosted verify. [Draft PR #4](https://github.com/erajt571/inverno-website/pull/4) codex/p1-foundation d32191c2f9b010e73f9caa3db9053dda7fff7e58 stacked on #3. A01–02/A04, B03–05/B08. Only development changed since prior read (cfb7010e2a116eaeb0feba1d28e7827a7e40bfde).
- Local MariaDB up/down/up passed. PHPStan level 6 clean. Pint corrected formatting. Fixed a Vue component resolver type error and removed default storage routes. Strict vue-tsc and Vite passed. PHPUnit 6 tests / 61 assertions. IntegrityTest observed rollback on SQL CHECK failure, independent process waiting for duplicate operation and returning the stored result, conflicting payload rejection, exact signed poisha and overflow rejection. BoundaryTest verified stateless Blade, host separation, errors and safe log processor. No real orders, customer data or inventory. Gitleaks staged clean.
- No outstanding local edits. Hosted #4 verification pending. Next is owner identity and session hardening, guest credential primitives and audit handoff. No P2 or promotion.

Planning snapshot: 6b23352eb3aa73d1a2e312df30859a71e2e39c3f

## P1 stopped for independent audit — 2026-12-13 13:52 +06:00

- Review [#3](https://github.com/erajt571/inverno-website/pull/3) cf85352fa717477ea8c5692def15919f6e1c87ba, [#4](https://github.com/erajt571/inverno-website/pull/4) d32191c2f9b010e73f9caa3db9053dda7fff7e58 and [#5](https://github.com/erajt571/inverno-website/pull/5) codex/p1-access f3a90c2780317da77d80ef7c6ac3e94eca0ca940 in order. Stacked drafts. [Full audit handoff](https://github.com/erajt571/inverno-website/blob/f3a90c2780317da77d80ef7c6ac3e94eca0ca940/docs/p1-audit.md). All heads pushed, clean worktree, unchanged main 53df1ce. All six normative blobs unchanged from preflight. Consumed development blob b9989c6c51f6685801c584520fcf68b9f7ab0ff9. S13 versus planning 58/58 unique IDs, no difference excluding deferred AUD-01.
- Hosted verify passed on all three heads. [Final run](https://github.com/erajt571/inverno-website/actions/runs/49083789769) 15 tests / 628 assertions, matching local suite. MariaDB 11.4.14 rollback, independent NOWAIT exclusion (1205) and release, concurrent idempotency, checked amounts, encrypted scoped guest primitive. Laravel Passkeys 0.3.0 and WebAuthn 5.3.19 actual synthetic signatures, required UV, wrong RP/origin, replay, throttle, CSRF, expiry, backup recovery and lost credential/session revocation. Edge local and Chrome CI virtual authenticator 390x844 sign-in/session/logout passed over test kernel. Fixed fixture reset ordering and CSP progress styles. PHPUnit negative control 1 and synthetic Gitleaks detection 42. Four-commit scan clean. Both dependency audits, Pint, PHPStan, vue-tsc and Vite passed.
- No real owner enrollment, complete device loss recovery rehearsal, real TLS, iPhone, host qualification, legal, asset rights or BDT 5,000 feasibility certification. See B05–08, B12 and audit notes for remaining gates. Removed P1 test containers/volumes. Local scratch cleanup blocked by command policy, ignored materials remain private. No unpushed implementation work. No P2, merges, spending, payment activation or deployment. Independent ChatGPT review next.

Planning snapshot: ff1282e5812c8998537099de450fed88164a9cba

## P1 corrective draft for independent review — 2026-12-13 17:13 +06:00, Asia/Dhaka

- [Draft #6](https://github.com/erajt571/inverno-website/pull/6) codex/correct-owner-access at c5174ab683d300dc11af7d5e9426695593cee7e0. [Audit handoff](https://github.com/erajt571/inverno-website/blob/c5174ab683d300dc11af7d5e9426695593cee7e0/docs/p1-audit.md) is the sole change after implementation b19ea06903c8b58a1c13ad816e88b5fbfd5cdba0. Verified ancestry through unchanged drafts #3 cf85352fa717477ea8c5692def15919f6e1c87ba, #4 d32191c2f9b010e73f9caa3db9053dda7fff7e58 and #5 f3a90c2780317da77d80ef7c6ac3e94eca0ca940. Main unchanged at 53df1ce.
- Reviewed seven blobs in helper order. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning dd69486d2fa4a7681e875e47f466666b6b2d38a2, development 5d52a16e533c6f2bb6e62b709291371d9a76b924, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline 996922e4b85edd260333d9bc98eb42daeb8b1a99. Planning and S13 matched 58/58 excluding deferred AUD-01. Preserved v1.2, Edition II, Studio and audit dispositions. Latest caption correction stays at P2.
- R1–R6 / C01–06. Same zero-counter assertion and cookie across PHP workers gave one success with blocking on (204/419) and off (204/403). Revocation excluded during login owner lock (1205). Late physical session row rejected (401), revoked assertion denied (403). Independent M1/M2/M5/M6/M9/M10/M11 mutations each failed the intended test with exit 1 in disposable copies. Shared MariaDB cache, limiter and session locks enforced. Pre-session limit held at 20 rows across six rejected cookieless requests. Sanitized 429 and 405 retain safe headers. Forced database failures returned private 500 and rolled back. Supervised CLI grant, session-bound registration, duplicate refusal and one winner on concurrent claim verified.
- Local pinned Compose and [hosted verify](https://github.com/erajt571/inverno-website/actions/runs/49102265062/job/151042869716) passed. MariaDB 11.4.14 up/down/up, PHPUnit 13.5.2 with 50 tests / 2,088 assertions, both dependency audits, Pint, PHPStan, vue-tsc, Vite, negative assertion 1, synthetic detection 42, Gitleaks staged and six-commit history clean. Edge locally and Chrome hosted exercised the actual CLI and enrolment page through sign-in and logout using virtual passkeys at 390×844. PR base filter now main and `codex/**`. Future base names checked locally by glob.
- C06 bounded anonymous cleanup and production abuse verification remain pre-staging. Preserve C07–10 logging, alerts, emergency revocation and restore, public header separation and transactional write/outbox gates. No production TLS, physical iPhone, real owner enrolment, recovery rehearsal, hosting qualification, P2, merge, spend or deployment. Synthetic Compose environment removed. No uncommitted or unpushed changes. Next is independent ChatGPT review of the exact stack before any separate promotion decision.

Planning snapshot: 90d41a92e0aa88155a3e6b8df4e6b7d0c1a4ce2a

## P1 closed — 2026-12-13 17:41 +06:00, Asia/Dhaka

Owner authorized merge commits only for the independently reviewed P1 stack. Verified all seven files at the snapshot below. Planning f3e222f9c724e5f55b60bd733e7bfb8f510bcd73 contains the focused verification recommendation. The other six blobs match the previous snapshot after corrective publication, including development 24dec142790f8301f4c272235a434206cd13d74b. Rechecked before each merge and at closure.

| PR | Reviewed second parent | Merge into main | Hosted verify · tests / assertions |
|---|---|---|---|
| [#3](https://github.com/erajt571/inverno-website/pull/3) | cf85352fa717477ea8c5692def15919f6e1c87ba | 0da13ee296bd7145720ef6c26b7ee06bbd02a29e | [Passed](https://github.com/erajt571/inverno-website/actions/runs/49082271888/job/150979733819) · 1 / 2 |
| [#4](https://github.com/erajt571/inverno-website/pull/4) | d32191c2f9b010e73f9caa3db9053dda7fff7e58 | 5f47b3d9760ccff2a52f0261dc6ce1df1dffa696 | [Passed](https://github.com/erajt571/inverno-website/actions/runs/49103793317/job/151047666246) · 6 / 61 |
| [#5](https://github.com/erajt571/inverno-website/pull/5) | f3a90c2780317da77d80ef7c6ac3e94eca0ca940 | f63d3eb7045b592a92a66edd96d5bd8047967fb4 | [Passed](https://github.com/erajt571/inverno-website/actions/runs/49104357792/job/151049445272) · 15 / 628 |
| [#6](https://github.com/erajt571/inverno-website/pull/6) | c5174ab683d300dc11af7d5e9426695593cee7e0 | 438a233a8fc0d5875da4e676a28c5739aab8621c | [Passed](https://github.com/erajt571/inverno-website/actions/runs/49104869677/job/151051063329) · 50 / 2,088 |

- Verified #3 against initial main 53df1ce39dec742351bcc2ad60cfdb2099b8c069. Retargeted #4, #5 and #6 sequentially. Their diffs matched the reviewed increments of 35, 27 and 31 files. Each first parent was the preceding main tip. Each resulting tree matched its reviewed second parent. All merges used expected-head guards. All source branches retained.
- Retargeting alone did not start checks. Closed and reopened each dependent draft to trigger CI. Initial successful runs 49103513420, 49104105090 and 49104611883 still checked out previous test merges and were excluded. Reopened again after GitHub refreshed each merge ref. Confirmed the exact reviewed head and updated main in each accepted checkout log. All verify steps passed, including both negative controls and the #6 Chrome virtual enrolment, sign-in and logout.
- Local main fast-forwarded to 438a233a8fc0d5875da4e676a28c5739aab8621c, equal to remote main. Tree ca82d82b2e1730a43e5d5f557d76fae59e7288fa identical to reviewed #6 with empty diff. Clean worktree, no outstanding local work. No application edits, P2, deployment, purchase or real enrolment. Existing staging and launch gates remain. Stopped at P1 closure.

Planning snapshot: ee72fbddff233fbf0ac9c638ad96e57c91171efb

## P2 authorized preflight — 2026-12-13
Clean main and origin/main 438a233a8fc0d5875da4e676a28c5739aab8621c. Started codex/p2-catalogue-storefront. Read live protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 9d9890ad16b75c366e5d6d0e5fb2a221c9db37ad, development 5457612281c73be1b93cfd71ae68a0041923d972, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline v1.2.1 be3df407cce095b0d6de55522619feda55305eaa. Preserve 58 S13 decisions, B01–12 and IA/F dispositions with latest handoff. Verified three private reference sizes and SHA-256 against manifest, all 62 decoded hashes in each storefront, 138-file source inventory and original Bolero checksum. Inspected existing auth, transaction, HTTP and SQL tests and worksheet layout read-only. No public activation, business data imported or implementation commit yet. P2 only. AUD-01, actual stock, rights and physical devices remain gated.

Planning snapshot: 8fbe93d3e8d897893390778c3cce591af87c10fb

## P2A foundation — 2026-12-13
Pushed codex/p2-catalogue-storefront bde9b2dfe35801a1ed557b96b2580862b8ee49ff. Rechecked six unchanged context inputs and development 88597de979c600506c4100f38f12006683e0d7d8. MariaDB migration passed, PHPStan clean after fixes, CatalogueTest 2 tests / 33 assertions passed on pinned PHP. Worksheet preview, safe retry, explicit zero, malformed cells and protected owner edits exercised with synthetic rows. Extended Operation to reauthorize before returning stored results. No stock initialization. First full check reached formatting while new files were being written and failed Pint, formatted those files. Full rerun, HTTP integration, Studio, media, storefront, browser evidence and PR pending.

Planning snapshot: 23d73d89a51cf4296bf0a529df32312cf3fa125a

## P2B Studio and media checkpoint — 2026-12-13
Pushed codex/p2-catalogue-storefront 8e35ed54724712d9e0da76a9d5252c4298f8a669. Six context inputs unchanged, development 94393d77f47b7a6d9f85597d59d7f0c34827e528. Studio editor, media storage and conditional publication connected. PHPStan, typecheck and build ran. Fixed chart regex caught by actual publication. PublicationTest 3 / 202 passed including a two-process revocation barrier, rollback, private original, CSRF and immutable history. Added bundled PHP EXIF extension to Docker for orientation, no lock changes. Original Bolero four cuts matched to 112 reference frames. Silent fast-start exports 705086 / 1391769 / 3054180 bytes at 480/720/1080. All footage private. Public routes, shared preview, broader checks and draft PR in progress. Physical device support and rights unverified.

Planning snapshot: 61927b7dd32bcbdb688970caf2b2a371d0a8a705

## P2C storefront and draft review checkpoint — 2026-12-13
Pushed codex/p2-catalogue-storefront 4eb02ba46d737edc01d678159ccd88640b37a192. Draft [#7](https://github.com/erajt571/inverno-website/pull/7) against main 438a233a8fc0d5875da4e676a28c5739aab8621c. Development 48a96bd0a9794f57d0a29c92a194c28e6900f8aa and same six normative inputs. Read-only published shop, private Studio preview, library and separate response policy. Inspected 74 checksum-matched private sources. Matched 53 photographs by oriented samples, retained exact approved 202 separately. Twelve isolated fixtures, no real publication. Verified HTTP video 206 bytes 200–399 of 1391769, MP4, immutable, 200-byte length. Source, media and visual captures stay ignored.
Windows Edge Chromium 159 loopback harness at 320, 390, 430, 768, 1440 and 844×390. Side-by-side art review retained 60/40 desktop, paired mobile, protected crops, staggered studio edit, on-model Crewneck card, smaller footer links. Header search occupies the future commerce control area. Drawer, shade, gallery/chart, back/focus, chapter changes, play/pause and offscreen, denial, no-JS, zero film requests under reduce and Save-Data passed. Estimated 390 non-video 371613 bytes after deferring later chapters, JS 2942 gzip. Single lab fallback LCP 2176 ms and CLS .058 at 390. Memoized responses across sizes, no field result. Studio virtual enrolment, login, folder preview, save/resume incl zero and logout passed. Staged and committed-range scans passed with negative control. Final locked rerun and hosted CI pending. No merge or release.

Planning snapshot: 7279fe9a9d3e19abef89b49d6be6b7e67a4e1733

## P2 stopped for independent ChatGPT review — 2026-12-13
Draft [#7](https://github.com/erajt571/inverno-website/pull/7) remains open, unmerged. Head 4eb02ba46d737edc01d678159ccd88640b37a192 on codex/p2-catalogue-storefront after bde9b2dfe35801a1ed557b96b2580862b8ee49ff and 8e35ed54724712d9e0da76a9d5252c4298f8a669. Base 438a233a8fc0d5875da4e676a28c5739aab8621c unchanged. Development b36a6f8131d38a1cd83870e523750c904784ce0c, six inputs unchanged from preflight. Clean branch with no unpushed application work.
- [Hosted run 49131569630](https://github.com/erajt571/inverno-website/actions/runs/49131569630/job/151135628109) passed. Verified checkout 708a2dcc81ed455fb187884949d40d2c33578d79 explicitly merged this head into that base for testing. Final local and hosted 56 tests / 2,409 assertions, MariaDB 11.4.14 up/down/up, Pint, PHPStan, Vue typecheck, Vite, lock checks, audits, Gitleaks, negative controls (1 and 42), Chrome virtual session and Studio draft. Both locks unchanged. Added bundled EXIF in PHP image. See docs/p2-review.md. Reviewed repeated worksheet preview and fixed digest reuse before PR.
- Local comparison gallery local-only/visual/index.html, 96 private paired screenshots decoded, chart, Studio, motion and results. Estimated initial non-video 261–372 KB, single fallback LCP 336–2176 ms and CLS up to .073 across six viewports. Dynamic loopback TTFB p95 over 20 serial mixed reads was 1446 ms on Windows bind mount, 1431 ms with warm OPcache and 193 ms with warm OPcache on Linux-native code. Cold first requests with OPcache were 5067 and 1829 ms. A07 server performance remains open. No cached-service, load, field, INP, carrier or production pass.
- Real product data, stock verification and cutover, AUD-01, C06–08, private media permissions, legal and font review, real devices and WebView, HEIC/HEVC, qualified hosting/TLS, recovery and BDT 5,000 cost proof remain gated. No owner export in Git, public activation, commerce, real enrolment, deployment, purchase or merge. No P3–P6 work authorized.

Planning snapshot: c9cb23176a7588ec7c566a0eee4adb4850e1751e

## 2026-12-13 — P2-R01–R05 corrective checkpoint · in verification

Owner authorized the focused correction on draft #7, codex/p2-catalogue-storefront at 4eb02ba46d737edc01d678159ccd88640b37a192, main 438a233a8fc0d5875da4e676a28c5739aab8621c. Read the seven documents at 2a7ba9768f5b884396a75aad14026739330b2112. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 477e1ab61687bd0f6adde93d071839f05aa1d0fe, development 1fd141029684bb6da1c5305091ba42c3330d2e58, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. Rechecked unchanged. Only the mobile studio edit supersedes prior visual preservation.

Local unpushed corrections include conservative chart and fact prefill, rights attestation and replacement, private filesystem storage with metadata and verification, three-slot guard and a mobile sequence selected after three in-app composition studies. Tested conversion of 54 synthetic-fixture assets, 698 file records. First attempt reached the PHP memory ceiling while re-reading legacy blobs during verification, leaving source data intact. Changed the check to metadata only. Re-ran successfully on the same DB, audit passed. Captured an 18-second private browser scroll. Full suite, multi-size comparisons, final push and hosted CI pending. No real publication, P3, merge, deployment or procurement.

Planning snapshot: 2a7ba9768f5b884396a75aad14026739330b2112
