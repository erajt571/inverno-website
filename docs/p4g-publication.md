# Edition II publication

The catalogue remains authoritative for products, stable slugs, variant combinations, prices and availability. Website edits point to product IDs. A collection has its own permanent key under /edits, so a name change cannot collide with a product, a legacy collection slug or an offer scope. Remove a live reference and publish before archiving its product. A known zero is valid.

Save creates a private revision. Review checks the currently published pieces, combinations, verified stock records, approved sources and all required bytes. The confirmation binds that revision, owner epoch, product editions and delivery policy version. Publish repeats validation under locks before moving the single published pointer. If another editor, catalogue change or delivery change intervenes, review again. Restore copies eligible content to a new private revision. It never resets counts or transactions. Product restore also requires rechecking facts before publication.

Page copy is plain text. Check both languages, customer commitments, permissions and any required disclosures against the active terms before publishing. Neither page text nor a restored edition writes checkout terms, prices, promotions, account settings or activation flags.

## Private media

Back up SQL and the private catalogue object store together. Keep originals and all referenced derivatives, including earlier edits. The offline media audit verifies retained objects before considering unreferenced objects over seven days old for quarantine. Restore verified bytes from backup when integrity checks fail. Never expose the store as a static web root.

Films use the same local content-addressed storage. A confirmed upload queues a private MP4 or QuickTime source up to 32 MiB, with 40 distinct originals per installation. A qualified isolated worker needs patched FFmpeg and FFprobe with MOV, AVC, HEVC and libx264 support, bounded CPU, memory and temporary disk, no network access to outside services and access to the same database, keys and private store. Keep FILM_WORKER off on the web host. On a qualified worker, the Laravel minute scheduler with FILM_WORKER enabled invokes `php artisan catalogue:film` once per tick. An interrupted job becomes eligible again after ten minutes. Only the current attempt can finish. No worker is enabled here.

The worker accepts a 1–20 second video with both dimensions at least 320, at most 4096 and at most 9 MP. It creates a centred portrait crop for the motion panel, three silent H.264 fast-start clips at 480, 720 and 1080 widths, each under 8 MiB. Inspect the actual crop and poster before confirming. Only a ready, selected derivative can be served publicly. A failed attempt can be retried, or use a supported replacement. A queued film may be waiting for a qualified worker. Use a still and poster without motion if needed.

Synthetic codec verification is available via `TEST_FILM_WORKER=1 vendor/bin/phpunit tests/PublicationTest.php` on an isolated test worker. The pinned web suite exercises quarantine and failure with no codec dependency. Host budgets, backup restoration, real-media permissions, actual phone formats, seamless loop quality, range delivery and physical Safari and Instagram behaviour still require qualification before launch.
