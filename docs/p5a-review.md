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
