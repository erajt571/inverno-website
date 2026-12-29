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

## 2026-12-14 — P2-R01–R05 delivered for independent review · draft #7

Resumed after the usage interruption. Reconciled all seven documents at 65ed40002566a2831d29249e043213624cdf3898. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 3cfe58ad4951168a42a5e3ac539feb5fc0b2b814, development 6ee652ecb1bee8b30d9c344f3fa8b32e0589db95, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. Planning added the resume checkpoint. The other five normative documents are unchanged. The working tree and [draft #7](https://github.com/erajt571/inverno-website/pull/7) agree on codex/p2-catalogue-storefront at 25630d6381b65ed786e9ac814c837ebf56c455b3, main base 438a233a8fc0d5875da4e676a28c5739aab8621c. This supersedes the local-only status at 99d89ce. Updated the PR description. No code change or fresh CI dispatch on resumption.

- R01 prefill covers explicit type, basis, component measurements, ranges, draft facts and unambiguous registered photos. Preserves original fields and review flags, holds suspect charts for explicit use and protects edits. R02 enables selected saved-draft permission confirmation or replacement, with operation/revision history, pending source retained, fresh verification and protected 202. R03 moves private bytes to local checksum keys, stages before SQL retries, verifies publication and serves approved current derivatives. Legacy retry and audit passed for 54 assets and 698 file records. Offline quarantine moved one deliberately aged synthetic orphan in an isolated copy, then the audit reported zero. See [recovery and review notes](https://github.com/erajt571/inverno-website/blob/25630d6381b65ed786e9ac814c837ebf56c455b3/docs/p2-review.md).
- R04/R05 private review workstation files relative to repository root are local-only/Inverno-P2-review.zip, local-only/P2-review/index.html, local-only/P2-review/01-Company.jpg and local-only/P2-review/In-good-company.mp4. Reviewed the seven contact sheets and remaining phone frames. ZIP contains 190 captures, seven sheets, index, metrics, recording and checksum list. All 200 payload hashes and index references checked. ZIP SHA-256 6d92ab2a94b279ef20f09ecaaddf8d5cdd66f61ed85ff6b38516f7a84d860cb9. These files require private transfer for another reviewer. No screenshots or private media in Git.
- At 390 × 844 both faces remain visible, the offset wine portrait occupies its own field, and the cuff leads into the paper ground of The Pieces. The MP4 is a silent deterministic 18-second browser walkthrough, not an FPS benchmark. Mobile motion is reversible. The chapter requires 73, 323 and 125. Against prior P2, 1440 × 900 and 844 × 390 visible entries and the 768 × 574 chapter region matched pixel for pixel. The tablet comparison excludes later product imagery below the chapter.
- Existing local pinned checks and [hosted run 49137288389 / job 151153894117](https://github.com/erajt571/inverno-website/actions/runs/49137288389/job/151153894117) passed on this head. Checkout log confirms the head and base. MariaDB cycle, 62 tests/2,646 assertions, Pint, PHPStan, type checks, locked build, dependency audits, virtual passkey/Studio flow, Gitleaks and both negative controls passed.
- Chromium 159 on Windows checked 320 × 640, 375 × 568, 390 × 844, 430 × 932, 667 × 375, 844 × 390, 768 × 1024 and 1440 × 900 with synthetic catalogue data. Final visual log shows no faults. Covered quick view, real frame links, Back/focus/scroll restoration, combinations and chart, autoplay denial and playback, reduced motion, Save-Data and JavaScript off. HTTP 206 returned the requested 200 bytes. Estimated non-video transfer 261,641–372,555 bytes, gzipped public JS 3,176 bytes. Fallback LCP 336–1,248 ms, CLS below 0.009. Warm Linux-native loopback p95 TTFB 435 ms over 20 serial requests. No field, Bangladesh network or capacity claim.

Stop at independent creative and engineering review. Preserve the 58 decisions and all prior gates including AUD-01, C06–08, rights, facts, legal and font approvals, verified stock, physical iPhone/Safari/Instagram WebView, HEIC/HEVC, hosting and TLS, backup recovery rehearsal, load, field evidence and BDT 5,000 annual feasibility. No merge, deployment, service purchase, live activation or P3.

Planning snapshot: 65ed40002566a2831d29249e043213624cdf3898

## 2026-12-14 — P2 closed · approved merge of #7

Read and reconciled context/live at 5ea306c28968d2a0d1a73c1773119ad8357f3b1e. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 70b7e1a82ecc532dfa324505fa4f67e0ae8e1002, development f5bc505505283dec2bfebdfc3e976460ce70241e, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. Latest planning records independent creative and focused engineering review and explicit user approval for P2 closure. Rechecked unchanged immediately before merge.

Verified [PR #7](https://github.com/erajt571/inverno-website/pull/7) at reviewed head 25630d6381b65ed786e9ac814c837ebf56c455b3 against main 438a233a8fc0d5875da4e676a28c5739aab8621c. Confirmed [hosted run 49137288389 / job 151153894117](https://github.com/erajt571/inverno-website/actions/runs/49137288389/job/151153894117) succeeded, including exact checkout pair, 62 tests, 2,646 assertions and Chrome Studio verification. Reused passing evidence. Marked ready and merged with GitHub expected_head_sha set to the full reviewed head.

Fetched origin/main at [merge 4cb11eb17aa24df7056a7d983e3963946a3e3870](https://github.com/erajt571/inverno-website/commit/4cb11eb17aa24df7056a7d983e3963946a3e3870). Parents are the exact base and reviewed head in that order. Both main and reviewed head have tree c0c4f9e6464d637a1cb3f3ed788678cd8d0ec65b. Git diff exited 0 with no changes. GitHub reports merged and closed. Preserved codex/p2-catalogue-storefront at the reviewed head.

P2 complete. No application edits, deployment, procurement, live activation or P3 work. All staging and launch gates, 58 decisions and deferred refinements remain in force. Further work requires separate authorization.

Planning snapshot: 5ea306c28968d2a0d1a73c1773119ad8357f3b1e

## 2026-12-14 — P3A · Canonical inventory foundation · draft #8

Read and reconciled all seven files at 821aaa52ec746e3675a0f9fd886db3ce3b6a91f3. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning a2cdaeb9aeb81a2cb407a8f03d42ae36c21c7f90, development f71e78fdc873f09cde7eb1699573003eb5970514, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. Latest P3 preparation and explicit authorization limit this checkpoint to P3A. Rechecked unchanged before push and reporting.

Verified main 4cb11eb17aa24df7056a7d983e3963946a3e3870 matches reviewed P2 tree c0c4f9e6464d637a1cb3f3ed788678cd8d0ec65b. Pushed codex/p3-core-commerce [aa5b5ca4b35c14bfdb4e29abed791de9e1bec608](https://github.com/erajt571/inverno-website/commit/aa5b5ca4b35c14bfdb4e29abed791de9e1bec608) and opened [draft PR #8](https://github.com/erajt571/inverno-website/pull/8) against that base. No unpushed implementation changes.

- The current verified_stock revision selects an immutable stock_events row per stable SKU. Explicit physical verification and a unique independent allocation key are required once. Missing or blocked balances remain unknown. Verified zero is publishable. Sets stay whole. Publishing, restore, draft proposals and reimport leave physical counts untouched. Shop, private preview, publication and Studio use the same read model. No route, asset, UI or dependency changes.
- Owner-only domain service uses Operation with locked epoch before replay, product and SKU checks, stock revision, bounded integer quantities, encrypted replay result and atomic audit events with previous/new counts, time, actor, operation and optional note. Reserved is zero pending real order ownership. Availability and shortage arithmetic tested separately. P3C must integrate reservation sums and extend event actions and operation uniqueness for multi-SKU writes.
- Offline migration requires MariaDB trigger privileges. Any P2 verified_stock row aborts before DDL, including an independent zero. Preserve and reconcile legacy data separately. Populated downgrade refused. Only isolated synthetic SQL data used.
- Local PHP 8.4.28 and MariaDB 11.4.14 up/down/up, Pint, PHPStan, staged review and Gitleaks passed. Focused PHPUnit 13.5.2 passed 54 tests / 2,131 assertions across inventory, catalogue, publication, access, boundaries, integrity, concurrency and security configuration. Independent transactions covered competing initialization/restock/correction, lock exclusion and revocation before write/replay. Also covered event failure rollback, update/delete rejection, stale revisions, duplicate pools, retired SKUs, worksheet isolation, sold-out filtering, structured availability and unknown preview.
- [Hosted run 49175957362 / job 151277431218](https://github.com/erajt571/inverno-website/actions/runs/49175957362/job/151277431218) passed on the exact head/base pair per checkout log. MariaDB migration cycle and 72 tests / 2,787 assertions passed, along with Pint, PHPStan, locked build, type checks, Composer and npm audits, Chrome virtual passkey and Studio flow at 390×844, Gitleaks and negative controls (synthetic credential exit 42, failing assertion exit 1). No physical device or broader creative retest.

Stop for independent ChatGPT review. All 58 decisions and Edition II retained. AUD-01, physical verification and cutover, C06–08, rights, legal, devices, hosting, recovery, budget and other staging/launch gates remain open. No P3B, orders, reservation writer, checkout, fulfillment, activation, merge, spend or deployment.

Planning snapshot: 821aaa52ec746e3675a0f9fd886db3ce3b6a91f3

## 2026-12-14 — P3B · Pricing and order foundation · draft #8

Read and reconciled the seven live files at f9307ad839b1d1418b11e39c10b952a4e3effdf0. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 8ab648942a5561773337ba3cd25e68191f7cdb89, development eb40798b77273572a4ce1482cab0bd495872f513, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. ChatGPT reviewed P3A and recommended P3B. User separately authorized P3B only. Rechecked unchanged before push and reporting.

Verified the reviewed P3A head aa5b5ca4b35c14bfdb4e29abed791de9e1bec608 on codex/p3-core-commerce and main 4cb11eb17aa24df7056a7d983e3963946a3e3870. Pushed [28b5831efd98bfdd76329952db51c7895a06a4e7](https://github.com/erajt571/inverno-website/commit/28b5831efd98bfdd76329952db51c7895a06a4e7) to the same [draft PR #8](https://github.com/erajt571/inverno-website/pull/8). No unpushed implementation changes.

- One website and owner Instagram service validates a merged basket against locked policy, published products, editions, SKU combinations and P3A balances. Defensive limits of 100 input rows and 9,999 units per basket. Poisha arithmetic with overflow checks. New quotes reject fractional taka without rounding. Inside/outside defaults BDT 80/120, uncertain zones carry a range and delivery_agreed=false. No live policy or boundary inferred.
- Signed fingerprints bind source identity, basket, edition, amounts, zone, terms and versions. Stale but valid baskets require new affirmative agreement. Unavailable lines fail closed. Exact retry checks scoped operation, original browser proof or owner epoch and request digest before repricing. Initial revision, immutable lines and terms, normalized encrypted contact, private reference lookup through the operation, scoped 32-byte guest credential with separate encrypted copy and verifier, and outbox intent persist atomically. Same normalized phone and basket within 24 hours flags possible pending duplicates internally. No notification sent and no stock changes.
- Local MariaDB 11.4.14 migration 009 up/down/up, PHP 8.4.28, PHPUnit 13.5.2 focused 55 tests / 1,454 assertions passed, plus Pint, PHPStan, staged review and Gitleaks. Includes stale price, fee, edition, terms and zone, invalid and unavailable SKUs, lock exclusion, simultaneous retry, revocation, receipt privacy, statement failure rollback, snapshot tamper rejection, duplicate window and manual parity.
- [Hosted run 49178137920 / job 151284351893](https://github.com/erajt571/inverno-website/actions/runs/49178137920/job/151284351893) succeeded on the exact head/base pair in the checkout log. MariaDB up/down/up, PHPUnit 85 tests / 2,958 assertions, Pint, PHPStan, type checking, locked build, dependency audits, Chrome Studio virtual passkey flow at 390×844, Gitleaks and both negative controls passed (synthetic credential exit 42, failing assertion exit 1). No physical device or activation test.

Stop for independent ChatGPT review. All 58 decisions, Edition II and P3A retained. Synthetic data only. No new routes, UI, dependencies, orders beyond pending, reservations, fulfillment, promotions, payments, P3C, merge, deployment, spend or activation. Later gates include P3C stock and agreement checks, P3D proof transport, guest redemption and revocation, separate key provisioning, actual policy and zone approval, B03 channel validation, AUD-01, C06–08, MariaDB trigger privileges and recovery, and all prior staging and launch gates.

Planning snapshot: f9307ad839b1d1418b11e39c10b952a4e3effdf0

## 2026-12-14 — P3C · Order lifecycle, reservations and fulfillment · draft #8

Read and reconciled all seven files at 333b9659224352062249651f37782d0f4a1126a6. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 59a67809ba186013cf63b1a79643e813cc5ee581, development 802f63530ec2f45f1960caa062ffbd713ca99143, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. P3B focused review and P3C recommendation reconciled with explicit user authorization for P3C alone. Rechecked unchanged before push and reporting.

Verified codex/p3-core-commerce at 28b5831efd98bfdd76329952db51c7895a06a4e7 and main 4cb11eb17aa24df7056a7d983e3963946a3e3870. Pushed direct child [4da041ef2c116eb8f8f07496fb4d3b338cdf4813](https://github.com/erajt571/inverno-website/commit/4da041ef2c116eb8f8f07496fb4d3b338cdf4813) to [draft PR #8](https://github.com/erajt571/inverno-website/pull/8). No unpushed implementation changes.

- One owner operation, locked epoch before replay, expected version and revision, current inventory reads, order events and outbox intents. Shared lock order documented in Selection. Active reservations are unique per order/SKU. Confirmation reserves all lines or none. Direct Instagram creation and confirmation commit together. New sales require active identity and independent availability. Existing commitments survive retirement, including shortage corrections.
- Agreed edits seal a new revision. Oldest retained units keep agreed prices, additional units use current editions. Unchanged fees and policy survive catalogue changes. Resolve estimates with an agreed edit before confirmation. All packed edits return to confirmed for recheck. Pack and cancel never deduct stock. Actual handover requires tracking or a verified documented exception. Dispatch releases and deducts once per SKU. Parcel lines are the exact immutable sealed revision linked by the parcel. COD uses the agreed total only on the no-receipts path. Payment review blocks unsupported cancellation and dispatch. Tracking corrections append encrypted history. Batch preview and execution use per-row checks and separate operation keys and transactions.
- Local PHP 8.4.28, MariaDB 11.4.14, PHPUnit 13.5.2. Migration 010 up/down/up passed. A populated upgrade using the reviewed P3B classes and synthetic two-line order exposed MariaDB 1442. Moved validated backfill before lock-taking triggers and reran successfully on the same fixture. Offline migration and trigger privileges required. Downgrade refuses orders. Focused catalogue, integrity, inventory, pending, publication and workflow suite passed 50 tests / 1,108 assertions. Pint, PHPStan, staged review and Gitleaks passed.
- Independent PHP processes and real SQL transactions observed waiting on the owner lock for web/web and web/direct last-unit claims, correction vs dispatch, restock vs dispatch, and cancellation vs dispatch in both orders. Tests cover multi-line reconciliation, late failure rollback, stale agreement, repack, historical SKU, shortage, mixed batch retries, epoch revocation and conflicts, unsupported payment state, incorrect seal count/sum, late line insertion, state skips and dangling revision rejection.
- [Hosted run 49183393569 / job 151301338059](https://github.com/erajt571/inverno-website/actions/runs/49183393569/job/151301338059) succeeded on the exact head/base in the checkout log. MariaDB up/down/up, PHPUnit 95 tests / 3,166 assertions, Pint, PHPStan, type checks, locked build, dependency audits, Chrome virtual passkey and Studio flow at 390×844, Gitleaks and negative controls passed (synthetic credential exit 42, failing assertion exit 1).

Stop for independent ChatGPT review. Synthetic data only. All 58 decisions, Edition II and prior staging/launch gates retained. No UI, routes, dependencies, P3D, delivery outcomes, returns, promotions, payment or settlement engine, public activation, deployment, spend or merge. P3D guest proof, revocation at receipt delivery and route controls, P3E Studio integration, P4 ledger/refunds and later gates including AUD-01, actual policies, C06–08, trigger grants and partial DDL recovery, backup restore and real devices remain open.

Planning snapshot: 333b9659224352062249651f37782d0f4a1126a6

## 2026-12-14 — P3D · Edition II storefront commerce · draft #8

Read and reconciled the seven live files at 5d9ebe0950147c3e249445934cb01dba72fb27de. Protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 517e8c092e2678e11f1fff43cb5d156e35e7fb11, development 518d8234ba850f2882d61deab8ed9d264f50b2c9, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline be3df407cce095b0d6de55522619feda55305eaa. Rechecked unchanged through push and reporting. User authorized only P3D after ChatGPT’s P3C review.

[3123c5e04bd699a1fdb1736798a57be7b6304af6](https://github.com/erajt571/inverno-website/commit/3123c5e04bd699a1fdb1736798a57be7b6304af6) on codex/p3-core-commerce is a direct child of 4da041ef2c116eb8f8f07496fb4d3b338cdf4813. Test-only follow-up [89e03f1a1768f3e1d9dbb3746fc90779e54d7fbe](https://github.com/erajt571/inverno-website/commit/89e03f1a1768f3e1d9dbb3746fc90779e54d7fbe) is the final head. [Draft PR #8](https://github.com/erajt571/inverno-website/pull/8) remains open against main 4cb11eb17aa24df7056a7d983e3963946a3e3870. [Review instructions](https://github.com/erajt571/inverno-website/blob/3123c5e04bd699a1fdb1736798a57be7b6304af6/docs/p3d-review.md). No unpushed implementation.

- Verified all three private HTML hashes and compared the P2 product evidence. Preserved the chapters, motion, protected crops, mobile In Good Company and footer identity. Bag and favourites persist browser-local selections. Revalidate editions and balances, select exact combinations from quick and full product, compare actual sizes in inches, edit quantities or remove stale lines. No fabricated chart, offer, mapping or stock.
- Guest COD checkout shows the canonical quote, BDT 80/120 defaults, uncertain-zone range and explicit renewed agreement. Test-only activation requires independent key, policy and exact zone map. One-day encrypted host cookie binds the browser and operation. Lost responses recover the committed receipt before repricing. Replays recheck owner epoch and current credential under locks. Revocation, replacement, expiry and restore epoch invalidate access. Fragment POST, clean URL, scoped 15-minute session, masked contact and current recorded tracking. No public lookup. No-script manual entry and single-piece checkout allow only a same-origin form referrer on a clean page to retain exact Origin validation. No credential in query or referrer. Private headers on success, redirects and errors.
- Local pinned MariaDB migration 011 up/down/up, pending suite 13 tests / 171 assertions, guest suite 5 / 444, stateless regression 2 / 82, Pint, PHPStan, typecheck, build, staged review and Gitleaks. Included peer revocation between commit and delivery, expired and rotated sessions, switch-off replay, stale prices, forged origin/proof/CSRF and spoofed forwarded IP limits. Two old checkout-404 expectations updated for private closed checkout and Studio isolation.
- Chromium over loopback HTTP and real SQL at 320, 390, 430, 667×375, 768 and 1440 px. Checked quick/full product, stock limits, edit/remove, favourites, reload, Back/focus, chart, reduced motion, Save-Data and playback, dropped committed response, cross-browser status, no-script redemption and changed delivery agreement. Two intended pending orders after the first browser run, no reservation. Local rate limit also stopped a timing batch as expected after browser traffic. After the window reset, 20 serial native loopback samples gave p95 TTFB 215 ms home, 337 ms quote and 397 ms submission. Across all local browser and timing runs 41 unique pending orders, zero reservations. No test markers or credentials detected in local server logs.
- Final opening estimate 377,319 bytes non-video, 6,386 bytes compressed JS, CLS below 0.008. Cold LCP 4,780 ms on Windows mount and 4,488 ms native exceeded target. Three warm lab observations 1,408 / 792 / 576 ms with static asset memoization. No field, INP, carrier or capacity claim. Private evidence under local-only/p3d and local-only/p3d-review.zip, seven captures with credentials and references masked, ZIP SHA-256 1dc5ebbe882d6ea3b25be91bfc4bfaa54609b62effb6e0ca33b6814d1615779d. No private media in Git.
- [Initial hosted run](https://github.com/erajt571/inverno-website/actions/runs/49218004494) hit the existing migration 010 downgrade guard after guest tests populated order history. Kept the refusal unchanged. The pinned runner now executes the empty-history group first, followed by the complementary suite with identical strict flags. Local empty-history preflight passed 1 / 9, remaining inventory and storefront tests passed 13 / 554. The follow-up changes only test organization, with no change to browser or runtime code.
- [Final hosted run 49218645899 / job 151414878541](https://github.com/erajt571/inverno-website/actions/runs/49218645899/job/151414878541) verified the exact final head and base. MariaDB up/down/up, 1 test / 9 assertions plus 99 / 3,609, total 100 / 3,618 passed. Pint, PHPStan, type checking, locked build, dependency audits, Chrome Studio virtual passkey at 390×844, Gitleaks and both negative controls passed (synthetic credential exit 42, failing assertion exit 1).

Stop for independent ChatGPT review. All 58 decisions retained. Synthetic tests only, test servers stopped. No new dependency, P3E Studio UI, P4, real data import, spending, production activation, deployment or merge. Outstanding gates include cold performance, physical iPhone and Instagram, actual host/load and field evidence, C06–08, key custody, restore rehearsal and expiry policy, rights, AUD-01, confirmed stock, zones, legal and commercial terms, and prior staging and launch gates.

Planning snapshot: 5d9ebe0950147c3e249445934cb01dba72fb27de

## 2026-12-14 — P3E Studio integration pushed · consolidated P3 exit review requested

Explicit P3E-only authorization and same-session resumption. No scope change in the two later planning entries. Read the seven-file snapshot at 5607b80c526ff196032ca13a15e556fa1716c68d and reconciled at 9ec531468d144a2122190a0c8f422d5497784a14. Blobs at the latter revision, in protocol / planning / development / Studio / architecture / audit / baseline order

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    10257623242d8c83c3cafb4f925985aac0101f39
    c89842e063a8262af2a2281563161de6d591010b
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    be3df407cce095b0d6de55522619feda55305eaa

[Draft PR #8](https://github.com/erajt571/inverno-website/pull/8) remains open on codex/p3-core-commerce, base main 4cb11eb17aa24df7056a7d983e3963946a3e3870. [P3E changes](https://github.com/erajt571/inverno-website/compare/89e03f1a1768f3e1d9dbb3746fc90779e54d7fbe...ed449462ced001cd628a8d50f499d2f4c8c713af) from the reviewed P3D head. Final head ed449462ced001cd628a8d50f499d2f4c8c713af. [Reproduction and review guide](https://github.com/erajt571/inverno-website/blob/ed449462ced001cd628a8d50f499d2f4c8c713af/docs/p3e-review.md).

- Integrated Studio navigation, real queues, filtered lists and private POST search by keyed exact name or word, normalized mobile and reference. Bounded contact reads. Both Instagram paths use the same quote and transaction services. Agreement comparison, reservation changes, repack, cancellation, packing checks, manual booking copy, actual dispatch, tracking history and per-order batch outcomes. Stock counts and blocked commitments link to affected orders and catalogue. No technical pool entry or inferred physical independence.
- Migration 012 adds keyed name search, receipt bag revision and immutable link events. Fresh passkey and verified contact for disclosure and replacement, separate revocation, transactional owner and credential checks, no bearer in ordinary summaries or creation results. Explicit readiness versus final validation. Exact retries after dropped responses and separate one-day browser proof. An old receipt cannot clear a different marked bag. Existing checkout activation gate retained.
- Targeted SQL/HTTP and local virtual-passkey Chromium checks with synthetic fixtures at 320/390/430/1440. Dropped checkout and Studio responses, second-tab receipt, unrelated bag preservation, customer status and tracking correction, link reveal/rotate/revoke, pending cancellation, direct confirmation, edit/repack, shortage introduced between batch preview and save, successful row preserved and blocked row retried after restock, tracked and verified-exception handover. Accumulated browser fixtures across runs ended with 5 dispatched, 1 cancelled, 5 parcels, 0 reservations and BDT 6,800 parcel COD, no collection inferred. No test contact or bearer markers found in local application/router log checks. Fixed rate-limit collision and same-page replacement-link redemption during verification.
- [First run](https://github.com/erajt571/inverno-website/actions/runs/49259384089) caught three Vue expressions split by formatting after the browser exercises. The follow-up named the handlers. Local production build, type check, targeted PHPStan, Pint, staged Gitleaks and final browser checks of item removal, private access clearing and list return/search privacy passed. [Final pinned run](https://github.com/erajt571/inverno-website/actions/runs/49260101002/job/151551653491) at exact head and base — 105 tests and 4,129 assertions passed (1 / 9 migration preflight and 104 / 4,120 remaining). Includes migration up/down/up, strict SQL and HTTP tests, catalogue regression, dependency audits, build, Chrome virtual passkey, secret detection and both negative controls.
- Consolidated private package returned locally to the owner as Inverno-P3-private.zip, SHA-256 1e875952bdc03f7216b140c32be58fc0d295eb5453552dd5b9cb5043e6c2efb1. All seven original P3D captures verified unchanged plus 12 masked P3E views, offline gallery, image checksums and functional evidence. Private media and test material outside Git. No unpushed implementation changes.

Stop for ChatGPT consolidated P3 visual, workflow and integrity review. Later independent audit proposed, not performed. All 58 decisions and Edition II retained. No P4, merge, deployment, live commerce, real data import or purchases. Preserve P4 scope, C06–08, trigger/grant and partial DDL safeguards, restore and key custody, privacy/retention and upstream logging, physical Apple/Instagram, host/load and cold LCP, AUD-01, product rights, actual zones/terms, legal review, stock and cutover gates.

Planning snapshot: 9ec531468d144a2122190a0c8f422d5497784a14

## 2026-12-14 — P3F integrated commerce exit corrections · independent review requested

Explicit P3F authorization on existing [draft PR #8](https://github.com/erajt571/inverno-website/pull/8). Reviewed start ed449462ced001cd628a8d50f499d2f4c8c713af, [corrective commit](https://github.com/erajt571/inverno-website/commit/ba8f5a7b1d3fdaa9154572e34c237c10489420b4) ba8f5a7b1d3fdaa9154572e34c237c10489420b4 on codex/p3-core-commerce. Base main 4cb11eb17aa24df7056a7d983e3963946a3e3870. [Review and recovery guide](https://github.com/erajt571/inverno-website/blob/ba8f5a7b1d3fdaa9154572e34c237c10489420b4/docs/p3f-review.md). Read and rechecked all seven at f3f6dab95f01a1fe11c721a2f22da447b80a8bd7. Blob IDs in protocol, planning, development, Studio, architecture, integrated audit and baseline order

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    f155c1ef1eb9648c035c35049cbdc7ed715b31cf
    bf5e6ec4223bf46f6c4f429fa1ab624201b81f14
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    be3df407cce095b0d6de55522619feda55305eaa

- Reproduced with synthetic fixtures before correction. A dropped committed Studio direct response followed by 429 unlocked resubmission, producing two confirmed orders. An ambiguous batch row fell back to stale preview. The guest form also unlocked after loss and throttle, with second-tab receipt recovery and no duplicate guest order observed. Expired auth variants initially source-derived. Confirmed stale policy-only agreement acceptance, missing current duplicate warning, cancellation display and fictitious One size. Wrong-key 012 left partial DDL. Direct SQL changed edition price and SKU combination inside a rolled-back probe. These are database integrity findings without a demonstrated application bypass.
- Studio preserves exact requests through uncertain results, passkey reauthentication and per-row replay. Guest preflight keeps the original proof, with a final five-minute recovery window inside the existing day and explicit next order. No persisted contacts or retry payloads. Only matching bag revisions clear. Historical receipt, current amended status, no-charge cancellation, coherent delivery terms, live pending duplicate checks and actual optional dimensions. Public stock visibility unchanged pending owner decision.
- Migration 012 checks sealed contacts and index key before DDL, freezes indexing, verifies schema and triggers and resumes backfill. 013 guards editions, media membership and stable SKU identity. Preserved legitimate drafts, publication, retirement, dispatch, historical amounts and downgrade guards. Failed copy decryption returns private recovery guidance. No key rotation. Local first full run exposed five catalogue fixture deletes blocked by the new guards. Transactional fixture isolation fixed all five. No guards disabled.
- Clean local strict MariaDB 11.4.14 cycle and 116 tests / 4,465 assertions (1 / 9, 1 / 14, 114 / 4,442), PHP 8.4.28 with GD, Pint, PHPStan, types and build passed. Eight isolated temporary mutations each failed its targeted test with exit 1, M02, M09, M22, M24, M34, M37, M41 and M43. A second SQL connection independently proved reservation lock exclusion and post-release access. No broad rerun.
- Local Chromium at 320, 390 and 1440 with a virtual passkey. Tested loss, service failure, throttle, authentication and cookie loss, restart, second tab and unrelated newer bag, partial batch, amended status and cancellation, all four dimension shapes plus explicit One size, no-script expiry, focus, storage and headers. Final browser segment left two packed orders with two reservations, two cancelled orders, no parcels, no payment events. No test contact or bearer markers detected in local router logs. Private archive Inverno-P3F-private.zip, eight masked captures and offline gallery, verified SHA-256 63677236561b0596e22d1769ccd1bc0f678f58a6f13a9697cde3ccf71522d6ae. No private media in Git.
- [Pinned CI 49300576505 / job 151691490856](https://github.com/erajt571/inverno-website/actions/runs/49300576505/job/151691490856) passed on the exact PR head and base. Verified the checkout and job log, 116 tests / 4,465 assertions with GD, MariaDB up/down/up through 013, platform and dependency audits, Pint, PHPStan, types, locked build, Chrome virtual passkey at 390×844, Gitleaks and both negative controls (42 and 1).

Stop for independent review. All 58 decisions, Edition II and full P4 scope retained, including non-owner writer races before automation. Maintain staging and launch holds for versioned derived indexes, key custody, reindex and guest reissue, restore rehearsal, C06–08, qualified host and grants, proxy and CGNAT budgets, logs and retention, cold LCP and load, physical iPhone and Instagram, zone coverage, AUD-01, stock, rights, terms, legal, channels and cutover. Test services stopped. No unpushed implementation, merge, P4 start, deployment, live checkout, real data import, purchases or new dependencies.

Planning snapshot: f3f6dab95f01a1fe11c721a2f22da447b80a8bd7

## 2026-12-14 — Final P3 stock privacy correction

[Owner-approved stock privacy correction](https://github.com/erajt571/inverno-website/commit/d41ba3e0c69f3601c2fbb5ae924e80f8dc0a5444) on draft PR #8 supersedes the earlier visibility hold. Product HTML and bag JSON expose availability only. Customer quantities, exact Studio inventory and server validation remain intact. [Pinned CI](https://github.com/erajt571/inverno-website/actions/runs/49303740726/job/151702555014) passed once, 117 tests / 4,528 assertions. Awaiting merge approval.

Head d41ba3e0c69f3601c2fbb5ae924e80f8dc0a5444 from ba8f5a7b1d3fdaa9154572e34c237c10489420b4. Focused MariaDB/HTTP 3 tests / 291 assertions, targeted PHPStan and typecheck passed. Low, high, zero and unconfirmed stock covered. Chromium selected seven units via product and bag. Native checkout accepted 37 and rejected 38 without returning stock. Over-quantity feedback now comes at quote or submission. Repeated requests may still allow inference. No new limits, dependencies, schema changes, merge, deployment or P4. Synthetic services stopped.

Seven blobs at efabf3169995bab87e432af1c5f86939cdb95e16 in protocol, planning, development, Studio, architecture, audit and baseline order

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    2fbc3af55dc7c5cf6d0173f5cf30eefd38639f2d
    bb1fb2c0ad3fe54762bf9dbc13ceb2feb75b2ca4
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    be3df407cce095b0d6de55522619feda55305eaa

Planning snapshot: efabf3169995bab87e432af1c5f86939cdb95e16

## 2026-12-14 — P3 closed · approved merge of #8

Read all seven at d86c51c00221fd5ef124965701348f5d13f9f106 and rechecked unchanged immediately before merge. Protocol, planning, development, Studio, architecture, audit and baseline blobs respectively

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    7f7758fdae5d7702b73b81c71690b88172539f2f
    e71c302d79ed0f43257877504c318145b74b9550
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    be3df407cce095b0d6de55522619feda55305eaa

Owner approved closure. Verified [PR #8](https://github.com/erajt571/inverno-website/pull/8) and unchanged successful [CI 49303740726](https://github.com/erajt571/inverno-website/actions/runs/49303740726/job/151702555014), attempt 1, 117 tests / 4,528 assertions. Marked ready and merged with the exact expected head. GitHub confirmed merged and closed. [Main merge](https://github.com/erajt571/inverno-website/commit/9cac7cdb529b033b77dfae83b3826c97b6d901c9) 9cac7cdb529b033b77dfae83b3826c97b6d901c9 has parents 4cb11eb17aa24df7056a7d983e3963946a3e3870 and d41ba3e0c69f3601c2fbb5ae924e80f8dc0a5444 in that order. Main and approved head share tree 2127dbedaeba521a3de03867828c27f4d1a60dd3. Local main fast-forwarded cleanly. Foundation runs on pull requests only. No separate main run or merge-commit checks. No suite rerun, implementation, P4 or deployment. All staging and launch gates remain open.

Planning snapshot: d86c51c00221fd5ef124965701348f5d13f9f106

## 2026-12-14 20:45 +06:00 — P4A financial foundation and payment operations · independent review requested

Read all seven at 3e31375355bdd82a00ba4d04da944af1545acf60. Baseline v1.2.2 and latest P4A-only authorization reconciled with P3 closure, all 58 S13 mappings and D1–D3. Protocol, planning, development, Studio, architecture, audit and baseline blobs in order

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    f3ce1babea91c255dd9cf84e9cce0701b8d96886
    6d9f96dd004ab1b77e38cf59b8c2af8ebd836e4b
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    e934e815e8b5e2c375f1de3d63c57de8159ee419

Verified main 9cac7cdb529b033b77dfae83b3826c97b6d901c9. Pushed [53fa2592e78f97a501efc5406e5a24c3302fb649](https://github.com/erajt571/inverno-website/commit/53fa2592e78f97a501efc5406e5a24c3302fb649) on codex/p4-business-operations. [Draft PR #10](https://github.com/erajt571/inverno-website/pull/10) remains open. [Review guide](https://github.com/erajt571/inverno-website/blob/53fa2592e78f97a501efc5406e5a24c3302fb649/docs/p4a-review.md).

- Immutable revision terms, verified direct receipts, refund and correction history, exact poisha, receipt slices and original parcel COD. Separate payment version, stale preview and handover checks. Agreement is required for fractional collection/refund. Free cancellation opens immediate manual refund work. Studio shows payments, corrections and oldest due refunds. Private status displays only customer amounts alongside existing safe order details.
- Pinned stack. Tested synthetic P3 upgrade, empty migration cycle and isolated inventory, Studio and finance upgrade groups (1/9, 1/14, 1/16). Missing guards and partial backfill resume, conflicting definitions and destructive downgrade refused. Original revisions, seals, parcels, stock and operations preserved. Final focused SQL/HTTP run passed 15 tests / 527 assertions including competing payment, edit, cancellation and dispatch, allocation bounds, recovery, rollback, guest privacy and existing no-payment paths. Pint, PHPStan, typecheck, build and staged Gitleaks passed.
- Mobile Chromium loopback 390/320 CSS px passed exact amount validation, lost response plus 429 and identical retry, correction, cancellation, refund queue, partial and complete transfers recorded, estimated order and exact 979.99 COD handover. Masked evidence kept local. Browser harness used installed Windows Node with the pinned container application and MariaDB. No physical device claim.
- One [hosted Foundation checkpoint](https://github.com/erajt571/inverno-website/actions/runs/49312179310/job/151732398351) passed. Checkout 0eb6fb63e5b5dd1af7c4e5a840fefbcafd815aac has the exact base and head as parents and the head tree 6229b4c3b6392cb2c5dda15323b684e8e3e592d7. 128 tests / 4,870 assertions including all three migration groups. Secret scan, negative controls, dependency audits, static checks, build and Chrome virtual passkey session passed. Rechecked live context unchanged before reporting.

Tradeoffs and next step. Estimate balances await fee agreement or cancellation. Correct direct entries before handover. Later outcomes, courier collections, cases, settlement and promotions remain outside P4A. No automatic transfer, live bKash instructions, REDX integration, real imports, deployment, spending or merge. All staging and launch gates remain, including physical devices, channel precision, restore and keys, host/grants, proxy, C06–08, non-owner concurrency, legal/rights, performance, inventory/AUD-01, zones and cutover. No unpushed or uncommitted implementation. Stop for independent ChatGPT review. No authorization for P4B–G.

Planning snapshot: 3e31375355bdd82a00ba4d04da944af1545acf60

## 2026-12-15 01:03 +06:00 — P4B1 delivery outcomes and financial reconciliation · independent review requested

Implementation consumed all seven at 33908165423495807cb4372b27dc87a01d0dbdd3. Reconciled P4A independent review and P4B1-only authorization with baseline v1.2.2, all 58 selections and D1–D3. After interruption, re-read all seven at 9d381cd009cc0f02a012371df64fda20a5b61cdd. Only planning changed to d595982ef20e6e969295334e228d6120311e5a30. Independent acceptance and explicit B2 authorization reconciled. Original protocol, planning, development, Studio, architecture, audit and baseline blobs respectively

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    3388a3a76673a3fc54a3f40aa1ea2aaf6e770415
    9579212b49c001c64dafaedd67f4e045ff1ce5d2
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    e934e815e8b5e2c375f1de3d63c57de8159ee419

Verified draft #10, local and remote P4A head 53fa2592e78f97a501efc5406e5a24c3302fb649 and main 9cac7cdb529b033b77dfae83b3826c97b6d901c9. Pushed [2039447948759b5a18d781a74295cff8ad85eaa2](https://github.com/erajt571/inverno-website/commit/2039447948759b5a18d781a74295cff8ad85eaa2) on codex/p4-business-operations, same [draft PR #10](https://github.com/erajt571/inverno-website/pull/10). [Review guide](https://github.com/erajt571/inverno-website/blob/2039447948759b5a18d781a74295cff8ad85eaa2/docs/p4b1-review.md).

- Froze P3 backfill inside migration 014 first and verified against P4A. Additive 015 links immutable parcel reports to financial events, preserving unique operations and parcel COD. Separate saves for outcome and gross permit either order and preserve unknown versus verified zero. Per-line acceptance, returns and missing quantities, explicit changed terms, active advance reassignment, bounded linked corrections, verified late direct payments, receipt-backed manual refunds, Studio tasks and customer-safe current status. No sellable increase.
- Pinned local PHP, Node build and MariaDB. Empty cycle and isolated inventory, Studio and populated P3/P4A financial upgrade groups passed (1/9, 1/14, 1/23). Checked partial DDL, wrong schema and guards, destructive downgrade refusal and prior history. Final focused 22 tests / 673 assertions passed including full COD with and without advance, 3 × 400 keep 2 plus 80 and 880 verified, refusal, excess advance, exact residual, unknown, zero and mismatches, peer races, rollback, source guards, replay, privacy and P4A regressions. Pint, PHPStan, typecheck, build and staged Gitleaks passed.
- Loopback mobile Chromium 390/320 CSS px using Windows Node driver passed default full selection, partial split, lost responses, 429 and identical retries, unknown to zero to corrected gross, one-poisha refund and persistent return task. Masked local evidence only. No physical iPhone or Instagram certification.
- [Hosted CI](https://github.com/erajt571/inverno-website/actions/runs/49318665119/job/151755528403) passed 136 tests / 5,120 assertions at abcf302f6d748a7f2d613203937641b146d92e01 with exact base and B1 head. Verified checkout, job logs, static/build, secret scan and Chrome results. No rerun on resumption.

Limitations. Original parcel and gross v1 allocations only. Gross reports are successive totals, never sum them. Settlement must use the active chain and correction slices. Returning and unresolved units stay visible for later inspection. No case management, restock, replacement, settlement, promotion, automation, real imports, spending, activation, deployment or merge. All staging and launch gates retained including device, channel precision, rights/legal, C06–08, keys and restore, hosting, concurrency, proxy, performance, stock/AUD-01 and cutover. No uncommitted or unpushed implementation. Clean local and remote B1 checkpoint verified. Completing the interrupted synchronization before authorized P4B2 only.

Planning snapshot: 9d381cd009cc0f02a012371df64fda20a5b61cdd

## 2026-12-15 01:34 +06:00 — P4B2 returns, exchanges and replacement fulfilment · independent review requested

Read all seven at 9d381cd009cc0f02a012371df64fda20a5b61cdd. Verified the clean B1 dependency, existing hosted success and [completed its missing report](https://github.com/erajt571/inverno-website/commit/2c96f0b25a643d93e9e30ba66252ef48c6d979bf) without a B1 rerun. Only development changed from 9579212b49c001c64dafaedd67f4e045ff1ce5d2. Reconciled the independent review and explicit P4B2 authorization with v1.2.2, S06, 58 selections and D1–D3. Later preparation remains proposals. Rechecked 2c96f0b25a643d93e9e30ba66252ef48c6d979bf. Protocol, planning, development, Studio, architecture, audit and baseline blobs respectively

    d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57
    d595982ef20e6e969295334e228d6120311e5a30
    3e38c792b195b07f4d73a7555c9b60d5ec818ad8
    f400979ad796b54c13e8ec0f8e1c8287a94880ae
    bc8774c5666a9941868aa41fe2aff02681874557
    4bbd80c440ee56e067ceb629852cd9e9e5b86050
    e934e815e8b5e2c375f1de3d63c57de8159ee419

Pushed [86b30acd18a36abb3f94e326894908a5272d8fea](https://github.com/erajt571/inverno-website/commit/86b30acd18a36abb3f94e326894908a5272d8fea) directly following 2039447948759b5a18d781a74295cff8ad85eaa2 on codex/p4-business-operations, [draft PR #10](https://github.com/erajt571/inverno-website/pull/10). [Review guide](https://github.com/erajt571/inverno-website/blob/86b30acd18a36abb3f94e326894908a5272d8fea/docs/p4b2-review.md).

- Linked request, review, decline, approval, release, cancellation and resolution. Original rejected units remain distinct from later returns. Recorded receipt, inspection, disposition and once-only sellable restock. Approval reserves replacement stock. Packing checks shortages. Handover consumes stock and seals the replacement line, tracking and COD. Independent outcome and verified gross history per shipment.
- Migration 016 extends the existing source guards, retains the original parcel and adds replacement holds and immutable task snapshots. One financial stream with version 3 allocation slices. No repeat use of advances. BDT 1,280 paid less 1,200 returned plus 1,000 replacement and 80 agreed additional charge gives total 1,160 and refund 120. Advisory 72-hour review with rights exceptions, fault-based fees, discretionary refusal recovery, 48-hour deadlines after inspection and approval, immediate free prepaid cancellation unchanged. Studio queues and private status updated.
- Synthetic pinned PHP 8.4.28, MariaDB 11.4.14 and Node 24.24. Empty migration cycle and isolated upgrade groups passed (inventory 9, Studio 14, finance 28 assertions), including populated P3/P4A/B1, partial DDL and immutable history. Focused SQL/HTTP group passed 13 tests / 250 assertions including eligibility and inspection races, atomic rollback, replay, charge and timing exceptions, shortage, multiple parcels, correction barriers, fractional refunds and private status. Fixed the historical test rollback order and paginated the shortage assertion for a populated queue. Pint, PHPStan, typecheck, build and staged Gitleaks passed.
- Loopback mobile Chromium at 390/320 CSS px with Windows Node driver passed exchange, lost inspection response, throttled retry, handover, collection, defect and partial refund with one poisha remaining then paid. Masked evidence local only.
- [Hosted checkpoint](https://github.com/erajt571/inverno-website/actions/runs/49373500394/job/151952399398) passed 148 tests / 5,301 assertions (145 / 5,250 plus 3 upgrade tests / 51), locked build, static checks, secret scan, negative controls and Chrome virtual passkey session. Verified PR test checkout c62dc5d58d65c926082d1278102cbaf6ff23b318 has parents 9cac7cdb529b033b77dfae83b3826c97b6d901c9 and 86b30acd18a36abb3f94e326894908a5272d8fea and the same tree as the head.

Limits for review. Use separate cases for different source groups or replacement SKUs. Original outcome and existing gross corrections are blocked with dependent cases. Check courier bookings manually after changes. Future settlement must follow each active gross chain. No uncommitted or unpushed implementation. Stopped for independent ChatGPT review. No P4C–G, bank settlement, promotion work, automated transfers, external integrations, real imports, activation, spending, deployment or merge. Edition II, budget and all staging and launch gates retained including legal, physical device, channel precision, host, restore, proxy, concurrency, performance, C06–08, actual stock/AUD-01 and cutover.

Planning snapshot: 2c96f0b25a643d93e9e30ba66252ef48c6d979bf

## 2026-12-15 — P4C verified backend checkpoint, Studio work in progress

- Resumed in place from P4B2 86b30ac on codex/p4-business-operations, draft PR #10. Pushed ceb953d3c45107877f70e0cbe15544ce82885e5b. Reconciled the interruption note with initial context 4d2516863eb9c3961099ee4c29c4a68c2f227e63. P4C scope unchanged.
- Added migration 017, shipment projections from Delivery, CaseBook and Ledger, owner-only bank batches, cost linking, allocation, review queue, explicit corrections and unresolved evidence. Bank entries stay separate from customer and stock events.
- Local pinned synthetic SQL/HTTP passed 8 tests / 161 assertions including original and two replacement parcels, concurrent allocation, corrections, blocked refund, retries and rollback. Finance upgrade passed 1 / 31 after fixing historical replay source selection. Earlier focused regressions 4 / 53 overlap the race check. Targeted Pint, PHPStan and staged Gitleaks passed. Hosted CI reserved for final head.
- Unpushed Studio settlement view, navigation, error guidance and browser scenario remain in this checkout. Local typecheck and build passed. Loopback fixture prepared, mobile workflow still pending, then final review guide, exact-head CI and synchronization. No merge, activation, deployment or P4D authorization. Accepted replacement subsequent return remains a P4 exit item.

Planning snapshot: dce641dce7bfa23568d356806186e1791efef723

## 2026-12-15 — P4C Studio checkpoint, hosted browser failure under investigation

- Draft PR #10 at 5177e69315c05ddb1ac84ae6ebeda0faacb40cdf. Studio, mobile scenario, guide and explicit allocation safeguard pushed. Local focused additional regression 1 / 11 passed. Loopback Chromium 390/320 passed deposit, loss then 429 and identical retry, estimated charges, verified fee, gross correction reopening, unmatched deposit, prior evidence and partial rematch leaving BDT 1,047.98.
- Run 49431520412 job 152157601057 checked merge ec9ff14 of that head and base 9cac7cd. Secrets, locked build, static and SQL passed 157 tests / 5,476 assertions. Overall run failed when hosted Chrome used a fresh test key and Home returned 500 after login. Reproduced a decrypt exception on the REDX count with a different isolated fixture key. Fix pending to keep references out of counting while preserving duplicate and confidentiality safeguards. Do not treat this head as green. P4C only.

Planning snapshot: cd50313e0530ea464d01c64c0159e55141360652

## 2026-12-15 — P4C manual REDX reconciliation complete for independent review

- Draft PR #10 updated and verified on codex/p4-business-operations at 4f033e01dbffe30d475f9fab31a3d70cf72f5cee, after P4B2 86b30ac, backend ceb953d and Studio 5177e69. See docs/p4c-review.md. Clean local and remote heads match. No unpushed implementation.
- Final hosted run 49432308996 job 152160294752 succeeded. Verified checkout 5b45eb0a5b03d01521759fccd5e0444716b7adbc with parents 9cac7cdb529b033b77dfae83b3826c97b6d901c9 and the exact PR head. Upgrade groups 1/9 + 1/14 + 1/31, main 155/5429, total 158 tests / 5,483 assertions. Secret detection, locked build, dependency checks, Pint, PHPStan, typecheck and virtual passkey Chrome passed. The earlier Chrome failure is resolved. Home counts no longer decrypt references. Locked writes still reject prior reference reuse. Local separate-key regression 1/7 and browser session passed.
- Pinned local evidence in the two preceding entries includes focused SQL/HTTP, upgrade, loss/retry and 390/320 Chromium. BDT 3,000 selected vs 2,700 bank leaves 300 unexplained. An acknowledged estimate leaves coverage open. A documented matching pool settles once. Source increments, independent replacement chains, partial payouts, failed/return cost links, signed adjustments, seven-day review, stale epoch, atomic rollback, concurrency, dependent cases and blocked corrections covered. Bank receipts stay outside customer balances and stock. Reopened pooled allocations require explicit rematching. Actual transfers stay recorded.
- Verify manual deposits without unique references against existing entries. Queue and journal reads need volume qualification. Remaining P4 exit items include subsequent returns of accepted replacements and resolved-case corrections beyond bounded reviewed gross evidence. Physical device, legal, channel, inventory, hosting, restore and launch gates remain. No real data, spend, integrations, activation, deployment or merge. Stop for independent ChatGPT review before P4D.

Planning snapshot: b18711247138a1dc2cd84f60e004d2206f69b17f

## 2026-12-15 — P4D pricing foundation, checkpoint 1 of 3

- Draft PR #10, codex/p4-business-operations from accepted 4f033e01dbffe30d475f9fab31a3d70cf72f5cee to pushed a62a0b2196fc8c288bffbca5c068647e90aea73b. Clean. Consumed protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 10161d3e7d90f410197c71b0d701f36169c6a90e, development 2c21b4534a7e17e1710c886fbe581b6436310f58, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline v1.2.2 e934e815e8b5e2c375f1de3d63c57de8159ee419. P4D authorization c2f83b3 remains operative.
- Pure readonly bdt-net-v2 evaluator. Whole-taka largest remainder by SKU, edition and ordinal, bounded integer divmod, independent best offer for each fee estimate, Dhaka boundaries, private coupon digest. Pinned PHP 8.4.28 / MariaDB 11.4 NetPriceTest 4 tests / 31 assertions passed, scoped PHPStan and Pint clean. Historical path unchanged. No promotion entry points enabled.
- Next checkpoint covers persisted seals, upgrades and replay, D2, financial integration and SQL/HTTP checks. UI, mobile and hosted Foundation still outstanding. Intermediate CI skipped intentionally. Both P4 exit gaps, all staging and launch gates retained. No activation, merge or deployment.
- Initial revision 91b4f8e956ac3de69a926228be3260a66daba584. Reconciled intervening planning 9f3f56aa6629594a44bd09aa5c524cba75aeadaa for publication. AG-01–03 remain separate after independent P4D acceptance.

Planning snapshot: 830b305039aa1c921a1c1a8d3a61ebdfdf5e9aab

## 2026-12-15 — P4D transactions and financial integration, checkpoint 2 of 3

- Codex, draft PR #10, clean push f3dbd31ab625cb8a5eb06418cdeb75ebab6d26ec after a62a0b2. Reconciled 0dcc248 then afcaac8, planning 065cded9cdd06ec93ec52a91d3fbce88276c773e and development 45b6501c8e10c6baf745827f60c7da64b910e909. Other five blobs unchanged from checkpoint 1. Adaptive assignment notes leave P4D with Codex. Account quotas unavailable here.
- Migration 018, immutable rule history, versioned net JSON in immutable revisions, additional seal and financial guard, canonical replay and signed agreements. D2 derives slots from current confirmed/packed/dispatched revisions under existing singleton owner lock. Cancellation and affected changes share the stock transaction. Gross-v1 kept for undiscounted orders without coupons. Partial acceptance consumes first ordinals. Case claims preserve ranges across cancellation, approval requires original net treatment. Bank and customer flows stay separate.
- Pinned local focused SQL/HTTP 52 tests / 990 assertions passed including pricing, pending, workflow, finance, nonuniform returns, slot race, rollback, estimate, expiry, zero COD, advances, fractional refunds, REDX, coupon privacy, Studio epoch and retry. Earlier isolated migration groups 1/9, 1/14, 1/33 passed after updating test downgrade sequencing for 018. Scoped Pint 27 files and PHPStan passed. Gitleaks clean. Intermediate CI skipped.
- Pending Studio creator and financial display, Edition II bag and checkout presentation, mobile, review guide and final exact-head hosted CI. Capacity projection and replay volume need qualification. Both mandatory P4 exit gaps remain, including subsequent returns of accepted replacements and remaining resolved-case receipt/refund corrections. No live offer, deployment or merge.

Planning snapshot: afcaac89a2117929845f97d596c3349aefcb2a4b

## 2026-12-15 — P4D checkpoint 3 of 3, ready for independent ChatGPT review

- Codex implementation on codex/p4-business-operations, open draft PR #10. Accepted P4C 4f033e01dbffe30d475f9fab31a3d70cf72f5cee → calculator a62a0b2196fc8c288bffbca5c068647e90aea73b → transaction and ledger f3dbd31ab625cb8a5eb06418cdeb75ebab6d26ec → final 654376978a71a2c50e48b93301a26c6dfe05ee4f. Clean, local/remote/PR match. No unpushed work. See docs/p4d-review.md. Consumed aeac86d854686aabcabb17fc49b30ae5e97bf4b5, development 5d9fd997e5c9e22ce61d9101f77e30b97ae35a8d, planning 065cded9cdd06ec93ec52a91d3fbce88276c773e, remaining blobs unchanged from checkpoint 1. No account quota telemetry available.
- Foundation 49470214459 job 152288380427 passed first final run. Verified PR checkout d5619637c362dcdb6812d41ead3d7fe0bbde84f2 with exact parents 9cac7cdb529b033b77dfae83b3826c97b6d901c9 and 654376978a71a2c50e48b93301a26c6dfe05ee4f. Isolated upgrade groups 1/9 + 1/14 + 1/33 and main 167/5722 = 170 tests / 5778 assertions. History secret detection, locked build and dependency checks, Pint 135 files, PHPStan, typecheck and Chrome virtual passkey enrol/login/logout passed.
- Local focused HTTP 19/1700, negative pricing seal, blank coupon and slot checks 4/217, affected amendment/estimate/coupon follow-up 3/91 passed. Corrected empty-coupon normalization exposed in Chromium. Final loopback Chromium 390 and 320 passed guarded draft preview, unavailable quantity, lost publication response and identical retry, bag savings, coupon feedback, pause/stale quote/renewed agreement, checkout retry, original receipt and private status, Instagram create-confirm, pending cap conflict. Synthetic BDT 1000 with 15% plus 80 delivery yields 930 on both channels. Confirmed orders alone held stock in fixture. No private captures committed.
- P4D only. No actual commercial activation, live data, deployment, merge, procurement or new dependencies. Qualification still required for campaign count and ledger reads, lock contention, real-device, legal, precision, inventory, recovery, hosting, staging and launch. Both mandatory P4 exit gaps remain open: subsequent eligible returns of accepted replacements and safe resolved-case receipt/refund corrections outside current reviewed gross corrections. Advanced offers and D3 override reserved for P4E. Stop for independent ChatGPT review. AG-01–03 handoff stays gated on independent P4D acceptance.

Planning snapshot: aeac86d854686aabcabb17fc49b30ae5e97bf4b5

## 2026-12-15 12:08 +06:00 — AG-01–03 Edition II mobile regression corrections · ready for independent ChatGPT review

- Antigravity implementation (Gemini 4 Neon, High reasoning; account quota telemetry not observable) on `codex/p4-business-operations`, open [draft PR #10](https://github.com/erajt571/inverno-website/pull/10), base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`. Verified dependency P4D head `654376978a71a2c50e48b93301a26c6dfe05ee4f` → fixes and guard `de89f0947f65a477e6183a0bb45a8defccb01397` → CI YAML block scalar `081b5222f382a28c0e6029d076f051a6148da306` → CI guard slot detection `d53b5655e229e82c517b410f2fe31b03a844298c` → final head `6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7`. Consumed and rechecked unchanged all seven live context documents at `38dd908116306e63f99a5c87aa1797c327de1798` (blobs `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `5d81d2679cc4c439ecbd9a68e30c8adf0cc343f4`, `fa9a50e831f5bf92693f34471ab12b0eec8a9143`, `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `bc8774c5666a9941868aa41fe2aff02681874557`, `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `e934e815e8b5e2c375f1de3d63c57de8159ee419`). Clean local and remote state; no unpushed work.
- Root causes reproduced fail-before on built P4D head `654376978a71a2c50e48b93301a26c6dfe05ee4f` and corrected:
  - AG-01: Vite emitted `public-*.css` (`company.css`) before the shared `shopping-*.css` chunk (`edition.css`, `shop.css`, `shopping.css`), so unconditional desktop `.company`/`.companyFrames` rules in `edition.css` overrode mobile `company.css` (390×844@3 rendered 3-column grid with frame widths 124/51/81 px and `span` `block`; 320×640@2 gave 98/39/65 px; 667×375@2 landscape collapsed all three images to 0×0 px). Moved desktop `.company`/`.companyFrames` rules out of `edition.css` into `company.css` under `@media not all and (max-width: 720px)`, mutually exclusive with `@media (max-width: 720px)`. Restored mobile full-bleed sequence, captions (`01`/`02`/`03` flex with hairline rule), burgundy gradient transitions, crops (`50% 9%`/`66%`/`58%`) and reversible scroll motion, while keeping desktop 768 (`[294,300], [226,255], [163,180]`) and 1440 (`[551,562], [424,461], [305,302]`) exact.
  - AG-02: Closing `#explore` via `#hideMenu` (`#top`) or `Escape` (`location.hash = 'top'`) jumped `scrollY` 1200 → 0, clobbered prior `#pieces` hash with `#top`, pushed `#top` so Back reopened `#explore`, and lost focus on `#menu` on click. Added progressive enhancement in `public.ts` and `shop.css` (`.explore:not([data-enhanced]):target, .explore.open`), `aria-controls="explore"` in `store.blade.php`, dynamic `aria-expanded`, focus movement to `#hideMenu` on open and `#menu` (`preventScroll: true`) on Close/Escape, preserved `scrollY`/prior hash/history, direct `#explore` hash cleanup via `history.replaceState`, auto-close on drawer open or outside click, and preserved no-JS `:target` fallback and product/bag drawer history.
  - AG-03: `Shop all` (`name="kind" value=""`) was the first submitter in `form.browse`, so pressing Enter in `#search` on `/shop?kind=set` or `/shop?kind=single` submitted `kind=` and reset to Shop all (both JS and no-JS). Added a visually hidden default submit button (`tabindex="-1" aria-hidden="true"`, non-`display:none`) as the first child of `form.browse` in `listing.blade.php` carrying `name="kind"` only for valid `set`/`single`. Preserves `kind`, filters and sort on Enter with zero duplicate `kind` params across `/shop`, `/collections/{slug}`, `/sale`, `/` and no-JS while preserving explicit tab clicks, `Apply` and `Clear`.
- Safeguards and evidence:
  - Added `application/tests/storefront.php` and `application/tests/storefrontGuard.mjs` (runs against built Vite assets in both CI synthetic bridge mode and local full Edition II loopback mode), strengthened `application/tests/commerce.mjs` mobile Company geometry checks beyond the 3-anchor count, and wired `Verify storefront regression guard in Chrome` into `.github/workflows/checks.yml`.
  - Local full Edition II loopback (`127.0.0.1:18129`, built assets): `storefrontGuard.mjs --loopback` passed AG-01 at 320×640@2 (301/269/320 px), 375×667@2 (353/315/375 px), 390×844@3 (367/328/390 px, reversible motion verified), 430×932@3 (404/361/430 px), 667×375@2 (407/374/460 px), 768×1024@2 and 1440×900@1 plus reduced-motion and no-JS; AG-02 (Close/Escape/Back/direct `#explore`/nav/drawer/no-JS); AG-03 (Enter/tabs/Apply/Clear/routes/no-JS). `commerce.mjs` passed (`transferred: 378559`, `js: 7403`, `cls: 0.0075`, `lcp: 880`), covering opening film playback/pause/Save-Data/reduced-motion, mobile Company geometry, quick-view, chart, favourites, bag, checkout, lost-response recovery, private status and no-JS purchase. Focused local PHPUnit `BoundaryTest`, `PublicationTest`, `StorefrontCommerceTest` passed 23 tests / 1,606 assertions; Pint 136 files, PHPStan level 6, `vue-tsc`, `vite build` and staged Gitleaks passed. Private before/after captures remain ignored under `local-only/ag-evidence/`.
  - [Hosted Foundation CI run 49476009075 / job 152307638532](https://github.com/erajt571/inverno-website/actions/runs/49476009075/job/152307638532) passed in 4m7s on exact merge `c877041` (`6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7` into `9cac7cdb529b033b77dfae83b3826c97b6d901c9`). Secret scan clean + negative control (`42`), Pint 136 files, PHPStan clean, `vue-tsc`, locked `vite build`, dependency audits, PHPUnit negative control (`1`), isolated upgrade groups (`1/9 + 1/14 + 1/33`) + main (`167/5722`) = 170 tests / 5,778 assertions, hosted Chrome Studio virtual passkey (10s) and hosted Chrome `storefrontGuard.mjs` (57s, synthetic 3-slot fixture without private media/fonts) all passed.
- Scope boundaries and limitations: No financial, pricing, order, stock, auth, migration, AG-04/05, P4E, dependency, real data, spending, activation, deployment or merge changes. Hosted Chrome storefront guard uses synthetic GD placeholder images without private `.woff` font binaries (expected 404s on `/edition/*.woff` and `/favicon.ico` tolerated in CI mode while all other HTTP >=400 errors fail); full photographic/font visual verification uses the local Edition II fixture and remains gated alongside physical iPhone Safari/Instagram WebView and all existing P4 exit/P5/P6 gates. Stopping for independent ChatGPT review.

Planning snapshot: 38dd908116306e63f99a5c87aa1797c327de1798

## 2026-12-15 14:35 +06:00 — P4E1 computational foundation, checkpoint 1 of 3 (in progress)

- Antigravity implementation (Gemini 4 Neon, Extra High reasoning; account quota telemetry not observable) on `codex/p4-business-operations`, open [draft PR #10](https://github.com/erajt571/inverno-website/pull/10), base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`. Verified accepted dependency `6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7` → pushed Checkpoint 1 commit [`8c8e5f66694b482b486c988740a7c840924bebfb`](https://github.com/erajt571/inverno-website/commit/8c8e5f66694b482b486c988740a7c840924bebfb) and independently verified on `origin/codex/p4-business-operations`. Consumed and rechecked unchanged all seven live context documents at `7c398e4f757025ffee049cd8edb77aa93d89530f` (blobs in helper order: `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `75ddd8825800d261f3ad5538c75ac08f175fc4a0`, `22acddbe4ec6cfebabbab0d8d7b6b158f69bea61`, `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `bc8774c5666a9941868aa41fe2aff02681874557`, `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `e934e815e8b5e2c375f1de3d63c57de8159ee419`). Clean worktree; no uncommitted or unpushed changes.
- Completed isolated Checkpoint 1 foundation under `application/app/Pricing/Advanced/`: `PricingException`, `ExactMath` (64-bit checked arithmetic, 94-bit doubling `mulDivMod`, D1 taka-bps ceiling, exact proper-fraction comparator), `BasketLine` (preserving 100-row / 9,999-unit limits and canonical `(sku_id, edition_id)` ordering), `Scope` (P4D inclusion/exclusion semantics plus sound 6-case static disjointness), `RuleDefinition` (`percent`, `fixed`, `delivery`, `bxgy` with separate qualifier/reward scopes and exclusions, `mix_match`, P4D `fromP4d()` interop, Asia/Dhaka schedule windows, timing-safe 64-hex coupon digests), `Compatibility` (mutual symmetry, no self/duplicate/unknown/delivery+delivery, rejects overlapping non-linear fixed/spend stacks), `Workload` / `WorkloadReport` (publication-time exact guard enforcing 32 campaigns, max 3 stacked merchandise rules + 1 delivery, max 64 compatible combinations, fail-fast clique enumeration and worst-case flow solve budget), and `AdvancedPrice` (`bdt-net-v3` canonical multi-campaign result with contiguous 1-based ordinal segments, `verify()`, `sliceLine()`, `sliceRanges()`, `unitDetails()`, `selectedCampaigns()`, `seal()`). Zero changes to existing P4D `NetPrice`, `Rule`, `Agreement`, `Offers`, migrations, routes or active checkout/publication paths.
- Checks executed on pinned PHP 8.4.28 (`inverno-p1-check`): `AdvancedFoundationTest` passed 6 tests / 64 assertions (0.097s, 26 MB); PHPStan level 6 clean (0 errors); Pint clean (146 files); Gitleaks 8.30.1 pre-commit staged scan clean (0 leaks). Not run yet: P4E1 solver, brute-force oracle, P4D SQL regression tests, benchmarks and hosted CI (reserved for Checkpoints 2–3).
- Status: **Incomplete intermediate checkpoint (1/3)** — safely isolated, existing active behaviour unchanged. Next continuation: implement Checkpoint 2 exact solver (`FlowSolver`, `AdvancedEvaluator`), independent brute-force reference oracle (<= 8 units, >= 1,000 deterministic seeded scenarios), explicit correctness tests, and P4D simple-rule parity tests from `8c8e5f66694b482b486c988740a7c840924bebfb`.

Planning snapshot: 7c398e4f757025ffee049cd8edb77aa93d89530f

## 2026-12-15 14:48 +06:00 — P4E1 exact solver and brute-force oracle, checkpoint 2 of 3 (in progress)

- Antigravity implementation (Gemini 4 Neon, Extra High reasoning; account quota telemetry not observable) on `codex/p4-business-operations`, open [draft PR #10](https://github.com/erajt571/inverno-website/pull/10), base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`. Accepted dependency `6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7` → Checkpoint 1 `8c8e5f66694b482b486c988740a7c840924bebfb` → pushed Checkpoint 2 commit [`c520eee26ed891da7706187b20d6337e13f876a3`](https://github.com/erajt571/inverno-website/commit/c520eee26ed891da7706187b20d6337e13f876a3) and independently verified on `origin/codex/p4-business-operations`. Consumed live context at `df92609cb40dc41b2049f532adef0d12e033c143` (development blob `021881c8d715fd5b4e256e7fd67251c11f1c40f3`; all six normative blobs unchanged from `7c398e4f757025ffee049cd8edb77aa93d89530f`). Clean worktree; no uncommitted or unpushed changes.
- Completed exact advanced evaluator and independent brute-force oracle:
  - `FlowSolver`: 2-stage exact Min-Cost Max-Flow (mandatory lower bounds `T_req`, flexible upper bounds `T_opt`), DAG `O(E)` initial potentials, Edmonds-Karp clamped Johnson potential updates preserving `rc >= 0` across all residual edges in 64-bit integer arithmetic without big-M or floats, followed by complementary-slackness tight-BFS lexicographic refinement.
  - `SingleRuleSolver`: exact `O(L)` / `O(L log L)` / `O(log K * log N)` solvers for standalone `percent`, `fixed`, `mix_match` (including lexicographic concave binary search for fixed bundle caps), and `bxgy` (including exact concave repetition search, `spend > 0` witness-anchored lexicographic reconstruction, and FlowSolver parity).
  - `AdvancedEvaluator` & `MerchandiseSolution`: fee-independent runtime connected-component decomposition, exact concave repetition bisection across 1..3 overlapping repeatables, optimal valid selection under strict total order `(payable ASC, campaignCount ASC, ruleKeysLex ASC, exactBps DESC, repsLex ASC, unitCodeLex ASC)`, D1 aggregate rounding UP once across stacked rules, two-stage deterministic largest-remainder whole-taka allocation, compact contiguous ordinal segments, fail-closed D2 availability input returning each selected campaign once per order.
  - `tests/Support/BruteForceOracle.php`: genuinely independent flat-unit brute-force oracle (`<= 8` units) exhaustively enumerating rule subsets and per-unit role assignments without sharing production solver, flow, binary search or segment code.
- Checks executed on pinned PHP 8.4.28 (`inverno-p1-check`): `AdvancedFoundationTest` + `AdvancedEvaluatorTest` passed 17 tests / 21,930 assertions (12.038s, 30.00 MB), covering all 9 explicit cases (1190@15%→1011, 1 fixed→1/0/0, 1200+800 2nd 80%→1360, 2×1200 2nd 80%→1440, adversarial Q/R overlaps & spend tie-break, 4 greedy counterexamples, fractional stacked aggregate D1 rounding & parsimony, overflow/malformed/D2 availability, permutation invariance), P4D simple-rule parity against `NetPrice::best()`, heterogeneous partial acceptance/return slicing, and 1,500 deterministic seeded randomized oracle scenarios (seed `20261215`, 0 mismatches across 4 stratified regimes including >100 overlapping multi-merch stacks and triple-merch stacks). P4D `NetPriceTest` regression passed on pinned MariaDB 11.4.14 (4 tests / 31 assertions, 0.640s). PHPStan level 6 clean (0 errors); Pint clean (152 files); Gitleaks 8.30.1 staged scan clean (0 leaks). Not run yet: pinned large-basket/boundary/adversarial benchmarks, P4E2 integration contract doc, full local/hosted Foundation CI.
- Status: **Incomplete intermediate checkpoint (2/3)** — isolated pure evaluator verified against oracle; existing P4D active routes and migrations untouched. Next continuation: execute Checkpoint 3 reproducible pinned-runtime benchmarks, calibrate/verify workload limits, write P4E2 versioned integration contract (`docs/p4e1-review.md`), run final hosted Foundation CI on exact head, and synchronize final completion status from `c520eee26ed891da7706187b20d6337e13f876a3`.

Planning snapshot: df92609cb40dc41b2049f532adef0d12e033c143

## 2026-12-15 15:06 +06:00 — P4E1 advanced promotion evaluation and deterministic allocation complete (ready for independent review)

- Antigravity implementation (Gemini 4 Neon, Extra High reasoning; account quota telemetry not observable) on `codex/p4-business-operations`, open [draft PR #10](https://github.com/erajt571/inverno-website/pull/10), base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`. Accepted dependency [`6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7`](https://github.com/erajt571/inverno-website/commit/6177aeaf1d089fdb9931a2ae6e7b1ac3509324d7) → Checkpoint 1 [`8c8e5f66694b482b486c988740a7c840924bebfb`](https://github.com/erajt571/inverno-website/commit/8c8e5f66694b482b486c988740a7c840924bebfb) → Checkpoint 2 [`c520eee26ed891da7706187b20d6337e13f876a3`](https://github.com/erajt571/inverno-website/commit/c520eee26ed891da7706187b20d6337e13f876a3) → final P4E1 Checkpoint 3 head [`25fd043a70d1271ab14a1b3b1cc4a2c6e9974948`](https://github.com/erajt571/inverno-website/commit/25fd043a70d1271ab14a1b3b1cc4a2c6e9974948), independently verified on `origin/codex/p4-business-operations`. Consumed all seven `context/live` documents initially at `7c398e4f757025ffee049cd8edb77aa93d89530f` and rechecked before final publication at `90d075ffdf9c67b87a40020ec95179d28e62fa77` (`protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `75ddd8825800d261f3ad5538c75ac08f175fc4a0`, `development.md` `c6ac52b170c54f4b28c05c622749f9f65a19ff15`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`; all six normative documents unchanged). Clean worktree, local Docker stack torn down (`docker compose down -v`), zero uncommitted or unpushed changes.
- Completed isolated `bdt-net-v3` advanced promotion computational foundation (18 files added, 0 existing files modified):
  - Pure immutable engine (`application/app/Pricing/Advanced/`): `PricingException`, `ExactMath` (64-bit integer poisha & `taka-bps` denominator `10,000` with 94-bit-safe `mulDivMod`), `BasketLine` (preserving 100-row / 9,999-unit basket bounds), `Scope` (qualifier/reward eligibility + exclusions + sound 6-check static disjointness), `RuleDefinition` (`percent`, `fixed`, `delivery`, `bxgy`, `mix_match` with schedules, coupons, campaign IDs & bounded repetition caps), `Compatibility` (symmetric pairwise matrix failing closed on overlapping NP-hard non-linear combinations while permitting delivery and statically disjoint stacks), `Workload` / `WorkloadReport` (publication-time exact workload guard deduplicating unique merchandise subsets across delivery variants), `SingleRuleSolver` (exact standalone solvers including fast unconstrained `bxgy` + `spend > 0` optimization), `FlowSolver` (2-stage Primal-Dual Min-Cost Max-Flow with Stage-2 dual offset `M_opt[i]`, exact `O(E)` DAG initial potentials, inline binary-heap Dijkstra, Dinic level-graph tight-edge blocking flow via static `dinicDfs`, and tight-BFS lexicographic tie-break refinement), `AdvancedEvaluator` & `MerchandiseSolution` (fee-independent runtime component decomposition, concave repetition bisection, strict total order `(payable ASC, campaignCount ASC, ruleKeysLex ASC, exactBps DESC, repsLex ASC, unitCodeLex ASC)`, D1 aggregate rounding UP once across stacked rules, two-stage largest-remainder whole-taka allocation, D2 non-mutating availability input returning each selected campaign once per order), and `AdvancedPrice` (`bdt-net-v3` compact contiguous ordinal segments with `sliceLine()`, `sliceRanges()`, `unitDetails()`, and independent delivery fee scenarios).
  - Independent verification & P4E2 contract: genuinely independent flat-unit brute-force oracle (`application/tests/Support/BruteForceOracle.php`, `<= 8` units), `application/tests/AdvancedFoundationTest.php`, `application/tests/AdvancedEvaluatorTest.php`, reproducible pinned benchmark harness `application/tests/advanced-pricing-benchmark.php`, and versioned P4E2 integration contract `docs/p4e1-review.md`.
- Verification & benchmark evidence:
  - **Local pinned PHP 8.4.28 + MariaDB 11.4.14**: `AdvancedFoundationTest` + `AdvancedEvaluatorTest` + P4D `NetPriceTest` passed 21 tests / 21,963 assertions (10.829s, 44.50 MB), covering all 9 explicit mandatory cases (1190@15%→1011, 1 fixed→1/0/0, 1200+800 2nd 80%→1360, 2×1200 2nd 80%→1440, adversarial Q/R overlaps & spend tie-break, 4 greedy counterexamples, fractional stacked aggregate D1 rounding & parsimony, overflow/malformed/compatibility/workload/D2 availability, permutation invariance), 1,500 deterministic seeded randomized oracle scenarios (seed `20261215`, 0 mismatches across 4 stratified regimes), P4D `NetPrice::best()` simple-rule parity, heterogeneous partial acceptance/return slicing recovery, and exact `127`-valid vs `>128`-rejected workload boundary tests.
  - **Pinned PHP 8.4.28 benchmarks** (`application/tests/advanced-pricing-benchmark.php` in `inverno-p1-check`, Linux x86_64, peak memory **6.47 MB real / 8.00 MB alloc**): B1 representative storefront (5 rows/12 units/8 campaigns/2 fees, 50 runs) median `0.349 ms` / p95 `0.870 ms` / max `1.082 ms` (7 segs, 4,247 B); B2 100×9,999 mixed 32 campaigns K=4,999 (15 runs) median `33.369 ms` / p95 `55.891 ms` (101 segs, 46,084 B); B3 100×9,999 single overlapping BxGy spend=0 (20 runs) median `10.156 ms` / p95 `14.155 ms`; B4 100×9,999 single overlapping BxGy spend>0 (10 runs) median `10.332 ms` / p95 `11.128 ms`; B5 100×9,999 3-merch+1-del overlapping stack (`flow_budget=82`, 10 runs) median `707.503 ms` / p95 `913.163 ms` (101 segs, 45,467 B); B6 100×9,999 boundary 2 overlapping BxGy (`flow_budget=114`, 5 runs) median `212.814 ms` / p95 `239.158 ms` (106 segs, 45,729 B); B7 100×9,999 boundary 3 overlapping repeatables (`flow_budget=127`, 5 runs) median `142.123 ms` / p95 `169.360 ms` (106 segs, 46,146 B); B8 100×9,999 equal-price degeneracy (10 runs) median `52.056 ms` / p95 `156.529 ms`; B9 100×9,999 32 campaigns / 64 combos (10 runs) median `9.664 ms` / p95 `11.425 ms`; B10 adversarial `K_32` guard rejection (50 runs) median `0.034 ms` / p95 `0.147 ms`. Calibrated publication-time workload bounds: `MAX_CAMPAIGNS = 32`, `MAX_MERCHANDISE_PER_COMBO = 3`, `MAX_DELIVERY_PER_COMBO = 1`, `MAX_VALID_COMBOS = 64`, `MAX_FLOW_SOLVES = 128`.
  - **Exact-head hosted Foundation CI**: [Run `49503149946`](https://github.com/erajt571/inverno-website/actions/runs/49503149946) / [Job `152398439508`](https://github.com/erajt571/inverno-website/actions/runs/49503149946/job/152398439508) **PASSED** in 3m50s on merged checkout `a3a48d0` (`Merge 25fd043a70d1271ab14a1b3b1cc4a2c6e9974948 into 9cac7cdb529b033b77dfae83b3826c97b6d901c9`):
    - Secret scan (`dev/secrets.sh`, pinned `gitleaks:v8.30.1`): 16 commits / 808.12 KB scanned, `no leaks found`; synthetic credential negative control rejected (`42`).
    - Dependency audits: Composer `No security vulnerability advisories found.`; npm `found 0 vulnerabilities` (both checks).
    - Static checks & build: Pint `PASS` (153 files), PHPStan level 6 `[OK] No errors`, `vue-tsc` + locked `vite build` (`built in 855ms`).
    - MariaDB 11.4.14 PHPUnit suites: `empty-order-history` `OK (1 test, 9 assertions)`, `studio-upgrade` `OK (1 test, 14 assertions)`, `finance-upgrade` `OK (1 test, 33 assertions)`, main suite `OK (184 tests, 27654 assertions)` in 33.621s (total **187 tests / 27,710 assertions** across all P1–P4D, AG-01–03, and P4E1 suites).
    - Chrome checks: Studio virtual passkey enrolment/login/logout passed at `390x844`; Storefront regression guard (`storefrontGuard.mjs`) passed AG-01, AG-02 and AG-03.
- Scope integrity, limitations & review handoff:
  - Zero modifications to existing P4D pricing (`NetPrice`, `Rule`, `Agreement`, `Offers`), migrations (`001`–`018`), public/Studio routes, quote/checkout/order writers, historical replay, Edition II UI, or lockfiles.
  - Genuine limitations / deferred gates: benchmarks were measured on local Docker Desktop Linux (not target production host); overlapping non-linear merchandise combinations (`fixed`, `mix_match(fixed)`, `spend > 0`) are fail-closed rejected unless statically disjoint or paired with `delivery`; transactional persistence, redemption-cap enforcement, Studio authoring/preview, public checkout activation, and D3 overrides remain deliberately out of P4E1 scope (documented in `docs/p4e1-review.md`).
  - **P4E1 complete — stopped for independent ChatGPT review.** Do not proceed into P4E2 without separate explicit authorization.

Planning snapshot: 90d075ffdf9c67b87a40020ec95179d28e62fa77

## 2026-12-15 15:35 +06:00 — P4E2A Checkpoint 1/3: P4E1 R1 & R2 corrections verified (in progress)

- Antigravity implementation (Gemini 4 Neon, Extra High reasoning; account quota telemetry not observable) on `codex/p4-business-operations`, open [draft PR #10](https://github.com/erajt571/inverno-website/pull/10), base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`. Verified P4E1 dependency `25fd043a70d1271ab14a1b3b1cc4a2c6e9974948` → pushed Checkpoint 1 commit [`2b89d88a31783c8d4b1dc46d6e8f1aeae77f906e`](https://github.com/erajt571/inverno-website/commit/2b89d88a31783c8d4b1dc46d6e8f1aeae77f906e) and independently verified on `origin/codex/p4-business-operations`. Consumed all seven live context documents initially at `0290d5fc73272957c90fbf87f57b78d5efb57691` and reconciled before publication at `ff360d2914fa8c6b06e1c5e258b2cde26d0a4195` (only `planning.md` updated `fd245ae` -> `92e876ec18209a5c76612ee7fff5e535307c7889` with optional post-E2A Claude review note; blobs in helper order: `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `92e876ec18209a5c76612ee7fff5e535307c7889`, `5cb8600b4875d3c3a7787e5281467f94ce943dcf`, `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `bc8774c5666a9941868aa41fe2aff02681874557`, `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `e934e815e8b5e2c375f1de3d63c57de8159ee419`). Clean worktree; zero uncommitted or unpushed changes.
- **R1 resolved (deterministic unit-identity rounding reconciliation)**:
  - Replaced campaign-priority Stage 1 tie-breaking in `AdvancedEvaluator::materializeScenario()` with stable unit-identity tie-breaking: exact-integer rules (`rem = 0`) keep exact whole-taka benefits; fractional rules (`rem > 0`) rank by largest exact remainder DESC and break equal-remainder ties exclusively by canonical earliest incremental unit `(sku_id ASC, edition_id ASC, ordinal ASC)` whose whole-taka discount increases from `floor` to `ceil`, never by campaign priority or campaign ID. Within each rule, proportional largest-remainder allocation retains byte-identical P4D `NetPrice::allocate()` parity and exact `bxgy(fixed)` per-unit caps. Updated independent `BruteForceOracle` on flat units `0..N-1` without sharing production allocation code.
  - Mandatory R1 regression verified across all 5 priority/ID permutations on SKU 1 (BDT 333) + SKU 2 (BDT 333) @ 10% (`66.60 -> 67`, SKU 1 always receives BDT 34 / net BDT 299 regardless of SKU 2 having higher priority and/or lower ID), plus differing group sizes/rates, multi-line rules where earliest SKU is exact integer, unequal remainders, triple reversed-priority stacks, overlapping same-SKU heterogeneous allocations (both priority orders), and input permutations.
- **R2 resolved (honest workload accounting, instrumentation & exact rule-version compatibility binding)**:
  - `RuleDefinition::toArray()` / `fingerprint()` and `Compatibility` now bind every compatibility graph to exact immutable campaign `version` and SHA-256 rule-definition `fingerprint`; both `Workload::analyze()` and `AdvancedEvaluator::evaluate()` call `Compatibility::assertMatchesRules()` and fail closed (`compatibility_version_mismatch` / `compatibility_definition_mismatch`) on any version bump or mutated definition.
  - `Workload::analyze()` now conservatively accounts for standalone `bxgy` flow reconstructions (`1` per `bxgy`), overlapping search solves **plus** final lexicographic reconstruction (`1` direct lex solve for 0-repeatable overlapping percent components, `search + 1` for repeatable components) within `MAX_FLOW_SOLVES = 128`, and cumulative standalone `bxgy(spend > 0)` scan repetitions within `MAX_STANDALONE_SPEND_BXGY_SCANS = 256` (bounding the adversarial `spend > 0` scan path previously measured at 1,163 ms for K=3,000 down to 157 ms median at exact K=256 while rejecting K=4,999 in 0.004 ms).
  - Added `EvaluationMetrics` and `AdvancedEvaluator::evaluateWithMetrics()` mechanically proving `actualFlowSolves <= estimatedFlowSolves <= 128`, `actualSpendScans <= standaloneSpendScans <= 256`, component cache reuse across cliques, and identical solve counts across 1 vs 2 delivery fee scenarios. Updated `docs/p4e1-review.md`.
- **Checks executed on pinned PHP 8.4.28 + MariaDB 11.4.14**: `AdvancedFoundationTest`, `AdvancedEvaluatorTest` (including 1,500-scenario independent oracle, seed `20261215`, 0 mismatches), and P4D `NetPriceTest` passed **23 tests / 22,222 assertions** (10.361s); Pint clean (154 files); PHPStan level 6 clean (0 errors); Gitleaks staged scan clean (0 leaks); pinned benchmarks B1–B11 passed (peak 6.65 MB real / 8 MB alloc; B1 median 0.402 ms `2/2` flows; B2 33.841 ms `8/8` flows; B4 adversarial K=256 binding spend scan `256/256` scans 157.442 ms; B5 674.863 ms `73/86` flows; B6 202.360 ms `105/117` flows; B7 114.230 ms `100/111` flows; B10 `K_32` rejected 0.091 ms; B11 spend-BxGy K=4,999 rejected 0.004 ms).
- **Status**: Incomplete intermediate checkpoint (1/3) — isolated computational corrections verified; no schema, active quote, checkout, or financial path modified yet. **Next continuation (Checkpoint 2/3)**: implement additive `bdt-net-v3` persistence migration, immutable compatibility & rule-version storage, canonical SQL/PHP seals and historical replay, D2 multi-campaign redemption accounting, publication validation in `Offers::change()`, and server-side quote/agreement integration from `2b89d88a31783c8d4b1dc46d6e8f1aeae77f906e`.

Planning snapshot: ff360d2914fa8c6b06e1c5e258b2cde26d0a4195

## 2026-12-15 — P4E2A Checkpoint 2 (Canonical v3 Persistence, Replay, D2 Multi-Campaign Redemption, and Delivery/CaseBook Core Wiring)

- **Branch / PR**: `codex/p4-business-operations` (Draft PR `#10`, base `main` `9cac7cdb529b033b77dfae83b3826c6dfe05ee4f`)
- **Remote Commit SHA**: `2c238508fe838cebecd9a73421009b6309b61020` (on top of Checkpoint 1 `2b89d88a31783c8d4b1dc46d6e8f1aeae77f906e` and P4E1 dependency `25fd043a70d1271ab14a1b3b1cc4a2c6e9974948`)
- **Consumed Context Revision**: `a4a949cf2247418d507b7fffe1c615cd174fe12c` (all six non-development normative blobs unchanged from `ff360d2914fa8c6b06e1c5e258b2cde26d0a4195`: `protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `92e876ec18209a5c76612ee7fff5e535307c7889`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`)
- **Status**: Checkpoint 2 complete, pushed, and verified locally on pinned MariaDB 11.4.14 + PHP 8.4.28; zero uncommitted or unpushed changes. Checkpoint 3 (comprehensive transactional/after-sales/HTTP integration verification, lock & workload benchmarks, frontend typecheck/build, full `dev/test.sh`, review doc, and exact-head hosted Foundation CI) is next.

### Completed in Checkpoint 2
1. **Additive schema evolution (`2026_12_15_000019_advanced_pricing.php`)**:
   - Added immutable append-only `offer_compatibilities` table (`version`, `pairs`, `declared`, `rules`, `digest`, `operation_id`, `epoch`, `created_at`) with `offer_compat_insert` (owner epoch + live `offer.change` op + strict sequential version + published rule-version verification + pair membership + SHA-256 digest verification) and immutability triggers (`offer_compat_update`, `offer_compat_delete`).
   - Extended `order_revisions.revision_amounts` CHECK constraint to permit `bdt-net-v3` while preserving `bdt-whole-v1` and `bdt-net-v2` unchanged.
   - Extended `order_seals.net_seal` trigger to validate `bdt-net-v3` documents in MariaDB (published `applicable`, immutable `offer_compatibilities` rule-version binding and authorized pairs, D1 aggregate ceiling, selected campaign attribution and pairwise compatibility, 1-to-1 `order_lines` match, window-function contiguous 1-based ordinal segment conservation, and per-campaign qualifier/reward conservation) while preserving exact `bdt-whole-v1` and `bdt-net-v2` branches.
   - Extended `financial_events.net_terms` trigger to require `allocation.version = 3` + `SHA2(r.pricing, 256)` for `bdt-net-v3`, keeping v1 and v2 unchanged.
   - Added idempotent `up()` schema/trigger validation and history-preserving `down()` refusal.
2. **Canonical persistence, replay, and safe serialization**:
   - Updated `AdvancedPrice` & `AdvancedEvaluator` to bind canonical `compatibility: {version, pairs}` into `bdt-net-v3`, verify selected pairs against compatibility, and serialize customer-safe bounded `customerScenarios()` / owner-safe `studioScenarios()` stripping internal `segments`, `exact_discount_bps`/`exact_benefit_bps` (which may exceed JS `Number.MAX_SAFE_INTEGER`), `applicable`, `compatibility`, and private coupon digests.
   - Extended `Agreement::replay()` and `Obligations::history()` to canonically replay `bdt-net-v3` from immutable `order_lines`, `editions`, `offer_versions`, and `offer_compatibilities`, verifying induced compatibility pairs and byte-identical JSON seal.
   - Extended `Quote` and `Amendment` to keep authoritative `bdt-net-v3` JSON server-side, bind `$price->seal()` into quote/edit HMAC fingerprints, and preserve `bdt-net-v2` unchanged whenever active rules are simple-only with empty compatibility pairs.
   - Added hardcoded fail-closed test-only gate `config('commerce.advanced_promotions') = false` (`Offers::advancedEnabled()`), keeping incomplete public/Studio advanced authoring inactive (`CommerceController` `/offer` and `/sample` remain simple-only).
3. **D2 multi-campaign redemption accounting & publication validation**:
   - Extended `Offers::used()` to union `bdt-net-v2` and `bdt-net-v3` (`JSON_TABLE` over `$.scenarios[0].campaigns[*]`) with `COUNT(DISTINCT order_id)` across confirmed/packed/dispatched current revisions.
   - Added locked transactional `Offers::activeSet()` (never unrestricted null availability), atomic `Offers::availableAll()`, and `Offers::anyFull()`, wired into `Lifecycle`.
   - Enforced `Compatibility::fromPairs()` + `Workload::assertValid()` across `draft`, `publish`, `resume`, `pause`, `end`, and domain-only `Offers::setCompatibility()` / `Offers::changeAdvanced()`, preventing version-bump or pause/resume bypasses.
4. **Amendment, Delivery, and CaseBook core integration**:
   - Implemented `Agreement::amend()` for `bdt-net-v3`: preserves unaffected agreed unit allocations across expiry/pause, resolves `Zone::Unknown`, allows safe partial recalculation only when untouched winners' exact segments and discounts remain identical, and fails closed (`409`) requiring explicit `reprice: true` + renewed customer agreement otherwise.
   - Wired `Delivery` (`AdvancedPrice::sliceLine()`) and `CaseBook` (`AdvancedPrice::sliceRanges()` + Studio `unit_details` without guest leakage) and `StudioRead` (`studio: true`) for `bdt-net-v3` orders.

### Focused Local Verification (Pinned MariaDB 11.4.14 + PHP 8.4.28)
- **Pint**: `PASS` (156 files).
- **PHPStan (level 6)**: `[OK] No errors` (145 files).
- **Gitleaks (staged pre-commit)**: `no leaks found` (~120.54 KB scanned).
- **`tests/FinanceUpgradeTest.php`**: `OK (1 test, 40 assertions)` — populated historical `gross-v1` + `bdt-net-v2` upgrade through `019`, partial DDL/trigger refusals, idempotency, and downgrade refusal with v3/compatibility data.
- **`tests/AdvancedPersistenceTest.php` + `AfterSalesTest.php` + `WorkflowTest.php` + `NetPriceTest.php` + `AdvancedFoundationTest.php` + `AdvancedEvaluatorTest.php`**: `OK (67 tests, 22,997 assertions)` — includes SQL tamper triggers, replay commercial-validity negative control, publication/pause/resume workload & version guards, two-connection concurrency race (`lifecycle-worker.php`) on last multi-campaign slot, partial-capacity atomic rollback, pre-dispatch cancel idempotent restore, post-dispatch retention, `Zone::Unknown` post-expiry resolution, committed retry, and `exact_discount_bps = 9,999,000,000,000,000 > JS Number.MAX_SAFE_INTEGER` safe-serialization check.

### Pending Work & Continuation Instructions
- **Checkpoint 3**: Add comprehensive `tests/AdvancedIntegrationTest.php` covering nonuniform same-SKU advanced partial acceptance/non-contiguous returns/replacement parcel separation/partial & fractional receipts & refunds/REDX settlement isolation with independently calculated expected figures, material amendments (unaffected preserved, safe partial recalculation, fail-closed partial recalculation requiring explicit `reprice` + renewed agreement), real HTTP synthetic integration (`/checkout`, `/order/status`, Studio `/commerce/*`, confirming public advanced activation remains unavailable), and pinned lab quote/transaction lock-duration measurements; run `npm ci --ignore-scripts`, `npm run typecheck`, `npm run build`, full `dev/test.sh`, write `docs/p4e2a-review.md`, push Checkpoint 3, run exact-head hosted Foundation CI (including storefront regression guard), sync final `development.md`, and stop for independent ChatGPT review.

Planning snapshot: a4a949cf2247418d507b7fffe1c615cd174fe12c

## 2026-12-15 — P4E2A Complete (Checkpoint 3, Exact-Head Hosted CI Green, Ready for Independent ChatGPT Review)

- **Repository / Branch / PR**: `erajt571/inverno-website`, `codex/p4-business-operations`, Draft PR `#10` (base `main` `9cac7cdb529b033b77dfae83b3826c6dfe05ee4f`)
- **Dependencies**:
  - Accepted P4D dependency: `654376978a71a2c50e48b93301a26c6dfe05ee4f`
  - P4E1 dependency: `25fd043a70d1271ab14a1b3b1cc4a2c6e9974948`
  - Approved baseline: `v1.2.2` (`e934e815e8b5e2c375f1de3d63c57de8159ee419`)
- **P4E2A Implementation Commits (all pushed & verified on `origin/codex/p4-business-operations`)**:
  - Checkpoint 1 (R1/R2 corrections): `2b89d88a31783c8d4b1dc46d6e8f1aeae77f906e`
  - Checkpoint 2 (canonical v3 persistence, replay, D2 caps, Delivery/CaseBook wiring): `2c238508fe838cebecd9a73421009b6309b61020`
  - Checkpoint 3 (financial/amendment/HTTP integration tests, read-path compatibility, tx benchmark, `docs/p4e2a-review.md`): `999759577baa75ef25682831c5d0bf831ca788b2`
- **Consumed Context Revisions & Blob IDs**:
  - Live context tip consumed before completion: `c2ef6c21c5ca293fc9213f1389414f4ad478e9f8` (normative blobs unchanged from `ff360d2914fa8c6b06e1c5e258b2cde26d0a4195`):
    - `docs/context/protocol.md`: `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`
    - `docs/context/planning.md`: `92e876ec18209a5c76612ee7fff5e535307c7889`
    - `docs/context/development.md`: `3d2fe637b1f4cbe9c46baa124de36a55e0999023`
    - `docs/context/studio-specification.md`: `f400979ad796b54c13e8ec0f8e1c8287a94880ae`
    - `docs/context/technical-architecture.md`: `bc8774c5666a9941868aa41fe2aff02681874557`
    - `docs/context/integrated-preproduction-audit.md`: `4bbd80c440ee56e067ceb629852cd9e9e5b86050`
    - `docs/context/build-baseline.md`: `e934e815e8b5e2c375f1de3d63c57de8159ee419`
- **Local & Remote Worktree Status**: Clean worktree (`git status --short` empty); local HEAD and `origin/codex/p4-business-operations` both equal `999759577baa75ef25682831c5d0bf831ca788b2`; zero uncommitted or unpushed changes; local Docker stack torn down (`docker compose down -v`).

### Verification Summary (Exact Head `999759577baa75ef25682831c5d0bf831ca788b2`)
- **Hosted Foundation CI**: **PASS (`success`, 3m17s)** — Run `49516646265` (`https://github.com/erajt571/inverno-website/actions/runs/49516646265`), Job `verify` (`152444923700`, `https://github.com/erajt571/inverno-website/actions/runs/49516646265/job/152444923700`):
  - `Scan proposed history and prove detection` (Gitleaks): PASS
  - `Run locked build and SQL checks` (`dev/check.sh` + `dev/test.sh`): PASS
  - `Verify the Studio session in Chrome`: PASS
  - `Verify storefront regression guard in Chrome`: PASS
- **Pinned Local Full Pipeline (`dev/check.sh` + `dev/test.sh`, PHP 8.4.28 / MariaDB 11.4.14 / Node 24.24.0 / npm 11.21.3)**:
  - `composer validate --strict`, `composer check-platform-reqs`, `composer audit --locked`: 0 advisories
  - `npm ci --ignore-scripts`, `npm audit --audit-level=moderate`: 0 vulnerabilities
  - `vendor/bin/pint --test`: PASS (158 files)
  - `vendor/bin/phpstan analyse --memory-limit=512M`: `[OK] No errors` (147 files)
  - `npm run typecheck` (`vue-tsc --noEmit`): PASS (0 errors)
  - `npm run build` (`vite build`): PASS (`2.10s`)
  - Intentional failing assertion gate: PASS (correctly exited `1`)
  - Migrations `001`–`019` up → rollback (`019`→`001`) → up: PASS
  - PHPUnit `--group empty-order-history`: `OK (1 test, 9 assertions)`
  - PHPUnit `--group studio-upgrade`: `OK (1 test, 14 assertions)`
  - PHPUnit `--group finance-upgrade`: `OK (1 test, 40 assertions)` (populated `gross-v1` + `bdt-net-v2` upgrade through `019`, partial DDL/trigger refusals, downgrade refusal with v3/compatibility data)
  - PHPUnit main suite (incl. `AdvancedFoundationTest`, `AdvancedEvaluatorTest` w/ 1,500-scenario independent oracle, `AdvancedPersistenceTest`, `AdvancedIntegrationTest`, `AfterSalesTest`, `WorkflowTest`, `NetPriceTest`, `StorefrontCommerceTest`, `StudioCommerceTest`, `SettlementTest`, etc.): `OK (194 tests, 28,240 assertions)`
  - Grand total: **197 tests, 28,303 assertions** (0 failures, 0 errors, 0 warnings, 0 risky, 0 skipped).
- **Pinned Lab Benchmarks**:
  - Computational (`tests/advanced-pricing-benchmark.php`, B1–B11): peak `6.65 MB` real / `8 MB` alloc; B1 `0.402 ms` (`2/2` flows), B4 adversarial `256/256` spend scans `157.442 ms`, B5 `674.863 ms` (`73/86`), B6 `202.360 ms` (`105/117`), B10/B11 rejected `< 0.1 ms`.
  - Transactional & lock duration (`tests/advanced-pricing-tx-benchmark.php`, 5 rows / 12 units / 8 campaigns / 5 compatible pairs on MariaDB 11.4.14): `quote` (`Zone::Unknown`, `FOR SHARE`) `10.078 ms` median (`20.727 ms` p95), `quote` (`Zone::Inside`, `FOR SHARE`) `10.684 ms` median, `submit` (`net_seal` + `Agreement::replay` + `net_terms`) `48.202 ms` median (`75.566 ms` p95), `confirm` (`users id=1 FOR UPDATE` + D2 `used()` + stock + replay) `28.190 ms` median (`49.519 ms` p95), `outcome` + `case` return request `45.656 ms` median (`58.910 ms` p95), peak `30.00 MB`. Production-host qualification remains a separate later gate.

### Scope Boundaries, Open Gaps & Next Step
- Public and Studio advanced promotion authoring/activation remain inactive by default (`config('commerce.advanced_promotions') === false`; `/desk/offer` rejects `bxgy`/`mix_match` with `422`).
- Both previously recorded mandatory P4 exit gaps remain open and untouched outside P4E2A.
- Complete contract, independent financial example, benchmarks, and explicit P4E2B dependencies are recorded in `docs/p4e2a-review.md` and `docs/p4e1-review.md`.
- **Execution Engine / Environment**: Gemini 4 Neon (Extra High reasoning); quota consumption not directly observable.
- **Stopped for independent ChatGPT review**. Do not proceed into P4E2B without separate explicit authorization.

Planning snapshot: c2ef6c21c5ca293fc9213f1389414f4ad478e9f8

## 2026-12-15 17:02 +06:00 — P4E2A-R Checkpoint 1: M1 compatibility anchoring, D5/D6 regressions, L2 contract, and D4 RetainedPricing foundation (in progress)

- **Branch / PR**: `codex/p4-business-operations`, open [draft PR #10](https://github.com/erajt571/inverno-website/pull/10), base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`.
- **Verified Dependency -> Pushed Checkpoint 1 SHA**: `999759577baa75ef25682831c5d0bf831ca788b2` -> [`46e49352d8cb5da4000a9bfae8c93da740f452c9`](https://github.com/erajt571/inverno-website/commit/46e49352d8cb5da4000a9bfae8c93da740f452c9) (independently verified on `origin/codex/p4-business-operations`; clean worktree, zero uncommitted or unpushed changes).
- **Consumed Context Revision & Blobs**: `5199324ec4d1b1c039be74464d12174428430b8b` (`protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `2c30654314fa53fd8bf64d457df775f9930625aa`, `development.md` `a1393b031f24c37d93508333295b8743b294073c`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`).
- **Completed in Checkpoint 1**:
  1. **M1 persisted `bdt-net-v3` compatibility anchoring**: Confirmed migration `019` unreleased (`main` ends at `013`). Hardened `2026_12_15_000019_advanced_pricing.php` (`net_seal` trigger) to reject null/non-integer/non-positive `$.compatibility.version`, enforce exact induced compatibility pairs (`Incomplete compatibility pairs`), and require authoritative current compatibility snapshot (`MAX(version)`) on initial revision 1 (`NEW.revision = 1`) under the existing `Offers::lock()` shared/exclusive lock contract while preserving historical compatibility snapshots on amendments (`NEW.revision > 1`). Hardened `Agreement::advancedRulesAndCompatibility()` and `Offers::activeSet()` to reject null persisted compatibility versions while keeping pure non-persisted `AdvancedEvaluator` nullable support intact. Verified coherent null-version, stale-initial-snapshot, and suppressed-pair attacks are rejected in both MariaDB `net_seal` and PHP `Agreement::replay()`.
  2. **D5 & D6 documented semantics and focused regressions**: Documented D5 two-stage rounding (campaign floor/ceil preservation, P4D parity without independent unit floor/ceil promise, L1 tie-break order preferring fewer campaigns then priority/rule ID before unrounded benefit) and D6 fixed `mix_match` aggregate benefit (`min(combined_eligible_subtotal, k * value)`, no individual bundle cap) in code comments and `docs/p4e1-review.md`. Added focused regressions in `AdvancedEvaluatorTest` for Claude M2 (`3×14@10% + 2×29@5% -> 8` as `5+3`), `[1,1,1,1,97]@10% -> [0,0,0,0,11]`, L1 tie-breaks, and D6 audited `[1,1,1,297]` group-size-2 fixed `100` -> `200` (not `102`).
  3. **L2 amendment presentation contract**: Added `Agreement::amendWithBasis()` and exposed `proposal.pricing_basis` (`mode`, `explicit_reprice_available`, `preserved_campaigns`, `unpriced_added_skus`) on `Amendment` / `Lifecycle::preview()` proving unrelated additions preserve agreed winning offers while pricing new lines at gross unless explicit `reprice: true` + customer agreement is used.
  4. **D4 canonical foundation (`App\Pricing\RetainedPricing`)**: Implemented pure/read-only retained-basket evaluation using only immutable `order_lines`, `editions`, sealed winning merchandise `offer_versions` (`start=null, end=null`), verified `offer_compatibilities`, and sealed `coupon`, with bounded liability capping (`min(current_liability, raw_retained)`) and deterministic whole-taka segment scaling.
- **Checks Executed (Pinned PHP 8.4.28 / MariaDB 11.4.14)**: Migrations `001`–`019` up -> rollback -> up PASS; Pint PASS (159 files); PHPStan level 6 `[OK] No errors`; Gitleaks pre-commit staged scan PASS (`0` leaks); `FinanceUpgradeTest` OK (`1 test, 40 assertions`); `AdvancedFoundationTest`, `AdvancedEvaluatorTest` (incl. 1,500-scenario oracle + D5/D6), `AdvancedPersistenceTest` (`7 tests, 219 assertions`, incl. M1 SQL+PHP negative controls, L2, and `RetainedPricing` foundation), `AdvancedIntegrationTest`, `NetPriceTest`, and `WorkflowTest` all PASS (`60 tests`). Not run yet: D4 transactional `Delivery`/`CaseBook`/`Ledger` integration, full D4 financial/concurrency/upgrade suite, frontend build/typecheck, and exact-head hosted Foundation CI (reserved for Checkpoints 2–3).
- **Status & Continuation**: Incomplete intermediate Checkpoint 1/3 (safe, existing active behavior intact). Next: Checkpoint 2 — wire D4 safeguarded retained-basket recalculation, cumulative liability/unit-map conservation, preview/consent fingerprint contract, and legacy replay preservation into `Delivery`, `CaseBook`, `Ledger`, `CaseStock`, `Lifecycle`, and `StudioRead`, plus independently calculated D4 financial tests from `46e49352d8cb5da4000a9bfae8c93da740f452c9`.

Planning snapshot: 5199324ec4d1b1c039be74464d12174428430b8b

### 2026-12-15 — P4E2A-R Checkpoint 2 verified and pushed
- Context revision consumed: `43c74d47398eeacebdf69ae4bd4b5ea7515d93ad` (authorization `5199324ec4d1b1c039be74464d12174428430b8b`, D4–D6 approved, P4E2A-R only).
- Implementation branch: `codex/p4-business-operations` at `931887df6a4581115359151f7bdc6c3b6f08518d` (Draft PR `#10`), verified on `origin/codex/p4-business-operations`; worktree clean.
- Completed in Checkpoint 2:
  - D4 transactional integration in `Delivery.php`, `CaseBook.php`, `CaseStock.php`, `Ledger.php`, and `Lifecycle.php`: safeguarded retained-basket partial acceptance and voluntary return recalculation, cumulative unit-map conservation across successive/mixed/non-contiguous/complete returns, wrong/defect `original_net` protection blocking merchant-fault clawbacks, bounded nonnegative liability with explicit `would_increase_liability` / `liability_increase_suppressed` disclosure, cancellation dependency guard (`409` when later approved case depends on earlier approved case), replacement shipment isolation, canonical `allocation.version = 4` `promotion_adjustment` audit records, and authoritative server preview (`Lifecycle::preview()` / `/desk/preview`) with HMAC consent `fingerprint` enforcement bound to order, revision, and finance versions.
  - Legacy replay preservation: `bdt-whole-v1`, `bdt-net-v2`, and pre-P4E2A-R `bdt-net-v3` events without `adjustment_version` replay byte-identically without retroactive mutation.
  - Updated `AdvancedIntegrationTest.php` for D4 preview/consent flow and added `AdvancedAfterSalesD4Test.php` covering mandatory independently calculated regression examples 1–8.
- Executed tests (pinned PHP 8.4.28 / MariaDB 11.4.14):
  - Pint (`160` files): PASS; PHPStan level 6 (`149` files): `[OK] No errors`; Gitleaks pre-commit: `0` leaks.
  - `AdvancedIntegrationTest`, `AdvancedAfterSalesD4Test`, `DeliveryTest`, `AfterSalesTest`, `AdvancedPersistenceTest`: OK (`37` tests, `910` assertions).
  - `FinanceUpgradeTest` (`--group finance-upgrade`): OK (`1` test, `40` assertions).
- Remaining work (Checkpoint 3): add mandatory examples 9–11 (fractional receipts/refunds/REDX isolation, two-connection concurrency races, atomic rollback, stale preview rejection, committed retry, pre-P4E2A-R legacy `v3` replay + HTTP `/desk/preview` & `/desk/change` tests), write `docs/p4e2a-r-review.md`, run full pinned `dev/check.sh`, push final Checkpoint 3 commit without `[skip ci]`, verify exact-head hosted Foundation CI (including Chrome Studio passkey and Storefront regression guards), tear down Docker stack, and publish final completion entry to `context/live`.
- Continuation: resume on `codex/p4-business-operations` at `931887df6a4581115359151f7bdc6c3b6f08518d` in the same worktree; do not start P4E2B, merge PR `#10`, or deploy.

Planning snapshot: 43c74d47398eeacebdf69ae4bd4b5ea7515d93ad

### 2026-12-15 — P4E2A-R completed and verified (ready for independent ChatGPT review)
- Context revision consumed: `aa7c60bdfab5308c6c6c3d4dda04dd04a2a04c8c` (authorization `5199324ec4d1b1c039be74464d12174428430b8b`, D4–D6 approved, P4E2A-R only; all six other shared documents unchanged).
- Implementation branch: `codex/p4-business-operations` at exact final remote SHA `b2c726b070691efd9fdbdd17ff6d491333434933` (Draft PR `#10`, base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`; verified dependency `999759577baa75ef25682831c5d0bf831ca788b2`). Worktree clean (`git status --short` empty); local Docker stack torn down (`docker compose down -v`).
- Checkpoint commits on `codex/p4-business-operations`:
  - Checkpoint 1: `46e49352d8cb5da4000a9bfae8c93da740f452c9` (M1 SQL+PHP compatibility anchoring, D5/D6 documented semantics & regressions, L2 amendment `pricing_basis`, canonical D4 `RetainedPricing` foundation).
  - Checkpoint 2: `931887df6a4581115359151f7bdc6c3b6f08518d` (D4 transactional integration in `Delivery`, `CaseBook`, `CaseStock`, `Ledger`, `Lifecycle`, authoritative server preview + HMAC consent fingerprint, mandatory examples 1–8).
  - Checkpoint 3 (final): `b2c726b070691efd9fdbdd17ff6d491333434933` (mandatory examples 9–11: fractional money/REDX isolation, two-connection concurrency race, atomic rollback, stale preview rejection, committed retry, pre-P4E2A-R `bdt-net-v3` historical replay, real HTTP `/desk/preview` & `/desk/change`, `DeliveryTest` pagination fix, and `docs/p4e2a-r-review.md`).
- Verification evidence:
  - Pinned local `dev/check.sh` (PHP `8.4.28`, MariaDB `11.4.14`, Node `v24.24.0`, npm `11.21.3`): Composer validate/platform/audit (`0` advisories), `npm ci --ignore-scripts` & `npm audit` (`0` vulnerabilities), Pint (`160` files PASS), PHPStan level 6 (`149` files `[OK] No errors`), intentional failing-assertion negative control (`exit 1`), `vue-tsc --noEmit`, `vite build`, migrations `001`–`019` up/rollback/up, and PHPUnit (`empty-order-history`: `1` test / `9` assertions; `studio-upgrade`: `1` test / `14` assertions; `finance-upgrade`: `1` test / `40` assertions; main suite: `208` tests / `28,673` assertions; combined `211` tests, `28,736` assertions, `0` failures/errors/warnings/skips).
  - Exact-head hosted Foundation CI (Run `49532325112`, Job `152499577570`, `headSha: b2c726b070691efd9fdbdd17ff6d491333434933`, `https://github.com/erajt571/inverno-website/actions/runs/49532325112`): **SUCCESS** (4m33s) — `Scan proposed history and prove detection`, `Run locked build and SQL checks`, `Verify the Studio session in Chrome`, `Verify storefront regression guard in Chrome`, and `Run docker compose down -v` all passed.
  - Gitleaks pre-commit scan: `0` leaks on all commits.
- Review deliverable: `docs/p4e2a-r-review.md`.
- Boundaries preserved: P4E2B, D3, P4F, P4G, production activation, deployment, PR merge, real data, and spend remain unauthorized and untouched; test-only `commerce.advanced_promotions = false` guard and both open mandatory P4 exit gaps remain intact. Stopped for independent ChatGPT review.

Planning snapshot: aa7c60bdfab5308c6c6c3d4dda04dd04a2a04c8c

### 2026-12-15 — P4E2B1 Checkpoint 1: Canonical promotional override foundation (in progress — incomplete intermediate checkpoint)
- Context revision consumed: `74c1aa87744c1063867fbb69666e65b4cd04aa47` (`protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `b508f3345a2eb6997faef65f0f9e9c29cf76a87d`, `development.md` `ea94e8d2a084913a85d7bcc673d13c106ee88abc`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`).
- Implementation branch / PR: `codex/p4-business-operations`, Draft PR `#10` (base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
- Accepted dependency -> Checkpoint 1 pushed SHA: `b2c726b070691efd9fdbdd17ff6d491333434933` -> `3b26bc50b703ad5e91b971e4658d9913d2b7df9e` (remotely verified via `git ls-remote`; clean worktree; pushed with `[skip ci]` as an incomplete intermediate checkpoint).
- Completed in Checkpoint 1 (pure foundation; zero active runtime behavior changes):
  1. Added `App\Pricing\Advanced\OverrideRequest`: strict validated D3 override request (`alternative`, `discretionary`, `automatic` clearing sentinel), bounded allowlisted `REASON_CODES`, required `reason_detail` (`>= 3` chars) for `other`, control-character rejection, and explicit `assertCommitConsent()` enforcing `customer_agreed`, `higher_payable_agreed`, and `delivery_benefit_loss_agreed` without representing owner attestation as independently verified customer consent.
  2. Added `App\Pricing\Advanced\OverridePrice` (`bdt-net-v4`): immutable canonical representation storing `selection_mode`, `applicable`, `compatibility`, authoritative `automatic.scenarios`, agreed effective `scenarios`, per-scenario `override.comparison` (`payable_delta`, `higher_payable`, `removes_delivery_benefit`, `delivery_benefit_lost`), immutable owner attestation (`kind`, `actor`, `epoch`, `recorded_at`), deterministic `proposalSeal()`, strict structural/conservation/proportional-discretionary `verify()`, customer-safe `customerScenarios()` (stripping all private override metadata and unsafe JS integers), and owner-only `studioSummary()` for P4E2B2.
  3. Extended `App\Pricing\Advanced\AdvancedEvaluator` (`evaluateOverride()`, `eligibleOptions()`, `materializeDiscretionaryLines()`) and `PricingException::conflict()` while keeping automatic `evaluate()` / `evaluateWithMetrics()` unchanged: validates genuine alternative eligibility/compatibility/coupon/scope/schedule/availability, computes deterministic proportional largest-remainder whole-taka discretionary unit allocations (tie-breaking by `sku_id ASC, edition_id ASC, ordinal ASC`), replaces all automatic delivery benefits with explicit disclosure, and handles unknown-zone two-scenario binding vs delivery zone resolution requirement.
  4. Added `application/tests/PromotionalOverrideFoundationTest.php` with independent fixed expected values covering alternative offers/stacks, invalid/incompatible/expired/capacity/coupon/scope rejections, discretionary unequal prices/ties/zero/full/bounds/94-bit arithmetic, delivery-benefit-loss and higher-payable disclosure, unknown-zone two-scenario binding, replay/tampering negative controls, and customer-safe vs Studio serialization.
- Executed verification (pinned Docker PHP `8.4.28` / MariaDB `11.4.14`):
  - `vendor/bin/pint --test`: PASS (`163` files).
  - `vendor/bin/phpstan analyse --no-progress --memory-limit=512M`: `[OK] No errors`.
  - Focused PHPUnit (`PromotionalOverrideFoundationTest`, `AdvancedFoundationTest`, `AdvancedEvaluatorTest`, `NetPriceTest`): `OK (31 tests, 22425 assertions)`.
  - Gitleaks pre-commit scan: `0` leaks.
- Remaining work (Checkpoint 2): additive migration `020` (`TOTALS_V4`, `SEAL_V4`, `FINANCE_V4`), `Offers` / `Agreement` / `Quote` / `PendingOrders` / `Amendment` / `Lifecycle` / `StudioRead` / `CommerceController` transactional integration, downstream `Obligations` / `RetainedPricing` / `Delivery` integration, comprehensive SQL/HTTP/financial/concurrency/rollback/retry tests (all 20 mandatory scenarios + `FinanceUpgradeTest`), `docs/p4e2b1-review.md`, full pinned `dev/check.sh`, and exact-head hosted Foundation CI.
- Active behavior status: `config('commerce.advanced_promotions')` remains `false` by default; no routes, migrations, or order flows expose unfinished override behavior. Both outstanding mandatory P4 exit requirements remain open.
- Continuation: resume in the same worktree on `codex/p4-business-operations` at `3b26bc50b703ad5e91b971e4658d9913d2b7df9e`.

Planning snapshot: 74c1aa87744c1063867fbb69666e65b4cd04aa47

### 2026-12-15 — P4E2B1 completed and verified (ready for independent ChatGPT review)
- Context revision consumed: `74c1aa87744c1063867fbb69666e65b4cd04aa47` (explicit P4E2B1 authorization & D3 commercial clarifications; Checkpoint 1 synced at `1c3e288a6e1195fee14df4da9b7b6db74073ea5f`; all six other shared documents unchanged at completion).
- Implementation branch / PR: `codex/p4-business-operations`, open Draft PR `#10` (`https://github.com/erajt571/inverno-website/pull/10`, base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`; verified dependency `b2c726b070691efd9fdbdd17ff6d491333434933`).
- Checkpoint commits on `codex/p4-business-operations` (remotely verified via `git ls-remote`):
  - Checkpoint 1: `3b26bc50b703ad5e91b971e4658d9913d2b7df9e` (pure canonical foundation: `OverrideRequest`, `OverridePrice` `bdt-net-v4`, `AdvancedEvaluator::evaluateOverride()` / `eligibleOptions()` / `materializeDiscretionaryLines()`, `PricingException::conflict()`, `PromotionalOverrideFoundationTest`).
  - Checkpoint 2 (final): `cee9634f80319f2ec93d01a390d979ebc00fc8ba` (additive migration `2026_12_15_000020_promotional_overrides.php` upgrading `TOTALS_V4`, `SEAL_V4`, `FINANCE_V4`; transactional integration across `Offers`, `Agreement`, `Quote`, `PendingOrders`, `Amendment`, `Lifecycle`, `StudioRead`, `CommerceController`; downstream D4 integration in `Obligations`, `RetainedPricing`, `Delivery`; `FinanceUpgradeTest`, `PromotionalOverrideIntegrationTest`, `lifecycle-worker.php`, and `docs/p4e2b1-review.md`).
- Verification evidence:
  - Pinned local `dev/check.sh` (PHP `8.4.28`, MariaDB `11.4.14`, Node `v24.24.0`, npm `11.21.3`, Composer `2.11.3`): Composer validate/platform/audit (`0` advisories), `npm ci --ignore-scripts` & `npm audit` (`0` vulnerabilities), Pint (`165` files PASS), PHPStan level 6 (`[OK] No errors`), intentional failing-assertion negative control (`exit 1`), `vue-tsc --noEmit`, `vite build` (`639` modules), migrations `001`–`020` up/rollback/up, and PHPUnit (`empty-order-history`: `1` test / `9` assertions; `studio-upgrade`: `1` test / `14` assertions; `finance-upgrade`: `1` test / `48` assertions; main suite: `221` tests / `29,198` assertions; combined **224 tests, 29,269 assertions**, `0` failures/errors/warnings/risky/skipped).
  - Exact-head hosted Foundation CI (Run `49569687345`, Job `152631527274`, `headSha: cee9634f80319f2ec93d01a390d979ebc00fc8ba`, `https://github.com/erajt571/inverno-website/actions/runs/49569687345`): **SUCCESS** (`3m26s`) — `Scan proposed history and prove detection`, `Run locked build and SQL checks` (executing full `dev/check.sh` on exact final head after dummy-string Gitleaks cleanup), `Verify the Studio session in Chrome`, `Verify storefront regression guard in Chrome`, and `Run docker compose down -v` all passed.
  - Gitleaks pre-commit scan: `0` leaks on both pushed commits.
  - Worktree cleanliness: clean (`git status --short` empty); local Docker stack torn down (`docker compose down -v`).
- Review deliverable: `docs/p4e2b1-review.md`.
- Boundaries preserved: P4E2B2 UI, Promotion Creator UI, P4F, P4G, production activation/deployment, PR merge, real data/campaigns, and spend remain unauthorized and untouched. `config('commerce.advanced_promotions')` remains `false` by default (`Offers::overrideEnabled()` guarded). Both outstanding mandatory P4 exit requirements remain explicitly open.
- Execution Engine: Antigravity Gemini 4 Neon (Extra High). Stopped after P4E2B1 awaiting independent ChatGPT review and subsequent explicit owner authorization.

Planning snapshot: 1c3e288a6e1195fee14df4da9b7b6db74073ea5f

### 2026-12-16 — P4E2B2 Checkpoint 1: Mandatory R1 preserved-override provenance and R2 single-campaign enforcement (in progress — intermediate checkpoint)
- Context revision consumed: `0aa2ecc5833e094bc91d621ff6a0f6b6d937484c` (`protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `506c0612bf848f77885e61efc547e86a290c9ecc`, `development.md` `45323594052c36b13f187ee7339062789bb8a1af`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`).
- Implementation branch / PR: `codex/p4-business-operations`, open Draft PR `#10` (base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
- Dependency -> Checkpoint 1 pushed SHA: `cee9634f80319f2ec93d01a390d979ebc00fc8ba` -> `5357c5006f90f014025aaf6abe1849b6f3ab58a9` (remotely verified via `git ls-remote`; clean worktree; pushed with `[skip ci]` as an intermediate checkpoint).
- Completed in Checkpoint 1:
  1. **R1 truthful preserved-override comparison & provenance (`bdt-net-v5`)**: Added additive `App\Pricing\Advanced\PreservedOverridePrice` (`bdt-net-v5`), `AdvancedEvaluator::evaluatePreservedOverride()`, `Agreement::liveAutomaticComparison()`, updated `Agreement::amendOverride()` / `Agreement::replay()` (`replayPreservedOverride()`), `Amendment`, `Lifecycle`, `Offers::used()`, `Obligations`, `Delivery`, and `RetainedPricing`, plus additive migration `application/database/migrations/2026_12_16_000021_preserved_override_provenance.php` (`TOTALS_V5`, `SEAL_V5`, `FINANCE_V5`). Preserved override amendments now explicitly separate: (a) immutable `origin_comparison` and `origin_attestation` (anchored by `origin_revision` + SHA-256 `origin_seal`), (b) `prior_comparison` (actual prior payable vs proposed payable, anchored by `prior_revision` + `prior_seal`), (c) `historical_automatic` (`status: 'equivalent'` with exact full-offer comparison — e.g., BDT 1,640 vs preserved BDT 1,760 on the mandatory regression — ONLY when original applicable rules yield identical winners/discounts/delivery/original-line segments with zero discount on added lines, else explicit `status: 'basis_differs'` with `scenarios: null, comparison: null`), (d) `amendment_attestation` (recording `commercial_terms_changed`, `renewed_agreement_recorded`, current `actor`/`epoch`, and server `recorded_at` without fabricating fresh override `higher_payable_agreed` or `delivery_benefit_loss_agreed` claims), and (e) optional preview-only `compare_live_automatic: true` returning `proposal.live_automatic_alternative` separately (refused on commit). Historical `bdt-net-v4` records remain sealed and untouched; customer-safe projections strip all provenance/comparison/attestation/segment/coupon data.
  2. **R2 single-campaign manual alternative selection**: Enforced `count($campaigns) === 1` for newly selected manual alternatives across `OverrideRequest::alternative()` / `fromInput()`, `AdvancedEvaluator::eligibleOptions()` / `evaluateOverride()`, Studio HTTP quotes/edits, and MariaDB `SEAL_V5` (`bdt-net-v4` inserts), while preserving automatic compatible multi-campaign stacks, historical `bdt-net-v4` multi-campaign replay (`OverrideRequest::fromStoredData()` + `allowHistoricalMultiCampaign: true`), and preserved `bdt-net-v5` amendments over pre-R2 multi-campaign records (including chained `v4 -> v5 -> v5` edits).
  3. **Regression & upgrade tests**: Updated `PromotionalOverrideFoundationTest`, extended `PromotionalOverrideIntegrationTest` with the mandatory R1 example (`BDT 1,200` A, `20%` C1 vs `10%` C2, `+BDT 600` B, `BDT 80` delivery -> preserved `BDT 1,760` vs equivalent historical `BDT 1,640`), discarded delivery benefit, `basis_differs`, unknown-zone resolution, contact-only edit, changed owner epoch, explicit live automatic comparison & repricing, SQL `SEAL_V5` and PHP `Agreement::replay()` tampering controls, and HTTP single-campaign enforcement; extended `FinanceUpgradeTest` with `020 -> 021` upgrade over populated `v1/v2/v3/v4` + historical pre-R2 multi-campaign `bdt-net-v4` + chained `v4 -> v5 -> v5` edits + partial trigger refusal + downgrade refusal.
- Executed verification (pinned Docker PHP `8.4.28` / MariaDB `11.4.14`):
  - `vendor/bin/pint --test`: PASS (`167` files).
  - `vendor/bin/phpstan analyse --memory-limit=1G --no-progress`: `[OK] No errors`.
  - Migrations `001`–`021` `migrate:fresh`, `migrate:rollback`, `migrate`: PASS.
  - PHPUnit (`--fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite`): `empty-order-history` (`1` test / `9` assertions), `studio-upgrade` (`1` test / `14` assertions), `finance-upgrade` (`1` test / `64` assertions), `PromotionalOverrideFoundationTest` (`6` / `132`), `PromotionalOverrideIntegrationTest` (`10` / `621`), `AdvancedFoundationTest` (`6` / `82`), `AdvancedEvaluatorTest` (`15` / `22,192`), `AdvancedPersistenceTest` (`7` / `219`), `AdvancedAfterSalesD4Test` (`10` / `274`), `AdvancedIntegrationTest` (`3` / `184`), `NetPriceTest` (`4` / `31`), `WorkflowTest` (`25` / `424`), `DeliveryTest` (`6` / `143`), `AfterSalesTest` (`14` / `192`) — combined **109 tests, 24,581 assertions**, `0` failures/errors.
  - Gitleaks pre-commit scan: `0` leaks.
- Remaining work:
  - **Checkpoint 2**: Inverno Studio integration (template-first Promotion Creator with advanced templates + compatibility + server preview; Instagram order creation & amendment with corrected D3/R1/R2/L2; D4 partial delivery & voluntary/merchant-fault return previews/consent in `Delivery.vue` and `CaseDetail.vue`; iPhone mobile verification + synthetic mobile browser journeys).
  - **Checkpoint 3**: Edition II customer-facing promotion integration (product/collection, bag, checkout, private order status), responsive synthetic browser QA (`320`, `390`, `430`, `1440` + default-disabled vs synthetic-enabled), full pinned `dev/check.sh`, exact-head hosted Foundation CI, and `docs/p4e2b2-review.md`.
- Boundaries preserved: `config('commerce.advanced_promotions')` remains `false` by default; both mandatory P4 exit requirements remain explicitly open.
- Continuation: resume in the same worktree on `codex/p4-business-operations` at `5357c5006f90f014025aaf6abe1849b6f3ab58a9` (Execution Engine: Antigravity Gemini 4 Neon Extra High).

Planning snapshot: 0aa2ecc5833e094bc91d621ff6a0f6b6d937484c

### 2026-12-16 — P4E2B2 Checkpoint 2: Inverno Studio advanced promotions, D3/R1/R2 overrides and D4 delivery/return integration (in progress — intermediate checkpoint)
- Context revision consumed: `1b69c599d6c7bf2e382a0d42b370598e2ed92d77` (all six normative documents unchanged from `0aa2ecc5833e094bc91d621ff6a0f6b6d937484c`).
- Implementation branch / PR: `codex/p4-business-operations`, open Draft PR `#10` (base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
- Checkpoint 1 -> Checkpoint 2 pushed SHA: `5357c5006f90f014025aaf6abe1849b6f3ab58a9` -> `9bdc6a8b3fad2e696809a595794dcad9ca968fc9` (remotely verified via `git ls-remote`; clean worktree; pushed with `[skip ci]` as an intermediate checkpoint).
- Completed in Checkpoint 2:
  1. **Guarded Studio backend contracts**: Added `/desk/compatibility` route (`routes/studio.php`) and `Offers::compatibilityListing()`, wired `/desk/offer` to `Offers::changeAdvanced()` ONLY when `Offers::advancedEnabled()` is true (default-disabled `false` stays simple-only and rejects advanced types/compatibility/overrides), added `effective_state` (`draft`, `scheduled`, `active`, `paused`, `ended`, `exhausted`) to `Offers::listing()`, added server-computed plain-language `explanation` (`qualified`, `reason`, `best_note`) to `Offers::preview()`, added sealed offer names + per-line net summaries to `AdvancedPrice::studioScenarios()` & `Agreement::offerNames()`, and exposed `advanced`, `compatibility`, `overrides_enabled`, and `terms.pricing_version` in `StudioRead`.
  2. **Template-first Promotion Creator & Compatibility (`Offers.vue`)**: Extended existing Studio creator with commercial-outcome templates (`percent`, `fixed`, `delivery`, plus `bxgy` and `mix_match` when `advanced` is true), progressive disclosure for scopes/exclusions/separate reward scopes/minimums/schedule/caps/priority, honest D5 rounding & D6 aggregate mix-and-match copy, authoritative server preview explaining why a basket qualifies or fails, explicit review gate before publish, effective status pills, lifecycle actions reassuring that pausing/ending never alters agreed orders, and plain-language published compatibility pairing without allowing unrestricted stacking.
  3. **Instagram order creation & amendment (`Editor.vue`, `Summary.vue`, `Detail.vue`, `core.ts`)**: Automatic best pricing remains default; unobtrusive collapsible `Offer & price adjustment` panel supports `automatic`, single-campaign `alternative` (R2, server-provided options), and whole-taka `discretionary` overrides with reason allowlist, owner attestation notice, mandatory separate higher-payable & lost-delivery-benefit consent checkboxes, truthful R1 preserved-override provenance & comparison (`prior_comparison`, `origin_comparison`, `historical_automatic` equivalent vs `basis_differs`, separate `Compare with today's live automatic offers`), L2 `pricing_basis` disclosure & explicit reprice, stale `409 Review changed terms` in-place quote refresh resetting consents while preserving inputs, and multi-campaign/discretionary rendering in `Summary.vue` and `Detail.vue`.
  4. **D4 delivery & return integration (`Delivery.vue`, `CaseDetail.vue`)**: Integrated authoritative `/desk/preview` + bound HMAC fingerprint consent for partial delivery acceptance on advanced/discretionary promotional orders (never computing binding liability client-side; displaying retained-basket calculation and suppressed liability increases while keeping verified courier collection separate) and for promotional returns (defaulting to `original_net`, offering safeguarded `retained_basket` only on eligible voluntary returns, disabling with server `blocked_reason` on merchant-fault `wrong`/`defect` returns, and never exposing `retained_basket` for unconditional discretionary discounts).
- Executed verification:
  - Pinned Docker PHP `8.4.28` / MariaDB `11.4.14` / Node `24.24.0`: `vendor/bin/pint --test` (`169` files PASS), `vendor/bin/phpstan analyse` (`[OK] No errors`), `npm run typecheck` (`vue-tsc --noEmit` PASS), `npm run build` (`vite build`, `640` modules PASS), and PHPUnit (`StudioAdvancedUiTest` `2` / `130`, `AdvancedIntegrationTest` `3` / `185`, `PromotionalOverrideIntegrationTest` `10` / `621`, `AdvancedAfterSalesD4Test` `10` / `274` — `25` tests, `1,210` assertions, `0` failures).
  - Synthetic mobile-browser Studio verification (`application/tests/p4e2b2Studio.mjs` via Playwright/Chromium Edge with virtual WebAuthn passkey at `390×844` and `320×640`): **ALL 8 STAGES PASSED (`0` page/console errors, `0` horizontal overflow at 390px and 320px)** covering default-disabled hiding, BxGy creation + ineligible/eligible preview + publish + compatibility + schedule/pause/resume/end, automatic direct & pending IG orders, R2 single-campaign alternative override + higher-payable consent, R1 preserved amendment + live compare + reprice, discretionary override + lost-delivery consent, stale `409` proposal recovery, D4 partial delivery acceptance, voluntary `retained_basket` return, merchant-fault protection, and discretionary `original_net`-only return. Synthetic visual captures inspected in `local-only/p4e2b2/`.
  - Gitleaks pre-commit scan: `0` leaks.
- Remaining work (**Checkpoint 3**): Edition II customer-facing promotion integration (product/collection, bag, checkout, private order status), responsive synthetic browser QA (`320`, `390`, `430`, `1440`, reduced motion, keyboard, AG-01/02/03 storefront guard, synthetic-enabled vs default-disabled), full pinned `dev/check.sh`, exact-head hosted Foundation CI, `docs/p4e2b2-review.md`, and final `development.md` sync.
- Boundaries preserved: `config('commerce.advanced_promotions')` remains `false` by default; both mandatory P4 exit requirements remain open; Chromium emulation is not physical iPhone/Safari qualification.
- Continuation: resume in the same worktree on `codex/p4-business-operations` at `9bdc6a8b3fad2e696809a595794dcad9ca968fc9` (Execution Engine: Antigravity Gemini 4 Neon Extra High).

Planning snapshot: 1b69c599d6c7bf2e382a0d42b370598e2ed92d77

## 2026-12-16 — P4E2B2 Completed (Checkpoint 3, Full Verification & Exact-Head Hosted Foundation CI)

- **Execution Engine**: Antigravity Gemini 4 Neon Extra High (exclusive worktree writer; stopped after P4E2B2 handoff pending independent ChatGPT review and explicit owner authorization).
- **Consumed context baseline**: Initial explicit authorization at `0aa2ecc5833e094bc91d621ff6a0f6b6d937484c` (Checkpoint 1 synced `1b69c599d6c7bf2e382a0d42b370598e2ed92d77`; Checkpoint 2 synced `65f8d171c8411b42919dbf5d88cba8438d40d73f`). All six normative context documents unchanged across P4E2B2 (`protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `506c0612bf848f77885e61efc547e86a290c9ecc`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`).
- **Branch / PR / Dependency & Three Verified Checkpoints**:
  - Branch: `codex/p4-business-operations`, Draft PR `#10` (`https://github.com/erajt571/inverno-website/pull/10`, base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
  - Conditionally accepted dependency (P4E2B1): `cee9634f80319f2ec93d01a390d979ebc00fc8ba`.
  - **Checkpoint 1** (`5357c5006f90f014025aaf6abe1849b6f3ab58a9`, remotely verified): R1 truthful preserved-override comparison & provenance (`PreservedOverridePrice` `bdt-net-v5`, migration `021` `TOTALS_V5`/`SEAL_V5`/`FINANCE_V5`) + R2 single-campaign manual alternative selection preserving pre-R2 multi-campaign `bdt-net-v4` historical replay.
  - **Checkpoint 2** (`9bdc6a8b3fad2e696809a595794dcad9ca968fc9`, remotely verified): Inverno Studio template-first advanced promotion authoring, compatibility management, Instagram D3/R1/R2/L2 orders & amendments, D4 partial delivery & returns, and mobile browser journeys (`p4e2b2Studio.mjs`, 8/8 stages pass at `390×844` & `320×640`).
  - **Checkpoint 3 (Final)** (`b4d4e7cb6be534a1d6e6758fae693993e3cdc4d2`, pushed without `[skip ci]` and remotely verified via `git ls-remote`): Edition II customer-facing promotion presentation (product/collection disclosures, bag/checkout authoritative quotes & qualifying guidance, guest `403` override rejection, post-delivery original promotional terms without private leaks), `StorefrontPromotionPresentationTest`, `p4e2b2Storefront.mjs`, and `docs/p4e2b2-review.md`.
- **Pinned Local Verification (`dev/check.sh` on fresh Docker stack, PHP `8.4.28`, MariaDB `11.4.14`, Node `24.24.0`, npm `11.21.3`, Composer `2.11.3`)**:
  - `composer validate --strict`, `check-platform-reqs`, `audit --locked` (`0` advisories); `npm ci --ignore-scripts`, `npm audit` (`0` vulnerabilities); Pint (`170` files PASS); PHPStan level 6 (`0` errors); failing assertion negative control (`exit 1`); `vue-tsc` (`0` errors); `vite build` (`640` modules PASS); migrations `001`–`021` up/rollback/up PASS.
  - Full PHPUnit suite: **230 tests, 29,722 assertions** PASS (`empty-order-history`: `1`/`9`; `studio-upgrade`: `1`/`14`; `finance-upgrade`: `1`/`64`; main suite: `227`/`29,635`; `0` failures/errors/warnings/risky/skipped).
  - Local Chromium/Edge Playwright suites (`0` console/page errors, `0` horizontal overflow): `browser.mjs` PASS (`390×844`); `storefrontGuard.mjs` PASS (AG-01 7 viewports + DPR + reduce/nojs, AG-02, AG-03); `p4e2b2Studio.mjs` PASS (8/8 stages, `390×844` & `320×640`); `p4e2b2Storefront.mjs` PASS (3/3 stages across `320×640`, `390×844`, `430×932`, `1440×900`, reduced motion, keyboard, default-disabled vs synthetic-enabled vs post-disable historical preservation).
  - Synthetic visual evidence: 12 synthetic PNG screenshots captured and inspected in gitignored `local-only/p4e2b2/` (`studio-*.png` × 6, `customer-*.png` × 6); zero private data, excluded from Git history.
  - Gitleaks pre-commit scan: `0` leaks across all 3 checkpoints.
- **Exact-Head Hosted Foundation CI**:
  - Run ID `49634773908` (`https://github.com/erajt571/inverno-website/actions/runs/49634773908`), Job `verify` ID `152865307353` (`https://github.com/erajt571/inverno-website/actions/runs/49634773908/job/152865307353`) on exact `headSha` `b4d4e7cb6be534a1d6e6758fae693993e3cdc4d2`: **SUCCESS** (`4m28s`) — `Scan proposed history and prove detection`, `Run locked build and SQL checks`, `Verify the Studio session in Chrome`, `Verify storefront regression guard in Chrome`, and `Run docker compose down -v` all passed.
- **Activation Boundary, Caveats & Open Gates**:
  - `config('commerce.advanced_promotions')` remains hardcoded `false` in `application/config/commerce.php`; no real campaigns, inventory, or customer data activated.
  - Physical-device qualification (physical iPhone / iOS Safari WebKit / Safari WebAuthn / mobile keyboard / live host) was **not** executed; headless Chromium emulation is not physical-device signoff.
  - Both mandatory P4 exit requirements remain explicitly open: (1) subsequent returns of accepted replacement merchandise; (2) expanded resolved-case receipt/refund corrections beyond bounded reviewed gross.
  - Local Docker stack torn down (`docker compose -p inverno-p1 -f compose.yaml down -v`); `codex/p4-business-operations` worktree is clean and synchronized. Awaiting independent ChatGPT review (`docs/p4e2b2-review.md`) and explicit owner authorization before any subsequent phase.

Planning snapshot: 65f8d171c8411b42919dbf5d88cba8438d40d73f

### 2026-12-16 — P4X1 Checkpoint 1: Canonical accepted-replacement source identity, liability attribution and version-5 replay (in progress — intermediate checkpoint)
- Context revision consumed: `50d81771edfb7fd64682edcc927d60f0c39db017` (`protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `05b588642cc18e94291b4055fabfd04a4674e869`, `development.md` `5456517c36e14a3a637407bdcad169e8f90d3a84`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`).
- Implementation branch / PR: `codex/p4-business-operations`, open Draft PR `#10` (base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
- Accepted dependency -> Checkpoint 1 pushed SHA: `b4d4e7cb6be534a1d6e6758fae693993e3cdc4d2` -> `313f6b5b3e05ac35ae91f4d983de6ffe76eb5d6f` (remotely verified via `git ls-remote`; clean worktree; pushed with `[skip ci]` as an intermediate checkpoint).
- Completed in Checkpoint 1:
  1. **Canonical source identity (`App\Finance\CaseOrigin`)**: Immutable version-1 source identity binding `(order_id, kind='replacement', parent_case, shipment, outcome, line, sku_id, edition_id, unit_price, accepted_quantity, source_day, depth)` with strict monotonic order (`parent_case < shipment < outcome < case_no`), bounded depth (`MAX_DEPTH = 16`), cross-order/future/forged/cycle rejection, and SHA-256 `origin_seal` over `parcel_reports.details`.
  2. **Additive immutable schema & SQL triggers (`application/database/migrations/2026_12_16_000022_replacement_returns.php`)**: Added `case_origins` table with foreign keys to `(order_id, entry)` in `parcel_reports`, `skus`, `editions`, `operations`, `CHECK` constraints enforcing monotonic ordering and bounds, `origin_INSERT` / `origin_UPDATE` / `origin_DELETE` immutability and provenance triggers, and `case_origin_guard` on `financial_events` enforcing version-5 allocation sealing, non-oversubscription, no `promotion_adjustment` on child cases, and blocking parent replacement `outcome` correction when a committed child exists. Preserves all pre-022 history untouched and refuses downgrade once replacement return history exists.
  3. **Source-qualified eligibility, attribution & liability conservation (`App\Finance\CaseBook`, `App\Finance\Ledger`)**: Separated original parcel eligibility/ranges/D4 maps from replacement eligibility (`eligibleReplacements()`, deterministic hole-preserving `replacementRanges()`), implemented `sourceLiabilities()` deducting child credits exclusively from the parent replacement shipment's effective merchandise liability (never re-crediting original merchandise or crediting replacement delivery fee as merchandise; enforcing nonnegative merchandise and total liability per source), enforced parent `outcome`/direct `collection`/reviewed-withdrawal dependency guards, required ancestor collection verification before child `dispatch`/`resolve`, preserved existing refund deadlines, added `allocation.version = 5` replay and `case_origins` verification in `Ledger::read()`, and preserved byte-identical replay for all pre-P4X1 `v1`–`v4` financial histories.
  4. **Safety gate**: `CaseStock::prepare()` intentionally rejects `origin` (`422`) in Checkpoint 1 so incomplete live transactional/UI flows stay inaccessible until Checkpoint 2.
  5. **Focused verification (`ReplacementReturnFoundationTest`, `FinanceUpgradeTest`, `InventoryTest`)**: Independently verified mandatory golden examples (BDT 1,200+80 -> BDT 1,000+80 -> defect return -> T=160, refund=1,000; subsequent exchange at BDT 1,350 + depth-2 grandchild return), same-SKU multi-replacement distinction, partial replacement acceptance disjoint from `back`, replacement receipt 72h window, D4 promotional isolation, refund deadline preservation, parent dependency guards, version-5 replay, MariaDB & PHP tampering negative controls, and populated `021 -> 022` upgrade / partial-DDL / downgrade refusal.
- Executed verification (pinned Docker PHP `8.4.28`, MariaDB `11.4.14`):
  - `vendor/bin/pint --test`: PASS (`173` files).
  - `vendor/bin/phpstan analyse --no-progress --memory-limit=512M`: `[OK] No errors`.
  - Migrations `001`–`022` `migrate:fresh` / `migrate:rollback` / `migrate`: PASS.
  - PHPUnit (`--fail-on-warning --fail-on-risky --fail-on-skipped --fail-on-empty-test-suite`): `empty-order-history` (`1`/`9`), `studio-upgrade` (`1`/`14`), `finance-upgrade` (`1`/`73`), and focused suite (`ReplacementReturnFoundationTest`, `AfterSalesTest`, `DeliveryTest`, `AdvancedAfterSalesD4Test`, `SettlementTest`, `FinanceTest`: `50`/`997`) — combined **53 tests, 1,093 assertions**, `0` failures/errors.
  - Gitleaks pre-commit scan: `0` leaks.
- Remaining work (**Checkpoint 2**): wire transactional `CaseStock::lock()` / `CaseStock::prepare()` and `Ledger::record()` (`case_origins` atomic persistence + consent fingerprint), REDX settlement integration & blocked correction evidence tests, two-connection concurrency / rollback / authorization / committed-retry / HTTP integration tests (`ReplacementReturnIntegrationTest`), Studio UI (`Cases.vue`, `CaseDetail.vue`, `Inspection.vue`, `Delivery.vue`, `core.ts`), customer-safe status projection (`guest.blade.php`), synthetic mobile browser journeys (`390` & `320` CSS px), full pinned `dev/check.sh`, `docs/p4x1-review.md`, exact-head hosted Foundation CI, and final `development.md` sync.
- Boundaries preserved: `config('commerce.advanced_promotions')` remains `false`; P4X2 resolved-case receipt/refund corrections remain separate and unauthorized; no PR merge, deploy, activation, or spend.
- Continuation: resume in the same worktree on `codex/p4-business-operations` at `313f6b5b3e05ac35ae91f4d983de6ffe76eb5d6f` (Execution Engine: Antigravity Gemini 4 Neon Extra High).

Planning snapshot: 50d81771edfb7fd64682edcc927d60f0c39db017

## 2026-12-16 — P4X1 Checkpoint 2 complete (Antigravity Gemini 4 Neon Extra High — ready for independent ChatGPT review)
- **Consumed context**:
  - Initial P4X1 authorization read: `origin/context/live` `50d81771edfb7fd64682edcc927d60f0c39db017` (`docs/context/planning.md` blob `05b588642cc18e94291b4055fabfd04a4674e869`, entry `## 2026-12-16 — P4X1 explicitly approved (Antigravity Neon Extra High)`).
  - Pre-Checkpoint 2 verified revision: `0d85033302103570bb4a25788cc99b9971e02324` (`docs/context/protocol.md` `d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57`, `planning.md` `05b588642cc18e94291b4055fabfd04a4674e869`, `build-baseline.md` `e934e815e8b5e2c375f1de3d63c57de8159ee419`, `studio-specification.md` `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, `technical-architecture.md` `bc8774c5666a9941868aa41fe2aff02681874557`, `integrated-preproduction-audit.md` `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, `development.md` `e8182ac4de1d387df6c3bc2b4e5b57ee6d9b4700`).
- **Branch / PR / Dependency / Checkpoint SHAs**:
  - Branch: `codex/p4-business-operations` (Draft PR `#10`, open/draft/unmerged, base `main` `9cac7cdb529b033b77dfae83b3826c97b6d901c9`).
  - Accepted P4E2B2 dependency: `b4d4e7cb6be534a1d6e6758fae693993e3cdc4d2`.
  - Checkpoint 1 SHA (remotely verified, synced at `0d85033302103570bb4a25788cc99b9971e02324`): `313f6b5b3e05ac35ae91f4d983de6ffe76eb5d6f`.
  - Final Checkpoint 2 SHA (remotely verified via `git ls-remote`, pushed without `[skip ci]`): `1847c805f2238f87d873ece327009517c4cdd653`.
  - Review document: `docs/p4x1-review.md`.
- **Completed P4X1 Checkpoint 2 deliverables**:
  - **Transactional stock & ledger integration (`application/app/Finance/CaseStock.php`, `application/app/Finance/Ledger.php`)**:
    - Sorted SKU locking (`CaseStock::lock()`) covers original order SKUs, active replacement SKUs, `case_origins.sku_id` (guarded with `Schema::hasTable('case_origins')` for pre-022 upgrades), incoming `$payload['origin']['sku_id']`, and proposed replacement SKUs before locking `orders`.
    - Live child `request` path validates canonical `origin`, requires `source === 'accepted'`, canonicalizes via `CaseBook::canonicalOrigin()`, and atomically persists + verifies `case_origins` inside the single-level transaction immediately before `financial_events` insertion (`case_origin_guard` SQL trigger).
  - **Studio mobile workflow (`Cases.vue`, `CaseDetail.vue`, `Inspection.vue`, `Delivery.vue`, `core.ts`)**:
    - Preserves fast original-order returns (no extra parcel picker unless eligible accepted replacements exist).
    - Adds plain-language `Delivered parcel` picker (`Original delivery`, `First replacement`, `Later replacement`, piece/variant, delivery date, agreed historical price, remaining eligible quantity), child origin banner (`From First replacement (Case N) · Delivered YYYY-MM-DD`), source-specific credit summary, sealed item labels in inspection, open-queue visibility in `/cases` over resolved parents, and parent `Delivery.vue` outcome/collection dependency locks.
  - **Private customer order status (`application/resources/views/guest.blade.php`)**:
    - Displays `"Return of replacement"` / `"Exchange of replacement"`, `"Returned piece · <name>"`, agreed credits/charges, replacement tracking, current total, verified receipts/refunds, and refund deadlines without exposing internal IDs, `case_origins`, `source_liabilities`, proofs, notes, or promotional internals.
  - **Comprehensive integration tests (`application/tests/ReplacementReturnIntegrationTest.php`, updated `ReplacementReturnFoundationTest.php`)**:
    - Mandatory golden Example 1 (BDT 1,280 -> 1,160 -> 160 / refund 1,000), committed retry idempotency, Studio `/cases` queue visibility over resolved parent, subsequent exchange with different price + shortage + cancellation release + fractional receipts/refunds + REDX settlement conservation + blocked reviewed withdrawal + chained depth-2 wrong-item return, partial replacement acceptance disjoint from `back`, real two-connection MariaDB concurrency races (`lifecycle-worker.php`) on accepted replacement unit & scarce stock + mid-transaction `outbox` trigger rollback, real HTTP `/desk/read`, `/desk/preview`, `/desk/change` with real WebAuthn passkey auth + unauthenticated + revoked owner epoch + stale order/finance rejections, real HTTP `GET /order/status` leakage checks, discretionary `bdt-net-v4` isolation, and `commerce.advanced_promotions === false` default guard.
- **Verification evidence**:
  - **Pinned local pipeline (`dev/check.sh` on fresh ephemeral MariaDB 11.4.14, PHP 8.4.28, Node v24.24.0, npm 11.21.3, Composer 2.11.3)**:
    - `composer validate --strict`, `composer check-platform-reqs`, `composer audit --locked`: PASS (0 advisories).
    - `npm ci --ignore-scripts`, `npm audit --audit-level=moderate`: PASS (0 vulnerabilities).
    - `vendor/bin/pint --test` (`174` files): PASS; `vendor/bin/phpstan` (level 6): `[OK] No errors`; intentional failing assertion negative control: PASS (`1`); `vue-tsc --noEmit` & `vite build` (`640` modules): PASS; migrations `001`–`022` up/rollback/up: PASS.
    - PHPUnit: `empty-order-history` **1 test / 9 assertions**, `studio-upgrade` **1 test / 14 assertions**, `finance-upgrade` **1 test / 73 assertions**, main suite **238 tests / 29,944 assertions** -> **Combined total: 241 tests, 30,040 assertions — OK**.
    - Downgrade refusal empirically confirmed (`Preserve replacement return history.`) when populated `case_origins` history exists.
  - **Synthetic mobile browser journeys (`application/tests/p4x1Studio.mjs`, Playwright + Edge Chromium, virtual WebAuthn passkey, `advanced_promotions = false`, `390×844` and `320×640` CSS px)**:
    - **PASS**: Journey 1 (accepted-replacement defect return on resolved parent, BDT 1,280 -> 760 -> 160, `/cases` queue, customer status zero leakage) & Journey 2 (subsequent exchange BDT 1,800 + 80 -> 2,040, parent `Delivery.vue` lock, chained `"Later replacement"`, customer status zero leakage) — **0 console errors, 0 page errors, 0 horizontal overflow**.
    - Gitignored local visual captures (inspected locally, outside Git): `local-only/p4x1/p4x1-request-390.png`, `p4x1-approve-390.png`, `p4x1-guest-return-390.png`, `p4x1-parent-locked-390.png`, `p4x1-chained-exchange-390.png`, `p4x1-guest-exchange-390.png`.
  - **Exact-head hosted Foundation CI (GitHub Actions)**:
    - Workflow `Foundation`, Run ID `49649142155` (`https://github.com/erajt571/inverno-website/actions/runs/49649142155`), Job `verify` ID `152916784183` (`4m24s`), exact `headSha` `1847c805f2238f87d873ece327009517c4cdd653` — **`conclusion: success`** (Gitleaks scan + detection proof, locked build + SQL checks, Chrome Studio session, Chrome storefront regression guard, Docker teardown all green).
  - Local pre-commit Gitleaks scan: `0` leaks. Local Docker stack (`inverno-p1`) torn down cleanly (`docker compose down -v`). Worktree clean.
- **Explicit status & retained exclusions**:
  - **P4X1 (first mandatory P4 exit requirement) is implemented and ready for independent ChatGPT review.**
  - **P4X2 (broader resolved-case receipt and refund corrections) remains explicitly retained as an outstanding mandatory P4 exit requirement.**
  - Local browser verification used Chromium emulation (not physical iPhone / Safari WebKit hardware qualification). `commerce.advanced_promotions` remains `false` by default; PR `#10` remains draft/unmerged; all P4F/P4G/P5/P6 and pre-launch gates remain intact. Work stopped pending independent ChatGPT review and explicit owner authorization.

Planning snapshot: 0d85033302103570bb4a25788cc99b9971e02324

## 2026-12-16 — P4X2 checkpoint 1 pushed

- PR #10 open draft, codex/p4-business-operations remote verified da4b0ffd0eaec6e08da87cf01a506427a341c127 from accepted 1847c805f2238f87d873ece327009517c4cdd653. Clean tree. Seven pinned blobs in protocol, planning, development, Studio, architecture, audit, baseline order (abbreviated) d3b8b924, 5315a01f, 65f41372, f400979a, bc8774c5, 4bbd80c4, e934e815. Rechecked unchanged.
- Canonical Funds/Ledger/CaseBook v6 corrections, original refund clocks, financial-only case stage, sealed applied/blocked/cleared evidence, additive migration 023 alongside 022. Owner-locked HMAC preview and commit core included to verify SQL writes through the real operation boundary. Old unpreviewed submissions fail closed. No new Studio controls yet. Guest stage label included.
- Fresh isolated pinned MariaDB migration through 023. Populated FinanceUpgradeTest 1/76 and focused Finance, Delivery, AfterSales, Settlement, ReplacementReturnFoundation + Integration 48/949 passed including both golden examples, overdue child, spent/real-transfer blocks, poisha, replay, immutable SQL and downgrade checks. PHPStan clean, Pint 10 PHP files passed, hook Gitleaks clean.
- Continue on same branch for Studio and review queue, customer privacy, focused HTTP/races/rollback/settlement coverage, mobile journeys, full dev/check.sh, review document and exact-head hosted CI. No merge, deploy, promotion activation or launch approval. P4F/G, integrated exit and prior gates unchanged.

Planning snapshot: 1f0bbb40dc6504c42b5027feb276a2d74edf2738

## 2026-12-16 — P4X2 checkpoint 2 for independent ChatGPT review

- Verified codex/p4-business-operations remote head 1b358d2ed41cbeb319d27f001a684bdced644861. Its sole parent is checkpoint 1 da4b0ffd0eaec6e08da87cf01a506427a341c127. Draft PR #10 stays open and unmerged. Working tree clean with no unpushed work. Review document at docs/p4x2-review.md.
- Reconciled planning fd9baf1c against c3ea334b. Only the checkpoint status and CI recovery note changed. Seven snapshot blobs in protocol, planning, development, Studio, architecture, audit, baseline order are d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, 3bd1c8fe4b51052e634115bfc5e1014f7c2e1082, 0eff0b6a19cdb4c20706f8033e45ab5e81270d16, f400979ad796b54c13e8ec0f8e1c8287a94880ae, bc8774c5666a9941868aa41fe2aff02681874557, 4bbd80c440ee56e067ceb629852cd9e9e5b86050, e934e815e8b5e2c375f1de3d63c57de8159ee419.
- Resolved run 49667078204/job 152980914461 failure. InventoryTest now takes 023 down before 022 and restores it after 022. FinanceUpgradeTest follows that order and verifies populated replay and trigger refusal. Checked remaining direct 016/022/023 downgrade probes are intentional protected-history refusals. Migrations 016 and 022 unchanged.
- Studio payment history now previews direct correction effects, requires verified amount and private evidence, and links blocked tasks to the affected order and entry. Review decisions retained. Financial-only case follow-up, explicit resolution, safe guest balance and deadline. Verified golden A net 1180/due 100 and B net 260/refund 100 with overdue deadline preserved. Owner verification is manual. Ambiguous entitlement, conflicting clocks and consumed funds require review.
- Focused SQL, HTTP, real two-connection races, rollback, replay, seal tampering, frozen COD, chained replacement and settlement tests 8/230 passed. Local pinned dev/check.sh passed migration cycle, dependency and static checks, typecheck/build and all four strict PHPUnit groups 1/9 + 1/14 + 1/76 + 245/30151 = 248 tests, 30250 assertions. Gitleaks clean. Only the separately exercised manual Studio regression selector fixes differed from the local pipeline copy.
- Real synthetic Edge Chromium with virtual WebAuthn at 320x640 and 390x844 passed both complete P4X2 and P4X1 flows with zero console/page errors or detected overflow. Checked private screenshots outside Git in local-only/p4x2/. Initial slow and incomplete-asset fixture retries resolved on the complete fixture. Historical studioCommerce.mjs payments and cases passed, including the corrected post-resolution replacement eligibility expectation. Local Studio virtual passkey smoke passed. The local storefront guard initially failed on the reused mobile fixture and passed AG-01/02/03 on a fresh isolated database.
- Verified exact-head hosted Foundation success https://github.com/erajt571/inverno-website/actions/runs/49712963934 job 153137697801 (3m31s). Raw log confirms inventory legacy test and all four counts match local. Gitleaks scan and detection proof, locked build/SQL, Chrome Studio session, storefront regression guard and teardown all passed.
- Ready for independent review only. Advanced promotions false, no merge, deployment, production use, spend or approval of P4 exit. P4F/G, integrated exit, conditional BxGy copy, P5/P6 and existing catalogue, stock, rights, AUD-01, hosting, performance, backup/restore, physical iPhone/Safari and launch gates retained.

Planning snapshot: fd9baf1c1ab45d6460f106a5230533d1458d737e

## 2026-12-16 — P4F checkpoint 1 pushed (Claude Code Opus, exclusive writer)

- Read context/live a581bfdd2918b3032a8982035ee0fa8276f7b60c (owner approval of consolidated P4F/G). Verified dependency and PR #10 head 1b358d2ed41cbeb319d27f001a684bdced644861 before work. Pushed checkpoint 1 as 715aca8ab70bea4fb7333220530a1fd1e0634974 on codex/p4-business-operations; remote SHA verified.
- Canonical contract: Ledger::read now records, after each verified replayed event, recognized merchandise, customer delivery charges and accepted units by SKU (CaseBook::recognized / Delivery::acceptedSkus). Finalized accepted-unit credits (approved_at after inspection) reduce once on their own event; replacement merchandise counts only after its own accepted outcome; X2 financial-only events have zero merchandise delta. No second balance, no stored projection; replay failure aborts the report (no partial totals).
- Insights::report: inclusive Asia/Dhaka today/7d/30d/custom windows (max 366 days, start inclusive/end exclusive), Website/Instagram filter, signed event deltas per period (earlier periods never restated), accepted vs reductions vs net, delivery charges separate, direct receipts / courier-reported collections / completed refunds / reversals separate and never summed into sales, refund-due as-of snapshot, order cohort by source/status, best/least by net accepted units with listed zero-sales and stable name/ID ties. Only orders with an event in the window are replayed.
- CSV export (owner POST /desk/export): aggregate only, no contacts/references/proofs, UTF-8 BOM, CRLF, formula-safe text including leading whitespace/control characters, private no-store attachment.
- Settings: append-only versioned studio_settings (migration 024; pending 24h, confirmed 48h, low stock <=2 defaults, bounded), owner Operation + epoch, stale version 409, exact-retry idempotent, update/delete triggers refuse. Delivery fees/zones, policy terms and REDX settlement days unchanged (days shown read-only from RedxBook).
- Home: pending/confirmed overdue reminders and low-stock (verified active, explicit zero included, shortage/unknown separate) use the same predicates as the new orders overdue and stock low/unknown/shortage drilldowns. Alerts are derived; alert_reads stores read state by condition fingerprint only, never hides a queue; a changed condition reopens.
- Focused pinned-container evidence: InsightsTest 5/5 (golden 1200+80 then -400 split by Dhaka day from the real replayed timeline; real-clock baseline delta incl. courier 1280 and refund 400 separate; Dhaka midnight; bounds; CSV; settings; queue/link parity and alert read); StudioCommerceTest 12/12 incl. new passkey HTTP owner-only test; 73 finance/after-sales/replacement/settlement/delivery tests pass; Pint and PHPStan clean; migration 024 up/down/up. Full dev/check.sh and hosted CI not yet run for this head.
- Not yet done (checkpoint 2): Studio Home/Insights/Settings UI and drilldown navigation, structured business export with fresh passkey, privacy-gated synthetic product-view metric (disabled), mobile 320/390 + desktop browser checks, full pipeline and exact-head CI. Known limits to review: delivery-charge recognition for exchange/return fees uses case fee or replacement shipment fee; acceptance count uses positive merchandise deltas; Insights cost is O(orders with events in window) replays, host qualification pending.
- No P4G, merge, activation, deploy, spend or business-rule change.

Planning snapshot: a581bfdd2918b3032a8982035ee0fa8276f7b60c

## 2026-12-16 — P4F checkpoint 2 pushed; P4F ready for independent review (Claude Code Opus, exclusive writer)

- Context read a581bfdd2918b3032a8982035ee0fa8276f7b60c; own checkpoint 1 entry 2b90e5bc2b9a031aea0056f10e65b702bb9b9d01 (development.md only). Branch codex/p4-business-operations, Draft PR #10: checkpoint 1 715aca8ab70bea4fb7333220530a1fd1e0634974, checkpoint 2 855ddc2b5dc796cb1cde8d6dc9e20fc9a585fcbc (remote verified). Diff since accepted P4X2 1b358d2: 2 commits, Ledger/CaseBook/Delivery read hooks, Insights, StudioSettings, migration 024, controller/routes, Studio Vue views, tests.
- Checkpoint 2 Studio: Home reminder strips (new orders over N h, confirmed not packed over N h, low stock) link to the same server predicates; "Mark reminders seen" writes alert read state only and strips remain until the work is done. Insights view (period/source filters, net sales by delivery/return date, delivery charges separate, money movements labelled not sales, refund-due as-of, best/least incl zero-sales, cohort, aggregate CSV). Settings view (bounded reminder thresholds, operation key per change, stale conflict; REDX days, fees, zones, terms fixed and not editable; account/backup linked). Desktop Nav adds Insights/Settings; mobile reaches them from Home.
- Verification: exact-head hosted Foundation https://github.com/erajt571/inverno-website/actions/runs/49724936302 job 153177080581 success on 855ddc2 (main group OK 251 tests/30367 assertions, previous 245/30151 + 6 new). Checkpoint 1 head run 49724339406 success. Local pinned dev/check.sh on a fresh database passed: composer/npm audits, Pint 180 files, PHPStan no errors, intentional failure gate (1), typecheck/build, migration cycle incl. 024, strict PHPUnit groups 1/9 + 1/14 + 1/76 + 251/30367 (matches hosted). Focused: InsightsTest 5/5, StudioCommerceTest 12/12, 73 finance regression tests, vue-tsc typecheck and Vite build clean.
- Not done / open for review: no synthetic passkey Chromium 320/390/desktop journey for the new views was run (existing browser suites unchanged); structured business export with fresh passkey and the privacy-gated product-view metric were not built (remain disabled/absent, no capture); owner push/email transport not built (in-portal only, truthful). Review points: delivery-charge recognition for return/exchange fees (case fee or replacement shipment fee), acceptance count from positive merchandise deltas, replacement/partial/D4 retained-net insight cases covered by the canonical replay but not by dedicated insight tests, Insights cost O(orders with events in window) replays with host qualification pending, alert read is a single-owner global state.
- No P4G, merge, activation, deployment, spend or business-rule change. Independent P4F review and integrated P4 exit acceptance remain mandatory.

Planning snapshot: 2b90e5bc2b9a031aea0056f10e65b702bb9b9d01

## 2026-12-16 — P4F checkpoint 2b pushed; handoff for independent Codex review (Claude Code Opus, exclusive writer)

- Read context/live 3222feb025087c9b040c65db34a351c42954c461 (only planning.md continuation note changed since 1f409d8). Verified 855ddc2 remote, then pushed 7ef6f54d77b9b914a96c85057ba139940446bfac on codex/p4-business-operations (Draft PR #10), remote verified. P4F commits since accepted P4X2 1b358d2: 715aca8, 855ddc2, 7ef6f54.
- Added: dedicated Insights tests with independently derived expectations — partial acceptance (3 x Tk400 shipped, 2 accepted: +80000, fee 8000, units 2, courier 88000; refused-unit return gives no reduction); accepted exchange (Tk1200+80 original, Tk1000 replacement + Tk80 fee: reserved and in-flight replacement net 0, after its outcome accepted 220000, reductions 120000, net 100000, fees 16000, original units 0, replacement 1, accepted parcels 2, delivered orders 1, refunds 12000 separate, ledger total 116000 unchanged); D4 retained promotion (2 of 3 accepted 239900, original_net credit 119900, net 120000); every receipt/refund/reverse event asserted to leave merchandise, fees and units unchanged.
- Added: fresh-passkey business export POST /desk/business (OwnerOnly:fresh, 5 minutes, throttled; per-order window figures, stable order IDs, data dictionary; no contacts, references, proofs, tracking, guest links; private no-store). HTTP test: fresh ok, after 301 s 403, no order reference in output. Insights UI button verifies passkey first.
- Added: product detail views disabled (no capture route or storage); report returns enabled false/count null and UI states off pending privacy review; synthetic-only 30-minute session/product dedup counts views not people, excludes owner/bot (unit test).
- Verification: exact-head hosted Foundation https://github.com/erajt571/inverno-website/actions/runs/49739848476 job 153225667980 success on 7ef6f54 (main group OK 255 tests/30598 assertions). Local pinned dev/check.sh on a fresh database passed: audits, Pint 180 files, PHPStan no errors, failure gate (1), typecheck/build, migration cycle, strict groups 1/9 + 1/14 + 1/76 + 255/30598 (matches hosted). Focused Insights 9/9 + StudioCommerce 7/7, Pint, PHPStan, vue-tsc, build clean.
- Spec reconciliation, open items (not silently dropped): (1) Synthetic passkey Chromium journeys at 320/390/desktop for Home reminders, Insights, Settings, exports and stock drilldown were NOT run (quota); next writer or reviewer should run them. (2) Delivery fees/zones: kept read-only and unchanged; planning allows prospective versioned fee/zone edits only via order_policy, but values are config-based and no approved new zone map or fee change exists, so editable fee/zone settings were not built — owner decision needed whether any editing UI is wanted now. (3) REDX settlement days reuse the existing Settlements control (no duplicate setting), shown read-only in Settings. (4) Store contact/details settings and channel toggles not built (no approved values; Checkout synthetic-only, advanced false, bKash/advance disabled unchanged). (5) Overdue/unresponsive delivery and settlement queues reuse existing Home counts; no new delivery-overdue reminder threshold. (6) Owner push/email transport absent by design (in-portal only). Review points: fee recognition rule, acceptance counted from positive merchandise deltas, per-request replay cost, single global alert read state.
- This is a self-report, not an independent audit. Ready for independent Codex review of P4F; no P4G, merge, activation, deployment or spend.

Planning snapshot: 3222feb025087c9b040c65db34a351c42954c461

## 2026-12-16 — P4F independent verdict and corrective checkpoint (Codex)

- Reviewed the actual 17-file P4X2 1b358d2..7ef6f54 delta, Claude checkpoints 715aca8, 855ddc2 and 7ef6f54. Verdict on submitted head: changes required, despite green Foundation 49739848476. See docs/p4f-review.md. The replay-derived D4 credits, replacement recognition after outcome, standalone finalized fee vs replacement outcome fee, X2 bookkeeping isolation, fresh export boundary and disabled view collection held up. Found pre-dispatch/cancelled cash exclusions, amended REDX gross overcount, missing replacement collections, parcel counts derived from money, omissions in current/period metrics, stale export filters and mark-seen refresh defects.
- Codex corrective head 1e340d64a8ef44ad2c4009b52000901f705765b7 verified on origin/codex/p4-business-operations, Draft PR #10. Signed collection slices, receipt vs refund reversals, accepted parcel state, event activity, outcomes, balances, REDX pooled store-wide bank/cost changes and outstanding gross, inventory, alerts/overdue refunds and Home figures. Prospective Studio delivery fee writes use operation + owner epoch and exclusive order_policy lock, immutable before/after, version conflict, exact retry and stale quote protection. No defaults changed, no new terms, map or activation. Same-SKU Tk1200 exchange plus two Tk80 fees gives one unit, two parcels, one order, Tk1360 courier gross. A zero-net acceptance counts. 88000→129000→128999 poisha ends at 128999, zero direct receipts. Both X2 golden cases assert unchanged recognized merchandise/fees/units. No historical rewrite.
- Local pinned dev/check.sh in isolated Docker PHP 8.4.28 / Node 24.24 / MariaDB 11.4, fresh DB, audits, Pint 182, PHPStan clean, failing control, typecheck/build, migration 025 up/down/up, strict groups 1/9 + 1/14 + 1/76 + 259/30680 = 262 tests/30779 assertions. First local tar had Windows line endings, corrected LF archive. Separate-key regression during development fixed by avoiding tracking decryption and withholding unverified Home totals while preserving work queues. Final app matches pinned run, only browser harness wait/timing and review notes changed afterward. Synthetic virtual-passkey Chromium via P4F_WIDTH=320/390/1366 tests/p4x1Studio.mjs passed all three including keyboard/read state, pending/confirmed, low/shortage/unknown, rate and reminder writes, invalid-date focus, both real CSV downloads, applied filters, privacy, no horizontal overflow or browser errors. Desktop initial 12s harness timeout under local load, reran with existing 45s suite allowance. Two-order report including Docker CLI bridge 1728/986/1254 ms respectively. No production performance inference.
- Limits: single-owner reminders, no external transport or capture, delivery timing proposals remain unverified (oldest handover shown, no invented SLA), period replay and in-memory CSV/stock/ranking require host qualification, legal terms must agree with prices before live changes. Physical Safari/Instagram, production rights, launch and independent integrated P4 exit remain open. No merge, activation, deployment, spend or P5/P6.
- Exact-head hosted Foundation 49748411470 job 153253562138 success on 1e340d64 including detection control, pinned SQL, Studio Chrome, storefront and teardown. P4F development gate passed after corrections. No outstanding local implementation or known blocking P4F defect. This verdict is independent only for Claude's delta. Proceed under the existing P4G approval.

Planning snapshot: ffc4fd96f5b8eb59a81c27756119ce6a7847d46d

## 2026-12-16 — P4G checkpoint 1 of 2, publication and media contracts (Codex)

- Resumed after usage interruption at live d388c8a and verified P4F remote 1e340d64, Draft #10, Foundation 49748411470 success. Only development changed since owner approval ffc4fd96. Preserved the uncommitted work and finished migration 026 verification and tests. Exclusive writer. Pushed and verified origin/codex/p4-business-operations 2d462ca6d6dedf915988b4a4c150de6b668727fe.
- Immutable private revisions and published pointer, current product editions and combinations, rights, hashes, fallback, approved copy, signed review bound to policy version and epoch, operation replay, stale refusal, archive interlock, content-only restore. Ordered collections/looks use persistent keys separate from catalogue scopes. No commercial or historical mutation. Private bounded asynchronous MOV/MP4 workflow, ready-only clips, no audio, retention checks and worker notes in docs/p4g-publication.md. Worker opt-in remains off.
- Reconciled failed pre-interruption tests. Staged originals under file lock before database mutation, supplied the synthetic policy row for the competing-lock test, verified rate limit and duplicate film retry. Migration 026 up, Pint, PHPStan clean, TEST_FILM_WORKER=1 PublicationTest 10 tests / 722 assertions passed with synthetic FFmpeg AVC source, 480/720/1080 conversion and privacy, damaged media, archive, competing product/stock/policy/site locks, stale proof, replay, failed/retried jobs and retained history. Gitleaks passed. No actual media or live data.
- Still to do in checkpoint 2 under existing authorization: Studio and storefront integration, conditional BxGy copy, responsive journeys, final pinned pipeline and exact hosted Foundation. Physical formats, verified rights, worker and host qualification, legal consistency, launch and independent P4 exit remain gated. No merge, activation, deployment, spend or P5/P6.

Planning snapshot: d388c8a10286719469a312b328e2509de5b23dd8

## 2026-12-16 — P4G checkpoint 2 of 2, Studio and Edition II integration (Codex implementation evidence)

- Exclusive writer on codex/p4-business-operations, Draft #10 against main 9cac7cdb529b033b77dfae83b3826c97b6d901c9. Verified pushed 166472e0416bddcfff3d0dd3f2423adbaa5d8517 after 2d462ca6d6dedf915988b4a4c150de6b668727fe. P4F closure stays 1e340d64a8ef44ad2c4009b52000901f705765b7. Live read b024f73805d7bf8f604233a2f29bc07d7de77d9d, protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 355c965eed22e9ab1d4a482c73a0e9065bea237a, development 03035a0057374dcb8ca1ddbfb38122d8c4415fe6, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline e934e815e8b5e2c375f1de3d63c57de8159ee419. Six requirements blobs unchanged since ffc4fd96.
- Website > Storefront & pages or Settings. Public contact handle and footer note, seven English/Bangla plain-text pages with canonical delivery display, ordered collections with stable /edits keys, shoppable looks and two bounded art-directed slots with stills, focal preview, poster, optional silent opening film and links. Shared authenticated phone/desktop renderer, saved drafts, explicit confirmation bound to product editions and delivery policy, published history, restore to private draft, protected public routing. Product gallery library/focus and reusable charts, card and drawer preview. Conditional BxGy lower bound accounts for distinct qualifier/reward roles and minimum spend. No pricing or promotion activation change. No actual fee or zone change.
- Checkpoint-one hosted run 49790036169 stopped at a newly reporting Composer audit (34 advisories, 7 Symfony components). Upgraded only error-handler, http-foundation, http-kernel, mailer, mime, routing and serializer from 8.2.1 to 8.2.2 in lockfile. No suppression. Initial final local run identified a config formatting issue, corrected. Pinned dev/check.sh then passed on tree d2ef348a275a0b5a5798522598760e7585a42fa4 in isolated Docker, PHP 8.4.28, MariaDB 11.4, Node 24.24.0. Composer and npm audits clean, Pint 187 files, PHPStan clean, intentional failing assertion rejected, typecheck/build, migration through 026 up/down/up, upgrade/refusal groups 1/9 + 1/14 + 1/76 and ordinary 262/30938 = 265 tests / 31037 assertions. Gitleaks clean.
- Separate TEST_FILM_WORKER=1 focused publication/film run 2/262 passed, including synthetic FFmpeg, corruption refusal, clip privacy, public local HTTP Range 206 and original denial, old clip removal, policy change invalidating review. Virtual-passkey Chromium tests/p4x1Studio.mjs P4G_WIDTH=320,390,1366 passed with synthetic products and test-only storage, keyboard reorder, save/resume, crop, owner preview and quick view, public draft isolation, publication, sold out, bilingual text, overflow, restore and product editor. After review hints changed, repeated 320 successfully with required fallback error focus and canonical Tk80/Tk120 confirmation. tests/p4e2b2Storefront.mjs passed 320/390/430/1440 with revised BxGy guidance, default-disabled and isolated fixture-only offers, reduced motion, customer flow and conflict recovery. Hosted workflow has separate Studio Chrome and storefront guards.
- Hosted Foundation 49793569021 job 153407090167 succeeded on exact head 166472e0416bddcfff3d0dd3f2423adbaa5d8517 in 4m51s. Verified job head SHA, secret detection control, locked build and SQL counts matching local (265/31037), zero reported advisories, Studio and storefront Chrome checks and teardown. Local temporary test containers removed. Working tree clean.
- Implementation evidence only. No independent acceptance of Codex corrections or P4G. Next is one integrated independent P4 exit review of the actual PR including D1–D6, both X1 and X2, cross-feature synthetic chain, authorization, replay, exact financial expectations, all 58 decisions and retained gates. Keep the PR draft. Physical Safari/Instagram, HEIC/HEVC/Live Photo, production media rights and legal copy, isolated worker resource/codec and host qualification, backup/restore, realistic performance and launch readiness remain open. No merge, real data import, production activation, deployment, spending or P5/P6.

Planning snapshot: b024f73805d7bf8f604233a2f29bc07d7de77d9d

## 2026-12-16 — Integrated P4 exit audit, partial and interrupted by quota (Claude Code Opus, read-only)

- Read context/live dd6c7a59a6d1c6242d9cf6c43908d708159f1c01: protocol d3b8b9249baca4f45ea0c0a0ae2968b3ed6efc57, planning 0ffc6ef2f88ef5cbe316868b66d2e3636d0b396d, development bc6a305fd8b6c2cd06c9e9b39ca11fbf2a7b9aaf, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, baseline e934e815e8b5e2c375f1de3d63c57de8159ee419, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050. Draft PR #10 open at exact head 166472e0416bddcfff3d0dd3f2423adbaa5d8517 (local = remote). Hosted Foundation 49793569021 job 153407090167 success, run headSha verified equal to that head; not rerun. Lockfile diff itself not reviewed, only the clean CI audit.
- Independence: Claude authored P4F 715aca8, 855ddc2, 7ef6f54, so it is not independently reviewed here; Codex's docs/p4f-review.md covers it. Independently reviewed Codex code: 1e340d64 Ledger, CaseBook, RedxBook diffs, Insights window, DeliveryRates.php in full; P4G Site.php and SiteController.php in full, Film.php process/verification paths, studio/shop routes, Storefront draft-version selection, Offers.php hint change. P4G (2d462ca, 166472e) changes no Finance or Orders code; outside publication/media it changes only the Offers hint and migration 026.
- Held up: stale draft refusal (Site.php:189); HMAC review proof bound to epoch, version, content, product editions and delivery policy (Site.php:207); publish re-runs product, combination, stock, rights and byte checks under locks (Site.php:206); restore re-validates into a new private revision (Site.php:199-201); draft only via owner-only studio.site.* routes (Storefront.php:61); public clip limited to the published, ready, intact opening film (SiteController.php:97-102); ffprobe/ffmpeg argv processes with file-only protocol, forced MOV, drefs off, memory cap, timeouts and bounds (Film.php:110-133); delivery fee writes locked, versioned, whole-taka, append-only before/after, idempotent and owner-authorized (DeliveryRates.php:23-48); signed receipt slices, refund-correction flag, parcels from accepted units before return deductions, store-wide REDX signed deltas, Dhaka-to-UTC window (Insights.php:26-36). BxGy change is hint text only, promotion application untouched.
- Findings: M1 (verify against Studio spec) films have no stored rights approval; publish checks photo rights approved (Site.php:168) but films only ready/intact (Site.php:175-177, Film.php:41-52), rights rest on the client X-Rights upload header (SiteController.php:64). L1 film original written (SiteController.php:71) before the idempotent operation (:73), orphan possible, mitigated by owner-only route and 7-day media quarantine. L2 (verify) BxGy hint now shown when unionQty is 0 (Offers.php:439-446). Nits: strict !== against DB value (Site.php:203); RedxBook movements 409 if created_at not monotonic with seq; opposite lock order publish vs archive relies on owner lock (Site.php:60-62).
- Not covered: 58-decision reconciliation; independent D1-D6, P4X1, P4X2 replays with derived expectations; rest of 1e340d6 Insights.php (89/26), StudioRead (62/12), SettlementQueue; migrations 025/026 bodies; PublicationTest/InsightsTest quality; composer.lock diff; Film::work lease/epoch (Film.php:72-108).
- Verdict: P4 exit development acceptance not granted yet; no blocking defect in examined scope, M1 needs a decision and coverage gaps must close. Physical device, media rights and legal copy, worker and host qualification, backup/restore, performance and launch remain separate gates. No code change, merge, activation, deployment, spend or P5/P6; PR #10 remains draft.

Planning snapshot: dd6c7a59a6d1c6242d9cf6c43908d708159f1c01

## 2026-12-16 — Integrated P4 exit audit completed: HOLD, film rights correction required (Claude Code Opus, read-only)

- Read context/live 926ed3db1e98745d1debfcd4f960aad04d1a8a54 (planning 389b711fbc8ccc431675ea78c9b22b835f1adce2; protocol, Studio, architecture, baseline and integrated audit blobs unchanged since dd6c7a59). Reconciled the new owner film-rights decision and ChatGPT's partial reconciliation. Draft PR #10 at exact head 166472e0416bddcfff3d0dd3f2423adbaa5d8517; Foundation 49793569021 already verified, not rerun. Continues the partial entry published in c9f77e8.
- Independence: Claude's initial P4F (715aca8, 855ddc2, 7ef6f54) is covered only by Codex's independent review. Claude independently reviewed Codex's 1e340d64 corrections and all P4G code.
- Verified at exact head: Insights includes cancelled and pre-dispatch cash, signed parcel deltas, refund reversals separate, paged activity, open-order debt; SettlementQueue source-filtered amounts with store-wide counts; Home withholds today's totals on a 409 while queues stay visible; overdue refunds compare due_since, which is the deadline (Ledger.php:190,400,463); stale alert fingerprints refused. Migrations 025/026: immutable triggers, guarded down(), ready-iff-files CHECK, film identity trigger. Film::work: attempt fencing, owner-epoch lock, 10-minute reclaim longer than worst-case conversion. L2 resolved (Offers.php:434-436 skips offers without eligible items). Lockfile: only 7 Symfony packages v8.2.1 to v8.2.2. Owner approvals at planning L851/L863 (prospective fee edits, history preserved, zone map unchanged, no fee change, store details only, activation protected) match the code.
- Independently derived expectations: 3 x Tk400, outcome corrected 2 to 3 accepted, collection 88000 to 129000 to 128999 gives net 120000, fees 9000, delivered 1, acceptances 1 (negative control against a second parcel), courier 128999, direct 0 (InsightsTest). Cancelled Tk100 advance refunded exactly with a one-poisha correction gives direct 10000, refunds 10000, refund reversals 1, due 1 (FinanceTest). PublicationTest refuses invented, stale and policy-superseded review proofs.
- Required correction (blocking under the owner-approved requirement in planning 926ed3d): M1. studio_films has no rights approval (migration 026); Site::ready and Film::verified check ready/intact only (Site.php:175-177, Film.php:41-52); the public clip checks published selection/ready/intact only (SiteController.php:97-102); the X-Rights header at upload (SiteController.php:64) is not durable digest-bound attestation. Needs per-film approval bound to the original digest with actor/operation/epoch/time, no backfill, enforced at review, publish, restore and public delivery, failing closed to the still/poster. My earlier photo-parity reading of M1 is superseded by this decision.
- Recommended in the same corrective task: L1 film original stored before the operation check (SiteController.php:71-73); L3 no attempt cap on film reclaim (Film.php:74-81); L4 rank "first listed" uses first draft edition date (Insights rank); L5 no film provenance (covered if M1 records attestation); L6 no Insights test for a non-zero direct-receipt reversal. Nits: Site.php:203 strict compare with a DB value, RedxBook movements 409 on non-monotonic created_at, publish/archive lock order relies on the owner lock.
- Coverage limits: the non-P4F/G decision rows, D1–D6, P4X1 and P4X2 rely on recorded per-phase independent acceptances (planning L867); only D4 was rechecked through its Insights test.
- Verdict: P4 exit development acceptance on HOLD until M1 is corrected and its delta independently reviewed; everything else in scope is accepted. Device, media rights/legal, worker/host, backup/restore, performance and launch remain separate gates. No code change, merge, activation, deployment, spend or P5/P6; PR #10 remains draft.

Planning snapshot: 926ed3db1e98745d1debfcd4f960aad04d1a8a54

## 2026-12-16 — P4R checkpoint 1, synthetic verification

- Draft PR #10, codex/p4-business-operations 74848516c6a1733d2334c9988cd94b11ad5a78e3 confirmed on GitHub branch and PR head, clean tree. Started at 166472e, approval 6e35108, initial context 0543d1a. Rechecked planning 787d06ecda69d592049d624c3270f2b10e3d3818. The allowance update did not change scope.
- M1/L5 migration 027 adds immutable per-original decisions, publication binding and worker cycle offset without inferred rights. Studio confirmation separate from processing. Approval changes invalidate proofs and old releases. Public delivery checks live selection, current grant and bytes, no-store including Range. Legacy manifest MP4 path closed, poster retained. Private preview retained. L1 preflight and conservative rollback cleanup under file lock. L3 three claims per cycle, explicit attempt-bound retry and expiry fencing.
- Pinned PHP 8.4.28/MariaDB 11.4 migration 026 to 027, empty downgrade/reapply, fresh migrations, history refusal, PublicationTest 12/929. Separate FFmpeg synthetic 12/953 including competing lease. Pint 188, PHPStan, typecheck, build, Composer/npm audits and staged Gitleaks passed. Edge synthetic journeys 320/390 with film withdrawal, reduced motion and reapproval, 1366 still only. No device, real asset, host or CDN qualification.
- Checkpoint 2 and final hosted verification pending. Independent P4 acceptance remains on hold. No merge, deployment, activation or P5/P6.

Planning snapshot: 24090caf5a45637e0b3fef2cefd8afb89d5d0a4e

## 2026-12-16 — P4R checkpoint 1 hosted follow-up

Foundation 49816972010 at 74848516c6a1733d2334c9988cd94b11ad5a78e3 passed secret detection and the upgrade groups, then hit PHP's 128 MiB limit allocating the existing 8 MiB + 1 rejected photo test after 176 tests. Paused reporting work (local Insights.php, Insights.vue and InsightsTest.php edits, two focused tests passed). Staged a test-only process isolation fix retaining the same limit, payload and assertions. Populated 026 to 027 synthetic upgrade separately proved unchanged ready bytes, integer pointer, attempt, private preview and no public permission. Synthetic FFmpeg run still 12/953. Full retest and follow-up push pending. No acceptance or production changes.

Planning snapshot: dd6ce613f37fe856e8f86363871fa6f3de8d3f86

## 2026-12-16 — P4R checkpoint 1 verified

PR #10 and remote head 5c169106328bb28b4e330fe8b52ec63eb380b135 supersede 7484851 with test process isolation only. Same 128 MiB limit, same rejected photo payload, no detection changes. Fresh pinned local migration/rollback/reapply, upgrade and application groups 1/9 + 1/14 + 1/76 + 264/31105 = 267 tests / 31,204 assertions. Separate FFmpeg 12/953. Foundation 49819094100 success on this exact SHA including secret control and both Chrome steps. Continuing checkpoint 2 with the three previously disclosed local reporting files. No merge or activation, independent review pending.

Planning snapshot: fff352abf353dda1332a93f6fad2768388815ef6

## 2026-12-16 — P4R checkpoint 2 verified (Claude Code Opus High, implementation evidence)

- Consumed context 0c7f91a2aaebe4b966d3e9ae8697cba66254324a (protocol d3b8b92, planning db44b10, development 10d834a, studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81). Rechecked unchanged before commit and before publication.
- Takeover: started from remote 5c169106328bb28b4e330fe8b52ec63eb380b135, with no local commits, nothing staged and no stash. Codex app idle. No test or PHP process was running in its containers, and the edited files were last written at 20:32. Preserved all four interrupted Codex files (Insights.php, Insights.vue, InsightsTest.php, p4fStudio.mjs): the L4 code plus drafted L4, L6 and integrated tests. Nothing was reset, stashed, discarded or force-pushed. Codex's containers were left untouched. Verification used a separate compose project.
- PR #10 is still a draft, head 92ce655b6b0ac85a3de4a25af8273e48a8b93f49 (one commit over 5c16910).
- Changed files:
  - Insights.php: Codex's L4 change, plus a PHPStan-safe replacement for a `match` on a mixed value.
  - Insights.vue: "First listing unknown" label.
  - InsightsTest.php: three new tests; `delivered()` gains an optional day; L6 strengthened.
  - p4fStudio.mjs: Studio label and CSV Unknown assertions.
  - docs/p4r-review.md: new.
- L4: first listing comes from the documented publish event of the earliest edition. Without that event it is reported as Unknown in Studio and the CSV, with period-end bounds and current-period-only eligibility, and no backfill. Editions are created only at publication, so production edition times were already publish times. The real defects were the missing period-end bound and undocumented fixtures being shown as known.
- L6, exact poisha by Dhaka day:
  - Receipt 10000 on 1 Apr. Direct reversal 1234 and refund 8766 on 2 Apr. Refund reversal 1 on 3 Apr. Refund due +1.
  - An unrelated COD sale on 2 Apr is reported exactly and unaltered: sales 120000/0/120000, fees 8000, 1 unit, courier 128000.
  - REDX bank, known, estimated and adjustments unchanged; outstanding +128000. CSV rows asserted.
- Integrated regression: 3 × 120000 with a 100 promotion, plus 8000 delivery.
  - Advance 10000 corrected to 9000; original receipt rows unchanged. Confirm: stock 5/3/2, due 358900.
  - 2 accepted, 1 refused: stock 2/0/2, due 238900. Collection 238900. Ledger 247900/247900/0/0.
  - Report: 239900/0/239900, fees 8000; cash direct 10000, courier 238900, reversals 1000; 2 units.
  - REDX batch 238900 gross, 6000 fee, 232900 net: bank +232900, known +6000, outstanding back to base. Events unchanged.
  - Site save, review and publish left every compared item exactly unchanged: financial events, stock, order and revisions, stock events, REDX entries, offer versions, ledger and report.
- Technical observations, investigated and not changed (no reproduced defect):
  - Site strict comparison: the pinned PDO returns native ints, checked.
  - RedxBook seq/time ordering fails closed with 409; recorded for P5 clock qualification.
  - Publication/archive lock order is serialized by the owner lock.
  - L2 remains closed. No promotion change.
- Traceability to the 58 decisions and D1–D6 is in docs/p4r-review.md. It maps by phase scope to accepted evidence. AUD-02–06 are not cited by ID in earlier reviews. The 04-06 payment gate stays P6.
- Pinned local check.sh (fresh DB) passed. The first run failed PHPStan on a `match` in Codex's change; it was fixed and the whole pipeline rerun.
  - Pint 188, PHPStan, Composer and npm audits, typecheck, build, and migrate/rollback/reapply all passed.
  - Test groups: 1/9 + 1/14 + 1/76 + 267/31187 = 270 tests / 31,286 assertions.
  - P4F Studio journeys in local Edge at 320, 390 and 1366 passed, with both CSVs and no browser errors.
  - Gitleaks origin/main..HEAD clean; synthetic credential rejected (42).
  - The film FFmpeg suite was not rerun because the delta does not touch film. The checkpoint 1 result of 12/953 stands.
- Foundation 49828473694, job 153529744641: success on exact SHA 92ce655b, including secret detection, SQL checks, Studio Chrome and storefront guard. Hosted main group 267/31187.
- Working tree clean, nothing unpushed. No merge, deployment, activation, real data, rights approval or P5/P6 work. Independent delta acceptance of both the Codex and Claude P4R work is still required. This entry is not self-certification.

Planning snapshot: 0c7f91a2aaebe4b966d3e9ae8697cba66254324a

## 2026-12-16 — P4 merged and verified on main (Claude Code Opus High, exclusive writer)

- Consumed context 4e43b081726b9cb26af870ae43454a1a87a38cb8: protocol d3b8b92, planning 49b192e, development 5f80398, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Owner approval for the exact-head P4 merge and P5A is at planning "2026-12-16 — P5A explicitly approved".
- Preflight: one local checkout, clean, no stash, no extra worktree, no unpushed commits. No other writer active. The P4R compose project was left untouched; verification used a separate compose project.
- PR #10 before merge: draft, open, head 92ce655b6b0ac85a3de4a25af8273e48a8b93f49, base 9cac7cdb529b033b77dfae83b3826c97b6d901c9, mergeable CLEAN. Required check Foundation 49828473694 (job 153529744641) succeeded on that head; it tested merge 7700943 of that head into that base.
- Marked ready, then merged with `--merge --match-head-commit 92ce655b…`. No squash, rebase or force push.
- Main is merge e43fa51c7dff7eed858bbefa35f021d669972d7a, parents 9cac7cd and 92ce655 in that order. Main tree 175a25c2fc055140e156d627aba9718bd97922af equals the accepted head's tree. Local main fast-forwarded and clean.
- Foundation runs on pull requests only, so there is no hosted run for the merge commit. Because the tree is identical, the exact-head hosted run covers it. As an extra check, the full pinned check.sh ran locally on e43fa51 with a fresh MariaDB 11.4 and PHP 8.4.28:
  - Composer validate and audit, npm audit, Pint (188 files), PHPStan, typecheck, build, and migrate/rollback/reapply all passed.
  - Intentional failure control rejected (1).
  - Tests: 1/9 + 1/14 + 1/76 + 267/31187 = 270 tests / 31,286 assertions, the same counts as the accepted head.
  - The Chrome steps were not rerun locally. They passed in the hosted run for the identical tree.
- P4 is closed. No deployment, activation, real data or P5B. Next: P5A on a new draft PR from verified main.

Planning snapshot: 4e43b081726b9cb26af870ae43454a1a87a38cb8

Planning snapshot: 4e43b081726b9cb26af870ae43454a1a87a38cb8

## 2026-12-17 — P5A checkpoints A1 and A2 pushed on draft PR #11 (Claude Code Opus High, exclusive writer)

- Consumed context 485a3b1977e07b847c1193dd826a1860f05d7921: protocol d3b8b92, planning 9902d6c, development 333f252, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Since my P4 entry (3731015) only planning changed. The five new entries record Gemini planning help, hosting, domain and custody preferences, and the preliminary A1 review. None changes P5A scope. The later entry at 485a3b1 reconciles the Gemini P5B handback as planning only and diagnoses the A2 Chrome blocker as a fixture key mismatch. The fix below matches that diagnosis: the missing-or-wrong-key guard stays fail closed, no history is deleted and no test is weakened. P5B is not started. Reconciled: the review's proposed A1 wording correction is applied (below). Shared hosting first and the owner as technical custodian are reflected in A3, which needs only PHP, sodium and cron.
- Draft PR #11 (https://github.com/erajt571/inverno-website/pull/11), branch codex/p5-readiness from main e43fa51. It stays draft and unmerged.

### A1 — security and operational safeguards
- 08df1f2: exact `TRUSTED_PROXIES` allowlist (boot fails closed on wildcards, /0, hostnames); hourly refused-access tallies without request detail; `ops:prune` bounded transient cleanup every 15 minutes with heartbeats; private `ops:status`; owner To-do line only when `OPS_MONITOR=true` or refusals reach 10; `/health` 503 without the database; outbox append-only triggers (migration 028). Runbook `docs/p5a-operations.md` §1–5, traceability `docs/p5a-review.md`.
- Hosted Foundation 49867928650 on 08df1f2 failed: the main PHPUnit process hit the pinned 128M limit in `Photograph.php` (local peak 127M; P4 baseline 120.5M). The limit and all assertions are unchanged. Fix 082c5a5 runs the P5A suites as their own PHPUnit invocations, like the upgrade groups. Hosted Foundation 49872083354 on 082c5a5: success.
- 16a370f: review correction. The owner line no longer says "Nothing is lost"; the status test asserts the wording.

### A2 — identity, keys and recovery
- 1005f4e: migration 029 adds forward-only lookup generations under independent versioned `LOOKUP_KEYS` (phone and name digests, current-basket duplicates). Every revision writer maintains building and active generations under a shared state lock. Search, the creation flag and the Studio duplicate signal read the active generation and return 503 when its key is missing or wrong. `lookup:index create/build/activate` does a dry run that validates each sealed contact against its legacy digest, then resumable bounded batches, then activation after a completeness proof that waits for open writes. `INTEGRITY_KEY` now keys stored seals, coupon and legacy digests. `APP_PREVIOUS_KEYS` and `GUEST_COPY_PREVIOUS_KEYS` are decrypt-only. Boot refuses a rotation without the pin and any key reused across domains. `guest:reseal` moves link copies to the current key without changing links. The guest restore floor only rises. `owner:access lock [--keep]` and `recover` (bounded enrolment grant for the existing owner only while no passkey exists). Runbook §6–8.
- Focused, fresh MariaDB: upgrade groups 3/99; `p5-identity` 5 tests / 431 assertions over the populated upgrade history (wrong lookup key, wrong encryption key, dry run, interrupted build, incomplete activation, resume, writer during build, activation blocked by a real second process, `CHECKSUM TABLE` history unchanged, APP_KEY rotation, guest reseal, emergency lock, lost-both-devices recovery). The main group with generation 2 active passed 267 tests / 31,194 assertions (peak 122.5M), and the operations group 18 / 721. Pint and PHPStan clean.
- Hosted Foundation 49875941481 on 1005f4e: PHP suite passed, but the Chrome journey failed. Studio Home correctly returned 503 because the browser bridge had no lookup key for the active generation. Fix 0836782: `tests/lookupKeys.php` derives one synthetic key pair from public labels at runtime for test.sh and both browser bridges. Hosted Foundation on 0836782: 49877729636 success, including both Chrome journeys: 1/9 + 1/14 + 1/76 + 5/411 + 267/31,194 + 18/712 = 293 tests / 32,416 assertions. A2 and A1 assertion counts vary slightly between runs because the resumable-build loops and tallies depend on the populated history; test counts are stable.

### State and gates
- Remote head 0836782 equals local HEAD. A3 (encrypted backup, isolated restore, resilience) is in progress locally and not yet pushed.
- Synthetic evidence only. No host, device or production qualification, deployment, real data, payment, checkout, promotion or film activation, and no P5B.

Planning snapshot: 485a3b1977e07b847c1193dd826a1860f05d7921

## 2026-12-17 — P5A checkpoint A3 pushed; P5A implementation complete on draft PR #11 (Claude Code Opus High, exclusive writer)

- Consumed context 3328b9c885c08857e2d70f87ae3d5b933d53d921: protocol d3b8b92, planning b5157e0, development 2812c93, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Since my A1/A2 entry (b7f8ec0): only planning changed (0cf49de, 3328b9c). Both entries are planning only. They provisionally accept Gemini P6 operations and managed-service research, select no provider and authorize nothing new. They also restate that the six-hour backup cadence is an aim, not a guaranteed RPO. Reconciled in 6dc811b, which corrects the runbook, traceability and drill output wording to match; behaviour and assertions are unchanged. The proposed maintenance cadences, quarterly drills and monitoring candidates stay planning and are not implemented.
- PR #11 (https://github.com/erajt571/inverno-website/pull/11) stays draft, open and unmerged. Head 6dc811b87c591f1786198e52d7aee1cc86f351a2, base main e43fa51c7dff7eed858bbefa35f021d669972d7a. Remote head equals local HEAD and the working tree is clean.

### A3 — encrypted backup, isolated restore and resilience (0153541, wording 6dc811b)
- `ops:backup` takes one `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY` view of every base table (DDL, rows by primary key), every trigger with DEFINER removed, the migration list and `APP_RELEASE`, then every private media object referenced by `media_files` under the existing media-store lock. Sessions, cache and locks are recreated empty. Views, routines and events stop the backup.
- Encryption and publication: libsodium secretstream (XChaCha20-Poly1305) under a fresh key per backup, sealed to an offline X25519 `BACKUP_PUBLIC_KEY`, with an Ed25519-signed manifest. Output goes to a `.partial-` folder and is fsynced, re-read and hash-checked before one rename. Failures leave no complete-looking folder and record a short code.
- Guards: a six-hour lease (overlap and lease loss), a backward-clock refusal, a free-space floor and missing-media refusal. A six-hourly schedule runs only when `BACKUP_ENABLED=true`. Provisional retention is 14 daily, 8 weekly and 3 monthly; it lists candidates by default and deletes only verified copies, and only with `BACKUP_RETENTION=true`.
- `ops:restore` and its checks:
  - It authenticates every byte before writing and refuses the live database, a non-empty target, and the live or a non-empty media folder.
  - It loads tables, then rows with foreign-key checks deferred, then triggers.
  - The copy is paused from its first table and fenced: sessions, cache, locks and heartbeats cleared, owner epoch raised, enrolment grant cancelled, guest floor raised. Counts are re-checked and the elapsed time printed.
  - `ops:resume` needs confirmation and refuses an incomplete restore.
- Pause gate: `Operation::run`, checkout and the film worker refuse while paused. Status reports a critical restore state, and flags a decryption key found on a server that runs backups.
- Defect found and fixed before commit: a plain pause read at the start of `Operation::run` fixed the caller's REPEATABLE READ snapshot before its row locks. Three accepted race tests caught it, comparing 409 with committed. It is now a locking read, which creates no read view, and the accepted tests pass unchanged.
- The restore drill database comes from an inline compose `configs` entry. The repository's `*.sql` ignore rule is untouched.
- Runbook `docs/p5a-operations.md` §9–13 covers backup keys and offline custody, the restore drill, clock and scheduler, the staging and least-privilege deployment recipe with forward-fix rollback and no automatic deployment, and an incident table. The A3 traceability is in `docs/p5a-review.md`.

### Verification
- Full pinned `dev/check.sh` (PHP 8.4.28, MariaDB 11.4, fresh database) on final head 6dc811b passed. Composer validate and audit, npm audit, Pint (219 files), PHPStan, typecheck, build, and migrate/rollback/reapply all passed, and the intentional failure control was rejected (1). Tests: 1/9 + 1/14 + 1/76 + p5-identity 5/429 + main 267/31,194 (peak 120.5M, unchanged) + p5-operations 18/726 + p5-recovery 2/142 = 295 tests / 32,590 assertions. The same pipeline also passed on 0153541 (295 / 32,587).
- Hosted Foundation on exact final head 6dc811b: run 49888200404, job 153741753793, success. Every step passed: secret scan and detection proof, locked build and SQL checks, the Studio Chrome journey and the storefront Chrome guard. Tests: 1/9 + 1/14 + 1/76 + 5/412 + 267/31,194 + 18/713 + 2/142 = 295 tests / 32,560 assertions. A3 head 0153541 also passed hosted (49885837085, 295 / 32,556). The identity and operations assertion counts vary slightly by run because resumable-build loops and tallies depend on the populated history; test counts are stable.
- Synthetic restore drill (`storage/logs/p5a-drill.json`, full populated suite history): local backup 1.13 s, restore 1.00 s; 59 tables, 14,591 rows, 20 media objects, 4,724,387 bytes. Hosted backup 0.28 s, restore 0.5 s; 59 tables, 14,589 rows, 20 media objects. Every historical table matched by `CHECKSUM TABLE`, along with the triggers and media digests. Wrong key, edited manifest, flipped byte, missing part, truncated stream, live or non-empty target, and interrupted restore all failed safe. A restored-order replay created no second order. Order writes and stale guest epochs were refused with 503 until `ops:resume`. Overlap, lease loss, backward clock, disk floor, missed-schedule alerts and retention without the opt-in were also exercised. The six-hour schedule is an aim, not a guaranteed RPO; missed backups alert at 8 hours and go critical at 24 hours, the maximum target. The 4-hour RTO target for a real operator is not measured on a real host.
- Earlier checkpoints: A1 082c5a5 (49872083354), A2 0836782 (49877729636). Both succeeded, as recorded in b7f8ec0.

### Gates and limitations
- All evidence is synthetic, on one local MariaDB and the hosted runner. Still unqualified: the real host, disk, cron and NTP; shared-hosting limits; an off-host copy destination; custodian key storage; a timed restore on the chosen host; legal retention; directory fsync on the host filesystem. Two guards are implemented but not directly tested: the missing-media backup refusal, and the paused-state branches of `Checkout::open` and the film worker. Checkout and the film worker are already off in tests, and the paused write funnel is tested.
- Still gated: P5B, hosting procurement, data import, production deployment, live payments, promotions, checkout activation and film publication. `BACKUP_ENABLED`, `BACKUP_RETENTION`, `OPS_MONITOR`, checkout and the film worker are off by default.

### Standalone next-session prompt
> Continue Inverno from the latest `context/live` in `erajt571/inverno-website`. Run `scripts/Sync-InvernoContext.ps1`, read all seven documents at the displayed commit, and record the commit and blob IDs. P5A is implemented on draft PR #11 (`codex/p5-readiness`, head 6dc811b, base main e43fa51): A1 082c5a5/16a370f, A2 1005f4e/0836782, A3 0153541/6dc811b. Evidence is in development.md and in `docs/p5a-review.md`. Keep PR #11 draft and unmerged until ChatGPT's independent P5A delta review and an explicit owner decision are recorded in planning.md. If that review requests corrections, apply only those on `codex/p5-readiness`, rerun the affected groups and the full pinned `dev/check.sh`, push, confirm the exact-head Foundation run, and publish evidence to development.md. Do not begin P5B, hosting, imports, deployment, payments, promotions, checkout or film activation without explicit authorization in planning.md. Never force-push, reset or discard work.

Planning snapshot: 3328b9c885c08857e2d70f87ae3d5b933d53d921

## 2026-12-17 — P5A targeted corrective checkpoint (H1–H3) pushed; awaiting independent acceptance (Claude Code Opus High, exclusive writer)

- Consumed context 6d4bd61 at start and 6d3753c at publication: protocol d3b8b92, planning d6f7fb7, development 23eb064, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Between them only planning changed (2964df4, 6d3753c): the quality-first engine allocation and the proposed GPT-quota continuity arrangement. Both are planning only; neither alters this checkpoint or grants any authorization. Gemini access and the fallback ownership are not qualified, and I have not acted on them.
- PR #11 (https://github.com/erajt571/inverno-website/pull/11) remains draft, open and unmerged. Head 6fd213851eb1820447d8e1af5df6dd49974ba3e0 = f553282 (correction) + 6fd2138 (dependency patch). Base main e43fa51 is unchanged. Remote head equals local HEAD.

### Reproduction on unchanged head 6dc811b (scratch test, not committed)
- H1: two uploaded films (one ready, three derivatives) gave 5 referenced objects and 0 in the manifest. Pushing one 32 MiB object as a single message exhausted the 128 MiB limit, and `Archive::read` also caps one frame at 32 MiB.
- H1 grants: MariaDB 11.4 with SELECT/INSERT/UPDATE/DELETE but no TRIGGER lists all 76 trigger names with empty bodies and refuses `SHOW CREATE TRIGGER` (1227). The old backup would therefore have failed with a generic `error` rather than silently. The finding is real, but its failure mode was loud.
- H2: two restores of one snapshot both gave floor 2 (reuse). A pre-snapshot guest link issued under configured epoch 3 redeemed on the copy. A passkey revoked after the snapshot signed in to the copy.
- H3: a website writer whose read view predated `lookup:index create 3` projected nothing into generation 3.

### Corrections (f553282)
- H1: `Backup::inventory` covers photo files, every film original in any state and ready derivatives, inside the snapshot, with one length per digest. Format 2 streams each object as a header followed by 1 MiB chunks, hashed while read. The restore writes each object to a temporary file and publishes it only once verified. The restored rows must reference exactly the restored objects. A preflight refuses `grants` without TRIGGER granted directly. Asset limits are unchanged.
- H2: `ops:restore --guest-epoch=<next>` takes the epoch from the custodian's record. It is refused unless above every snapshot epoch (floor and credentials) and the host's configured epoch, checked before any write. The floor is set to it. The fence also removes every passkey; re-enrolment is through `owner:access recover`. `ops:resume` checks for itself that the epoch equals the record, that a passkey was enrolled after the restore with no open grant, and that every retained object is intact in the media root, then asks for confirmation. Passkey verification and historical records are untouched.
- H3: the writable and active generations live on the share-locked `lookup_state` row (migration 000031), written by `create` and `activate` under their exclusive lock. Writers get a current read with no new row locks, so there is no inversion with `build`. `build` now locks its order headers before its first plain read.
- Runbook §7–10 and §12–13 were corrected. §9 previously claimed config metadata (hosts, epoch, key versions, flags, versions) that the manifest never recorded; it now lists the actual fields. The backup grant model is stated. `docs/p5a-review.md` has the traceability table.
- Test-fixture changes: a third synthetic lookup key (the count assertion is now 3; the main group runs with generation 3 active); the edited-manifest variant is now format 2→3; and the compose init adds a restricted synthetic user `fixture_notrigger`.
- 6fd2138 (separate, lockfile only): advisory GHSA-jxpx-53gf-mvvw, published 2026-12-17 00:48 UTC, made `composer audit --locked` fail. guzzlehttp/guzzle 8.7.0→8.8.1 and psr7 3.6.1→3.7.0.

### Verification
- Focused: p5-identity, PublicationTest and p5-recovery on fresh databases. The new H3 test fails on the original lookup code (0 of 4 projections) and passes with the fix.
- New coverage:
  - queued, failed, ready and withdrawn films, plus an exact `Film::MAX` upload, backed up, restored and byte-identical, checked against an independently computed retained set
  - flipped and cut media streams
  - missing film original and damaged photo refused as `media`; restricted grants refused as `grants`
  - missing, equal and reused epochs refused; stale and reused config gives 503; recorded and higher epochs reject old links, status cookies and receipts with 403
  - revoked passkey refused on the copy; each `ops:resume` refusal exercised in order
  - paused `Checkout::open` closed, and `catalogue:film` with `FILM_WORKER` on claims nothing while paused (with unpaused controls)
  - stale-view website, Studio edit and Studio confirmed writers across create and activate; a missing key gives 503 with no fallback
- Full pinned `dev/check.sh` on the final tree (PHP 8.4.28, MariaDB 11.4, fresh database): passed (exit 0). Composer validate and audit, npm audit, Pint (220), PHPStan, typecheck, build, migrate/rollback/reapply and the intentional failure control (1) all passed. Tests: 1/9 + 1/14 + 1/76 + 6/445 + 267/31,198 (peak 120.5 MB, unchanged) + 18/737 + 4/567 = 298 tests / 33,046 assertions. Before the guzzle advisory, the first full run stopped only at `composer audit`.
- Hosted Foundation on exact head 6fd2138: run 49976752626, job 154047934705, success, every step passed (secret scan and detection proof, locked build and SQL checks, Studio and storefront Chrome guards). 298 tests / 33,011 assertions. Identity and operations assertion counts vary with history; test counts are stable.
- Drill (`p5a-drill.json`): local backup 3.26 s, restore 1.7 s, 59 tables, 14,812 rows, 34 objects (largest 33,554,432 bytes). Hosted backup 0.72 s, restore 0.8 s, 14,816 rows, 34 objects. Recovery-process peak 114.8 MiB of 128 MiB, mostly the in-test 32 MiB upload; the backup and restore stream in 1 MiB chunks.

### Limitations and gates
- Synthetic evidence only. The 32 MiB upload path leaves about 13 MiB of headroom under 128 MiB in the test process; production PHP limits are qualified on the host. Still unqualified: the backup user's grants on a real host (TRIGGER also permits creating triggers, so a dedicated backup user is recommended), the custodian's offline epoch record, the owner's re-enrolment on a real device after a restore, the timed restore on the chosen host, directory fsync, and the earlier A3 host items. Restored queued films whose owner epoch predates the restore fail on their first worker attempt (unchanged A3 behaviour).
- PR #11 remains draft and unmerged. P5B starts only after independent acceptance and an explicit exact-head merge authorization. No procurement, deployment, real data or activation.

Planning snapshot: 6d3753c0cd8090d4ca8676ed4641166be87b61b1

## 2026-12-17 — P5A independent audit packet prepared locally for Gemini Chat (Claude Code Opus High; read-only, no code change)

- **Context:** read at 1ca1df2. The only change since d76be0a is the planning entry recording Gemini's failed qualification and asking for a sanitized exact-head packet; this entry follows it. Blobs: protocol d3b8b92, planning eb1f707, development 5667026, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81.
- **Packet:** `P5A-corrective-6fd2138`, a local, uncommitted plain-text packet in the ignored `local-only/audit-packet/out/`. Five logical files, split at line boundaries at 300 KB into 11 files: 01 context (4 parts), 02 source and diff (2), 03 evidence (3), 04 instructions, 05 manifest. Contents:
  - the complete `6dc811b..6fd2138` diff;
  - full numbered bodies of the 16 changed files at head, the 8 changed application files at base, 34 named unchanged dependencies, and all seven context documents;
  - the raw hosted log for run 49976752626, fetched with gh;
  - every saved local log, including failing iterations and the H3 negative control, and the reproduction harness source;
  - git blob and SHA-256 for every source file;
  - adversarial review instructions.
- **Checks made by the generator:**
  - The hosted job checked out the merge e4fc4aa (6fd2138 into e43fa51). Its tree, 4a2b9b8, is identical to the head tree, and e43fa51 is an ancestor of the head.
  - Gitleaks found one generic-api-key match on planning prose ("wrong key, corrupt/truncated"). It was reviewed and judged a false positive, and the manifest lists it.
  - No e-mail, token or local path was found or redacted.
- **Omitted:**
  - the full composer.lock body (the diff is included);
  - vendor code, binaries and unrelated application files.
- **Limitations:**
  - The 6dc811b reproduction console output was never saved; only the harness and the writer's report exist.
  - No H1 or H2 negative-control logs were saved.
  - The final full-run log embeds no commit id; it ran on the tree committed one minute later.
  - GitHub's global advisory API returns 404 for GHSA-jxpx-53gf-mvvw. The public Packagist record (high, guzzle >=8.0.0,<8.8.1) is included; psr7 has no record and was updated as guzzle's dependency.
- **Reusable generator for P5B and P6:** `local-only/audit-packet/` (script, review template, per-checkpoint files, README). No tests rerun, no application change. PR #11 stays draft and unmerged, and nothing was authorized, merged, started or deployed.

Planning snapshot: 1ca1df299ef552783b39e2026ea50b9911312fc0

## 2026-12-17 — P5A second corrective checkpoint F-01 to F-08 pushed; packet ready; awaiting independent acceptance (Claude Code Opus)

- **Context:** I started from 58f8c43 ("Gemini packet audit qualification and P5A hold"). Before committing I rechecked and found c6f3ef3, with three commits in between: the continuity arrangement approved as protocol v2, and normal mode continuing. They add no implementation authorization and do not change the F-01 to F-08 scope. The v2 checkpoint duties are push, exact-head CI, development.md and a packet that includes failed evidence; all of them are followed below. Blobs at c6f3ef3: protocol ca2dbcb, planning 4b72dee, development d878e9f, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Only the planning summary was available; the detailed Gemini report was not.
- **Commit:** 884d7f8 on `codex/p5-readiness` (PR #11, draft), base 6fd2138. 18 files changed: 11 application, 4 test, `dev/test.sh` and 2 docs.
- **Corrections:**
  - **F-01:** the restore fences each row as it is inserted.
    - `ops_state` gets paused, a null `restored_from` and the new floor.
    - Owner epochs are raised and the `first_owner` grant is cleared.
    - Sessions, cache, cache locks, heartbeats and passkeys are not loaded.
    - Completion is recorded last, under a row lock, with its preconditions checked.
    - `Pause::unfinished()` (a missing row, or paused with no marker) refuses sign-in, first-owner claim and bootstrap, `Emergency::recover`, `ops:resume` and the status line.
  - **F-02:** the media target is resolved canonically, including when it does not exist yet. It must be separate from the live root in both directions, never a link, and absent or empty. It is checked again after it is created.
  - **F-03:** a null or malformed `lookup_state.generations` returns 503 on every order write.
  - **F-04:** `Backup::chunk` accumulates reads to the exact length and refuses an early end of file as `media`.
  - **F-05:** each handle is closed exactly once. A rename onto an existing path or link is refused, and the partial file is removed.
  - **F-06:** a missing `ops_state` row fails closed in the guest epoch check, sign-in and `ops:resume`.
  - **F-07:** a test verifies the three-way cycle of a Studio edit, a lookup build and an activation. Deadlocks are detected, bounded retry resolves them, the edit replays once, and every generation-4 digest recomputes from sealed history. No architectural change.
  - **F-08:**
    - manifest type checks and `hash_equals` on part hashes;
    - the media inventory reads every `media_files` row;
    - link-safe removal;
    - docs §7 and §10 updated, with a traceability table in `docs/p5a-review.md`.
- **Gemini's omitted-source gaps:**
  - **Inventory test:** the main recovery test now proves the backup set equals the `media_files` digests plus `Film::retained()`, and that no referenced object on disk lies outside it.
  - **Supervised recovery test:** the F-01 test runs supervised owner recovery on the paused copy, in order:
    1. recover;
    2. enrol;
    3. sign in;
    4. add a backup passkey;
    5. confirm two passkeys and submission still 503;
    6. move media into place;
    7. `ops:resume`.
  - **Sources added to the packet:** the earlier migrations, AuditMedia, Site, Edition, Photograph and Film sources, AccessController, EnrolController, OwnerOnly and Studio routes.
- **Reproduction:** the new tests were run with the 6fd2138 application files swapped in. F-01, F-02, F-03, F-04, F-05 and F-06 each fail. F-07 passes on both versions, as a verification should.
- **Results:**
  - **Local full pinned pipeline** on the tree committed as 884d7f8 (exit 0). Static checks: Pint 221 files, PHPStan no errors. Tests (tests / assertions per group):

    | Group | Result |
    |---|---|
    | empty-order-history | 1 / 9 |
    | studio-upgrade | 1 / 14 |
    | finance-upgrade | 1 / 76 |
    | p5-identity | 8 / 655 |
    | main | 267 / 31,200 |
    | p5-operations | 18 / 739 |
    | p5-recovery | 4 / 1,827 |
    | p5-restore-safety (new process) | 5 / 387 |

  - **Hosted Foundation, exact head:** run 49993837642, job 154103643924, success. It ran on merge f1d7a30, whose tree is identical to the head tree. Assertions per group were 9, 14, 76, 591, 31,200, 712, 568 and 387. Local recovery counts are higher because the bind-mounted local media root holds objects left by earlier runs, and each one is checked as unreferenced.
  - **Drill peak:** 115 MiB of the unchanged 128M.
  - **Lock cycle on the committed head:** 2 deadlocks detected, 1 edit attempt, build and activation exit 0.
- **Harness:** the five restore-safety tests run in their own PHPUnit process. In the same process the recovery group exceeded 128M: each in-process app refresh retains about 0.5 MiB, which is a pre-existing harness behaviour. The limit was not raised. A fourth synthetic lookup key backs the lock-cycle test.
- **Packet:** `P5A-corrective2-884d7f8`, local and uncommitted, in the ignored `local-only/audit-packet/out/`. It was made by the established generator: 5 logical files in 11 parts, manifest SHA-256 fcfc3da9c126b36bb911a15ff70efc053b9f1c68ee8838d90cd4bcc52a3f2085. Contents:
  - the complete 6fd2138..884d7f8 diff;
  - bodies of the 18 changed files at head and the changed application files at base;
  - 51 named dependencies and the seven context documents;
  - the raw hosted log;
  - every local log, including the failing iterations and the negative control.

  Gitleaks found one previously reviewed planning-prose false positive. Nothing was redacted.
- **Limitations:**
  - All evidence is synthetic.
  - The lock-cycle test cannot force which transaction InnoDB rolls back.
  - Directory fsync, the backup user's grants, the custodian's epoch record, owner re-enrolment on a real device and the timed restore on the chosen host remain host items.
- **Gates:** PR #11 remains draft and unmerged. P5B has not started. No procurement, deployment, real data or activation. Stopped for independent acceptance of 884d7f8.

Planning snapshot: c6f3ef3c7a6e7d1edf6b0b0ab43d91175c1105b3

Planning snapshot: c6f3ef3c7a6e7d1edf6b0b0ab43d91175c1105b3

## 2026-12-17 — P5A closed: PR #11 merged at the accepted head (Claude Code Opus)

- **Context:** read at 8c0d071, which records Eraj's explicit approval of the merge. Since 3136268 there have been two planning entries: 42726ca recorded independent acceptance by Gemini and GPT, and 8c0d071 recorded the merge and the P5B B2 cleanup approval. No other document changed.
- **Pre-merge verification (all matched; no discrepancy):**
  - PR #11 head 884d7f85e21744b3ac11ff340dc21f3852da68f2 and base e43fa51c7dff7eed858bbefa35f021d669972d7a; main was still at e43fa51.
  - Head tree 99c886aedd548eebd6010aa6b9a5862f98e5b2f4, the accepted tree.
  - Foundation run 49993837642 succeeded on that exact head.
  - No commits on the branch after the head; the PR was mergeable and clean.
- **Merge:** the PR was marked ready, then merged with a merge commit as for PR #10 (`gh pr merge --merge --match-head-commit 884d7f8`). Merge commit 9215548ed76088e9aad4e0208ba0e7e7ca573490, with parents e43fa51 and 884d7f8. PR #11 is now MERGED (2026-12-17T07:05:28Z).
- **Post-merge verification:**
  - main is 9215548. Its tree is 99c886aedd548eebd6010aa6b9a5862f98e5b2f4, identical to the accepted tree, with no diff from 884d7f8.
  - Foundation triggers only on pull_request, so no run applies to main. The exact-tree evidence of run 49993837642 remains valid, and nothing was re-run.
- **Preserved:**
  - **Approved P5B B2 cleanup.** These are Gemini's minor items 1–4 and notes 1–3, done with focused tests and full checkpoint verification before production qualification:
    - FirstOwner unfinished-restore issue guard;
    - Archive exact reads and exception-safe handle cleanup;
    - scandir, empty-path and symlink root safety;
    - malformed film metadata diagnostic;
    - prepared-source custody wording;
    - standalone test fixture.

    Relevant packets must include the omitted migrations.
  - **External qualification gates:** all still open. These cover the real host restore, filesystem behaviour, custody epoch, devices, legal, rights, stock and launch.
  - **Continuity protocol v2:** unchanged.
- **Not done:** no corrections were implemented, P5B was not started, and nothing was procured, deployed, imported or activated. The `codex/p5-readiness` branch was left in place. Stopped after P5A closure, ready for a fresh GPT conversation and the finalized P5B task.

Planning snapshot: 8c0d07166a573a16f47bdf94b4c56c0a6b26b927

Planning snapshot: 8c0d07166a573a16f47bdf94b4c56c0a6b26b927

## 2026-12-17 — P5B B1 integrated experience checkpoint ready for independent review (Claude Code Opus, exclusive writer)

- Read context/live 4a15de33c0d1b75063a0351d19e9c484e5222cc1 (protocol ca2dbcb, planning 5058e2e, development a7a7114, Studio f400979, architecture bc8774c, integrated audit 4bbd80c, baseline e934e81). Rechecked before publication: unchanged. Base main 9215548 (tree 99c886a). Branch codex/p5b-experience, draft PR #12, head 252a77adb73b8ee04ce2fca9068122d693e76aa3. B1 only. B2 has not started.
- Product defect fixed: from 768 px up, the footer "Type credits" link floated away from its colophon sentence (legacy `.ending a { float: right }`). `edition.css` now unfloats only that link. Negative control: the new check fails on the pre-fix build (768: float right, gap 112 px; 1440: 407 px) and passes after the fix (gap 0 at every width).
- Test defect fixed: `visual.mjs` still expected the film after the P4 rights gate. It now checks the poster-first opening by default and keeps the film checks under VISUAL_FILM=1.
- New evidence, all with synthetic data and the authorised local-only Edition II assets:
  - `tests/experience.mjs`: 8 pages at 320/390/430/768/1440. Automated WCAG 2.2 AA checks found no failures. Covered: keyboard and focus, the drawer (trap, size guide as the last frame from the same source, sold-out option disabled, Escape restores focus), the footer (row 29), no visible AI caption (row 31), silhouette hash 4caff8d8 at 768×1024, and the film under deny, reduced motion, Save-Data and normal playback. Rights approval gave direct 200 and Range 206; withdrawal gave 404 with 0 requests.
  - `tests/film.php`: the rights-path fixture.
  - `tests/ownerTasks.mjs`: six owner tasks at 390 and 320. Each takes at most 3 screens. Taps: confirm 3, pack 4, handover 4, delivery 3, collection 3, Instagram order 8 plus 5 typed fields. Receipt copy and the denied-clipboard selection fallback both work, the token stays out of the URL, and the status link is redeemed. No product change was needed.
  - Accepted journeys P4X1, P4X2 (390/320), P4F 390 and P4G (390/320) were rerun on this branch: all pass.
  - `docs/p5b-review.md` and `docs/p5b-traceability.md`: 58 decisions, D1–D6 and rows 29–31, with gated rows marked as gates.
- Verification:
  - Local pinned pipeline: 305 tests, 34,919 assertions, pass. A first run failed only because the shared tmpfs database still held the film fixture; the 027 rollback trigger correctly refused. It passed after a database reset.
  - Hosted Foundation 50022937379 at the exact head: success, 305 tests, 33,557 assertions, identical trees.
  - Gitleaks: clean.
- Audit packet P5B-B1-252a77a is in local-only (11 files). Manifest SHA-256 c5afaeafec1a72bee448e77f8d72749fda610716105e2761b4df5e9e2bc6b6c4. Two Gitleaks false positives were reviewed and listed: a log SHA-256 and planning prose.
  - The generator's local-path redaction now also covers backslash and URL-encoded forms, and it stops if the user name remains. The earlier draft packets were regenerated, not shared.
  - Private screenshots, images, fonts and the film are excluded. Their hashes are listed.
- Advisory findings, not changed: listing and product pages start at h2; the home page lacks a meta or og description (owner copy).
- Limitations: portable desktop browser only. Physical devices, screen readers, Instagram WebView to Safari, real networks and field Core Web Vitals are not covered. Lab readings are single observations.
- Gates unchanged: host, devices and media, owner facts, AUD-01 stock truth, legal, rights, payment and activation.
- No merge, deployment, activation, provider contact, spend, B2 or P6. PR #12 stays draft pending independent B1 review and an explicit exact-head merge approval.

Planning snapshot: 4a15de33c0d1b75063a0351d19e9c484e5222cc1

## 2026-12-17 — P5B B1-R corrective checkpoint (F-01 to F-05) pushed; packet ready; awaiting independent review (Claude Code Opus, exclusive writer)

- Read context/live 0b339fc6cd41aacb15292085f57195de957cb8f6 (protocol ca2dbcb, planning a1eb3ee, development 669c958, Studio f400979, architecture bc8774c, integrated audit 4bbd80c, baseline e934e81). Rechecked before publication: unchanged.
- Approval: "B1-R explicitly approved" (planning 2026-12-17), covering F-01 to F-05. F-06 stays with B2/P6.
- Refs: draft PR #12, branch codex/p5b-experience. Audited head 252a77a → new head ec9975c39b4a721c9392f51d36d7244c519cf47c (tree c793499ba8affad2fd52e3d8bf4845528aeb664f). PR base main 9215548.
- Scope: no product code changed. Two fixtures, three harness files, two documents.

### Findings

- **F-01, root cause.** A script that boots Laravel's console kernel without running a command reports any uncaught exception and exits 0. Reproduced with RuntimeException and abort(422); plain PHP exits 255. The committed `film.php --withdraw` withdrew the rights, then the republish failed with 422. It never printed "withdrawn", yet exited 0, both directly and through the wrapper; the wrapper only execs and masked nothing. The live checks passed because the withdrawal had already committed in its own operation.
- **F-01, fix.**
  - `film.php` and `edition.php` exit 1 on any exception.
  - `--withdraw` only withdraws: no republication, edition unchanged, prints `withdrawn <digest> edition <n>`.
  - `--republish` must print `republish refused 422 edition <n>`.
  - Approval stays digest-bound. Prepared cuts stand in for the FFmpeg worker, which is not qualified.
  - `experience.mjs` calls the fixture directly with documented synthetic keys; the wrapper is retired.
  - Verified: approved direct 200 and Range 206; after withdrawal, no film markup, 0 requests, poster kept, direct and Range 404; all `no-store, private` from `App\Http\Surface`; republication refused with the clip still 404.
- **F-02 and F-05.** The new `tests/a11y.mjs` enforces every finding:
  - landmarks, h1 count and skipped levels, alt text, ids, labels and names;
  - 2.5.8 spacing, circle-to-target and circle-to-circle;
  - contrast, and image-backed text sampled from real pixels (the `.heropair` included);
  - full keyboard traversal past the footer, with the skip link first;
  - overflow.

  Dispositions: a page without an h1 (two or a skipped level still fail), inline links, and one native unsized checkbox. Results:
  - 45 audits; 96–99 image-text samples, lowest 5th-percentile contrast 5.01:1;
  - home 54/55 keyboard stops, product 34/35;
  - drawer 17 distinct dialog controls, no escape, no body focus, Escape restores;
  - sold out: Add stays disabled after a forced click and enables for an available size;
  - refused autoplay comes from Edge's own policy (NotAllowedError before any user activation): poster, control, note and recovery asserted, no request-count claim;
  - reduced motion and Save-Data: 0 video requests.
- **F-03.** Owner tasks at 390 and 320 audit 14 guest and Studio screens and fail on any guest or Studio browser error. T7 records the REDX bank settlement from Home: 2 screens, 3 taps, 2 typed amounts, with the exact-match confirmation kept. Counts for T1–T6 are unchanged, as are the receipt, clipboard, private-link and token checks.
- **F-04.** All eight discrepancies are corrected in `docs/p5b-review.md` and `docs/p5b-traceability.md`:
  - hash claim;
  - commerce.mjs is not in Foundation;
  - withdrawal description;
  - denied-autoplay request claim;
  - header attribution;
  - counts;
  - footer reference;
  - 04-03 is now a gate; AUD-02 → WorkflowTest expired-offer test; AUD-05 → InsightsTest reminders, the P4F drill-down and code reading.

  A sanitized private-artifact hash inventory is added (67 files; path, size and SHA-256 only).

### Negative controls

Logs are in local-only. Each control fails on its intended assertion:

- A: playable ignores the latest decision.
- B: republish guard removed.
- C: the 252a77a fixture.
- D1: missing alt.
- D2: unnamed control.
- E: spacing geometry.
- F: non-modal drawer.
- G: guest console.error.

Failed and invalid iterations are retained:

- a G attempt aimed at `public.ts`, which the guest pages do not load;
- flaky deny sampling, caused by Playwright evaluates acting as a user gesture;
- one final-run attempt served by a stale server, not counted.

### Verification

- experience.mjs passed on committed head ec9975c, from the documented prerequisites (fresh keys, migrate:fresh, edition, film, server).
- Owner tasks: 390 on ec9975c; 320 on the same harness before the commit.
- visual.mjs passed on a freshly seeded fixture.
- Local pinned pipeline: exit 0, 305 tests, 34,963 assertions.
- Hosted Foundation 50048382398 at the exact head: success, 305 tests, 33,554 assertions, identical tree.
- Gitleaks: clean.
- Packet P5B-B1R-ec9975c is generated in local-only, pinned to the context revision this entry creates.

### Limits and next step

- Not claimed: WCAG certification, physical devices, screen readers, Instagram WebView, the FFmpeg worker. Host, commercial, legal, rights, custody, AUD-01 and launch gates are unchanged.
- No merge, deployment, activation, provider contact, real data, B2 or P6. PR #12 stays draft pending independent B1-R review and an explicit exact-head merge approval.

Planning snapshot: 0b339fc6cd41aacb15292085f57195de957cb8f6

## 2026-12-17 — P5B B2 checkpoint I: P5A residuals and B1-R audit findings corrected; B2 methodology declared (Claude Code Opus, exclusive writer)

- Read context/live d5688f2fce36f6c6e5d1b9aaa4441a1b66a8b18f (protocol ca2dbcb, planning 88d3b2f, development ba08ccb, Studio f400979, architecture bc8774c, integrated audit 4bbd80c, baseline e934e81). Rechecked before publication: unchanged.
- Approval: the owner-approved "P5B B2 — Consolidated Implementation and P5 Exit Verification" assignment.
- Refs: draft PR #12, branch codex/p5b-experience. B1-R head ec9975c → checkpoint I head 1de802dab4b8f2ea256455b570ef66fad8a57435 (tree 57f500307ede281daad5021f5a1f04b45d0c6537). PR base main 9215548.

### P5A residuals

- Minor 1: `FirstOwner::issue()` refuses while a restore is unfinished, and `studio:enrol` reports it.
- Minor 2: archive reads accumulate to the exact length and fail closed on damage.
- Minor 3: archive handles are released exactly once, before cleanup, and the original failure is kept.
- Minor 4: restore targets and cleanup enumerate every entry with scandir, normalise aliases, refuse "..", and never follow links. 17 unsafe targets are tested.
- Note 1: malformed film metadata is an explicit media failure in `catalogue:audit`.
- Note 2: the runbook now separates repository-derived artifacts, privately custodied prepared sources and imported media.
- Note 3: `p5-restore-safety` runs standalone (`dev/restore-safety.sh`, its own CI step). Locally: 11 tests, 628 assertions.
- The packet will include the four migrations that were omitted before.

### B1-R findings

- M-01: every harness writes a provenance record, and `p5bEvidence.mjs` runs them. Task JSON is written per width.
- M-02: text-shadow, decoration and stroke are suppressed while sampling. Expected, captured and skipped samples are asserted, and minimums below the requirement are recorded. Pre-commit reading: 96 samples, lowest 5th percentile 4.57:1. The minimum is 4.22:1 on "Inverno / A knitwear study" at 1440. It is left to P6 manual follow-up (MD-04), with no design change.
- M-03: section and width allowlists, coverage, offscreen focus and exemption records are asserted.
- M-04: `film.php` and `edition.php` exit 1 on bootstrap, connection and fixture failures (`dev/fixture-failures.sh`, in CI).
- M-05: the documentation is corrected. AUD-05 now has its own test for the confirmed-order invariant.
- N-01: the drawer has 16 focusable descendants plus the dialog.
- N-02: wording separates activation from passive autoplay. A Studio error control was added.
- N-03: lookup keys are passed explicitly, HTTP failures are collected, and the runner stops only the server it started. The 3,528 ms 390 LCP was the first page against a cold server, and is re-measured in checkpoint II.

### Negative controls

- `dev/b2-negative.php`: 14 controls in temporary copies, each failing with its intended message: all 14 pass on the final code (minor1 to minor4, note1, note3, media-film-limit and aud05-prune-releases).
- `dev/b2-harness-controls.mjs`: 5 contrast-harness controls plus a baseline. Keeping the shadow reproduces B1-R's 5.01 and 4.28.
- M-03: 6 allowlist controls. N-02: the Studio console-error control.

### Verification

- The first local pinned pipeline failed the new AUD-05 test. It fixed the Home count at 1, and the suite's shared database had 16 overdue confirmed orders. The test is corrected, and the failure is recorded in the review.
- A second run reused a stale sql container and is not counted. A third, on a fresh database, ran out of memory in the main group, which was already at 122.5 MB in B1-R. The AUD-05 test now runs in its own `p5b-b2` process. The limit is unchanged.
- Local pinned pipeline on a fresh database: exit 0. 312 tests and 35,306 assertions. Pint 222 files, PHPStan clean, and the audits and fixture-failure checks pass. Peak memory: 122.5 MB in the main group and 126.5 MB in p5-restore-safety, so little headroom.
- Hosted Foundation at the exact head: Foundation run 50080884634, job 154401006733: success. 312 tests and 33,888 assertions in the pipeline, plus the standalone restore-safety step (11 tests, 628 assertions). The merge tree matches head tree 57f5003.
- Pint, PHPStan and gitleaks (working tree and committed range): clean. The commit hook and `dev/secrets.sh` covered 3 commits from origin/main, with the synthetic credential rejected (42). The push went out before the range scan finished: its first attempt failed on a Git Bash path rewrite and was rerun clean after the push.
- Evidence harnesses at the exact head: `p5bEvidence.mjs` ran visual, experience, tasks-390 and tasks-320 at 1de802d: exactHead true, nothing dirty, all exit 0. 45 audits, 99 overlay samples, 0 skipped, lowest 5th percentile 4.57:1 and minimum 4.22:1 (same text). Drawer: 16 focusable descendants at 390 and 1440. No faults. All 7 owner tasks pass at both widths. Visual LCP: 3,152 ms on the first cold page at 390, 180–420 ms for the rest.

### Methodology declared before measurement

- `docs/p5b-performance.md` sections 1–3 and the `dev/bench` harness are committed in this checkpoint, before any benchmark measurement. Budgets: A07, with 30 % headroom.
- `docs/p6-qualification.md`: the P6 checklist. Nothing in it has been carried out.

### Limits and next step

- No merge, deployment, activation, provider contact, real data, load on shared hosting, live restore, or production capacity or RPO/RTO claim.
- Host, commercial, legal, rights, custody, device, AUD-01 and launch gates are unchanged. PR #12 stays draft.
- Next: checkpoint II benchmark on the isolated `inverno-bench` stack.

Planning snapshot: d5688f2fce36f6c6e5d1b9aaa4441a1b66a8b18f

## 2026-12-17 — P5B B2 checkpoint II: SafeLog channel defect fixed; benchmark, lab and resilience measured against the declared budgets (Claude Code Opus, exclusive writer)

- Read context/live e7b709b1b04434a2e9b91531a58656bc6b39445a (protocol ca2dbcb, planning 88d3b2f). Rechecked before publication: unchanged.
- Approval: the owner-approved "P5B B2 — Consolidated Implementation and P5 Exit Verification" assignment.
- Refs: draft PR #12, branch codex/p5b-experience.
  - Checkpoint I head 1de802d.
  - Pre-measurement corrections 92ca742aa33887a17ce2e8b5b018629d0003c5bd (tree fe2bb53).
  - Results head ec934c9ab69938f859000301d23c2fb6353cc467 (tree a3402d3).
  - PR base main 9215548.

### Found before measurement: SafeLog never ran through the log channel

- `SafeLog` did not implement Monolog's `ProcessorInterface`, so Laravel could not build the only log channel. Every log call fell back to the emergency logger, which writes full messages, context and traces to `storage/logs/laravel.log`.
  - The fixture's copy had reached 47.5 MB. It holds synthetic test output only.
  - The defect dates from P5A A1 (08df1f2).
  - Whether real data ever reached such a file is not established, but P5 used synthetic data and no deployment exists.
- Fix: the processor implements the interface.
  - New BoundaryTest through the configured channel. It failed before the fix and passes after it.
  - New negative control: `safelog-channel`.
- Harness corrections before measurement, at 92ca742: clean cold readings, race and outage pieces through the reviewed publish path, film approval before the first workload, the declared resilience procedures, and results written on failure. Recorded in `docs/p5b-performance.md` 1.8.
- Hosted Foundation for 92ca742: run 50090163532, job 154433891198, success. Merge tree matches fe2bb53.

### Measured at 92ca742

All on the isolated `inverno-bench` stack: app and database 1 CPU and 1 GiB each, loopback only, synthetic data. The main run recorded `exactHead: true` with nothing dirty. Every run is reported, with none repeated selectively.

- **Server TTFB.** No errors in any workload.
  - Dynamic p95: W10 68.6 ms, W25 75.4 ms, W50 244.3 ms, 15-minute steady 76.7 ms, burst 234.4 ms, overlap 74.4 ms, clip 83.6 ms. All met with headroom (budget 600 ms).
  - Cacheable p95 at most 99.1 ms (budget 300 ms).
  - Highest single responses: 1,142.6 ms (W50) and 1,980.2 ms (burst).
- **Checkout writes.** Placement p95 444.6 ms, confirmation p95 498.6 ms, overlap placement p95 178.2 ms. All met with headroom (budget 1.5 s).
- **Races.** 50 rounds for 1–5 simultaneous buyers, all passing, with 110 confirmed and 40 left pending as the unit counts require.
- **Invariants.** They held after every step, and all 7 negative-control perturbations failed as intended.
- **Overlap.**
  - The backup ran during load in 4,663 ms: 702 media objects, 163.0 MB. It verified with the offline key.
  - The film worker pass was a no-op (no film waiting).
- **Database restart.** 34 fast 500s over 3.6 s, then no errors in the final 60 s. No manual step was needed.
- **Database stopped during a checkout: not met as declared.**
  - No response within 10 s.
  - The diagnostic probe read `/health` 503 at 15.4 s, `/shop` 500 at 15.4 s and checkout 500 at 30.8 s. Docker name lookups take about 3.9 s each, and there is no connect timeout.
  - No partial order. The identical retry placed one order (204). The replay answered 204, and stock was unchanged.
- **Lab** (Edge, no network delay, 5 loads per profile):
  - Phone LCP max 1,880 ms: met, without headroom.
  - Desktop LCP max 700 ms.
  - CLS about 0.
  - Interaction max: phone 216 ms, not met (one load; median 120 ms). Desktop 72 ms. Desktop ratio 2: 160 ms.
- **Transfer** at gzip-6:
  - Phone 510,851 bytes: met, without headroom.
  - Desktop 370,161 bytes.
  - Desktop ratio 2: 697,797 bytes, not met. It is mostly the two 1440 opening photographs.
  - Public JavaScript: 7,633 bytes.
  - A ratio-3 phone fetches the 720 film cut (1,391,769 bytes), not the 480 cut (705,086 bytes).
- **Results document.** `docs/p5b-performance.md` section 4. The tables are printed by `dev/bench/report.mjs` from the raw results, which stay local-only.

### Dispositions

- No product code changed in response to the readings.
- P6 items carried: MD-02 (cut selection and real-image transfer), HO-02 (where stderr goes) and HO-06 (database failure timing, with a connect timeout if the database is remote).
- The review summary is in `docs/p5b-review.md`.

### Verification of the results commit

- Commit hook gitleaks: clean.
- `dev/secrets.sh` over the new commit: clean, with the synthetic credential rejected (42). Its first attempt failed on the Git Bash path rewrite again and was rerun with path conversion off before the push.
- Hosted Foundation for ec934c9: run 50105292619, job 154487433838: success. 313 tests and 33,903 assertions in the pipeline, plus the standalone restore-safety step (11 tests, 628 assertions). The merge tree matches head tree a3402d3.

### Limits and next step

- No merge, deployment, activation, provider contact, real data, shared-host load, live restore, or production capacity or RPO/RTO claim. Portable-lab readings only.
- All host, device, commercial, legal, rights, custody, AUD-01 and launch gates are unchanged. PR #12 stays draft.
- Next: checkpoint III, the final integrated regression and P5 exit traceability, then the sanitized audit packet for ec9975c..final.

Planning snapshot: e7b709b1b04434a2e9b91531a58656bc6b39445a

## 2026-12-17 — P5B B2 checkpoint III: P6 qualification checklist, final integrated regression and P5 exit traceability; sanitized audit packet produced (Claude Code Opus, exclusive writer)

- Read context/live 6bb477ce7027a717876f28a552020116359456cb (protocol ca2dbcb, planning 88d3b2f). Rechecked before publication: unchanged.
- Approval: the owner-approved "P5B B2 — Consolidated Implementation and P5 Exit Verification" assignment.
- Refs: draft PR #12, branch codex/p5b-experience. Final head 45d807cf042472ac3730a1815e63d851ad417afd (tree 7300941d5c14b6e72e7248249aea95008fcf73c1). B2 commits since the B1-R head ec9975c: 1de802d, 92ca742, ec934c9, 45d807c. PR base main 9215548.

### Checkpoint III

- `docs/p6-qualification.md`: the P6 checklist, grouped into five gate categories:
  - G1 portable lab;
  - G2 host;
  - G3 devices and media;
  - G4 owner facts;
  - G5 legal, rights, payment and activation.

  Each item lists preconditions, procedure, expected outcome, evidence and responsible party. Every item is "Not started". Checkpoint II added HO-02 (where stderr goes), HO-06 (database failure timing) and MD-02 (film cut and transfer readings).
- `docs/p5b-traceability.md`: the 58 decision rows, D1–D6, Open Notes 29–31, film rights, the B2 SafeLog correction and the A07 measurement outcome. The exit summary maps every gate to one category and checklist item. AUD-01 stays a gate (G4 / OF-01). The categories stay distinct, and portable-lab evidence stands in for none of the others. P5 acceptance is not self-certified.

### Final integrated regression

- Local pinned pipeline at ec934c9, on a fresh database. 45d807c changes only `docs/p5b-traceability.md`.
  - Exit 0: 313 tests and 35,350 assertions.
  - Pint 222 files and PHPStan clean. Composer and npm audits 0. Fixture-failure checks as expected.
  - Peak memory 120.5 MB in main and 126.5 MB in p5-restore-safety, under the unchanged 128M.
- Hosted Foundation at the final head: run 50108819344, job 154499947883, success.
  - 313 tests and 33,901 assertions, plus the standalone restore-safety step (11 tests, 628 assertions).
  - The merge tree matches head tree 7300941.
- Exact-head evidence harnesses at 45d807c (`p5bEvidence.mjs`: experience, tasks-390, tasks-320, visual): all exit 0, exactHead true, nothing dirty. 45 audits, 99 overlay samples, 0 skipped, lowest 5th percentile 4.57:1 and minimum 4.22:1 ("Inverno / A knitwear study" at 1440, P6 MD-04). Drawer: 16 focusable descendants at 390 and 1440. No faults. All 7 owner tasks pass at 390 and 320. Visual LCP: 2,020 ms on the first cold page at 390, 164–296 ms for the rest.
- Secret scans: gitleaks clean in the commit hook on every B2 commit. `dev/secrets.sh` was run over each pushed range, with the synthetic credential rejected (42).

### Audit packet (local-only, not committed)

- Label `P5B-B2-45d807c`: head 45d807c, correction base ec9975c, context revision 6bb477c, hosted run 50108819344.
- `05-PACKET-MANIFEST.md` SHA-256 73bb8423a6f1d12d01e8a22d0900a125fb76eea8d1a85c22674529d2dcb82b77. 14 numbered parts plus the manifest, about 3.5 MB, with nothing truncated. Sources come from committed revisions only, including the four previously omitted migrations.
- 62 evidence items, including failed iterations, the measured results and a SHA-256 inventory of the raw benchmark files. Private images, fonts, film, screenshots and the bench keys are withheld.
- Gitleaks over the packet: 2 findings, both read and accepted as non-secrets and listed in the manifest. One is a log-file digest; the other is planning prose already accepted in B1-R.
- Manual screen: no email address, local user name, key material or private asset. Phone-like values are committed dummies.
- Generator corrections:
  - The first attempt stopped before writing, because JSON-escaped paths kept the local user name. The local-only generator now also redacts that form.
  - The second attempt was quarantined on the two findings above. That copy was removed after review, and the packet was regenerated.
- Not committed and not uploaded anywhere. The owner transfers it.

### Limits and next step

- Not done, and not authorised: merge, ready-for-review, deployment, activation, provider contact, procurement, real data, rights approval, shared-host load, live restore, and production capacity or RPO/RTO claims.
- Continuity v2 fallback is not activated.
- All G2–G5 gates are unchanged. PR #12 stays draft.
- Next: the owner transfers the packet to the independent reviewer. GPT coordinates and gives final acceptance.

Planning snapshot: 6bb477ce7027a717876f28a552020116359456cb

## 2026-12-18 — P5 closed: PR #12 merged at the accepted head (Claude Code Opus, exclusive writer)

- Read context/live 913233b5a1a3b4fda8f170a66ef2bc7c262cf01e (protocol ca2dbcb).
  - Independent acceptance: planning "2026-12-18 — P5B B2 portable acceptance; exact-head merge approval pending" (dc9c292). Gemini's static packet verdict was ACCEPT WITH NAMED NON-BLOCKING ITEMS, and GPT gave final acceptance.
  - Merge authorization: planning "2026-12-18 — PR #12 exact-head merge explicitly approved" (913233b), from the owner.
  - Rechecked before publication: unchanged.
- Verified remotely before the merge, all matching:
  - PR #12 was open, draft, MERGEABLE/CLEAN, head 45d807cf042472ac3730a1815e63d851ad417afd.
  - Base and main were both 9215548ed76088e9aad4e0208ba0e7e7ca573490.
  - Branch tree 7300941d5c14b6e72e7248249aea95008fcf73c1.
  - Hosted Foundation run 50108819344, job 154499947883: success at that head. It checked out merge 39ecea6 (parents 9215548 and 45d807c), whose tree is 7300941.
- Merge: PR #12 marked ready, then merged with a merge commit, as for PR #11, pinned to the accepted head (`--match-head-commit`).
  - Merge commit d7dae139daa0be20b6403d5fda13aa6e4efd6808, "Merge pull request #12 from erajt571/codex/p5b-experience", parents 9215548 and 45d807c.
- Verified after the merge: origin/main is d7dae13, the accepted head is an ancestor, and the main tree is 7300941d5c14b6e72e7248249aea95008fcf73c1, identical to the accepted tree. The workflow runs on pull requests, so no new hosted run was triggered for the push to main. The tested merge tree is the same tree.
- Nothing was modified or rerun in this task: no source, documentation or branch changes, and no tests, audits or benchmarks.

### P6 carry-forward (retained from planning dc9c292; not executed)

- **Checklist reconciliation before P6 execution**, superseding `docs/p6-qualification.md` where they conflict:
  - DV-05: an independent tester runs the seven Studio tasks on a real phone. No mandatory business-owner rehearsal.
  - DV-01: muted inline autoplay by default where permitted, with a discreet control or poster fallback. Respect reduced motion and browser restrictions.
  - B07: restore the ten-file real iPhone upload and conversion gate (HEIC/HEVC/Live Photo/portrait/orientation/EXIF-GPS).
  - 04-03: verified Dhaka and outside-zone map, and REDX timing.
  - 01-06: explicit approval before activating a promotion.
  - The technical custodian is distinct from the business owner, including in the passkey, recovery and backup custody rows.
  - Traceability is corrected to match.
- **M-02:** latency margin is not host resource headroom.
  - Measure CPU, RAM, entry processes and database connections within provider permissions (HO-02, HO-04).
  - Qualify active FFmpeg overlap, prune, and an interrupted worker or lease under traffic (MD-01 and host resilience). No shared-host load without permission.
  - Keep the independent timed restore and RPO/RTO targets.
- **m-01, HO-06:** a short PDO connect timeout for a network database (proposed 3–5 s), with DNS handled separately. Prove failure within 10 s and exactly-once retry on isolated staging. Never stop a shared provider database.
- **m-02, proposed hardening, needs P6 implementation approval:**
  - `Archive::create` header-failure handle cleanup.
  - `Backup::database` cleanup when the transaction fails before its try block.
  - `AuditMedia` JsonException handling.
  - Each with focused fault tests.
- **m-03:** no rerun is needed solely for the benchmark offset. The per-request traces are inventoried but were not independently inspected.
- **m-04:** correct the historical versus final counts and the manifest labels. Follow up interaction latency in HO-05 and on real devices.
- **m-05:** track the 128M CI ceiling, splitting processes if needed. MD-02: high-DPR transfer (697,797 bytes at 1440, ratio 2) and cut selection. The 720 film cut is 1.392 MB, which meets 1.5 MB without the 30 % margin. MD-04: the actual contrast minimum of 4.22:1 and the bright film frames.
- **Also carried:** HO-02 (where stderr goes) and the SafeLog production check.
- **All external gates stay open:** host, domain and cost; devices; media rights; stock (AUD-01); legal and payment; custody; cutover; activation; launch.
- **Preserved:** the 58 decisions, D1–D6, Edition II and the owner-simplicity requirement.

### Limits

- No P6 execution, corrective implementation, procurement, provider contact, deployment, real-data import or activation.
- Continuity v2 stays on standby. GPT coordinates P6 separately.

Planning snapshot: 913233b5a1a3b4fda8f170a66ef2bc7c262cf01e

## 2026-12-18 — P6 carry-forward corrections, guarded host probe and deployment preparation: draft PR #13 pushed; packet ready; awaiting independent delta review (Claude Code Opus, exclusive writer)

- Read context/live 8be47a3e341abdc153e1eb92d76a29f05092ac72 at the start (protocol ca2dbcb, planning c034982).
  - Rechecked before publication: df691bb2446be073eeb47a6890ce21dfa848ddf9. Only planning changed (840d649), with three entries: hosting enquiries sent, domain cart evidence, and domain purchased.
  - Reconciled: getinverno.com is recorded as registered (owner-confirmed; DNS, TLS and registrar settings not verified), and HO-01 records the two enquiries, replies pending. This is commit c5b671e, comments and documentation only. No authorisation is inferred.
- Approval: planning "2026-12-18 — Immediate P6 execution scope approved", and the owner's P6 instruction (essential technical corrections and deployment preparation; no merge, procurement, deployment, real-data import or activation).
- Refs: draft PR #13, branch codex/p6-hardening, base main d7dae139daa0be20b6403d5fda13aa6e4efd6808. Commits b3685ef, 6c88594, c5b671e. Head c5b671e58c26ccc1e798c8a4bd4eeaae59700914 (tree 4e36781c7ff9732697e7744cf0d59b0323f1e0d9).

### Corrections

- **m-01 / HO-06:** `PDO::ATTR_TIMEOUT` from `DB_CONNECT_TIMEOUT` (default 3 s) on the `mariadb` and `restore` connections.
  - `App\Operations\FailFastConnector`, bound as `db.connector.mariadb`, remembers a lost-connection connect failure per DSN for 10 s in the PHP process. Laravel's connect retry and query retry therefore no longer multiply the wait.
  - Portable readings, using a stalled local listener and never a stopped shared database:
    - Before: `GET /health` took 12.2 s with the 3 s timeout (four connect waits).
    - After: about 3.1 s (`/health` 503, `/shop` 500, `POST /checkout` 500).
    - The identical retry and replay after recovery place exactly one order, and stock events are unchanged.
  - DatabaseOutageTest. Host readings stay HO-06.
- **m-02:** Three fixes, each with a fault test:
  - `Archive::create` releases the archive when the header cannot be written.
  - `Backup::database` releases the archive and records the failure when the snapshot fails to start.
  - `ops:audit-media` reports JSON the decoder refuses as damaged media.
- **HO-02 / RS-04:** `php artisan ops:probe [--json] [--durability]`.
  - Read-only: database reads run in a rolled-back `READ ONLY` transaction.
  - `--durability` writes, syncs, renames and removes one file on the backup disk.
  - Prints no host, path, user name or key. HostProbeTest.
- **m-05:** The single restore-safety process exceeded the pinned 128M after the full suite: it stopped in the malformed-film test. In the same container, it peaked at 124.5 MB alone at d7dae13 and 125.0 MB at b3685ef.
  - Split into `p5-restore-safety` (9 tests) and `p6-restore-safety` (5 tests). `dev/restore-safety.sh` runs each from a fresh database. The limit is unchanged.
- **Reconciliation:**
  - `docs/p6-qualification.md`: DV-01, DV-05, MD-01, MD-02, MD-05, HO-01, HO-02, HO-04, HO-06, the RS rows, OF-04 and LG-06, with the custodian distinct from the business owner, plus a G1 table for these corrections.
  - `docs/p5b-traceability.md`: counts labelled by head, and gates mapped to the new items.
- **Deployment preparation**, none of it run on a host:
  - `dev/release.sh <commit>`: builds a reviewed commit, never the working tree.
  - `dev/install-release.sh`: stages and probes the approved commit only. The switch needs `--switch` and a matching `APP_RELEASE`.
  - `application/.env.production.example` (placeholders) and `docs/p6-deployment.md`.

### Verification

- **Local pinned pipeline** at 6c88594, on a fresh database (`down`, then `run --rm check`). c5b671e changes only comments and documentation.
  - Exit 0: 318 tests and 35,618 assertions across 11 PHPUnit processes.
  - Pint 226 files and PHPStan clean. Composer and npm audits 0. Fixture-failure checks as expected.
  - Peak memory: main 123.0 MB, p5-restore-safety 99.0 MB, p6-restore-safety 112.5 MB, p6 68.5 MB. Restore drill peak 115.5 MiB.
  - Earlier iterations kept as evidence:
    - Iteration 1 was not counted: the stack's database kept development data, and a rollback refused to discard inventory history before any test ran.
    - Iteration 2 at b3685ef: every group passed until restore-safety ran out of memory (m-05, above).
- **Standalone restore-safety** (`dev/restore-safety.sh`), run alone: 95.0 MB and 106.5 MB.
- **Negative controls** (`dev/b2-negative.php`): note1-audit-exception, p6-audit-json, p6-archive-header, p6-fail-fast, p6-connect-timeout and media-film-limit each fail with their intended message.
  - Proposed control p6-snapshot-start did not discriminate (the mutated code passed: PHP releases the unreferenced archive during unwinding). It was removed and is disclosed.
  - The p6-fail-fast expected message was corrected after its first run.
- **Hosted Foundation** at the head: run 50151338742, job 154649533649, success. It checked out merge a798f8a (parents d7dae13 and c5b671e), whose tree 4e36781 is identical to the head tree. 318 tests and 34,096 assertions, plus both standalone restore-safety processes (9 tests and 527 assertions; 5 tests and 138 assertions). Peak memory: main 123.0 MB, restore-safety 99.0 and 112.5 MB, and 95.0 and 106.5 MB alone. Run 50150951207 at 6c88594 also succeeded.
- **Release build:** `dev/release.sh 6c88594` produced `inverno-6c88594d5acf.tar.gz`, SHA-256 42b4e240f5437aa6a21c2f95830ac0b42331e09d760d762c612bb56447f412f2. It stays in local-only and was not uploaded.
  - RELEASE.json names the commit and tree. It contains no `.env` except the examples, no tests, no local-only material and no storage files. All 7,798 entries in SHA256SUMS verified.
  - Reproducibility of a second build is not verified.
- **Secret scans:** gitleaks clean in the commit hook on every commit. `dev/secrets.sh` was run over origin/main..HEAD, with the synthetic credential rejected (42).

### Audit packet (local-only, not committed)

- Label `P6-hardening-c5b671e`: head c5b671e, base main d7dae13, context revision df691bb, hosted run 50151338742.
- `05-PACKET-MANIFEST.md` SHA-256 cb49c91f2741f4fdffbc991dc3a53762ef4fe8ae42f4f796a63fdcdcb0fee58a. 10 numbered parts plus the manifest, about 2.3 MB, with nothing truncated. Sources come from committed revisions only, with 16 named dependencies.
- 12 evidence items, including the three pipeline iterations, both negative-control runs, the secret scans, the release build and its inspection, and the two exploratory scripts. Failed iterations and the non-discriminating control are disclosed.
- Gitleaks over the packet: 1 finding, the planning sentence on backup-key failure cases, already accepted in B1-R and B2. It was read again, accepted as a non-secret and listed in the manifest.
- Manual screen: no e-mail address, local user name or key material. The only token-like value is the committed synthetic `ghp_` control in `dev/secrets.sh`.
- Generator stops:
  - The first attempt stopped before writing, because the release inspection log's `ls -la` owner column held the local user name. That column is masked in the evidence copy, and the provenance says so.
  - The second attempt was quarantined on the reviewed prose finding. That copy was removed, and the packet was regenerated.
- Not committed and not uploaded anywhere. The owner transfers it.


### Limits and next step

- Not done, and not authorised: merge, ready-for-review, deployment, DNS, TLS, procurement, real data, activation, shared-host load and production capacity or RPO/RTO claims.
- Nothing ran on a host. HO-01 to HO-06, RS-01 to RS-04 and every G2–G5 gate remain open. The main suite's 123.0 MB peak is tracked under m-05.
- Next: the owner transfers the packet to the independent reviewer for an exact-head delta verdict. Merging needs separate explicit approval.

Planning snapshot: df691bb2446be073eeb47a6890ce21dfa848ddf9

Planning snapshot: df691bb2446be073eeb47a6890ce21dfa848ddf9

## 2026-12-18 — P6 targeted correction: a failed host probe blocks install-release.sh --switch (PR #13, c8b0584); awaiting GPT direct acceptance (Claude Code Opus, exclusive writer)

- Read context/live abe6ce1c4a771f9404c5270c055e0c37277d593c (protocol ca2dbcb, planning 11cd121). Rechecked before publication: unchanged.
- Approval: planning "2026-12-18 — P6 targeted corrective approval" (abe6ce1), and the owner's instruction for this checkpoint. GPT performs direct independent acceptance; no Gemini packet is required for this checkpoint.
- Refs: draft PR #13, branch codex/p6-hardening, head c8b05841deca5c64b04bea24082949b32f971c4b (tree b5af789d8499cad56912b572b3c2a996100d1f60), one commit since the previous head c5b671e.

### Correction

- `dev/install-release.sh`: the probe's exit status was swallowed (`… || echo`), so `--switch` repointed `current` even when `ops:probe` reported a gap or could not run. A non-zero probe now refuses `--switch` with exit 2 before `current.next` is created, and `current` stays unchanged. Without `--switch`, a failed probe still only reports.
- `dev/install-release-test.sh` (new), run in `dev/check.sh` and so in hosted CI. It uses a synthetic base, a synthetic artifact built like `dev/release.sh`, and a stub `php` standing in for the probe. It checks:
  - Probe exit 1 (gap) and 127 (cannot run): `--switch` refused, `current` unchanged, no `current.next` left.
  - Probe exit 1 without `--switch`: nothing live changes.
  - Control: probe exit 0 with `--switch` switches.
- `docs/p6-deployment.md`: records the refusal, and that an existing `releases/<commit>` is reused without re-verification.

### Verification

- **Focused**, in the pinned image (`docker build -q dev`): the test passes against the fixed script. Against the unfixed `c5b671e:dev/install-release.sh` it fails as intended: exit 0 where 2 was expected, and the log shows "stub probe exit 1" followed by "current -> releases/2222…". `sh -n` is clean on the three scripts.
- Application code is unchanged since c5b671e. The full pinned pipeline was not rerun locally; hosted CI runs it at the head.
- **Hosted Foundation** at the head: run 50155807489, job 154665264236, success. It checked out merge 990a363 (parents d7dae13 and c8b0584), whose tree b5af789 is identical to the head tree. The log shows `install-release-test.sh` passing all four cases, then 318 tests and 34,099 assertions, plus both standalone restore-safety processes. Peak memory: restore-safety 99.0 and 112.5 MB, and 95.0 and 106.5 MB alone.
- **Secret scans:** gitleaks clean in the commit hook. `dev/secrets.sh` was run over origin/main..c8b0584 (4 commits), with the synthetic credential rejected (42).

### Existing-release reuse: remaining integrity concern (reported, not changed)

When `releases/<commit>` already exists, the script verifies the new artifact in a staging folder and then discards it. It probes and switches to the existing folder without checking it. Remaining gaps:

1. **Contents are not re-verified.** Files edited, deleted or added after the first staging (by hand, by a failed copy, or by tampering) go live unchecked.
2. **Identity is not compared.** The existing folder's `RELEASE.json` is not compared with the artifact's, so a folder with the right name but other contents is trusted.
3. **Links are not checked.** The `.env` and `storage` links in the existing folder are not checked to point at `shared/`.
4. **A plain re-check would misfire.** Rerunning `sha256sum -c SHA256SUMS` there would fail on `./storage/.gitignore`, because `storage` is then the shared link. It would also miss added files, because only listed files are checked. A sound check would compare the file list as well as the digests, with `storage/` excluded and Laravel's runtime caches under `bootstrap/cache` allowed.
5. **No out-of-band authenticity.** The archive's `.sha256` travels with the archive, and `RELEASE.json` is self-declared. Nothing outside the artifact binds its bytes to the approved commit. A digest recorded at build time and approved with the commit (for example an `INVERNO_APPROVED_SHA256` check) would close this.
6. **Minor:** a killed run (SIGKILL) can leave a `releases/.staging-*` folder, because the exit trap does not run.

Options for a later approved change, smallest first:
- Refuse when `releases/<commit>` already exists, unless an explicit flag allows reuse.
- Re-verify a reused folder against the fresh staging copy.
- Add the out-of-band digest.

### Limits

- Not done, and not authorised: merge, ready-for-review, deployment, DNS, TLS, procurement, real data and activation. Nothing ran on a host.
- Stopped for GPT acceptance.

Planning snapshot: abe6ce1c4a771f9404c5270c055e0c37277d593c

Planning snapshot: abe6ce1c4a771f9404c5270c055e0c37277d593c

## 2026-12-18 — P6 portable preparation merged: PR #13 at the accepted head (Claude Code Opus, exclusive writer)

- Read context/live 606e259a46c64d1352ee3eeb1ee1dcee4dd02430 (protocol ca2dbcb). Planning entries "P6 corrective checkpoint review" (GPT accepted the probe correction and recommended a conditional merge) and "PR #13 merge approved" (from the owner). Rechecked before publication: unchanged.
- Verified before the merge, all matching the approval:
  - PR #13 was open, draft, MERGEABLE/CLEAN, head c8b05841deca5c64b04bea24082949b32f971c4b.
  - Base and main were both d7dae139daa0be20b6403d5fda13aa6e4efd6808.
  - Branch tree b5af789d8499cad56912b572b3c2a996100d1f60.
  - Hosted Foundation run 50155807489: success at that head. Its checkout merge 990a363 has tree b5af789.
- Merge: PR #13 marked ready, then merged with a merge commit, as for PRs #11 and #12, pinned to the accepted head (`--match-head-commit`).
  - Merge commit fd9ee99e6add63f14ca60f09d700bb252f5454ed, "Merge pull request #13 from erajt571/codex/p6-hardening", parents d7dae13 and c8b0584.
- Verified after the merge: origin/main is fd9ee99, the accepted head is an ancestor, and the main tree is b5af789d8499cad56912b572b3c2a996100d1f60, identical to the accepted tree. The workflow runs on pull requests, so the push to main triggered no new run. The tested merge tree is the same tree.
- Nothing else was changed or rerun: no source, documentation, tests or builds.

### Deployment blockers retained (not resolved by this merge)

- **Release integrity:** `dev/install-release.sh` reuses an existing `releases/<commit>` without verifying its contents, identity (`RELEASE.json`) or `.env` and `storage` links.
- **Artifact authenticity:** nothing outside the artifact binds its bytes to the approved commit.
- Before any deployment, either of these is required:
  - a trusted, independently recorded artifact digest, plus verification of the actual destination's contents, identity and links;
  - fresh verified staging with no unchecked reuse.
- Both need separate approval.

### Limits

- Portable preparation only. All external qualification gates stay open: host, DNS and TLS, devices, media rights, stock (AUD-01), legal and payment, custody, cutover, activation and launch.
- No procurement, deployment, real-data import, activation or further implementation. Stopped after the merge closure.

Planning snapshot: 606e259a46c64d1352ee3eeb1ee1dcee4dd02430

Planning snapshot: 606e259a46c64d1352ee3eeb1ee1dcee4dd02430

## 2026-12-18 — P6 final portable release-integrity correction: draft PR #14 (208dbce), hosted Foundation success; awaiting independent exact-head review (Claude Code Opus, exclusive writer)

- Read context/live f8fb49d7e5f89e57e3a37e6fde045750fb53162d (protocol ca2dbcb, planning 957a25f, development eefcd33, studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81). Rechecked before publication: unchanged.
- Approval: planning "2026-12-18 — Final portable release-integrity correction approved" (f8fb49d) and Eraj's instruction for this checkpoint. Main verified at fd9ee99e6add63f14ca60f09d700bb252f5454ed (PR #13 merged).
- Refs: draft PR #14, branch codex/p6-release-integrity, head 208dbce8e24424d7a05930650d58aba7ac09f096 (tree 1fec34877ceeb3b3bb4a0515b55148535672325b), base fd9ee99 (tree b5af789), one commit. Files: `dev/install-release.sh`, `dev/install-release-test.sh`, `dev/check.sh` (comment only), `docs/p6-deployment.md`. No application code changed.

### Correction

- **Trusted digest.** `INVERNO_TRUSTED_SHA256` (64 lowercase hex) is required. It is typed from the approval record, never from the `.sha256` that travels with the archive. A private copy of the archive must hash to it, and the sidecar must agree, before anything is listed or unpacked.
- **Identity.** `INVERNO_APPROVED_TREE` is required. `RELEASE.json` must begin with exactly the approved commit and tree.
- **Safe extraction and contents.** The archive listing must hold only regular files and folders, with no absolute or `..` names. After unpacking it is checked again for links and special files. The files present must equal the `SHA256SUMS` list and each must match. A shipped `.env` is refused.
- **Shared links.** `shared/.env` must be a regular file and `shared/storage` a real folder, neither a link. After linking, `.env` and `storage` must be the only links in the release, pointing at the shared paths. The base is resolved with `pwd -P`, so the links are absolute.
- **Destinations.** Every run installs a fresh `releases/<commit>-<UTC time>`. It refuses any existing path there or at `current.next`, dangling links included, and a link at `releases/`. It moves the folder with `mv -T`, after a pre-check. `--switch` targets only the folder this run has just verified. The previous reuse of an existing `releases/<commit>` is removed.
- **Unchanged.** The failed-probe refusal and the `APP_RELEASE` check. Every refusal leaves `current` unchanged and removes the staging folder.
- **Runbook** (`docs/p6-deployment.md`). How the commit, tree and digest printed by `dev/release.sh` are recorded with the approval. The new command. The fresh folder for each run. Migrate from the section 4 folder, then switch with a fresh verified one. Rollback names a release folder.

### Verification

- **Focused**, in the pinned image (`docker build -q dev`), all 26 cases of `dev/install-release-test.sh` pass. Each refusal case also checks that `current` is unchanged, that no staging folder is left, and, where the probe was not reached, that no release folder was created.
  - Trusted digest: missing, malformed, incorrect.
  - Tampering: the artifact with its original sidecar; the artifact and sidecar replaced together; the sidecar alone; no sidecar.
  - Identity: wrong approved tree; wrong commit or tree in `RELEASE.json`.
  - Contents: an unlisted file, an altered file, a shipped `.env`, a symlink entry, an absolute entry.
  - Destinations: an existing folder, a dangling link, a link to a release; a pre-existing `current.next`, left as it was; linked `releases/`, `shared/storage` and `shared/.env`.
  - Probe: exit 1 and exit 127 with `--switch` are refused; a failed probe without `--switch` only stages.
  - Control: a successful switch, with both shared links checked.
- **Negative controls** (same suite):
  - main's installer: fails case 1 (exit 0 with no digest);
  - destination pre-check removed: fails case 16 (exit 0 onto an existing empty folder);
  - `current.next` check removed: fails case 19;
  - both link checks around extraction removed: still refused, by the shared-link check. That layer is not tested independently.
- `sh -n` is clean on both scripts. The full pinned pipeline was not rerun locally.
- **Hosted Foundation** at the exact head: run 50218812660, job 154881070012, success. It checked out merge 44c060a (fd9ee99 + 208dbce), whose tree 1fec348 is identical to the head tree.
  - The log shows all 26 installer cases and the closing line.
  - PHPUnit: 13 OK processes, 332 tests and 34,762 assertions, including the standalone restore-safety step. The peak was 123.0 MB in the main group.
  - Secret scan: no leaks, with the synthetic credential rejected (42). Gitleaks was also clean in the commit hook.
- **Review evidence (local-only, not in Git):** `local-only/p6/release-integrity/` holds:
  - `pr14.diff` (sha256 df7ca6b3e5f1…);
  - `focused-test.log`;
  - `ci-50218812660.log` (sha256 4790ad1bcfa2…);
  - `review.md` (manifest and focus).

### Limits

- Synthetic portable checks only. It has not been run on a host, and it relies on GNU tar, coreutils `mv -T` and `sha256sum`. A host must provide them (G2).
- A SIGKILL can still leave a `releases/.staging-*` folder (no trap runs). A probe-failed fresh folder stays as staged, but `current` never points at it.
- The trusted digest's independence depends on the custodian's recording practice: owner approval stating the digest, kept apart from the transferred files.
- Not done: merge, deployment, procurement, real data, activation and commerce. All P6 qualification gates, the 58 decisions, D1–D6, Edition II and owner simplicity are untouched. Continuity v2 is on standby.

### Next

Independent exact-head delta review of PR #14 at 208dbce, then Eraj's separate exact-head merge decision.

Planning snapshot: f8fb49d7e5f89e57e3a37e6fde045750fb53162d

## 2026-12-18 — PR #14 merged at the accepted head; portable pre-hosting development complete (Claude Code Opus, exclusive writer)

- Read context/live a6869cadce487fd7c5f06992d0322cd524d80647 (protocol ca2dbcb, planning c48d371, development 354257b, studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81). Approval: planning "2026-12-18 — PR #14 merge approved", after "PR #14 independent delta acceptance" (GPT).
- Verified before the merge, all unchanged:
  - PR #14 was open, with one commit.
  - Head 208dbce8e24424d7a05930650d58aba7ac09f096, base main fd9ee99e6add63f14ca60f09d700bb252f5454ed, head tree 1fec34877ceeb3b3bb4a0515b55148535672325b.
  - Foundation run 50218812660 (job 154881070012): completed, success, on head 208dbce. GitHub reported the PR mergeable and clean.
- Merge: PR #14 was marked ready and merged with a merge commit, pinned to the head (`--match-head-commit 208dbce…`). It merged at 2026-12-18T03:51:23Z.
- Main after the merge: 9472b4fbed9c5ea7f565c7285cdb329e5158deba (parents fd9ee99 and 208dbce), tree 1fec34877ceeb3b3bb4a0515b55148535672325b. That is the accepted tree. The local main was fast-forwarded to it, and the checkout is clean apart from the ignored local-only folders.
- **Portable pre-hosting development is complete**, as Eraj recorded. No further implementation is in progress or proposed by the writer.
- Retained, all open:
  - Every external qualification gate: host procurement and G2 host checks (including GNU tar and coreutils on the host), devices (G3), owner facts and cutover (G4), and legal, payment, rights, activation and launch (G5).
  - DNS, TLS and registrar verification for the domain.
  - Trusted build and digest-record provenance, and the custodian-controlled deployment window.
- The 58 decisions, D1–D6, Edition II and owner simplicity are unchanged. Continuity v2 is on standby.
- Not done: deployment, procurement, real-data import, activation and commerce. The remote branch codex/p6-release-integrity is kept, not deleted. Next proposed work in planning: physical-device qualification and catalogue preparation, each needing its own approval.

Planning snapshot: a6869cadce487fd7c5f06992d0322cd524d80647

## 2026-12-18 — P6 device-qualification corrections: draft PR #15 (ea5f130), hosted Foundation success; awaiting independent review (Claude Code Opus, exclusive writer)

- Read context/live 50f0c55a2abac084efb91b40d43db47cb0128c56 (protocol ca2dbcb, planning 676f324, development ef0b8d0, studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81). Rechecked before publishing: same revision and blobs.
- Approval: planning "2026-12-18 — Device correction approval by reference". It approves the itemized storefront corrections in the local handoff (local-only/p6/device/handoff-prompt.md), a draft PR and exact-head CI. No merge, procurement, deployment, real-data import or activation.
- Refs:
  - Branch codex/p6-device-corrections from main 9472b4f, in a separate worktree. The main checkout and its running device stack were not touched.
  - Draft PR #15, head ea5f130485a6113da1ff3c5830c8daf1b1edbaec.
  - Commits: 93ff6cc (storefront corrections), 0fbb121 (harness), d4810e7 (CR-05 without a layout shift), ea5f130 (CR-06, server-side quoting).
- Corrections:
  - CR-01: Muted autoplay stays wherever the browser allows it. Under reduced motion, Save-Data or reduced data, or when autoplay is refused, the poster stays and the labelled play control is shown. No film is requested until it is pressed. No browser restriction is bypassed.
  - CR-05: In that resting state on phones, the poster sits beside the still, so both photographs stay in frame. It moves there with a transform, so it is not a layout shift. A local probe measured CLS 0.2114 before the transform fix and 0.0004 after.
  - CR-02: The right diamond image runs from 1.82 to 1 as the left runs from 1 to 1.82, for every colour, crochet 201 included.
  - CR-03: Desktop pins the company frames, which rise in one after another. Phone movement is about twice what it was.
  - CR-04: The pinned distance is 1.1 screen heights. Progress is time-smoothed with a capped rate and finishes about 1.1 s after a fast flick. Scrolling is never blocked. Reduced motion stays static.
  - DF-01: The street arrows stay fixed for all five pieces. The co-ords colours sit to their right, so the layout does not move.
  - DF-02: Root cause: Android Chrome applies text size as page zoom, so the viewport drops under 550 px and the static landscape rule applied. The static rule is now landscape only.
  - Favicon: a neutral placeholder in public/.
  - CR-06: The district drop-down and the area drop-down (only for a district with listed areas) both come from CHECKOUT_ZONES. A district may now map to a single zone. Matching ignores case, and an unlisted pair still gets an estimate. No zones or fees are supplied.
- Verification (synthetic fixture, isolated loopback):
  - p6Device.mjs (new): 390, 320 and 1440 px, reduced motion and Save-Data on and off, emulated 200 % and 257 % page zoom, landscape, 768 px. Pass. The negative control on main's files fails every item.
  - StorefrontCommerceTest: 14 tests, pass. The negative control fails the new CR-06 test.
  - Also passing: storefrontGuard (AG-01/02/03, plus a desktop CR-03 check), experience.mjs, visual.mjs (VISUAL_FILM=1, re-run after CR-05; initial bytes under 600 KB) and commerce.mjs (including the no-script purchase through the drop-downs).
  - pint and phpstan: clean.
  - Public JS: 7.18 kB gzip (budget 150 KB).
  - Pinned regression: pass at ea5f130 (exit 0; pint, phpstan, typecheck, build, migrations, fixture-failure gate and all 11 PHPUnit groups, 318 tests).
  - Foundation: run 50258369480 (job 155010551784) success on ea5f130.
  - Gitleaks: no leaks on every commit.
- Planning reconciliation required:
  - DV-01/DV-02: the poster now shows the play control (CR-01).
  - 04-03/OF-04: CR-06 adds whole-district zones. The verified Dhaka-city areas and REDX fees are still needed before activation.
- Flagged for planning: Studio is left unchanged, by Eraj's decision. An order with an empty area shows an empty slot in its address line, and the Studio editor's Area field is still required.
- Limits:
  - 200 % text is emulated only. Reduced data can't be emulated. Battery saver is covered only through refused autoplay.
  - The owner's focal points are kept: the left still's face touches the split.
  - No-JS portrait shows the right diamond image at 1.82.
- Not done: merge, deployment, procurement, real data, activation, promotion. G2–G5 stay open.
- Next: independent review of the sanitized packet. After merge approval, Eraj re-checks only these items on the Pixel with local-only/p6/device/start.ps1.

Planning snapshot: 50f0c55a2abac084efb91b40d43db47cb0128c56

## 2026-12-18 — PR #15 merged at the approved head; device stack updated for the owner's recheck (Claude Code Opus, exclusive writer)

- Read context/live 7d67b76321a0fc18233a9196ff6c47566ae58fd1 (protocol ca2dbcb, planning f163c72, development fe1157b, studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81).
- Approval: planning "2026-12-18 — PR #15 owner-directed merge approval and reconciliation". Eraj approved the merge without further corrections or independent review of the flagged items. Per planning, this is not independent technical acceptance.
- Planning reconciled:
  - CR-01: the play control under conserve preferences is accepted.
  - CR-06: zones may be whole-district or area-specific; unmapped addresses stay estimates.
  - Studio: the Area/empty-address item is deferred without correction.
  - OF-04 stays open: no actual zones or fees.
- Verified before the merge, all unchanged:
  - PR #15 was open with 4 commits.
  - Head ea5f130485a6113da1ff3c5830c8daf1b1edbaec, base main 9472b4fbed9c5ea7f565c7285cdb329e5158deba, head tree fe2e66bcc494337af0321b49bb1506cd65ece42c.
  - Foundation run 50258369480 (job 155010551784): success on ea5f130. GitHub reported the PR mergeable and clean.
- Merge:
  - PR #15 was marked ready and merged with a merge commit, pinned to the head (`--match-head-commit ea5f130…`), at 2026-12-18T09:04:25Z.
  - Main is now b982cdb4fbf85da6c13c3a8abf3dd0479c5a919a (parents 9472b4f and ea5f130), tree fe2e66bcc494337af0321b49bb1506cd65ece42c, the approved tree.
  - The local main was fast-forwarded and is clean apart from the ignored local-only folders.
- Local device stack (synthetic data only):
  - Updated in place: the committed main tree, plus the build from the verified ea5f130 build (manifest f18b757…).
  - Caches were rebuilt and the app container restarted. No migrations were pending.
  - The synthetic database, synthetic keys and the existing Studio passkey were kept.
  - Smoke checks on loopback: favicon 200 on both hosts; the new film control, company pin, street row and checkout drop-downs are present; Studio sign-in 200.
- Recheck by Eraj, corrected items only: CR-01 to CR-06, DF-01, DF-02 and the favicon. Run local-only/p6/device/start.ps1 on the current network, then desktop.ps1 for the PC.
- Not done: production deployment, procurement, real-data import, activation and commerce. G2–G5 and every other qualification gate stay open. The remote branch codex/p6-device-corrections is kept.

Planning snapshot: 7d67b76321a0fc18233a9196ff6c47566ae58fd1

## 2026-12-20 — Project status report (Codex)

- Read the seven-file context snapshot at 5f859e4c095ba32e6b42844eadcc3d5d0c6369a5. Blob IDs: protocol ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659, planning f163c7234560ee9227facfeb93b6a9b05fbbad46, development c676537aa7162ec1a1d7ce6ae634307610640c92, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, integrated audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline e934e815e8b5e2c375f1de3d63c57de8159ee419.
- Portable pre-hosting development closed with PR #14. Local main records PR #15 merged at b982cdb4fbf85da6c13c3a8abf3dd0479c5a919a. Development records Foundation run 50258369480 succeeding at ea5f130 and the synthetic device stack smoke checks passing. The PR #15 merge was owner-directed with incomplete independent review. No tests were rerun for this report.
- No completed post-merge Pixel recheck is recorded. Physical iPhone Safari and Instagram, accessibility, actual iPhone media, and final-domain authentication remain open. Checkout supports district and area routing, but approved REDX zones and fees (OF-04) remain open. The Studio Area item was deferred by the owner.
- The owner reports purchasing getinverno.com. DNS/TLS and registrar configuration remain unverified. The snapshot records enquiries to SNBD, SoftoChain, HostSeba and BengalCloud with no qualified provider selected. Host validation and backup/restore, approved catalogue/physical stock and cutover, media rights, legal/payment readiness, custody and separate release/activation approvals remain open.
- No source edits, deployment, import or activation during this checkpoint. Existing untracked application/local-only/ was left untouched.

Planning snapshot: 5f859e4c095ba32e6b42844eadcc3d5d0c6369a5

## 2026-12-20 — Studio handoff and deployment readiness source review (Codex)

- Context reviewed at b5a684eb0777d61ac9edc21a75a89f6a5bed4bc1. Blobs: protocol ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659, planning f163c7234560ee9227facfeb93b6a9b05fbbad46, development da0ba619415e584ef76bd0a1b52b56e8c52c8e9d, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline e934e815e8b5e2c375f1de3d63c57de8159ee419. Source at main b982cdb4fbf85da6c13c3a8abf3dd0479c5a919a.
- Studio Settings saves two whole-taka Inside/Outside Dhaka rates via the owner commerce action and DeliveryRates, for new quotes. Editing requires an existing order_policy row. Checkout takes district/area mappings from server CHECKOUT_ZONES; no Studio mapping editor or per-district price editor was found. Unmapped addresses receive an estimate.
- Studio Payments records verified manual receipts/refunds, including bKash as a ledger method. No Studio control for enabling customer payment channels or a bKash checkout integration was found. Preserve the approved COD-first and separately gated payment scope. Checkout::open explicitly requires the isolated test environment/database, so a production launch also needs a separately approved activation code change; flipping CHECKOUT_ENABLED alone cannot open it.
- Technical handoff still needs host qualification, DNS/TLS, isolated staging, timed backup/restore and rollback evidence, physical device and passkey qualification, and approved closed-checkout deployment. Catalogue, stock, delivery facts and payment policy are owner inputs. If zone mapping is expected to be owner-editable, that requires an approved change; current operation assigns the technical custodian the server configuration based on the owner's verified map.
- Static inspection only. No tests rerun, no source changes, and no provider contacted or deployment performed.

Planning snapshot: b5a684eb0777d61ac9edc21a75a89f6a5bed4bc1

## 2026-12-20 — Studio order terms and delivery zones, draft PR #16 (Codex)

- Reviewed and rechecked context 5f0f1555b388b05cf4a0b47f10edca3b29a8d95c. Blobs: protocol ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659, planning f163c7234560ee9227facfeb93b6a9b05fbbad46, development c377a3cb73681b4752f1d9adce2a286cec9fe01a, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline e934e815e8b5e2c375f1de3d63c57de8159ee419. Scope from Eraj's direct request: implement Studio editing; explain production checkout changes.
- Draft PR #16, branch codex/studio-order-policy, head 6392b3544a71be3b682010865df7b2602ff27a5c, based on main b982cdb4fbf85da6c13c3a8abf3dd0479c5a919a. Studio can initialize and edit checkout order terms and map whole districts or named areas to either existing delivery rate. Legacy CHECKOUT_ZONES is the fallback until Studio saves a map. Unmapped addresses stay estimates. Saves are authorized, version-checked, idempotent and audited. Checkout classifies new submissions under the policy lock, re-quotes changed terms/rates, and preserves prior agreements and committed retries.
- Verification: local fresh MariaDB migration, typecheck, production asset build, Pint and PHPStan. Focused checkout and rate suite passed 16 tests on the implementation commit. Initial hosted PHPStan flagged a redundant replay assertion; removed it while retaining replay and persisted-history checks. Hosted Foundation run 50589529422, job 156100180460, passed at the final head, including SQL, Chrome and restore-safety checks. Staged secret checks passed.
- Production checkout separately blocked by the test-runtime requirement in Checkout::open. A separately approved activation change must allow a qualified production runtime while retaining closed-by-default configuration, valid policy/map and guest key/epoch, and pause and recovery protections. Verify the closed and enabled paths on isolated staging with synthetic COD orders and a qualified host before the owner's separate activation approval.
- No merge, deployment, production data, payment-channel changes, or activation. Physical-device and hosting qualification remain open. Existing application/local-only/ was outside the PR. No unpushed source changes.

Planning snapshot: 5f0f1555b388b05cf4a0b47f10edca3b29a8d95c

## 2026-12-20 — Production checkout gate implemented, still closed by default (Codex)

- Reviewed and rechecked context 38ba258450498f01872919a8885e3534edc0195a. Blobs: protocol ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659, planning f163c7234560ee9227facfeb93b6a9b05fbbad46, development fbe00e21964f813e5386025cbe4305d406a267c1, Studio f400979ad796b54c13e8ec0f8e1c8287a94880ae, architecture bc8774c5666a9941868aa41fe2aff02681874557, audit 4bbd80c440ee56e067ceb629852cd9e9e5b86050, baseline e934e815e8b5e2c375f1de3d63c57de8159ee419. User explicitly approved the activation code only, keeping customer checkout closed until host testing and separate approval.
- Draft PR #16 now includes the production checkout gate at 5646bfd38538bb7343287d45fae0da406fc1ead7. Production needs CHECKOUT_ENABLED=true and CHECKOUT_APPROVED_RELEASE matching the deployed APP_RELEASE. Defaults are false and blank. A different deployed release closes checkout. The isolated testing guard and existing valid key/epoch, pause, terms and delivery-map checks are retained. Production refuses the fixture database identity. Runbook documents the restricted synthetic staging drill, post-approval activation and emergency closure.
- Local verification on an isolated MariaDB fixture: new gate test passed 79 assertions, checkout and fee regression passed 17 tests and 1,287 assertions, fresh migrations, Pint and PHPStan passed, commit secret scan clean. The production-path test simulates runtime and database identity using the same synthetic fixture connection. Hosted Foundation run 50590693195, job 156103767876, passed on the exact PR head.
- No host setup or configuration, merge, deployment, production data import, payment change or activation. Still open: qualify the host, test this exact release with synthetic data on isolated staging, and obtain separate owner approval for customer checkout. No unpushed source changes.

Planning snapshot: 38ba258450498f01872919a8885e3534edc0195a

## 2026-12-23 — Temporary Cloudflare Tunnel demonstration (Claude Code, exclusive writer)

- Read context/live 9ce4d1d: protocol ca2dbcb, planning 519ff70, development b2daca9 (before this entry), Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Planning was checked for demonstration, tunnel and P6 device items; no entry covers a demonstration. This session did not read planning in full.
- Scope: Eraj's explicit, temporary demonstration authorization for the storefront and synthetic checkout, with Studio secured separately. No merge, DNS change, hosting purchase, real data, payment, courier, notification or activation.
- Source: main b982cdb4fbf85da6c13c3a8abf3dd0479c5a919a, exported with git archive. The working tree (codex/studio-order-policy, PR #16 draft) was not used; its unmerged changes are excluded.
- Environment: the existing local P6 device stack, rebuilt from main. Synthetic keys and a synthetic tmpfs database, regenerated for this run. Testing configuration with APP_DEBUG off. Checkout enabled only in the isolated testing configuration. No mail, payment, courier, backup or monitoring integration configured.
- Access: two temporary Cloudflare Quick Tunnels, one per demonstration host name, with no account, no permanent DNS and no hosting cost. The application listens on loopback only. The database publishes no port. A LAN address does not reach the application port.
- Checks through the external HTTPS addresses: storefront and product pages 200; photographs and edition assets 200; film clip 206 with range support; synthetic guest checkout placed one pending cash-on-delivery order through the storefront and reached the receipt page; Studio sign-in page 200 on its own host; unknown host refused; unknown route returns a generic message without a stack trace.
- Studio: no owner passkey is enrolled on the demonstration database, so Studio sign-in is not yet possible. Enrolment uses a one-time grant issued just before use, with the owner's device. Nothing was enrolled or delivered in this record.
- Not done: iPhone Safari and Instagram checks (G3, still open); PK-01 on the final Studio host (a demonstration passkey does not carry over and must be enrolled again on the final host); DV-05 independent tester; any merge, deployment or activation.
- Temporary addresses, enrolment grants and order references are kept only in the local record, not here. Restart and stop instructions are in the local record of this session.
- Verification: the external checks above were run in this session. No test suite was run for this entry.

Planning snapshot: 9ce4d1df9a9c19bf6772169cb5a422ae2d9e2212

## 2026-12-23 — PR #16 merged at the approved head (Claude Code, exclusive writer)

- Approval: Eraj explicitly approved the merge in chat on 2026-12-23 ("Approve merge"). This is not yet in planning.md; ChatGPT should reconcile it.
- Before the merge: PR #16 (codex/studio-order-policy) was open and a draft, mergeable, base main b982cdb, head 5646bfd38538bb7343287d45fae0da406fc1ead7. The check on that head was Foundation run 50590693195, success.
- Merge: marked ready, then merged with a merge commit pinned to the head (`--match-head-commit`). Merge commit 23c2b859d7639aecf71af3b3508aef65cdd92f55 on main, which contains the head.
- Independent review: none recorded beyond the hosted CI above. The merge is owner-directed, as with PR #15, and is not independent technical acceptance.
- Production: the checkout gate ships closed by default (CHECKOUT_ENABLED false, approval blank). Activation for a specific release remains a separate approval.
- The temporary demonstration still runs from main b982cdb and was not rebuilt. Rebuild it before the next demonstration.

Planning snapshot: 4492754974220635dc4eb4f61e9e530ad31c0252

## 2026-12-23 — Shared cPanel adaptation for Rabbie, draft PR #17 (Claude Code, exclusive writer)

- Scope: Eraj's consolidated instruction in chat, matching planning "Sole hosting provider selection and adaptation direction". Rabbie only; no FFmpeg, MySQL 8.4, one cPanel account.
- Read context/live 158b559, rechecked unchanged before publication: protocol ca2dbcb, planning 8c2a1fe, development 8e16f75 (before this entry), Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81.
- Source: [draft PR #17](https://github.com/erajt571/inverno-website/pull/17), branch claude/shared-hosting, head 55458b46f99db8d47132e5791abeea44d0c29959, tree fdebc106a7671f9d3a63c4532a18d0ef77f40325, base main 23c2b859d7639aecf71af3b3508aef65cdd92f55 (PR #16 merged). Not merged. No unpushed source changes.
- Films: Studio stores prepared MP4 (H.264) files directly after validation in plain PHP, keeping the picture track only. Conversion worker, FFmpeg and FFprobe removed from production. Rights, private preview, withdrawal, poster, reduced motion and several screen sizes kept. Unsupported iPhone clips are refused with instructions.
- Database: MariaDB replaced by MySQL 8.4 LTS in migrations, triggers, checks, locking, backup, restore, tests, CI and tools. No table or column removed. Existing migrations were edited in place because no production database exists.
- Background work: one cron entry (`ops:cron`) with database claims, leases, retry delays and recovery of killed runs. Newest encrypted backup copied to a private Cloudflare R2 bucket; two kept on the server after confirmed copies.
- Hosting: three limited database users, read-only host probe, private rotating logs, web root rules, installer usable with cPanel's PHP. Trusted digest, verification and refusal rules unchanged. Checkout closed by default, unchanged from PR #16.
- Documents: one runbook docs/deployment.md (replaces docs/p6-deployment.md) and one provider page docs/rabbie-checklist.md. Qualification items MD-01, MD-05, HO-01, HO-02, HO-04 and RS-01 updated.
- Dependency: league/commonmark 2.10.12 to 2.11.1 for advisory GHSA-3jp3-hwvj-8g9p.
- Hosted Foundation run 51372453895, job 158720630032, success on the exact head; the tested merge tree equals the head tree. MySQL 8.4 fresh install and rollback, 352 tests and 38,132 assertions, restore-safety groups repeated from fresh databases, 27 installer cases, audits, secret scan, static analysis, Studio and storefront browser checks.
- Local, synthetic, before the final commit, which changes two documents only (application folder identical): release build c07da08 (archive SHA-256 86cfbafda4f22f49860fc61a83c7415dee68407ce0f9f4bff5f7624344b1e4ec, not uploaded) installed on a simulated shared host by the runbook, with cron, second release and rollback, passed. Edge: film upload to withdrawal at 390 and 1366 px, storefront experience, and seven owner tasks at 390 px passed.
- Failed evidence kept: hosted runs 51364186772 (dependency advisory), 51365004277 and 51366495500 (mistakes in new tests), first simulated host run (PHP kept the old release for up to 123 s after a switch; runbook now waits three minutes with the site down), first runs of three browser harnesses (test setup), and one of 19 negative controls whose assertion order was corrected.
- Not proven: Rabbie's real versions, privileges, limits, firewall and outbound HTTPS; a real R2 bucket; iPhone Safari, Instagram's browser and Android with this change. The simulation is not evidence about the provider.
- Review packet SH-adaptation-55458b4 generated in ignored local-only, manifest SHA-256 cd9a8a5b4564a59f11006bf76582b2f23b0520c394f2cab8aef686677c297207. Independent review not yet done.
- For ChatGPT to reconcile: the architecture and baseline still allow MariaDB and expect conversion of iPhone film formats. The approved direction replaces both with MySQL 8.4 and guidance to export MP4 (H.264). Encrypted customer backups in R2 would leave Bangladesh, so the copy is off by default and gated on legal review and Eraj's approval (LG-02).
- No merge, purchase, deployment, DNS change, real-data import or activation. Next: Rabbie's answers to the checklist, independent review, then Eraj's separate approvals.

Planning snapshot: 158b559c3b45659bf2e52cae43536e3af108a05d

## 2026-12-24 — SH-R1 minimal corrections pushed to draft PR #17 (Claude Code)

- Scope: Eraj's chat instruction "SH-R1 Minimal Corrections", matching planning "Reduced SH-R1 scope — owner direction". H01, H03, H04, H05 only. No new PR, merge, deployment, procurement or activation; checkout stays closed by default.
- Source: [draft PR #17](https://github.com/erajt571/inverno-website/pull/17), head a59001262f1ad5c4692cf07f77636a0674c8bbab (tree 6fe3c09881497a596b81b7c54ccfc022019476c4), parent 55458b46f99db8d47132e5791abeea44d0c29959, base main 23c2b859d7639aecf71af3b3508aef65cdd92f55. No migration, dependency or workflow change.
- H01: film samples must lie inside an mdat box and share no bytes; units read and prepared size are capped. Direct upload unchanged.
- H03: a backup is copied only after its manifest signature, id, format and both encrypted files check out. Automatic local deletion is removed.
- H04: status reports the data age of the newest backup on the server and of the newest confirmed copy (attention 8 h, critical 24 h).
- H05: publication, copy confirmation and deletion by hand need an unexpired lease; publication also needs its own row still running. Cron starts no further job once maintenance mode is on. Runbook has drain steps.
- Hosted Foundation run 51424490217, job 158901203508, success on the exact head: 359 tests, 38,112 assertions, restore-safety groups repeated from fresh databases. Local full check and restore-safety passed on the same tree.
- Seven new tests fail on the old code; a file whose samples share bytes exhausts the 128 MB PHP limit there.
- First local run failed formatting and static analysis in the new code and tests; fixed before commit.
- Real prepared Edition II films and one MOV are read the same before and after (parser only).
- Operational change: the server no longer removes backups. Disk use grows by one full backup per run until removed by hand; the runbook gives the precaution.
- Deferred, listed with precautions in docs/deployment.md section 15: decoder-settings and picture-unit validation, edit-list tolerance, per-size preview attestation, stricter host probe, redirect host list, upgrade of an existing database, rollback rehearsal. Also: confirmed copies are not rechecked, only the newest backup is copied, and the lease check and the following step are not atomic.
- Not run: simulated shared host, Edge browser harnesses, full negative-control set. Not proven: Rabbie, a real R2 bucket, phones.
- Context read: the changes since 158b559 (planning and development) plus targeted reads; the other five documents are unchanged since that revision and were not reread in full.
- Next: independent review of a590012, then Eraj's separate approvals.

Planning snapshot: b5798cfcd5b072c4160cc297d49503ae82b41143

## 2026-12-24 — SH-R1 review packet (Claude Code)

- Packet SH-R1-a590012 generated in ignored local-only for head a59001262f1ad5c4692cf07f77636a0674c8bbab, correction base 55458b46f99db8d47132e5791abeea44d0c29959, context b5798cfcd5b072c4160cc297d49503ae82b41143, hosted run 51424490217. Manifest SHA-256 022518a49539feb4191aae14a7671a0314b087e8a9fd1c3956287ddfb11521c9. Not uploaded; independent review not yet done.

Planning snapshot: d5a09594ac8d15129c01b8a89b6f96c0b00238e9

## 2026-12-24 — PR #17 merged, shared-host adaptation closed (Claude Code)

- Authorization: Eraj's chat approval of head a59001262f1ad5c4692cf07f77636a0674c8bbab, matching planning "Owner merge approval" at context 47a4172.
- Before merge, unchanged: head a59001262f1ad5c4692cf07f77636a0674c8bbab, base 23c2b859d7639aecf71af3b3508aef65cdd92f55, tree 6fe3c09881497a596b81b7c54ccfc022019476c4 (merge preview the same). Foundation run 51424490217 success on that head.
- PR description updated to cover SH-R1, draft marked ready, merged 2026-12-23T20:12:52Z.
- Main: 10a97184b375fafe59f512d23b16f0d5a1715654, parents the accepted base and head, tree 6fe3c09881497a596b81b7c54ccfc022019476c4. The workflow runs on pull requests only, so there is no separate run on main.
- Independent acceptance covers the SH-R1 delta only; deferred limitations in docs/deployment.md section 15 stay open.
- docs/rabbie-checklist.md still asks for disk room for three backups. Since SH-R1 removed automatic deletion, ask for more headroom when sending it. Not changed in the repository.
- Next: Rabbie's written answers (HO-01), then the owner's separate purchase approval. No deployment, procurement, DNS change, real-data import or checkout activation.

Planning snapshot: 47a4172fdc92fe16c507c21556878f9bb52adaf6

## 2026-12-25 — MariaDB compatibility assessment (Claude Code, read-only)

- Scope: Eraj's chat request after Rabbie's report. No repository code changed, no revert, no pull request, no contact with the live database, no deployment. Waiting for approval.
- Read context/live 56359b7: planning and development in part, database mentions across all seven documents. Blobs: protocol ca2dbcb, planning 2fb0fd4, development 24f5fdc, Studio f400979, architecture bc8774c, audit 4bbd80c, baseline e934e81. Main 10a9718.
- Cause reproduced locally: unmodified main on MariaDB 11.4.14 stops at migration 2026_12_13_000003_identity with SQL error 1064, after creating the users table. Rabbie's own error, version and deployed revision are still unknown.
- Source: commit 349c8e7 replaced MariaDB with MySQL 8.4 (17 migrations, 9 app and config files, tests and tools). Reversing it on main merges without text conflicts but is not sufficient alone: Backup.php, BackupUser.php and HostProbe.php were later written for MySQL, and the reversal brings back obsolete film tests in BackupRestoreTest.php.
- Trap: the current backup column query matches no column on MariaDB (0 of 398), so backups fail there until it is changed.
- Disposable candidate, not committed: the reversal, those three files, and engine lines in tests. The film, MP4, cron, backup copy, status and restore files checked are byte-identical to main, and the migrations equal the pre-swap ones plus 000036.
- Local synthetic results on MariaDB 11.4.14, in parallel shards: 359 tests passed across the shards after the test-file corrections, the same count as hosted run 51424490217; PHPStan clean; Pint clean before the last test-file edits. First runs failed on the obsolete film tests and a missing test helper. One extra error came from a reduced test selection; that test passed in the full shard.
- Not run: typecheck, installer cases, browser harnesses, negative controls, hosted CI, any MariaDB version other than 11.4.
- Public pages, unauthenticated: the shop returns 200 and /health returns 200, which proves only a database connection, not the schema.
- Recommendation: return to MariaDB only, 11.4 if Rabbie has it. Do not support both engines. A new empty database is required.
- Needed from Rabbie: SELECT VERSION(), exact error, migrate:status, deployed revision and any local edits, whether the database holds anything to keep, TRIGGER and binary log settings.

Planning snapshot: 56359b79a371a9da1c4f48f4563c6ae5dd71b382

## 2026-12-25 — MariaDB 11.4 compatibility correction, draft PR #18 (Antigravity, temporary delegated writer)

- Scope: Eraj's delegated implementation exception (planning 2026-12-25 "Implementation delegation exception") because Claude Code and Codex usage limits were exhausted. Restore MariaDB 11.4-only compatibility for Rabbie's confirmed MariaDB 11.4.14 host while preserving all shared-hosting and SH-R1 changes from PR #17. Isolated disposable clone and synthetic MariaDB 11.4.14 containers only; active workspace, production credentials, live database and hosting account untouched.
- Read context/live `267a198bfee224d1798ca15fea81d0a61bebace1` (all seven documents read at task start and rechecked unchanged before push and publication): protocol `ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659`, planning `c9eb50cc492495a36211e7adc5207e02dfd32814`, development `7de3fdc5e4ffe10bc3f0fa60b648d7a66e53a312` (before this entry), Studio `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, architecture `bc8774c5666a9941868aa41fe2aff02681874557`, audit `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, baseline `e934e815e8b5e2c375f1de3d63c57de8159ee419`.
- Source: [draft PR #18](https://github.com/erajt571/inverno-website/pull/18), branch `codex/mariadb-11-4-compatibility`, base `main` `10a97184b375fafe59f512d23b16f0d5a1715654`, exact head `4bce6eb14b8014673b701a035c5fe1d9972b4410`, tree `8a384bf5bb7230dd3d50b3946583f45a75f1df1b` (2 commits: `32b032e` MariaDB 11.4 restoration across 74 files, `4bce6eb` `spomky-labs/pki-framework` 1.6.4 -> 1.7.0 in `application/composer.lock` for advisory `GHSA-p4fv-3wh4-fgcj` / `PKSA-5fcg-ymjr-sx1z`). Draft, unmerged, no unpushed work.
- Database & app changes: selectively reversed MySQL-only changes from `349c8e7` (removed `App\Integrity\Definition`, restored the 17 pre-swap MariaDB migrations while preserving `2026_12_23_000036_cron_and_backup_copy.php`, restored `mariadb` driver/connection/FailFastConnector/cache config and test engine assertions); corrected post-`349c8e7` MySQL assumptions in `Backup.php` (`IS_GENERATED = 'NEVER'` instead of `GENERATION_EXPRESSION = ''`), `BackupUser.php` (`mariadb` connection), and `HostProbe.php` (MariaDB 11.4 LTS version check, keeping `db-trigger-log`, `db-collation`, `db-engine`, `db-connections`, `db-trigger`); preserved FFmpeg-free prepared-film tests and SH-R1 tests in `BackupRestoreTest.php`, `AppTestCase.php` (`assertNoTransaction` using `@@in_transaction`), `CronTest.php`, `HostProbeTest.php`, `PublicationTest.php`, `film.php`, `p4e2b2-bridge.php` and `dev/b2-negative.php`; updated `compose.yaml` (pinned `mariadb:11.4@sha256:221c31c85c2243416cd7067326bc803694243bcf1d1edd3e655bee3e3124a476` = `11.4.14-MariaDB-ubu2404` with `utf8mb4_unicode_ci`), `dev/bench/bench.yaml`, `dev/shared-host/run.sh`, `application/.env.production.example`, `docs/checks.md`, `docs/deployment.md`, `docs/p5a-operations.md` and `docs/rabbie-checklist.md`.
- Preserved: all 58 approved business decisions and D1–D6, Edition II storefront and Studio, financial/inventory/order invariants, passkeys, checkout closed by default, FFmpeg removal and bounded MP4 validation (`Film.php`, `Mp4.php`, `Clip.php`, `FilmTest.php` byte-identical to `main`), and all SH-R1 corrections (`BackupCopy.php`, `Cron.php`, `Status.php`, `RunBackup.php`, `RunCron.php`, `Backup.php` lease/fencing/manual retention, migration `000036`).
- Hosted CI: [Foundation run 51747314368 / job 159971895245](https://github.com/erajt571/inverno-website/actions/runs/51747314368/job/159971895245), `success` on exact head `4bce6eb14b8014673b701a035c5fe1d9972b4410` (tested merge preview `66d1ae7`, tree equals head tree `8a384bf5bb7230dd3d50b3946583f45a75f1df1b`). Gitleaks history scan + synthetic credential probe (42), Pint (238 files), PHPStan (0 errors), Composer/npm audits (0 vulnerabilities), TypeScript typecheck + Vite build, 27 `install-release.sh` cases, `fixture-failures.sh`, fresh `migrate` / `migrate:rollback` / `migrate` on MariaDB 11.4.14, 359 tests / 38,125 assertions across all 11 PHPUnit groups, Studio session and storefront regression guard in Chrome, and isolated fresh-database `restore-safety.sh` (14 tests / 665 assertions: `p5-restore-safety` 9/527, `p6-restore-safety` 5/138).
- Local synthetic verification on MariaDB 11.4.14: full `check.sh` passed (359 tests / 38,186 assertions; backup/restore drill 60 tables, 15,154 rows, 42 media objects, 8,388,608 B largest object, 96.1 MiB peak under 128M), isolated `restore-safety.sh` passed (14 tests / 665 assertions), `dev/secrets.sh` passed (2 commits, 0 leaks, synthetic 42), and `dev/release.sh` (archive `inverno-4bce6eb14b80.tar.gz`, SHA-256 `2851c97b81a94ce68eb757eadb68c167b7f2156e8a56437772426011c81a1b36`, not uploaded) + `dev/shared-host/run.sh` passed on MariaDB 11.4.14 with `--log-bin=ON --log-bin-trust-function-creators=OFF` (probe caught both `log_bin_trust_function_creators` and `db-collation` gaps before error 1419; migration, web checks, closed checkout, 8 MB body, process-function-disabled cron + encrypted backup, switch and rollback all passed).
- Failed evidence kept: first local `check.sh` run failed `composer audit --locked` on `spomky-labs/pki-framework` 1.6.4 (`GHSA-p4fv-3wh4-fgcj` / `PKSA-5fcg-ymjr-sx1z`, reported 2026-12-23T19:58Z), resolved in commit `4bce6eb`; second local `check.sh` run exited 125 when Docker Desktop transiently disconnected during PHPStan (after Pint passed 238 files), resolved on restart before full pass.
- Omissions / open gates: not run — `dev/b2-negative.php` full 19-case matrix, Edge/physical-device browser harnesses, MariaDB versions other than 11.4.14. Still unknown from Rabbie — exact earlier error, deployed revision, `migrate:status`, whether the live database holds partially applied tables or data to keep, `TRIGGER` grant, and `log_bin`/`log_bin_trust_function_creators` state. A fresh empty MariaDB 11.4 database requires separate explicit owner approval and confirmation that no existing database data needs preservation.
- Review packet generated locally with manifest SHA-256 `00b7f594066ef234ae10f90769e40e441da0a12147e2bf7b9ad2d872fed6d5f6`. No merge, deployment, DNS change, production DB modification, real-data import, checkout activation or provider contact performed. Next: independent exact-head acceptance review of PR #18.

Planning snapshot: 267a198bfee224d1798ca15fea81d0a61bebace1

## 2026-12-25 — Independent review of draft PR #18 (Claude Code)

- Scope: Eraj's chat request to take over the check of Antigravity's work after Codex reached its limit. Review only: no commit to the PR, no merge, no ready-for-review change, no deployment, no provider contact.
- Read context/live e0957eb: planning and development changes since cf4787f; the other five documents are unchanged since 56359b7 and were not reread.
- Reviewed head 4bce6eb14b8014673b701a035c5fe1d9972b4410, tree 8a384bf5bb7230dd3d50b3946583f45a75f1df1b, base main 10a97184b375fafe59f512d23b16f0d5a1715654. GitHub reports it mergeable and clean.
- Verdict: accepted for merge, no blocking finding. Reviewer note: the PR follows the approach of my own earlier assessment, so this is an independent check of the implementation, not of the approach.
- Method: compared the PR tree with a reversal of 349c8e7 computed separately before the PR existed. Only 21 files differ, all read in full diff. Migrations equal the pre-swap set plus 000036. In app/Operations and app/Console only HostProbe, Backup, BackupUser and FailFastConnector differ from main, engine lines and comments only; app/Catalogue, logging, routes, public and the release scripts are identical.
- Hosted run 51747314368 log read: merge preview 66d1ae7, 359 tests in the main sequence, 14 repeated in isolation, audits clean.
- Closed an omission: all 19 negative controls ran on the exact head, local MariaDB 11.4.14, and behaved as intended.
- Note, not blocking: the packet says pki-framework 1.7.0 was required. The advisory is fixed in 1.6.5; 1.7.0 is a feature release published 2026-12-24. It is used in passkey key handling. Audit is clean and the hosted suite and Chrome Studio session passed with it. Check a real passkey sign-in on the host after deployment.
- Not independently checked: Antigravity's local logs, packet manifest and shared-host simulation; physical devices; Rabbie's host.
- Open before deployment: new empty database approved by Eraj, contents of the current one, deployed revision, TRIGGER and binary log settings, checkout state, revocation of the exposed enrolment grant.
- Next: Eraj's separate merge approval, then a separate deployment approval.

Planning snapshot: e0957eb7023655832c9c6d0c7a99c4580c12d368

## 2026-12-25 — PR #18 merged, MariaDB 11.4 on main (Claude Code)

- Authorization: Eraj's chat instruction "Merge PR #18", after the review recorded at context 7b534cb.
- Before merge, unchanged: head 4bce6eb14b8014673b701a035c5fe1d9972b4410, base 10a97184b375fafe59f512d23b16f0d5a1715654, tree 8a384bf5bb7230dd3d50b3946583f45a75f1df1b, Foundation run 51747314368 success, context/live 7b534cb.
- Marked ready and merged 2026-12-25T07:53:53Z with the head pinned.
- Main: 1408bb4d5965db8c667780fc8abdf1638baeb19c, parents the reviewed base and head, tree equal to the reviewed tree. The workflow runs on pull requests only, so there is no separate run on main.
- The public checkout page, read without signing in on 2026-12-25, says checkout is closed.
- No deployment, release build, database change, provider contact or activation. The live site still runs whatever Rabbie deployed earlier.
- Next: Rabbie's answers (contents of the current database, deployed revision and server edits, TRIGGER and binary log settings), revocation of the exposed enrolment grant, then Eraj's separate approval of a new empty database and of deployment.

Planning snapshot: 7b534cbfd5b517d893a4d65f8e6ced6871e576bb

## 2026-12-26 — Original Edition II restoration prepared locally (Codex)

- Eraj authorized local preparation and isolated tests only. Main 1408bb4d5965db8c667780fc8abdf1638baeb19c, PR #18, PHP 8.4.28 and MariaDB 11.4.14. No app changes. Original stopped demo left untouched. Its tmpfs database was gone. Replayed b982cdb4fbf85da6c13c3a8abf3dd0479c5a919a from the recorded edition --commerce and film steps using the retained assets read-only. All 702 source objects matched by SHA-256. Cannot certify unrecorded subsequent database edits.
- Private local handoff Inverno-Restoration-1408bb4, archive Inverno-Edition-II-1408bb4.tar.gz, SHA-256 6888c820e66054796c1f36a476da1657460b7e4d15678cff2964da1e4a00724d. Includes content-only standalone CLI, inventory, checksums and cPanel import and rollback instructions. No private bundle or application files pushed.
- Isolated import verified 12 published pieces, 38 SKUs, 62 placeholder units, BDT 1000–2100, 54 photos and 698 photo objects, Line of sight opening and three Bolero sizes. Retained test descriptions and measurements verbatim. No sample order, identity, credentials, policy, reservation or finance imports. Fresh destination catalogue and stock events only as required by the services. Duplicate, missing approval and checkout-enabled guards refused. All 12 public models matched. All 15 storefront responses matched after normalizing build and clip URLs. Video frames matched after shared-host MP4 cleaning. Local Chrome at 390 and 1440 checked the home, shop, Bolero and muted playback. Checkout closed.
- Studio service writes tested and rolled back for every product, every SKU, website publication and film withdrawal. Media audit passed. Encrypted before/after backups verified. Pre-import restore into a separate empty DB came up paused with zero pieces. No production access, enrolment, deployment, DNS change or activation. No real passkey or physical device test.
- Pending separate owner media and publication approvals, secure owner setup, host release and empty-state checks, verified host backup and separate import authorization. Do not reuse synthetic permissions. Keep checkout closed pending owner corrections and separate launch approval. Antigravity handoff saved locally.

Planning snapshot: cf45d477033a22513c33fb1672140fb3ddb635ce

## 2026-12-26 — Independent verification of local Edition II restoration deliverables (Antigravity)

- Scope: verify Codex's saved local restoration package (`Inverno-Restoration-1408bb4`) and address only genuine local discrepancies without unnecessary rebuilds. No application changes, production access, deployment, database import, DNS changes, enrolment grants or checkout activation.
- Read and rechecked context/live `1d96c935d21267f6635074ffb64bb53e3a55c7dd` (unchanged across start and completion; only `development.md` changed since Codex's preparation snapshot `cf45d477033a22513c33fb1672140fb3ddb635ce`): protocol `ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659`, planning `e5c623fac4b17905cee4b3b0bbb77f713d990d6f`, development `4d19472b4aa0eec6983dae20713bea56e03b7801` (before this entry), Studio `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, architecture `bc8774c5666a9941868aa41fe2aff02681874557`, integrated audit `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, baseline `e934e815e8b5e2c375f1de3d63c57de8159ee419`. `origin/main` unchanged at `1408bb4d5965db8c667780fc8abdf1638baeb19c` (tree `8a384bf5bb7230dd3d50b3946583f45a75f1df1b`). Active repository branch `codex/studio-order-policy`, untracked `application/local-only/`, and stopped original demo containers/volume left untouched (volume verified mounted read-only on the disposable verification container inside internal network `inv-restore26`).
- Archive and manifest checks: `Inverno-Edition-II-1408bb4.tar.gz` verified at `144,591,961` bytes, SHA-256 `6888c820e66054796c1f36a476da1657460b7e4d15678cff2964da1e4a00724d` (sidecar `.sha256` passed GNU `sha256sum -c` in Linux). Archive holds 720 entries (4 directories, 716 regular files), zero links/special files, zero unsafe paths, clean LF endings on all packaged text files, and 716/716 1:1 `SHA256SUMS` coverage matching `Content-checksums.txt` and adjacent `IMPORT.md`/`INVENTORY.md`. `RELEASE.sha256` matched 227/227 files against `origin/main` (`git archive`) and the isolated test target. Private source MOV (`17,429,619` bytes, SHA-256 `13fb4d6e21cba41ae693597a371dd24d9968e0fdadb3037aa611ff2581fc0bb0`) verified local only and excluded from the transfer archive.
- Code, runbook and target verification: audited `restore.php` and `IMPORT.md` against `main` (`1408bb4`), including shared-storage layout, `config:cache` compatibility, blank `CHECKOUT_APPROVED_RELEASE=`/`CHECKOUT_ENABLED=false` parsing, MariaDB 11.4.14 triggers, and rollback commands; no genuine discrepancies found. Read-only checks on the isolated target passed `restore.php verify` (12 published pieces, 38 SKUs, 62 placeholder units, 54 photos, 698 photo files, 3 film sizes, live edition 2), `catalogue:media-audit` (54 assets verified, 0 old unreferenced objects), storage modes (all 232 catalogue subdirs and `edition/` mode 700; all 702 catalogue objects and 13 edition files mode 600), all 60 tables and 78 triggers with zero imported orders/customers/credentials/passkeys/sessions/finance/policy rows, and negative guards refusing nonempty target and enabled checkout. Cross-checked `INVENTORY.md` against `content.json` (12/12 rows matched), `pieces.json` (byte-identical), 15/15 captured HTML pages (byte-identical after build-asset and clip-digest normalization), visual `Evidence/` PNG pairs (SHA-256 and visual inspection across 390 and 1440 viewports), both encrypted backups via `ops:restore --verify-only` (pre-import 60 tables / 0 media; post-import 60 tables / 702 media), and the paused pre-import restore drill database (60 tables, 0 products/media/passkeys, `paused=1`, `guest_epoch_floor=2`, `users.epoch=2`).
- Verdict: saved restoration archive and handoff package are intact and ready; no local rebuild or edits needed. Remaining gates belong to Eraj and the business owner: explicit public media rights and authorization for placeholder descriptions, charts, prices, stock and campaign; verified production release, clean empty target, secure private owner setup and verified host backup through the separately authorized operator; and separate launch/checkout activation approval (checkout remains closed).

Planning snapshot: 1d96c935d21267f6635074ffb64bb53e3a55c7dd

## 2026-12-26 — Standalone Studio demonstration

- Eraj asked for a keepable, shareable HTML mockup of the Studio. Built one local HTML file from Studio Vue views and styles at verified `origin/main` `1408bb4d5965db8c667780fc8abdf1638baeb19c`. This is a demonstration artifact outside the tracked application. No application, deployment, or business-policy changes.
- Included Home, orders and fulfillment, inventory, catalogue, content, promotions, payments, REDX settlements, returns/exchanges, deliveries, insights, settings, account, sign-in and enrolment screens. Browser-only sample records and simulated actions. Supporting storefront and customer-status views are illustrative. Demo state resets on a full reload. Included checksum-verified thumbnails and a video-only derivative of the existing Edition II study. No actual customer records, production data, credentials, or source images embedded.
- Artifact `local-only/studio-mockup/Inverno-Studio.html`, 1,446,761 bytes. SHA-256 `d523d97fa98ad72a811262d3cf113b6e97f759a3cc1086c784c6ea3363ca8516`. Gitleaks 8.30.1 scanned the HTML with zero findings. Local Edge `file://` verification at 1366 and 390 CSS px covered 30 routes per width with no HTTP(S) requests, console errors, or horizontal overflow. Desktop click-through covered order confirmation and packing, product photo decoding, a stock change, and CSV export. Initial smoke checks caught sample-report and promotion data issues and a click-handler failure in the offline adapter. Corrected them before the passing run. No production Studio inspection or device certification.
- Context consumed `e6a12be84980c9e844f9be2145bb882458e1e4e3`. Protocol `ca2dbcb19b0fdb16b3eb26101a8b63b26eafa659`, planning `e5c623fac4b17905cee4b3b0bbb77f713d990d6f`, development `7d7fa9b82c7670d21ea176f537eba5e6950fbfef`, Studio `f400979ad796b54c13e8ec0f8e1c8287a94880ae`, architecture `bc8774c5666a9941868aa41fe2aff02681874557`, audit `4bbd80c440ee56e067ceb629852cd9e9e5b86050`, baseline `e934e815e8b5e2c375f1de3d63c57de8159ee419`.

Planning snapshot: e6a12be84980c9e844f9be2145bb882458e1e4e3

## 2026-12-27 — Restoration package rechecked; hosted shell access still unverified (Claude Code, read-only)

- Scope: Eraj's continuation request. No application change, production access, import, deployment, enrolment grant or checkout change. The host was not contacted over SSH.
- Coverage: protocol and the newest planning and development entries read directly. A delegated read-only pass covered the other four documents and searched older planning and development entries.
- Package: archive `Inverno-Edition-II-1408bb4.tar.gz`, 144,591,961 bytes, SHA-256 `6888c820e66054796c1f36a476da1657460b7e4d15678cff2964da1e4a00724d`, matches its sidecar and the 2026-12-26 record. 720 entries, no links or unsafe paths, 716/716 payload hashes pass. `content.json` holds 12 products, 38 SKUs, 62 units and 54 media records. `RELEASE.sha256` passes against a fresh export of `1408bb4`. The import and verify rehearsal was not repeated.
- GitHub: `origin/main` `1408bb4d5965db8c667780fc8abdf1638baeb19c`, no open pull requests, no GitHub deployment records.
- Public checks without sign-in: `/`, `/shop`, `/health`, `/checkout` and the Studio sign-in page return 200. Home and shop show no pieces. Checkout says closed.
- Open before import: working shell access and independently checked server fingerprint; deployed revision, `migrate:status`, probe, empty catalogue and backup setup on the host; owner access and backup passkey as `IMPORT.md` section 1 requires; revocation of the exposed enrolment grant; media and publication permission; separate import authorization.
- For decision: all 12 packaged descriptions read "Isolated visual fixture. Measurements, combinations and prices are test data." and would be public after import. Older baseline clauses forbid unverified prices and stock in production; planning 2026-12-25 confirms the demo set, but no new baseline version records it.

Planning snapshot: 995c6f52b25ed15ae22d66969a0cd768bac8da8c

## 2026-12-27 — Content import depends on owner enrolment (Claude Code, read-only)

- Source reading of `1408bb4` and the packaged `restore.php`, not a host test. `restore.php check` and `apply` require `users` row 1. `FirstOwner::bootstrap` creates that row only when the owner completes passkey registration; `studio:enrol` itself creates no user.
- So on a host with no enrolled owner the saved package cannot be imported. This conflicts with the expectation that delayed enrolment would not block content restoration. Host owner state is unverified.
- Proposal: keep the importer unchanged and schedule enrolment before the import window. Any bypass is an identity-code or importer change needing its own approval and review. Backup preparation and read-only host checks do not depend on enrolment.

Planning snapshot: 3ba38c9dfc4dc8a5a42b646ab219b5ed8ca05ffb

## 2026-12-28 — cPanel Terminal works; host layout differs from the import runbook (Claude Code, from Eraj's screenshots)

- Read-only commands run by Eraj in cPanel Terminal. Claude Code did not connect to the host. SSH from Eraj's PC not yet retested.
- The three SSH host key fingerprints read from inside the server match those saved on Eraj's PC.
- The app is in `~/laravel` (with `artisan` and `RELEASE.json`), not the documented `~/inverno/current` and `shared/`. `/usr/local/bin/php` is 8.4.29; `/usr/local/bin/ea-php84` does not exist.
- A `inverno-cpanel-10a97184b375.zip` is in the home folder. `10a9718` is the PR #17 merge, before the MariaDB correction `1408bb4` that the package requires. What `~/laravel` actually runs is not yet verified.
- Effect: the packaged import stays on hold until the deployed release and layout are reconciled. No production change made.

Planning snapshot: 82f3e544e6d94ac1fce46e80f0bcdb21ddb71c13

## 2026-12-28 — Host state read: modified pre-MariaDB release, no business data (Claude Code, from Eraj's screenshots)

- `~/laravel/RELEASE.json` says `10a97184b375fafe59f512d23b16f0d5a1715654` (PR #17, MySQL). The database is MariaDB 11.4.14, connection name `mysql`, 60 tables, all 33 migrations Ran in one batch. Unmodified `10a9718` cannot migrate on MariaDB, so host code or migrations differ from the repository; extent and trigger coverage unverified.
- Zero rows in users, passkeys, products, SKUs, media, editions, orders, operations and financial events. Rows exist in cache, sessions, migrations and the singleton state tables. No owner is enrolled.
- `ops_backups` and `ops_heartbeats` are empty: no backup recorded and no sign cron has run.
- `public_html/link.php` and `laravel/link-key.php` are on the host and in neither `10a9718` nor `1408bb4`. Purpose unknown; web-reachable script, review needed.
- Proposal, not approved: keep the current install untouched and install verified `1408bb4` by `docs/deployment.md` with a new empty database, then enrol the owner and import. No production change made.

Planning snapshot: bc27aa1c680646631acc311c69e53eddc2ca69f8

## 2026-12-28 — Temporary web maintenance page is still live (Claude Code)

- Eraj pasted the source of `public_html/link.php`; Claude Code loaded `https://getinverno.com/link` once without a key. It returns 200 and shows the form. Nothing was submitted.
- It is a key-protected setup page whose own comment says to delete it after setup. With the key, anyone can run migrations, empty the database while no user or order exists, and issue the first-owner enrolment code, which would give control of Studio while no owner is enrolled.
- No sign of misuse was checked for or found: users and passkeys were zero on 2026-12-28.
- Recommended: move it out of the web root now. Awaiting Eraj's approval; not yet done.

Planning snapshot: c3d1d5afa035707587f81188062e671a6b83f384

## 2026-12-28 — Web maintenance page removed from the public folder (run by Eraj, checked by Claude Code)

- Eraj reports moving `public_html/link.php` to `~/link.php.removed`. Afterwards `https://getinverno.com/link` and `/link.php` return 404; `/`, `/shop`, `/health`, `/checkout` and the Studio sign-in page return 200.
- `~/laravel/link-key.php` remains outside the web root. Rabbie should be told the page is gone.
- Next, awaiting Eraj: prepare the clean `1408bb4` install (release archive and step list, local work only).

Planning snapshot: 13237d8c7cfc24852b50e8237d6c8e6bdf6368ae

## 2026-12-28 — Release build of 1408bb4 refused by dependency audit (Claude Code, local only)

- Eraj approved preparing the clean-install package. `dev/release.sh 1408bb4d5965db8c667780fc8abdf1638baeb19c` stopped at `composer audit --locked --no-dev`; no archive was produced.
- 6 advisories in 4 packages, reported 2026-12-26 to 28: `egulias/email-validator` 4.0.5 (2 high), `league/commonmark` 2.11.1 (medium), `nesbot/carbon` 3.15.2 (medium, low), `nette/utils` 4.1.6 (low). A static search of `application/app`, `routes` and `config` found no mail sending, email validation or markdown use; vendor paths not analysed.
- A throwaway-container update to 4.0.7, 2.12.0, 3.17.0 and 4.1.7 gave a clean audit. Nothing committed, not tested.
- The restoration package is pinned to `1408bb4` and will need repointing and a new rehearsal for a patched commit.
- Install step list drafted locally. It also records that `ops:probe` refuses a switch on a shared disk unless `BACKUP_COPY_ENDPOINT` names a bucket, so an R2 bucket is needed before going live.
- Awaiting Eraj: dependency update PR. No production change.

Planning snapshot: bec71545fcb295eb1efe99647ce476cb6cef4a66

## 2026-12-29 — One-script install and import prepared; awaiting Eraj's run (Claude Code)

- Eraj asked for the shortest path. Instead of a new database, folder layout and backup bucket, `go.sh` (private, local) installs a release into the existing `~/laravel`, rebuilds the existing database after confirming it holds no users, products or orders, creates owner row 1 with no passkey, and imports the restoration package. It keeps the old app, web folder and a database dump in `~/inverno-before`. Checkout stays off.
- Release: local commit `e2e6fa8c7d8fd925bc5e59a5b4257f1fa72f60a5`, tree `6c0cf23bcee6dbe81ea0a3b0bc595e75d6cd0d7a`, branch `claude/dependency-advisories` on `1408bb4`; only `composer.lock` changes (the four advisory fixes). Archive SHA-256 `ccb8280bd8083471ea1df4889352633110f49919fe5c233530325f7c8b9985db`. Not pushed, no hosted CI, no independent review.
- Local evidence: `check` exit 0, 359 tests passed. Docker rehearsal on a flat layout with synthetic data: install and import verified 12 pieces, 38 SKUs, 62 units; pages and sample photos 200; checkout closed; `owner:access recover` printed a code; a forced database-stage failure restored the old app. The importer copy has its release constant repointed. Not rehearsed on the host.
- A `1408bb4` archive with the advisories accepted was also built at Eraj's permission (SHA-256 `f2d4c1aa991cb06ea04ff863c163b66a46aac378054726d9ed6d8b081d06e45f`, file list matches the package). Unused fallback.
- Deferred until after go-live: automated backups and cron, limited database users, owner passkeys, pull request and review for `e2e6fa8`.
- Eraj reports the three files uploaded to the host. `go.sh` not yet run.

Planning snapshot: 9f4cb37a5b61f41d4b718ada8e1e3b0d7b30adda

## 2026-12-29 — Demo content is live on getinverno.com (run by Eraj, checked by Claude Code)

- Eraj ran `go.sh` in cPanel Terminal and reports it finished. Its output was not shared, so migration, import verification and media audit lines are not independently recorded.
- Public checks afterwards, without sign-in: `/`, `/shop`, `/collections/line-of-sight`, `/health`, `/checkout` and Studio sign-in return 200; 12 product pages and one photo from each return 200; a campaign clip returns 200 `video/mp4`; checkout says closed; `/link`, `/.env`, `/RELEASE.json` and `/storage/logs/` return 404. No physical-device check.
- Deployed code is expected to be local commit `e2e6fa8c7d8fd925bc5e59a5b4257f1fa72f60a5`, which is still not on GitHub, has no hosted CI and no independent review. Treat `main` `1408bb4` as differing from production by `composer.lock`.
- Open: owner passkey enrolment with `owner:access recover` (owner row exists, so `studio:enrol` refuses); no automated backups or cron; single full-privilege database user; product descriptions still carry the test-data sentence; old install and dump kept in `~/inverno-before`. Rabbie should not re-upload the earlier zip.

Planning snapshot: 25e5f283b12a270c4bf5f6d4f196720e75553653

## 2026-12-29 — Live library update pushed as PR #19 (Claude Code)

- At Eraj's instruction, pushed `claude/dependency-advisories` at `e2e6fa8c7d8fd925bc5e59a5b4257f1fa72f60a5` and opened [PR #19](https://github.com/erajt571/inverno-website/pull/19) against `main` `1408bb4`. Only `application/composer.lock` changes.
- This head is what `go.sh` installed on the host. Hosted CI had not reported when this was written. Not merged; independent review outstanding.

Planning snapshot: 4bfc61dc3f4e327ecfbe3a3f42d3d47bbb2d9edb

## 2026-12-29 — Daily backup setup prepared and rehearsed; not yet run on the host (Claude Code)

- Eraj asked for backups. `backup-setup.sh` (private, local) turns on the app's encrypted backup with the site's own database user, runs it once, and schedules one daily cron line (03:15 server time) that prunes transient rows, runs `ops:backup`, keeps the newest 7 folders and writes `~/inverno-latest-backup.tar` with the newest backup and a sealed copy of `.env`.
- No off-host bucket. The independent copy is Eraj's manual download of that one file. Keys are generated on Eraj's PC; the recovery key never goes to the server.
- Docker rehearsal with synthetic keys on the flat layout: first backup 60 tables, 702 media objects, about 139 MiB; cron line installed; `ops:restore --verify-only` passed off the host and the sealed settings opened. A full restore was not rehearsed.
- Keeping 7 local copies is a simple cap chosen for now, not the provisional 14/8/3 retention.

Planning snapshot: dde86321c2e507aa093794a3272c2b0764333539

## 2026-12-29 — Owner passkey setup fails: "Setup could not start" (Claude Code, open)

- Live `/enrol/options` answers 403 to a deliberately wrong code (CSRF, session, web PHP 8.4.29 healthy). A Docker rehearsal with the placeholder owner answers 200 to a real code.
- `Enrol.vue` shows the same message when the browser lacks `PublicKeyCredential.parseCreationOptionsFromJSON`; `Session.vue` and `desk/core.ts` use the same JSON methods. MDN compat data gives `toJSON` as Safari 18.4. So Studio enrolment and sign-in need iOS 18.4 or later, which no project note records.
- The owner's screenshot looks like an older Safari; the iOS version is not yet confirmed, so this is the leading hypothesis only.
- First step: update the iPhone. A code fallback for older browsers would need a change, review and deployment.

Planning snapshot: 19c367c9b24a60f90b551d15b60976d05b529e3e

## 2026-12-29 — Owner is signed in to Studio from a laptop (reported by Eraj)

- Eraj reports she enrolled a passkey on an updated laptop and is in Studio. Not independently checked.
- Laptop failure just before: Claude Code had told her to open `/enrol` before the code was made. `owner:access recover` deletes every session (`Emergency::recover`), so the open page was stale. Making the code first and then opening the page worked.
- iPhone: she has not updated it (no storage space). Its code was accepted on the server but no passkey was saved, consistent with the Safari 18.4 requirement; iOS version still unconfirmed.
- One passkey as far as known. If the laptop is lost, `owner:access recover` is the way back.
- Still open: run `backup-setup.sh` before she edits much (no output reported yet); test-data sentence in descriptions; PR #19 review.

Planning snapshot: 5a16cf5ec71b15275ec3e698e5e1da6ddc60936e

## 2026-12-29 — Backups set up on the host (reported by Eraj)

- Eraj reports the backup steps done through step 7: keys made and stored, `backup-setup.sh` run on the host, the archive downloaded and the off-host check run. Claude Code saw only the key-creation output; the host and check outputs were not shared.
- Still to confirm: `~/backup-daily.log` shows an `OK` line from the scheduled run on 2026-12-30. Download the archive weekly.
- Keys in custody are three lines (`BACKUP_PUBLIC_KEY`, `BACKUP_SECRET_KEY`, `BACKUP_VERIFY_KEY`).

Planning snapshot: 87d2d4e82360256f3697c673af147f4c063e3944

## 2026-12-29 — First host backup verified off the server (Eraj's output)

- Eraj ran the off-host check on the downloaded archive: backup `20261228191259-a470db00` verified, snapshot 2026-12-28 19:12:59 UTC, 60 tables, 702 media objects; the sealed settings copy opens. A full restore has not been rehearsed.
- Correction to the previous entry: the first scheduled run is 03:15 server time on 2026-12-29. Server file times suggest UTC-5, so about 14:15 in Bangladesh that day. Confirm by an `OK` line in `~/backup-daily.log`.

Planning snapshot: 8e9ecfa91cbbb78efd455a20bdfeee86ed702cc4

## 2026-12-29 — Client proposal document prepared locally (Claude Code)

- At Eraj's request, prepared a 15-page client proposal PDF. It is private and local (`local-only/proposal/`), not in Git. No application, host, DNS, checkout or business-policy change.
- Product facts were taken from this record, `origin/main` `1408bb4` and unauthenticated loads of the public site. It states that checkout is closed and lists the open launch steps. Performance figures are labelled as the 2026-12-17 test-system readings.
- Price, payment split, warranty, support times, validity and governing law are marked blanks or suggestions, not decisions. Ownership transfer on final payment, a training session and written guide, and the short agreement terms are drafts awaiting Eraj.
- Seen on the live site: product descriptions still carry the test-data sentence, and the returns, terms and privacy pages only say to contact Inverno.
- PR #19 is open, mergeable and its hosted check passed; it is still not merged.

Planning snapshot: adfb558b17bc7a313ce69223053b80ec94f3c782

Planning snapshot: adfb558b17bc7a313ce69223053b80ec94f3c782

## 2026-12-29 — Pre-project client pitch prepared locally (Claude Code)

- Eraj clarified that the proposal should read as one given before the build. Prepared a new 22-page landscape PDF in `local-only/pitch/` (private, not in Git). It replaces the approach of the earlier handover-style proposal.
- Pricing and commercial terms come from Eraj's 22 December quotation, Rev. 2. The launch payment timing, month-by-month plan and short agreement terms are drafts awaiting Eraj.
- Screens are public store captures and the offline Studio demo, labelled as design previews with sample data. Load and last-piece checks are written as pre-launch commitments, not live-host results.
- No application, host, DNS, checkout or business-policy change.

Planning snapshot: 688f20f2572c045b85507a88b2007f8d88660c5c

Planning snapshot: 688f20f2572c045b85507a88b2007f8d88660c5c

## 2026-12-29 — Product details sheet prepared locally (Claude Code)

- At Eraj's request, prepared a fill-in workbook for the 12 published pieces so the test content can be replaced before launch. It is private and local (`local-only/product-sheet/`), not in Git. No application, host, Studio data, stock, checkout or business-policy change, and the owner's Google workbook was not edited.
- Prefilled from Eraj's 29 December export of the discovery workbook, with the source cell shown beside each value. The two sweaters without a catalogue section use the chart recorded in planning. No live test price, measurement, stock or description was carried over. Actual prices and quantities are not recorded here.
- Still needed from the owner: prices for nine pieces; fabric and care for ten; stock for the crochet sweater and multicolour crewneck, and for one size each of the drop shoulder and pointelle; XL measurements for the pointelle; body or garment basis; photo permission; launch choice for nine pieces.
- Flagged for the owner, not resolved: some co-ords stock rows match the bolero set and the square-neck rows match the sleeveless polo, so they may have been copied; the meaning of "Teracotta green"; two co-ords size S readings partly hidden on the chart; no black co-ords or blue polo photo; four photos carry an Instagram mark; whether the generated crochet and crewneck pictures match the real garments.
- Categories, descriptions, photo descriptions and returns wording are drafts awaiting approval. The returns wording uses only rules already recorded in planning. Five points stay open (return condition, change-of-mind deadline, which delivery legs the customer pays, refused parcels, refund method), and the legal check is still needed.
- Checks: 266 prefilled workbook values compared with the export, no mismatch; all 279 formulas recalculated in a separate engine without errors; every page rendered with no clipped text. Not opened in Excel or Google Sheets.

Planning snapshot: 8c4ed5b342c60e5d2f73ee80404eeed7923e8671
