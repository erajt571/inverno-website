# P5A review notes

Scope: planning "2026-12-16 — P5 comprehensive preparation" (A1–A3), approved in "2026-12-16 — P5A explicitly approved". Portable synthetic qualification only. P5B, host and device qualification, production activation and launch stay gated. No commercial rule, price, promotion, financial engine, media right or creative direction changed.

## Checkpoint A1 — security and operational safeguards

| Requirement | Implementation | Evidence (`tests/OperationsSafetyTest.php` unless named) |
|---|---|---|
| C06 pre-session throttle and rejected cookieless growth | Existing `StudioEntry` and `GuestRequest` limits kept; first refusal per window counted | `test_shared_address_visitors_succeed_and_cookieless_rejections_stay_bounded`; existing `SecurityConfigTest::test_cookieless_limit_is_shared_before_session_allocation` |
| C06 bounded anonymous cleanup | `ops:prune` dry run and bounded apply, scheduled every 15 minutes without overlap | `test_cleanup_removes_only_expired_transient_rows_in_bounded_batches`, `test_cleanup_rechecks_expiry_under_a_concurrent_renewal` (real second process blocked on a row lock) |
| Explicit trusted proxies, spoofing resistance | `App\Http\Proxies` replaces the framework middleware; exact allowlist, FOR and PROTO only, boot fails closed | `test_unsafe_proxy_configuration_fails_closed` (9 cases), `test_forwarded_headers_are_ignored_without_an_exact_trusted_proxy`, `test_exact_trusted_proxy_resolves_the_client_but_never_host_or_prefix` |
| Shared-address legitimate use | Unchanged per-address and per-proof budgets | 30 visitors behind one address all served (503 paused, never 429) |
| C07 privacy-minimized diagnostics | `SafeLog` keeps an exception class or an exact allowlisted code; hourly `security_tallies` without request detail, 90-day retention | `test_logs_keep_only_allowlisted_codes`, status test, existing `BoundaryTest::test_logs_drop_messages_context_and_extra` |
| Truthful health | `/health` 503 when the database fails; `ops:status` with heartbeats from the DB clock, clock-skew check, missing evidence never normal; owner line only when monitoring is enabled or refused sign-ins reach 10 | `test_status_is_truthful_and_private_and_the_owner_line_stays_plain`, `test_health_reports_an_unavailable_database_without_detail` |
| Outbox lifecycle | Migration 028 triggers: no delete, identity immutable, processed mark one-way; no consumer, nothing marked delivered | `test_outbox_entries_are_append_only_with_a_one_way_processed_mark` |
| C09 private cache, film withdrawal, Range refusal | Unchanged; the proxy middleware does not alter `Surface` | Existing `BoundaryTest`, `PublicationTest` (Range 206 while approved, 404 after withdrawal) |
| C10 owner write authorization | Unchanged | Existing `AccessTest`, `ConcurrencyTest` |
| New non-owner writers | Cleanup deletes and heartbeat/tally upserts only; no business table. Each cleanup DELETE is bounded, retried and predicate-checked under lock; heartbeats refuse to run inside an open transaction | Concurrency test above; heartbeat transaction guard |
| Disabled capabilities | No notification transport, analytics, push or SMS added | — |

Limitations: real proxy chains, CGNAT budgets and upstream log redaction need host evidence. `/health` checks only the database.

## Checkpoint A2 — identity, keys and recovery

