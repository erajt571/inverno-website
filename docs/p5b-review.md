# P5B · Integrated experience review (B1, B1-R, B2)

Implementation evidence for independent review of B1, B1-R and B2. Not an acceptance verdict. Readings are marked by the checkpoint that produced them: B1 (head `252a77a`), B1-R (head `ec9975c`) and B2 (this checkpoint). A B1 or B1-R reading is kept as historical evidence even where B2 measured differently. B2 corrections are in [the B2 section](#b2-corrections-m-01-to-m-05-n-01-to-n-03).

Base: main `9215548ed76088e9aad4e0208ba0e7e7ca573490`, tree `99c886aedd548eebd6010aa6b9a5862f98e5b2f4`. Context revision `4a15de33c0d1b75063a0351d19e9c484e5222cc1` for B1 and `0b339fc6cd41aacb15292085f57195de957cb8f6` for B1-R. Per-decision evidence is in [the traceability matrix](p5b-traceability.md).

## B2 corrections (M-01 to M-05, N-01 to N-03)

B2 answers the independent Gemini audit of B1-R. No product code changed for these findings. The harnesses, the fixtures and this documentation changed. The P5A residual corrections (Minors 1–4, Notes 1–3) are product and test changes, listed in [the P5A review](p5a-review.md#p5b-b2-residual-corrections).

### Evidence provenance (M-01)

- `tests/provenance.mjs` gives every browser harness one record: git head and tree, the dirty file list, `exactHead` (true only with a clean tree), the SHA-256 of the build manifest, the fixture identity, a sanitized command line, the environment subset (key values are recorded only as `set`), the start and finish times, and the result. The harness prints it as `PROVENANCE` and writes it into its report.
- `tests/p5bEvidence.mjs` prepares the fixture and runs each harness as its own process with its own log and exit status. The fixture steps must exit 0 and print exactly the expected success line.
- Owner tasks write `tasks-390.json` and `tasks-320.json` separately: provenance, width, results, notes, audits, browser errors and HTTP failures (status 400 or above).
- A run with `exactHead: false` is a pre-commit iteration and is never cited as exact-head evidence. The exact-head runs are the ones in the B2 packet, at the commit they name.
- Accessibility exceptions are recorded by surface. On the storefront the only exception is the user-agent-sized "Available" checkbox on `/shop` and the collection pages (15 audits). The guest and Studio screens of the owner tasks record their own lists in `tasks-<width>.json`.

### Image-backed contrast (M-02)

- Hiding the glyphs alone left their text-shadow, decoration and stroke in the captured backdrop. The home page's white type has a dark shadow, so B1-R measured partly against its own shadow and overstated the ratio. B2 suppresses colour, text fill, text-shadow, decoration colour and stroke colour on every image-backed text and its descendants while capturing. Each sample records whether it had a shadow or a decoration.
- Each audit now reports the expected sample count, the samples and any skipped sample with its reason. `enforce()` asserts that every marked text was expected, that captured plus skipped equals expected, and that the only skip reason is clipping to under 2 px in the viewport. No sample was skipped in B2.
- Each sample records its minimum, 5th percentile and median, and `minBelow` when the minimum is under the requirement. The requirement stays on the 5th percentile, as in B1-R. The threshold was not changed.
- B2 pre-commit reading (`local-only/p5b-b2/iter-precommit-3`): 96 samples of 12 distinct texts in 45 audits. Lowest 5th percentile 4.57:1 and lowest minimum 4.22:1, both on "Inverno / A knitwear study" at 1440 (normal and reduced motion). B1-R read 5.01:1 and 4.28:1 for the same text. The difference is the shadow it left in the backdrop, as the shadow-kept control below shows. The minimum is below 4.5:1, which the 5th-percentile rule permits. It goes to the manual P6 follow-up with the bright Bolero frames. No design change was made.
- Negative controls (`dev/b2-harness-controls.mjs`, audit section at 1440, `local-only/p5b-b2/controls/m02.log`). Each control mutates a temporary copy of the harness, never the committed file. The unmutated copy passes. Dropping one sample fails with "image-backed samples unaccounted for". Skipping one for a reason other than clipping fails with "skipped samples". Losing one marked text fails with "image-backed text marked vs sampled". Capping a 5th percentile at 4.49:1 fails on that sample. Keeping the text-shadow in the backdrop passes, and reproduces B1-R's figures exactly: "Inverno / A knitwear study" reads 5.01:1 (5th percentile) and 4.28:1 (minimum) with the shadow kept, against 4.57:1 and 4.22:1 with it suppressed. "Line of sight" reads 8.08:1 against 7.74:1. Texts without a shadow read the same either way. A first attempt is kept as `m02-iter1`: its baseline failed in fixture preparation, because a stopped earlier run was still writing to the same database. It is not used as evidence.
- Limits: the box is the element's rectangle, not its glyph outlines. Anything stacked above the text is captured as backdrop. A film shows one frame. Percentiles are a heuristic, not a WCAG measure.

### Selection, coverage and exemptions (M-03)

- `EXPERIENCE_SECTIONS` and `EXPERIENCE_WIDTHS` are checked against allowlists. An empty, blank or unknown selection fails before anything runs. Controls (`local-only/p5b-b2/controls/m03-summary.log`): `bogus`, ` , `, an empty value, `drawer,bogus`, width `999` and width `abc` all exit 1 with the naming message.
- Each selected section must produce its results: the audit section 45 audits, the keyboard section four traversals, and so on. The selection and the sections run are written to the report.
- `enforceKeys()` asserts that no focus stop is offscreen and that the traversal has stops.
- Inline exemption: allowed only when the target sits in a block that has other text. Every use is recorded in `inlineExempt`. B2 recorded none on the storefront.
- Native-control exemption: allowed only when the control has the user agent's computed 13×13 px size. A styled control no longer qualifies. Every use is recorded in `userAgentSized`.

### Fixture exit status (M-04)

- Before (`local-only/p5b-b2/checkpoint1/m04-before.log`): with unusable lookup keys, both B1-R fixtures exited 0. Laravel's handler had not been installed yet when the bootstrap failed.
- Now `film.php` and `edition.php` run bootstrap, connection and body inside one handler that prints the error and exits 1. Success output is strict: `published <sha256> edition <n>` and `edition ready <n> pieces`.
- `dev/fixture-failures.sh` runs in the pinned pipeline. It expects exit 1 for malformed lookup keys, an unreachable database port, a missing film and empty storage, and exit 2 for a production environment (`m04-after.log`).

### Documentation (M-05)

- Duplicate film table header removed. Title and introduction say which checkpoint each reading belongs to.
- Overlay counts: B1-R cited 99 samples from its iteration run (`p5br-exp4`). Its committed-tree run in the B1-R packet (`p5br-exp-final`) had 96. The number of home-page samples changes between runs, because the frame in view decides which texts are over imagery. Per run the home page had 6–13 samples per width in normal mode and 4–7 under reduced motion. Shop and collection pages have 1–2. The product, care and order pages have none. Each run asserts its own expected count, so the variation is never hidden.
- AUD-05 traceability: the cited InsightsTest reminder test covers pending orders only. B2 adds `test_an_overdue_confirmed_order_is_flagged_and_keeps_its_reservation`. A confirmed order past the confirmed-order threshold appears in the overdue drill-down and the Home count. It stays confirmed, with the same reservation and event history, after the alert is read, after scheduled housekeeping and 30 more days. Negative control `aud05-prune-releases` (`dev/b2-negative.php`): a prune that deletes reservations makes the test fail (`local-only/p5b-b2/checkpoint1/negative-controls-cp2-1.log`, and again after the correction below in `-cp2-2.log`). The first local pinned-pipeline run failed this test, because it fixed the Home count at 1. The main suite shares one database across its 268 tests, so other overdue confirmed orders counted too (16). The test now requires the order in the drill-down, a Home count of at least 1 that equals the alert count, and a count that never drops after housekeeping and 30 days. The failed run is kept as `local-only/p5b-b2/checkpoint1/pipeline-precommit-1-fail.log`. With the test passing in full, the next fresh run stopped at test 232 of the main group: PHP exhausted the pinned 128M limit (`-3-oom.log`). B1-R's main group already peaked at 122.5 MB. The test now runs in its own `p5b-b2` group process in `dev/test.sh`, after the main group and under the same limit, as the P5A suites do. The limit is unchanged. A run between those two reused a stale database container and is not counted (`-2-stale-db.log`). The passing run (`-4.log`): 312 tests and 35,306 assertions across the processes. Peak memory: 122.5 MB in the main group and 126.5 MB in `p5-restore-safety`, which holds a 32 MiB film body. These test processes have little headroom under the pinned limit. Any further test in them should take its own process.
- Negative-control offsets: the `NcN`, `NdN` and `NaN` lines in the B1-R control logs are `diff` output comparing the mutated working file with the file at B1-R. Every offset was rechecked against `ec9975c`, and all match: `Film.php` 92, `Site.php` 180, `picture.blade.php` 3, `piece.blade.php` 15, `public.ts` 509, and the appends after the last lines of `guest.ts` (472) and `public.ts` (632). Control C replaced `film.php` with blob `855c2b2` from `252a77a`.

### Drawer, autoplay and Studio errors (N-01, N-02)

- Drawer: 16 focusable descendants plus the dialog itself. B1-R's "17 distinct controls" counted the dialog as a control. The harness computes the list (rendered, enabled, not inert, not inside a closed `<details>` other than its summary) and presses Tab and Shift+Tab four more times than its length, 20 each way. Every listed control must be reached, nothing else inside, nothing outside. The document body may be active for one step while the browser wraps, never two. The first B2 run failed on a closed `<details>` body, which the browser rightly skips, and the list was corrected.
- Autoplay: "normal" plays after user activation in the harness (`firstPlayActivated` is recorded). Passive autoplay is refused under Edge's `user-gesture-required` policy, and the deny case asserts `NotAllowedError` before any activation. Neither reading is evidence for iPhone Safari or Instagram's in-app browser, which stay with the physical-device gate.
- Studio errors: with `P5B_FAULT=studio`, the owner-task harness raises a Studio `console.error`. The run must fail with "studio console.error: P5B negative control". It did (`local-only/p5b-b2/controls/n02.log`). Notes, browser errors and HTTP failures are asserted empty in a `finally` block, so an early return cannot skip them.

### Cold 390 px reading and fixture handling (N-03)

- B1-R's `visual.mjs` run recorded 3,528 ms LCP at 390. 390 is the first viewport the harness opens against a cold single-process PHP server. The other widths read 316–404 ms in the same run. The B1 table's 1,820 ms was also a first, cold page. These are single lab observations. The B2 performance checkpoint ([performance, load and resilience](p5b-performance.md)) measures cold and warm distributions separately.
- The Studio harness reads the lookup keys from the container and passes them explicitly with `-e LOOKUP_KEYS` to the bridge and to `studio:enrol`. Before, the bridge relied on the inherited environment.
- `p4x1Studio.mjs` records every response of 400 or above, and the owner-task journey fails if there is any. The evidence runner stops only the fixture server it started, and republishes the film after the experience run withdraws it.

## B2 checkpoint II finding: the log channel never applied SafeLog

Found while smoke-running the benchmark, before any measurement.

- **Defect.** `config/logging.php` lists `App\Logging\SafeLog` as the only channel's processor. Laravel accepts only processors that implement Monolog's `ProcessorInterface`, and `SafeLog` did not. So the channel could not be built, and every log call fell back to Laravel's emergency logger. That logger writes the full message, context and stack trace to `storage/logs/laravel.log`, which is the content SafeLog exists to drop. The fixture container's file had reached 47.5 MB of synthetic test output. The defect dates from P5A A1 (08df1f2). The existing tests called `SafeLog` directly, never through the channel.
- **Fix.** `SafeLog implements ProcessorInterface`. Its method already had that signature. No other code changed.
- **Test.** BoundaryTest `test_the_configured_channel_applies_the_filter_and_never_falls_back` logs through the configured channel, with only the stream redirected to a temporary file. It requires the exception class, the allowlisted code and `application.event` in the stream. Free text, a phone number and context keys must be absent, and `storage/logs/laravel.log` must not grow. It failed before the fix with "The emergency logger was used." (`local-only/p5b-b2/safelog-before-fix.log`) and passes after it.
- **Negative control.** `safelog-channel` (`dev/b2-negative.php`) removes the interface, and the test must fail with that message.
- **Not established.** Whether any real data reached such a file. P5 used synthetic data only, and no deployment exists. P6 hosting should confirm where stderr goes on the chosen host (HO-02).

## B2 checkpoint II results, in brief

Measured at `92ca742` against the budgets declared beforehand. The full tables and every run are in [performance, load and resilience](p5b-performance.md#4-results-measured-at-92ca742). These are portable-lab readings, not host or field evidence.

- **Met with headroom.**
  - Server timing at 10, 25 and 50 users, the 15-minute steady run, bursts, overlap and the clip run, all with no errors. The highest dynamic p95 was 244.3 ms (W50), against 600 ms.
  - Checkout writes: p95 498.6 ms against 1.5 s.
  - Public JavaScript: 7,633 bytes gzip-6.
  - CLS.
- **Met without headroom.**
  - Phone LCP, 1,880 ms maximum.
  - Phone initial transfer, 510,851 bytes gzip-6.
  - Desktop ratio-2 interaction, 160 ms.
- **Not met.**
  - Initial transfer at 1440 and device pixel ratio 2: 697,797 bytes.
  - Phone-profile interaction maximum: 216 ms. That is one load of five, and the median is 120 ms.
  - A placement with the database stopped took about 15–31 s to fail rather than within 10 s. Docker name lookups and no connect timeout are the cause. The retry still placed exactly one order, with stock unchanged.
- **Held.**
  - 50 race rounds for 1–5 buyers.
  - The invariants after every step, with all seven negative controls failing as intended.
  - A backup during load, verified offline.
  - Recovery from a database restart: 34 fast 500s over 3.6 s, then none.
- **No-op.** The film worker pass during overlap had no film waiting.
- **Carried to P6.** MD-02 (cut selection and transfer), HO-02 (stderr destination) and HO-06 (database failure timing). No product code changed in response. The SafeLog defect above was fixed before measurement.

## B1-R corrective checkpoint

B1-R addresses the independent audit hold on B1 (head `252a77a`), findings F-01 to F-05. F-06 stays with B2/P6. No product code changed. The corrections are in the test fixtures, the harnesses and this documentation. The sections below are corrected in place, and their B1-R rows give the new evidence.

### F-01 · Why the committed withdrawal "passed"

The committed `film.php --withdraw` withdrew the rights and then republished. Republishing correctly failed with HTTP 422, because the opening still named the withdrawn film. So the fixture never printed "withdrawn", yet it exited 0, both directly and through the untracked wrapper (`local-only/p5br-f01-repro.log`, `p5br-f01-direct.log`).

The root cause is Laravel's console exception handler. A script that boots the console kernel without running a command reports any uncaught exception and returns 0. This reproduces with a plain `RuntimeException` and with `abort(422)`; plain PHP exits 255. The wrapper only `exec`s, so it masked nothing. The earlier passing log looked like success because the rights withdrawal had already committed in its own operation: the live checks then saw a revoked film.

The fix:

- `film.php` and `edition.php` install an exception handler that prints the exception and exits 1.
- `--withdraw` only withdraws and prints `withdrawn <digest> edition <n>`.
- `--republish` must print `republish refused 422 edition <n>`.
- `experience.mjs` runs the fixture directly, with the documented synthetic `APP_KEY` and `LOOKUP_KEYS`. The wrapper is no longer used.

### Negative controls

Each control changes one thing, runs the committed harness section at 390 and is then reverted. The files were checked to be identical afterwards. Logs are `local-only/p5br-nc-*.log`.

| Control | Change | Fails on |
|---|---|---|
| A | `Film::playable` ignores the latest rights decision | "withdrawn opening keeps its poster": the withdrawn film still plays and the clip returns 200 |
| B | `Site::ready` drops the approved-film guard | "republish check republish accepted" (final logs `-final-a`, `-final-b`) |
| C | `film.php` from `252a77a` | "withdrawal output In Application.php …": an HttpException with exit 0, rejected |
| D1 | `picture.blade.php` drops `alt` | "390 / normal missing alt" |
| D2 | Product frame buttons lose `aria-label` | "unnamed controls" |
| E | Synthetic pages: 16 px targets 2, 5 and 10 px apart, 24 px touching, and a lone target | Findings for 2 px (circle meets target) and 5 px (circles meet). None for the others (`p5br-nc-E-spacing-geometry.log`) |
| F | Quick view opened with `show()` instead of `showModal()` | "focus reached the page behind the drawer" |
| G | `guest.ts` logs a `console.error` | Owner tasks fail with "browser errors: guest console.error". A first attempt changed `public.ts`, which the guest pages do not load, and so it passed. It is kept as `p5br-nc-G-mistargeted-public-ts.log`. |

Failed iterations are kept as well:

- `p5br-exp1.log`: data-URL decode refused by the CSP.
- `p5br-exp2.log`: the image-text detector sampled clipped size-guide text.
- Earlier control B runs (`-iter2` to `-iter6`): the harness read the opening on a fixed delay, and Playwright evaluates scripts as a user gesture, which gives the page user activation. The deny check now waits for the first `play()` to settle before evaluating anything, and it asserts `NotAllowedError`.

### Evidence categories

- New execution evidence (B1-R): `experience.mjs` (`p5br-exp4.log`, then the final committed-tree run in the packet), owner tasks at 390 and 320, `visual.mjs` on a freshly seeded fixture, the pinned `dev/check.sh` pipeline, and the negative controls above.
- Previously accepted evidence: the PHP tests and journeys named in the matrix. They are cited, not rerun, except where the pipeline runs them.
- Manual local inspection: the Edition II visual comparison sheets from B1, and an overlay crop checked by eye while diagnosing the gradient frames. Both stay private and are listed only in the hash inventory.
- Remaining gates: physical devices and Instagram's in-app browser, host and infrastructure, commercial, legal and rights, custody, AUD-01, the FFmpeg worker, and launch. None is claimed.

## How the evidence was gathered

- Isolated Docker Compose stack (`-p inverno-p5b`), MariaDB 11.4 on tmpfs, the testing database only, synthetic keys.
- Storefront fixture: `tests/edition.php --commerce` publishes 12 synthetic pieces with the authorised Edition II prepared images and fonts, kept local-only. One SKU has zero stock so the sold-out state is real.
- Film fixture: `tests/film.php <original>` publishes a rights-approved opening through the same reviewed Site path the owner uses (save, review with proof, publish), with the digest-bound approval. Prepared derivatives stand in for the FFmpeg worker, which this fixture does not qualify. `--withdraw` only withdraws the rights; it does not republish. `--republish` then tries to republish content that still names the withdrawn film and must be refused. See B1-R below: the B1 description of `--withdraw` was wrong.
- Browser: Playwright-core 1.66.0 driving Microsoft Edge 159 on Windows. This is a portable desktop browser with viewport emulation. It is not evidence for physical phones, Instagram's in-app browser or real networks.
- Widths: 320, 375, 390, 430, 667 (landscape), 768, 844 (landscape) and 1440.

Screenshots and comparison sheets use private Edition II imagery and font rendering. They stay in `local-only/` and are not in Git or any packet. The B1 claim that the packet listed their hashes was false. B1-R adds a sanitized inventory (relative path, size and SHA-256 only), `local-only/p5br-private-artifacts.sha256`, which the B1-R packet carries.

## B1-A · Storefront, creative and accessibility

### Visual comparison against Edition II

`tests/visual.mjs` captured the real storefront at every width. Side-by-side sheets with the Edition II reference studies are in `local-only/p5b-b1/<width>-compare.jpg`.

| Area | Result |
|---|---|
| Opening | Matches the study's full-bleed frame and type at every width. Without an approved film the opening is poster-first by design. |
| Protected silhouette | Served unchanged: 768×1024 WebP, SHA-256 `4caff8d8…e8072f1`, with alt text, at 390 and 1440 (`experience.mjs` section 4b). |
| Chapters, stripes, street, look | Same order, crops and scroll choreography as the study. |
| In Good Company, mobile | The heading wraps to two lines at 320–430. This is the approved AG-01 cascade. |
| Multicolour Crewneck card | Uses the on-model frame. The study shows a flat lay. Kept, per B02. |
| Footer | Full logo inside the frame at every width. Mobile links measure 12 px at 320 (study 12), 12.09 px at 390 (study 13.07) and 13.33 px at 430 (study 14.41), as Open Notes row 29 approves. Mobile targets are at least 44 px high. B1-R: `experience.mjs` section 4 now asserts both below 768 px. |
| Row 31 | No visible "AI assisted" text on any audited page at any width. Internal provenance stays in `media.provenance`. |

### Defect found and fixed: the footer credits link floated away

At 768 px and wider, "Type credits" was detached from "Inverno Apparels ·" and pushed to the far edge. The legacy rule `.ending a { float: right; }` also matched the link inside the colophon sentence. Mobile was not affected.

- Fix: `resources/js/edition.css` sets `float: none` on `.ending .colophon > span a`. The Instagram and "Back to the film" links keep their placement.
- Regression check: `experience.mjs` section 4 now asserts that the credits link has no float, sits on the same line as its sentence and is less than 30 px from it.
- Negative control: on the build before the fix the new check failed, `768 credits {"float":"right","gap":112,"sameLine":false}`, and the gap was 407 px at 1440 (`local-only/p5b-exp4-negative.log`). After the fix the gap is 0 at every width (`p5b-exp5.log`).
- Before, after and reference sheet: `local-only/p5b-b1/1440-colophon-ref-before-after.jpg`.

### Stale harness corrected: `visual.mjs` and the opening film

Since the P4 film-rights gate, an opening plays only if its film is rights-approved. `visual.mjs` still waited for the play control and timed out. It now checks the poster-only opening by default: no video element, no MP4 request and a loaded poster. With `VISUAL_FILM=1` it runs the original film checks. The film behaviour itself is covered below.

### Film

Rows marked B1-R were re-established by the corrected harness (`local-only/p5br-exp4.log`).

| Case | Result |
|---|---|
| Autoplay refused (B1-R) | Edge's own policy (`--autoplay-policy=user-gesture-required`) refuses the first `play()` with `NotAllowedError` before the page has any user activation. The poster stays, with the "Play opening film" control and the note "Film paused. Use play to try again." Pressing play recovers: the film plays, the note clears and the control reads "Pause opening film". The script may already have requested the video, so no request count is claimed. The B1 "no video requests" claim was unsupported. |
| Reduced motion | Poster only, no control, 0 video requests. |
| Save-Data | Poster only, no control, 0 video requests. |
| Normal | Plays. 44×44 control, pauses from the keyboard, pauses offscreen. 1 video request. The 480 cut is 705,086 bytes. |
| Approved, direct and Range (B1-R) | 200 `video/mp4` and 206 `bytes 0-99/705086`, both `no-store, private`. |
| Withdrawn live, no republication (B1-R) | Withdrawal alone (`film.php --withdraw`, which must print `withdrawn <digest> edition <n>` and leave the published edition unchanged) stops the film at once: no clip markup, 0 video requests, poster and title kept, direct and Range 404 with `no-store, private`. |
| Republication refused (B1-R) | Republishing content that still names the withdrawn film is refused with 422, the edition is unchanged and the clip stays 404. |

The cache and robots headers come from `App\Http\Surface::protect`, which sets `no-store, private` and `noindex, nofollow` on every response. Only named, successful, stateless shop GETs relax that, and never the film clip. ProtocolTest, BoundaryTest and PublicationTest assert those headers. `experience.mjs` checks only the clip's headers, over direct HTTP. The B1 text did not say where they came from.

### Storefront functions

| Check | Result |
|---|---|
| Quick view drawer, 390 and 1440 (B1-R) | 24 Tab and 24 Shift+Tab presses visit 17 distinct controls inside the native modal dialog (B2 correction: 16 descendants plus the dialog, see N-01), never a background control and never rest on the document body. The size guide is the last gallery frame, four arrow presses away. Its table has the same source as the size guide. The sold-out option shows "M · Sold out" and is disabled. Add stays disabled before a choice and after a forced click on the sold-out size, and enables only for an available size. Escape closes the dialog and restores focus and the URL. |
| Exact stock | The drawer shows status only, never a count. |
| Canonical and social | Colour parameters canonicalise. `og:title`, `og:url` and `og:image` are present. Products have a meta description and Product JSON-LD in BDT with availability and no rating fields. |
| Sitemap | Excludes private and filtered routes. |
| Staging | With shop indexing off, every response carries `X-Robots-Tag: noindex, nofollow`. Private routes are `no-store, private`. Source and tests are given above. |
| Search, filter, sort, bag, favourites | Named and reachable from the keyboard. Foundation runs `storefrontGuard.mjs`. `commerce.mjs` is the local P3D journey: it does not run in Foundation and was not rerun in B1 or B1-R. The B1 text said otherwise. |

### Accessibility, WCAG 2.2 AA

`experience.mjs` audits `/`, `/shop`, a product, `/collections`, a collection, `/care/delivery`, `/care/terms` and `/order` at 320, 390, 430, 768 and 1440, and the home page again under reduced motion: 45 audits in all. The shared checks are in `tests/a11y.mjs`. B1-R: every finding now fails the run through `enforce()`. B1 collected some findings without asserting them. The numbers below are from `local-only/p5br-exp4.log` and its report.

| Check | Result |
|---|---|
| Language, one main landmark, at most one h1, no skipped heading level, alt text, duplicate ids, labels | Asserted. No failures. |
| Accessible names, from the browser's accessibility tree | Asserted. No unnamed controls. |
| Target size (2.5.8) | Asserted. No failures. B1-R corrected the geometry: a 24 px circle centred on an undersized target must not meet another target, nor the circle of another undersized target. The exceptions are inline links in running text and native controls the author did not size. One control uses the second exception: the "Available" filter checkbox inside its label, on `/shop` and the collection pages. |
| Contrast on solid backgrounds | Asserted. No failures. The home page checks 107 text elements at 320–430 and 108 at 768 and 1440. |
| Text over images (B1-R) | Asserted. Any text that overlaps a visible image, video, canvas or background image by at least 25 % of its box is sampled. This includes the `.heropair` opening and the gradient-backed company frames. For each box the harness hides the glyphs, screenshots the pixels behind them and requires the 5th-percentile contrast to meet 4.5:1, or 3:1 for large text. 99 samples of 12 distinct texts across the 45 audits; the home page has 6–13 per width. The lowest 5th percentile is 5.01:1. B1's "two elements" counted wrong, and it relied on the fallback background colour. B2 correction: these B1-R figures include text-shadow in the backdrop, and the per-mode ranges are restated under M-02 and M-05. |
| Keyboard (B1-R) | Asserted. Traversal runs to the end of the page and must leave the document, after reaching the footer's 12 controls. The skip link is the first stop. Every stop has a visible focus indicator and none is obscured (2.4.11). Home: 54 stops at 390 and 55 at 1440. Product page: 34 and 35. B1's "45 stops" was wrong. |
| Reflow | Asserted. No horizontal overflow at any audited width. |

Dispositions, not failures:

- The shop, collection and product pages start at h2. WCAG does not require an h1, so the harness allows a page without one (it still rejects two, and skipped levels). Changing this would alter the approved type hierarchy.
- The home page has no meta or `og:description`. The copy needs the owner's approval.

Automated checks cannot cover everything. Screen readers (VoiceOver, TalkBack), 200 % text zoom on a phone and real touch were not tested. They belong to the physical-device gate.

### Lab readings

B1 readings. These are single observations from one cold local run, not field data or budgets. B1-R and B2 readings, and the cold 390 px observation, are under N-03.

| Width | Initial non-video bytes | Requests | LCP | CLS |
|---|---|---|---|---|
| 320 | 167,999 | 13 | 208 ms | 0.0005 |
| 390 | 231,459 | 14 | 1,820 ms (first, cold page) | 0.0004 |
| 1440 | 369,819 | 14 | 408 ms | 0.0001 |

## B1-B · Studio, commerce and owner usability

### Representative journeys reused, rerun against this branch

The accepted browser journeys were rerun on this branch's build inside the isolated stack. All passed with 0 page errors.

| Run | Covers | Log |
|---|---|---|
| P4X1, 390 | Replacement, return and subsequent exchange, with customer status | `local-only/p5b-journey-NONE-0.log` |
| P4X2, 390 and 320 | Integrated after-sales and corrections | `p5b-p4x2-390.log`, `p5b-journey-P4X2_WIDTH-320.log` |
| P4F, 390 | Insights, alerts, export | `p5b-journey-P4F_WIDTH-390.log` |
| P4G, 390 and 320 | Catalogue, crop, preview, publish, sold out, restore | `p5b-journey-P4G_WIDTH-*.log` |

The historical `studioCommerce.mjs` modes need retired containers and were not rerun. Their accepted evidence is cited in the matrix.

### Guest receipt and private link

Tested before any change, per the brief. No change was needed.

- Checkout from a synthetic bag leads to the receipt.
- With clipboard permission, Copy stores the full link and says "Link copied. Keep it somewhere private."
- With the clipboard refused, the full link is selected for manual copying and the page says "Copy the selected link and save it privately."
- The token never appears in the page URL.
- Opening the saved link shows the pending order status, and the address bar ends up without the fragment.

This does not show that Instagram's in-app browser hands the link to Safari. That stays a physical-device check.

### Owner task scripts

`tests/ownerTasks.mjs` runs each task from Studio Home on a fresh synthetic order. A screen is a distinct path. A tap is a click or a tick. Typing is counted separately. The goal of about 3 screens and 6 taps is a guide, not a pass mark. No owner rehearsal took place.

| Task | Screens | Taps | Typed fields |
|---|---|---|---|
| Confirm a new website order | 2 | 3 | 0 |
| Pack a confirmed order | 3 | 4 | 0 |
| Record the REDX handover | 3 | 4 | 1 |
| Record a delivery outcome | 3 | 3 | 0 |
| Verify the courier collection | 3 | 3 | 1 |
| Record the REDX settlement (B1-R, T7) | 2 | 3 | 2 |
| Create a manual Instagram order | 3 | 8 | 5 |

T7 starts from the Home strip "REDX outstanding now". It ticks the one parcel whose collection T5 verified (৳1,280), and types the actual bank receipt (৳1,200) and the verified deductions (৳80). It saves only when Studio shows "Exact match · ৳1,280", then checks that the parcel has left the outstanding list. The exact-match confirmation stays. Typed counts include only genuine data: amounts, the tracking number, and the customer and address fields.

B1-R reran the tasks at 390 and 320 with the same counts (`local-only/p5br-tasks1-390.log`, `p5br-tasks1-320.log`). The receipt, clipboard, private-link and token checks passed at both widths. Each run also:

- audits 14 guest and Studio screens with the same enforced checks as the storefront: checkout, receipt, order status, Home, order to confirm, order to pack, ready-to-pack queue, handover, dispatched order, deliveries, collection saved, settlements, settlement saved and the Instagram order form. That covers landmarks, a single h1, labels, names, targets, contrast and no overflow at 390 and 320;
- fails on any page error or `console.error`, on the guest pages as well as in Studio. In B1 the Studio error assertion sat on a branch that tasks mode never reached.

The B1 counts are superseded (`p5b-tasks2-390.log`, `p5b-tasks-320.log`).

Every task stays within three screens. The Instagram order takes eight taps because the owner enters the customer and picks the product. Each tap is a deliberate choice, so no change is proposed.

The first 390 run failed at packing. The script ticked boxes before the order page had loaded. The script now waits for the "Pack this order" heading (`local-only/p5b-tasks1-390.log`). That was a test defect, not a product defect.

## Limitations

- Portable lab only: one Windows desktop browser with emulated widths, a local network and synthetic data. No physical phones, Instagram WebView, real courier, payment or host.
- Lab readings are single observations, not field Core Web Vitals.
- Visual approval used the authorised Edition II images and fonts, which stay private. The shareable B1-R packet carries a sanitized hash inventory, not pictures.
- The film fixture uses prepared derivatives. It does not qualify the FFmpeg worker.
- No WCAG certification is claimed. The automated checks do not replace screen-reader, zoom or physical-device testing.
- AUD-01 stays a separate gate. Unknown stock is not zero.
- The external gates are unchanged: portable lab, qualified host and infrastructure, physical devices and media, owner facts (catalogue, stock, cutover), and legal, rights, payment and activation.
