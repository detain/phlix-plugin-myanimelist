# Ticket-ID legend

One-line index of the internal ticket IDs (`PG-###`, `MAL-##`, `item-5c3`)
cited across this repo's prose — package code (`src/`), tests (`tests/`),
GitHub workflow files (`.github/workflows/`), and helper scripts
(`scripts/`). The IDs name the review/plan items that drove each behavior;
the code comments remain the operative documentation. A per-file pointer
lives in `MyanimelistMetadataProvider`'s class docblock.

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
| MAL-01 | Same-repo fork isolation of the Codacy coverage upload — fail-closed enable switch plus the same-repo predicate (cited in `tests/Unit/SecurityAuditCheckTest.php` and `.github/workflows/test.yml`). |
| MAL-02 | Rate-limiter yield-safety: callers interleaving across the wait yield each reserve a distinct slot — no shared-slot burst (cited jointly with MAL-08 in one `enforceRateLimit` test docblock). |
| MAL-03 | Least-privilege top-level `permissions: contents: read` pins in `.github/workflows/test.yml` and `dispatch.yml`. |
| MAL-04 | Checkout-action pin ticket: `actions/checkout` is pinned in workflows to an estate-canonical full SHA rather than a mutable tag; the current pin is v7.0.1 `3d3c42e5aac5ba805825da76410c181273ba90b1` (the earlier v6.1.0 pin `d23441a4…` was rotated away by dc91e02). |
| MAL-06 | TLS-posture resolve-once boundary: `use_ssl_verification` is resolved once in the constructor into the typed `verifyTls` property, so the provider carries the posture before any client is built (tested with MAL-13's fail-safe direction). |
| MAL-08 | Rate-limiter wake-truth: a newer back-off deadline survives the first caller's wake, and a throwing sleep is contained (cited jointly with MAL-02 in one `enforceRateLimit` test docblock). |
| MAL-09 | Loss-of-peer-authentication wording for `use_ssl_verification=false` — the channel stays TLS-encrypted; verification is what is dropped. |
| MAL-11 | Re-enable self-healing: `onEnable()` reopens the latch and `onDisable()` drops `$httpClient`, so a reused same instance cannot inherit stale state. |
| MAL-13 | Fail-safe coercion direction for TLS verification: only boolean `false` disables it; ambiguous values resolve to verified. |
| MAL-15 | Body-cap warnings keep three distinct phrasings (declared Content-Length vs stream size vs bytes read) and render sizes as human-readable `N,NNN,NNN-byte (M MiB)` rather than raw digit runs. |
| MAL-18 | `scripts/add-copyright-headers.py` splits camelCase per path segment before capitalising generated file titles. |
| item-5c3 | The `plan_plugins` boot-I/O landmine (the 2026-07-18 production revert in the sibling plugin line): `onEnable()` must do zero network I/O and never block every resident worker at boot. |