| Requirement | Implementation | Evidence (`tests/KeyLifecycleTest.php`, group `p5-identity`, runs before the main group) |
|---|---|---|
| R6 versioned, independently held index key | Migration 029: `lookup_generations` (forward-only triggers), `lookup_digests` (phone and name purposes), `order_duplicates`; `LOOKUP_KEYS` with a stored key check | `test_lookup_generations_build_resumably_activate_only_when_complete_and_fail_closed` |
| Reconcile every writer and reader | `Snapshot::append` (website, manual, confirmed and every edit) projects into building and active generations under a shared state lock; `PendingOrders` creation flag, Studio duplicate signal and Studio search read the active generation | Same test, plus the whole main group runs with generation 2 active |
| Verified, bounded, resumable reindex | Dry run decrypts and validates every sealed contact against its legacy digest; bounded batches with a stored cursor; activation proves completeness and waits for open writes | Populated history from the upgrade groups; wrong lookup key, wrong encryption key, interrupted build, incomplete activation, resume, writer during building, activation blocked by a real second process until an open write commits |
| Fail closed, no history rewrite | Missing or wrong active key pauses search with 503; `CHECKSUM TABLE` of revisions, names, lines, seals and guest credentials plus order digests and creation flags identical before and after | Same test |
| APP_KEY and integrity separation | `INTEGRITY_KEY` keys every stored digest; `APP_PREVIOUS_KEYS` decrypt-only; boot refuses rotation without the pin and any key reused across domains | `test_app_key_rotation_keeps_sealed_records_readable_and_stored_digests_stable` |
| Guest copy rotation | `GUEST_COPY_PREVIOUS_KEYS` decrypt-only; `guest:reseal` (header then credential locks) moves copies without changing verifier, epoch or link; unreadable copies are reported, never dropped | `test_guest_copy_rotation_reseals_without_changing_links_or_verifiers` |
| Restore epoch custody | `ops_state.guest_epoch_floor` only rises (trigger); a lower `GUEST_RESTORE_EPOCH` pauses guest access | Exercised with the restore in A3 |
| Emergency lock and supervised recovery | `owner:access lock [--keep]` and `recover` with confirmation; recovery reuses the bounded first-enrolment grant for the existing owner only while no passkey exists | `test_emergency_lock_revokes_sessions_and_optionally_every_other_passkey`, `test_supervised_recovery_after_both_devices_are_lost_issues_one_bounded_enrolment` |
| Legal 90-day access proposal | Unchanged and gated; no active or unresolved link expires | — |

Limitations: key custody, the secret store and the identity proof used by the custodian are procedural and need host and owner qualification. Migration 012's historical name backfill still uses the key in force when it ran; it touches only databases upgraded from before 012.

## Checkpoint A3 — encrypted backup, isolated restore and resilience

| Requirement | Implementation | Evidence (`tests/BackupRestoreTest.php`, group `p5-recovery`, runs last over the whole populated suite history) |
|---|---|---|
| Consistent snapshot incl. schema and triggers, media, manifest, release metadata | `Backup`: one `START TRANSACTION WITH CONSISTENT SNAPSHOT`; `SHOW CREATE TABLE/TRIGGER`; media objects under the store lock; manifest with counts, hashes, migrations and `APP_RELEASE` | `test_backup_and_timed_isolated_restore_preserve_history_and_fence_every_epoch` |
| Independent encryption and authentication, offline key custody | Per-backup secretstream key sealed to an offline X25519 key; Ed25519-signed manifest; server holds no decryption key (Status critical if it does) | No plaintext contact, phone, reference or note in any backup file |
| Atomic completion, no delete until verified | `.partial-` folder, read-back hash check, single rename; retention only on verified records and only with `BACKUP_RETENTION=true` | Lease-loss and disk cases leave no folder; retention lists candidates and deletes nothing |
| Wrong key, corrupt, truncated, missing, partial DDL, interrupted | Two-pass restore: authenticate every byte, then load; target must be separate and empty; paused from the first table | Wrong box key, wrong verify key, flipped byte, edited manifest, missing part, truncated stream with a re-signed manifest, live target, live media folder, non-empty target, interruption after `orders` |
| Invariants after restore | Tables first, rows, triggers last; counts re-checked | `CHECKSUM TABLE` identical for every historical table (orders, revisions, lines, seals, stock, reservations, promotion allocations, payments, refunds, corrections, REDX, publication rights, media, lookup projections, operations), identical triggers, media digests, Studio search and `RedxBook` on the copy |
| Fencing and controlled resume | Sessions, cache, locks and heartbeats cleared; owner epoch raised; grant cancelled; guest floor raised; paused until `ops:resume` | Writes 503, stale guest epoch 503, Status critical, `ops:resume` confirmation |
| Post-snapshot reconciliation without duplicates | Operation idempotency plus guest fencing | Replay of a restored order: 403 and no new order; lost order entered once, replay idempotent |
| Missed cron, lease failure, overlap, disk/quota, clock | Heartbeat thresholds 8 h / 24 h; six-hour lease; free-space floor; backward-clock refusal | `test_overlap_lease_loss_clock_disk_missed_schedule_and_retention_fail_safe` |
| Synthetic RPO/RTO | Six-hourly schedule (6 h aim, not a guaranteed RPO; alerts at 8 h and 24 h); timed restore | `storage/logs/p5a-drill.json`, printed at the end of `dev/test.sh` |
| Staging, least privilege, no automatic deployment | Runbook sections 12–13 | — |

