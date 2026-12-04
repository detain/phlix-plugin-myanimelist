# Ticket-ID legend

One-line index of the internal ticket IDs cited in this plugin's prose
(`PG-###`, `MAL-##`, `item-5c3`). The IDs name the review/plan items that
drove each behavior; the code comments remain the operative documentation.

| ID | Topic |
|----|-------|
| PG-057 | Legacy `lookup()` / `extractAnimeName()` deprecation track — the host no longer calls this path; removal planned for v0.4.0. |
| PG-058 | Parse-boundary key trust: every array key is set by `parseAnimeResponse()`, so post-condition coalescing is refused (the preg strips the string by construction). |
| PG-059 | `media_type` normalization is documented pass-through-lowercase prose, not a no-op match table. |
| PG-060 | Strict RFC 7231 `Retry-After` HTTP-date parsing — the `createFromFormat` weekday-shift contradiction is rejected via a canonical round-trip comparison. |
| PG-171 | Lifecycle latch: the server-side `MetadataManager` has no provider-removal API, so `onDisable()` closes an inert latch over the orphaned adapter instead of un-registering it. |
| PG-172 | Symmetric title-matching bands — query-inside-title and title-inside-query score alike; the word-form `Episode NN` strip is constructed there. |
| PG-173 | Honest scope of `MAX_RESPONSE_BYTES`: the cap bounds decode cost and cache residency, not the vendored client's network-level buffering; the `use_ssl_verification=false` escape hatch is tabled here as reviewed-accepted. |
| PG-174 | Strict JSON-object validation — a decoded top-level list is never cacheable (failure path). |
| PG-175 | Two-seam registration model (era-bridging): the duck-typed legacy `MetadataManager` map and the interface-path `SourceRegistry` auto-registration are both live on purpose. |
| PG-176 | Out-of-range episode durations saturate to unknown/null instead of throwing a `strict_types` TypeError. |
| PG-177 | `httpGetJson()` is protected seam-by-design: the class's only protected method, a load-bearing test-override surface; the class is deliberately not final. |
| PG-178 | Visible `*ForTest` seams (`setClockForTest` / `setTimerSleepForTest` / `setWaitTickForTest`) replacing silent-breakage `ReflectionProperty` injection. |
| PG-179 | `client_id` header-injection guard — printable ASCII only, anchored with `\z` (not `$`) so a trailing-LF value cannot bypass the CRLF check. |
| MAL-01 | Same-repo fork isolation of the Codacy coverage upload — fail-closed enable switch (cited in `tests/Unit/SecurityAuditCheckTest.php`). |
| MAL-03 | Least-privilege top-level `permissions: contents: read` pins in `.github/workflows/test.yml` and `dispatch.yml`. |
| MAL-04 | `actions/checkout@v6` pinned to the estate-canonical full SHA `d23441a48e516b6c34aea4fa41551a30e30af803` (v6.1.0). |
| MAL-09 | Loss-of-peer-authentication wording for `use_ssl_verification=false` — the channel stays TLS-encrypted; verification is what is dropped. |
| MAL-11 | Re-enable self-healing: `onEnable()` reopens the latch and `onDisable()` drops `$httpClient`, so a reused same instance cannot inherit stale state. |
| MAL-13 | Fail-safe coercion direction for TLS verification: only boolean `false` disables it; ambiguous values resolve to verified. |
| item-5c3 | The `plan_plugins` boot-I/O landmine (the 2026-07-18 production revert in the sibling plugin line): `onEnable()` must do zero network I/O and never block every resident worker at boot. |
