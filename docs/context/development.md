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