Limitations: synthetic data and a single local MariaDB only. Real host disks, cron, NTP, shared-hosting limits, off-host copy, custodian key storage, legal retention and an actual timed restore on the chosen host need P5B qualification.

## Corrective checkpoint — independent review findings H1–H3

Scope: planning "2026-12-17 — P5B scope explicitly approved; P5A targeted corrective gate (independent review)". Each finding was reproduced on head 6dc811b before the change. The 128 MiB PHP limit, existing asset limits and accepted negative controls are unchanged. Two accepted test lines changed meaning-preservingly: the synthetic lookup key count (now three versions, so a third generation can be created) and the edited-manifest variant (format 2 to 3).

| Finding | Reproduced on 6dc811b | Cause | Correction | Evidence |
|---|---|---|---|---|
| H1 film bytes | Backup of two uploaded films (one ready with three derivatives): 5 objects referenced, 0 in the manifest | Inventory read `media_files` only | `Backup::inventory` covers photo files, every film original in any state and ready derivatives, with one length per digest; the restore requires the restored rows to reference exactly the restored objects | Independent SQL-computed retained set equals the manifest and the restored folder; queued, failed, ready and withdrawn films; rights rows and decisions identical; nothing published |
| H1 full-size object | One 32 MiB object pushed as one message exhausted the 128 MiB limit, and `Archive::read` caps one frame at 32 MiB | Object = digest + whole body in one sealed message | Format 2: header then 1 MiB chunks, hashed while streamed; restore writes a temporary file and publishes it only once verified | Exact `Film::MAX` upload through `/films`, backup, restore and byte-identical file; peak memory in `p5a-drill.json`; flipped and cut media streams refused |
| H1 missing or damaged media | Guard implemented but untested | — | Unchanged guard, now hashed while streamed | Missing film original and same-size damaged photo each refuse `media`, leave no folder and record the code |
| H1 trigger grants | MariaDB 11.4 without TRIGGER lists trigger names with empty bodies and refuses `SHOW CREATE TRIGGER` (1227), so the old backup failed with a generic `error` | No grant preflight | Preflight requires TRIGGER on the schema or globally, granted directly, and refuses `grants` | Synthetic `fixture_notrigger` user (compose init) refuses `grants`; runbook section 9 states the backup grants |
| H2 guest epoch | Two restores of one snapshot both gave floor 2; a pre-snapshot link issued under a configured epoch 3 redeemed on the copy | Floor derived as snapshot floor + 1; configured epochs above the floor stayed valid | `ops:restore --guest-epoch` from the custodian record, refused unless above every snapshot epoch (floor and credentials) and the host's configured epoch; floor set to it | Missing, equal and reused epochs refused before any write; stale lower, reused and older epochs give 503; recorded and higher epochs reject old links, status cookies and receipts (403); new orders carry the new epoch |
| H2 passkeys | A passkey revoked after the snapshot signed in to the restored copy | Restore copied passkeys; epoch rise only ends sessions | Fence removes every passkey in the copy; re-enrolment via `owner:access recover` | Revoked device refused on the copy; supervised re-enrolment then sign-in |
| H2 resume | `ops:resume` only asked | — | Machine checks: epoch equals the record, a post-restore passkey with no outstanding grant, every retained object intact in the media root | Each refusal exercised in order, then confirmed resume |
| H3 lookup generations | A writer whose view predated `create` projected nothing into the new generation | Plain generation read after the shared state lock returned the older REPEATABLE READ view | Writable and active generations kept on the share-locked `lookup_state` row (migration 000031), written by `create`/`activate` under their exclusive lock; no new row locks, so no inversion with `build`, which now locks its order headers before its first plain read | Website, Studio edit and Studio confirmed writers with stale views across create and activate maintain generation 3 and see its duplicates; missing key gives 503 with no fallback; the same test fails on the original lookup code |
| Pause gates | `Checkout::open` and the film worker paused branches untested | — | Unchanged | Synthetic open checkout closes when paused; `catalogue:film` with `FILM_WORKER` on claims nothing while paused and claims when resumed |
| Runbook metadata | Section 9 listed host names, epoch, key versions, flags and versions as manifest metadata | Not recorded | Text now lists the actual manifest fields | — |

Remaining: the backup grant model, timed restore and custodian epoch record still need qualification on the chosen host.
