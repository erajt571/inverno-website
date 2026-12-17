# P5B B1 · Integrated experience review

Implementation evidence for independent B1 and B1-R review. Not an acceptance verdict. B2 (performance budgets, load and resilience, P5A residual cleanup, operational and device readiness) has not started.

Base: main `9215548ed76088e9aad4e0208ba0e7e7ca573490`, tree `99c886aedd548eebd6010aa6b9a5862f98e5b2f4`. Context revision `4a15de33c0d1b75063a0351d19e9c484e5222cc1` for B1 and `0b339fc6cd41aacb15292085f57195de957cb8f6` for B1-R. Per-decision evidence is in [the traceability matrix](p5b-traceability.md).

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

| Case | Result |
|---|---|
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
| Quick view drawer, 390 and 1440 (B1-R) | 24 Tab and 24 Shift+Tab presses visit 17 distinct controls inside the native modal dialog, never a background control and never rest on the document body. The size guide is the last gallery frame, four arrow presses away. Its table has the same source as the size guide. The sold-out option shows "M · Sold out" and is disabled. Add stays disabled before a choice and after a forced click on the sold-out size, and enables only for an available size. Escape closes the dialog and restores focus and the URL. |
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
| Text over images (B1-R) | Asserted. Any text that overlaps a visible image, video, canvas or background image by at least 25 % of its box is sampled. This includes the `.heropair` opening and the gradient-backed company frames. For each box the harness hides the glyphs, screenshots the pixels behind them and requires the 5th-percentile contrast to meet 4.5:1, or 3:1 for large text. 99 samples of 12 distinct texts across the 45 audits; the home page has 6–13 per width. The lowest 5th percentile is 5.01:1. B1's "two elements" counted wrong, and it relied on the fallback background colour. |
| Keyboard (B1-R) | Asserted. Traversal runs to the end of the page and must leave the document, after reaching the footer's 12 controls. The skip link is the first stop. Every stop has a visible focus indicator and none is obscured (2.4.11). Home: 54 stops at 390 and 55 at 1440. Product page: 34 and 35. B1's "45 stops" was wrong. |
| Reflow | Asserted. No horizontal overflow at any audited width. |

Dispositions, not failures:

- The shop, collection and product pages start at h2. WCAG does not require an h1, so the harness allows a page without one (it still rejects two, and skipped levels). Changing this would alter the approved type hierarchy.
- The home page has no meta or `og:description`. The copy needs the owner's approval.

Automated checks cannot cover everything. Screen readers (VoiceOver, TalkBack), 200 % text zoom on a phone and real touch were not tested. They belong to the physical-device gate.

### Lab readings

These are single observations from one cold local run, not field data or budgets. Budgets are B2 work.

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
