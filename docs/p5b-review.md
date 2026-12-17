# P5B B1 · Integrated experience review

Implementation evidence for independent B1 review. Not an acceptance verdict. B2 (performance budgets, load and resilience, P5A residual cleanup, operational and device readiness) has not started.

Base: main `9215548ed76088e9aad4e0208ba0e7e7ca573490`, tree `99c886aedd548eebd6010aa6b9a5862f98e5b2f4`. Context revision `4a15de33c0d1b75063a0351d19e9c484e5222cc1`. Per-decision evidence is in [the traceability matrix](p5b-traceability.md).

## How the evidence was gathered

- Isolated Docker Compose stack (`-p inverno-p5b`), MariaDB 11.4 on tmpfs, the testing database only, synthetic keys.
- Storefront fixture: `tests/edition.php --commerce` publishes 12 synthetic pieces with the authorised Edition II prepared images and fonts, kept local-only. One SKU has zero stock so the sold-out state is real.
- Film fixture: the new `tests/film.php` publishes a rights-approved opening through the same reviewed Site path the owner uses (save, review with proof, publish). `--withdraw` withdraws the rights and republishes.
- Browser: Playwright-core 1.66.0 driving Microsoft Edge 159 on Windows. This is a portable desktop browser with viewport emulation. It is not evidence for physical phones, Instagram's in-app browser or real networks.
- Widths: 320, 375, 390, 430, 667 (landscape), 768, 844 (landscape) and 1440.

Screenshots and comparison sheets use private Edition II imagery and font rendering. They stay in `local-only/p5b-b1/` and are not in Git or the packet. The packet lists their hashes.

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
| Footer | Full logo inside the frame at every width. Mobile links are 12.09 px at 390 against 13.07 px in the study (Open Notes row 29). Mobile targets are at least 44 px high. |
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
| Autoplay refused | Poster stays. "Play opening film" control and the note "Film paused. Use play to try again." No video requests. |
| Reduced motion | Poster only, no control, 0 video requests. |
| Save-Data | Poster only, no control, 0 video requests. |
| Normal | Plays. 44×44 control, pauses from the keyboard, pauses offscreen. 1 video request. The 480 cut is 705,086 bytes. |
| Approved, direct and Range | 200 and 206. `no-store`, private. |
| Withdrawn | No clip markup, 0 video requests, direct and Range requests 404, poster shown. |

### Storefront functions

| Check | Result |
|---|---|
| Quick view drawer, 390 and 1440 | Focus moves in and stays in the modal. The size guide is the last gallery frame, four arrow presses away. Its table has the same source as the size guide. The sold-out option shows "M · Sold out" and is disabled. Add stays disabled until a size is chosen. Escape restores focus and the URL. |
| Exact stock | The drawer shows status only, never a count. |
| Canonical and social | Colour parameters canonicalise. `og:title`, `og:url` and `og:image` are present. Products have a meta description and Product JSON-LD in BDT with availability and no rating fields. |
| Sitemap | Excludes private and filtered routes. |
| Staging | Every response carries `X-Robots-Tag: noindex, nofollow`. Private routes are `no-store`. |
| Search, filter, sort, bag, favourites | Named and reachable from the keyboard. Their behaviour is covered by `storefrontGuard.mjs` and `commerce.mjs` in Foundation. |

### Accessibility, WCAG 2.2 AA

`experience.mjs` audits `/`, `/shop`, a product, `/collections`, a collection, `/care/delivery`, `/care/terms` and `/order` at 320, 390, 430, 768 and 1440.

| Check | Result |
|---|---|
| Language, landmarks, alt text, duplicate ids, labels | No failures. |
| Accessible names, from the browser's accessibility tree | No unnamed controls. |
| Target size (2.5.8), with the spacing and inline exceptions | No failures. |
| Contrast on solid backgrounds | No failures. The home page alone checks 107 text elements. |
| Text over images | Two elements on the home page. Reviewed by eye: legible. |
| Keyboard | The skip link is the first stop. Every stop has a visible focus indicator and none is obscured (2.4.11). The home page has 45 stops. |
| Reflow | No horizontal overflow at 320. |

Advisory findings, not changed:

- The shop, collection and product pages start at h2. WCAG does not require an h1, so this is not a failure. Changing it would alter the approved type hierarchy.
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
| Create a manual Instagram order | 3 | 8 | 5 |

The counts are the same at 390 and 320 (`local-only/p5b-tasks2-390.log`, `p5b-tasks-320.log`). The receipt checks also passed at both widths.

Every task stays within three screens. The Instagram order takes eight taps because the owner enters the customer and picks the product. Each tap is a deliberate choice, so no change is proposed.

The first 390 run failed at packing. The script ticked boxes before the order page had loaded. The script now waits for the "Pack this order" heading (`local-only/p5b-tasks1-390.log`). That was a test defect, not a product defect.

## Limitations

- Portable lab only: one Windows desktop browser with emulated widths, a local network and synthetic data. No physical phones, Instagram WebView, real courier, payment or host.
- Lab readings are single observations, not field Core Web Vitals.
- Visual approval used the authorised Edition II images and fonts, which stay private, so the shareable packet has hashes, not pictures.
- AUD-01 stays a separate gate. Unknown stock is not zero.
- The external gates are unchanged: portable lab, qualified host and infrastructure, physical devices and media, owner facts (catalogue, stock, cutover), and legal, rights, payment and activation.
