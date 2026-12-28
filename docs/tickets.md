# Ticket-ID legend

One-line index of the internal ticket IDs cited across this repo's prose —
package code (`src/`), tests (`tests/`), GitHub workflow files
(`.github/workflows/`), helper scripts (`scripts/`), `README.md` and
`CHANGELOG.md`. The IDs name the review/plan items that drove each behavior;
the code comments remain the operative documentation. A per-file pointer
lives in `MyanimelistMetadataProvider`'s class docblock.

## Namespaces

Three families track this plugin's review lineage, and a bare number does not
say which family it belongs to:

| Family | What it names | Cited in |
|--------|---------------|----------|
| `PG-###`, `MAL-##`, `item-5c3` | estate / server-side review items | `src/`, `tests/`, `.github/workflows/`, `scripts/` |
| `S-myanimelist-NN` | plan-step ordinals, as they landed in commit subjects | `src/`, `tests/`, `CHANGELOG.md` |
| `phlix-myanimelist-NNN` | finding IDs of the review generation that drove the step | `src/`, `tests/`, `README.md`, `CHANGELOG.md` |

`S-myanimelist-NN` and `phlix-myanimelist-NNN` are two ledgers, not two
spellings of one number: the ordinal that labels a landed step is not the
finding that motivated it, and later review generations have reused bare
ordinals for different items. A number match against another ledger is
therefore not evidence of identity — every row below states what the ID means
**as it is cited in this repo's prose**. One drift of this kind is already on
record here: `CHANGELOG.md` called be72f81 "the S-myanimelist-22 refactor"
while that commit's subject reads `[S-myanimelist-23]` (corrected forward in a
dated erratum beside the entry).

A fourth, shorter form appears where a *step* rather than a finding is meant:
`S-mal-NNN`, the current board's step id for this repo (e.g. `S-mal-017` at
`tests/Unit/MyanimelistHostContractPinsTest.php:20`). It is not indexed here;
its ledger is the review queue, not this checkout.

## `PG-###` / `MAL-##` / `item-5c3` — estate and server review items

| ID | Topic |
|----|-------|
| PG-057 | Legacy `lookup()` / `extractAnimeName()` deprecation track — the host no longer calls this path; removal planned for v0.4.0. |
| PG-058 | Parse-boundary key trust: every array key is set by `parseAnimeResponse()`, so post-condition coalescing is refused (the preg strips the string by construction). |
| PG-059 | `media_type` normalization is documented pass-through-lowercase prose, not a no-op match table. |
| PG-060 | Strict RFC 7231 `Retry-After` HTTP-date parsing — the `createFromFormat` weekday-shift contradiction is rejected via a canonical round-trip comparison. |
| PG-171 | Lifecycle latch: the server-side `MetadataManager` has no provider-removal API, so `onDisable()` closes an inert latch over the orphaned adapter instead of un-registering it. |
| PG-172 | Symmetric title-matching bands — query-inside-title and title-inside-query score alike; the word-form `Episode NN` strip is constructed there. |
| PG-173 | Honest scope of `MAX_RESPONSE_BYTES`: the cap bounds decode cost and cache residency, not the vendored client's network-level buffering; the `use_ssl_verification=false` escape hatch is tabled here as reviewed-accepted — with its accepted use stated honestly (a broken system CA store, NOT a self-hosted proxy: no proxy is wired on this path, per the phlix-myanimelist-014 retraction) and the `ca_bundle` middle rung (phlix-myanimelist-013) as the proper repair, which pins a PEM trust anchor with verification kept ON. |
| PG-174 | Strict JSON-object validation — a decoded top-level list is never cacheable (failure path). |
| PG-175 | Two-seam registration model (era-bridging): the duck-typed legacy `MetadataManager` map and the interface-path `SourceRegistry` auto-registration are both live on purpose. |
| PG-176 | Out-of-range episode durations saturate to unknown/null instead of throwing a `strict_types` TypeError. |
| PG-177 | Protected override seam-by-design on the provider: `MyanimelistMetadataProvider::httpGetJson()` is one of exactly two protected methods on the provider (with `scoreSearchResults()`), a load-bearing test-override surface; the provider is deliberately not final, while the decomposed collaborators (`MyanimelistTransport`, `MyanimelistScorer`) are final with public methods. |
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

## `S-myanimelist-NN` — plan-step ordinals

The ordinal a step carried when it landed, as it reads in that step's commit
subject. `git log --grep='S-myanimelist-NN'` resolves each row to its carrier
commit(s).

| ID | Topic |
|----|-------|
| S-myanimelist-01 | Enable-time lifecycle batch: host PSR-3 logger wired at `onEnable()`, registration last-mile throw contained, pooled client dropped on disable (findings phlix-myanimelist-003/-019/-027; group header in `tests/Unit/MyanimelistMetadataProviderTest.php`). |
| S-myanimelist-03 | Monotonic clock (`hrtime`) base for all measured intervals + timing-test hardening (`84f2318`; with phlix-myanimelist-033: the HTTP-date `Retry-After` leg bridges epoch-to-epoch before joining the monotonic base). |
| S-myanimelist-04 | Bound cache residency, tombstone 404s, evict by usage (`22eec5f`; findings phlix-myanimelist-004/-023/-024; group header in `tests/Unit/MyanimelistMetadataProviderTest.php`). |
| S-myanimelist-06 | `getDetails()` emits resolved keys only — absent, never present-null (`d4c17ef`); the shape law the adapter's id-only stub row obeys. |
| S-myanimelist-08 | Pin the 503 `Retry-After` back-off end-to-end + the six-arm coverage ledger (`2f5db53`; findings phlix-myanimelist-009/-035). |
| S-myanimelist-09 | 2026-12-02 guard-test closes: Codacy upload-gate pin + `test_snake_case` rename + rules-doc sync in `SecurityAuditCheckTest` (`578a61b`; findings phlix-myanimelist-010/-031/-036). |
| S-myanimelist-11 | Page-walk title search to the 100×3-page budget and expose the ranked `candidates` seam (`3175cc1`, carrier merged via `30c3e09`; finding phlix-myanimelist-012). |
| S-myanimelist-15 | HTTPS-only scheme allowlist on mapper image URLs (`9d5facb`; finding phlix-myanimelist-022). |
| S-myanimelist-19 | Host-contract stub drift tripwire (`8e93cfe`; findings phlix-myanimelist-034/-051). |
| S-myanimelist-20 | Provider docblock prose truth + this ticket-ID legend (`cf6eb5a`, fix1 `b72a96c`; findings phlix-myanimelist-026/-037/-039/-043/-044/-045). |
| S-myanimelist-22 | Reconcile then restore the consulted-vs-answered rule prose in the `sourceName()`/`supportedMediaTypes()` docblocks (`dcd0a4a`, r1 `134be68`, restore after the S-23 decomposition reverted it `9be9981`; finding phlix-myanimelist-013). |
| S-myanimelist-23 | Decompose the provider monolith into transport/scorer/mapper collaborators (`be72f81`; finding phlix-myanimelist-049). |

## `phlix-myanimelist-NNN` — review findings

Finding IDs of the review generation(s) that drove the steps above, as cited
in `src/`, `tests/`, `README.md` and `CHANGELOG.md` prose. Topics state what
each ID means **at its citation sites in this repo**; later review
generations have reused some bare ordinals for different items, and those
ledgers are not cross-referenced here.

| ID | Topic |
|----|-------|
| phlix-myanimelist-001 | Coroutine-regime gate: credential-dispensing waits refuse (fail-fast) unless the hook-able regime is detected; regime re-measured on (re-)enable. |
| phlix-myanimelist-003 | Wire the host PSR-3 logger at enable: `onEnable()` resolves `LoggerInterface` and calls `setLogger()` so the warning paths reach the log. |
| phlix-myanimelist-004 | Cache TTL bounds freshness, not residency: entry count + retained decoded size are what get capped (the raw-body cap alone cannot keep one 2xx from pinning memory). |
| phlix-myanimelist-005 | Single-flight coalescing: concurrent lookups of one cold URL share a single request (flight registered synchronously before the first yield; belt re-check after the limiter sleep). |
| phlix-myanimelist-006 | Shape law: resolved keys only — a value the provider could not resolve is ABSENT, never present-null and never a placeholder. |
| phlix-myanimelist-007 | Test-probe law: a fixture request that matches no probe key throws — it must never ride the transport down to a silent-null result vacuously. |
| phlix-myanimelist-008 | Zero-request conviction for id-guard bypass arms: a recording fake makes a bypassed guard surface as a counted HTTP request, not an empty result. |
| phlix-myanimelist-009 | A 503 must record its `Retry-After` back-off end-to-end (and non-finite values fall back to the default interval, never `Timer::sleep(INF)`). |
| phlix-myanimelist-010 | Codacy upload-gate pin: the phpunit job's upload step keeps its fail-closed enable switch + same-repo predicate, and no `continue-on-error` anywhere in the job. |
| phlix-myanimelist-011 | Best-match floor in the scorer: only a confident title match survives (score, length and door halves). |
| phlix-myanimelist-012 | Search window + paging: request MAL's 100-entry window, walk same-host `paging.next` within the page budget, and expose the ranked `candidates` option while default callers keep the zero-or-one shape. |
| phlix-myanimelist-013 | Docs-only: the consulted-vs-answered rule prose in the `sourceName()`/`supportedMediaTypes()` docblocks (what S-myanimelist-22 restored). |
| phlix-myanimelist-013 | Current-generation TLS middle rung (landed as S-mal-011): the optional `ca_bundle` setting injects `cafile` and keeps `verify_peer`/`verify_peer_name` ON — a pinned trust anchor overrides the raw verify-off toggle, so a private-CA deployment never trades peer authentication away. **Not** the older -013 docs-only row above — the bare ordinal collides across generations, which is why this row spells out the generation. |
| phlix-myanimelist-014 | Current-generation warning truth (landed as S-mal-011): the verify-off warning no longer advises the nonexistent self-hosted-proxy deployment (nothing on this path wires a proxy) — it states the real accepted use, a broken system CA store, until/unless `ca_bundle` repairs it. |
| phlix-myanimelist-016 | Current-generation rate-limiter wake re-check (landed as S-mal-013): a caller waking into a strictly newer recorded `Retry-After` re-anchors its slot and re-parks against it — bounded by `RATE_LIMIT_MAX_PARK_ROUNDS` and the park budget — instead of issuing one request into a window the server just re-opened. The older generation has no -016 row: this ordinal is cited only by S-mal-013's limiter prose, so the generation is spelled out here. |
| phlix-myanimelist-017 | Id width cap: a 30-digit run is refused, not cast to `PHP_INT_MAX` and fetched anyway. |
| phlix-myanimelist-017 | Current-generation inline-park envelope cap (landed as S-mal-013): the leader leg's rate-limit park is capped to the request's own deadline envelope (`RATE_LIMIT_MAX_INLINE_PARK_SEC`) and a recorded window past it answers null, logged 'deferred by back-off' — one 429 no longer stalls every distinct miss for the full `Retry-After`. **Not** the older "Id width cap" -017 row above — the bare ordinal collides across generations, which is why this row spells out the generation. |
| phlix-myanimelist-018 | Id laundering gate: `is_numeric` admitted INF/saturating/negative junk onto the canonical-id path; the digit check is anchored instead. |
| phlix-myanimelist-019 | Registration last mile: a throw from `$container->get()`/`registerProvider()` is logged as a scrubbed warning and swallowed — plugin boot stays alive in every resident worker. |
| phlix-myanimelist-022 | HTTPS-only scheme allowlist on mapper image URLs; the same posture binds the scorer's `paging.next` follow (no client-id leak to another origin). |
| phlix-myanimelist-023 | 404 tombstones: one 404 parks a short negative cache answering absence at zero cost; ONLY 404 parks (429/503 never do), and tombstones die with the positive cache. |
| phlix-myanimelist-023 | Current-generation fail-safe sleep (landed as S-mal-013): consecutive `timerSleep` throws are counted and the third REFUSES the lookup — the limiter degrades to refusal rather than fail-open issuing unpaced — and it self-heals on any park that actually runs. **Not** the older "404 tombstones" -023 row above — the bare ordinal collides across generations, which is why this row spells out the generation. |
| phlix-myanimelist-024 | LRU touch on read: a cache hit re-inserts its entry, so eviction order tracks USE, not insertion. |
| phlix-myanimelist-025 | Native coroutine await on the hook-able regime: zero poll ticks consumed; two wait topologies selected per call, with a belt if the probes mislead. |
| phlix-myanimelist-026 | Rate-limit prose must state the aggregate honestly: the limiter is process-local, so an N-worker pool presents roughly N/s against MAL (~14 workers at estate defaults). |
| phlix-myanimelist-027 | Drop the pooled HTTP client on disable: `onDisable()` nulls `$httpClient` so a re-enable rebuilds a fresh transport. |
| phlix-myanimelist-029 | Details-blip stub carries the resolved `id` ONLY — never the user's search query as display title. |
| phlix-myanimelist-030 | Hard decimal-digit cap constant for accepted MAL ids. |
| phlix-myanimelist-031 | `test_snake_case` method rename in the guard suite (mechanical, zero assertions moved). |
| phlix-myanimelist-032 | `DETAIL_FIELDS` — the load-bearing host-contract vocabulary — gets its test pins (`tests/Unit/MyanimelistHostContractPinsTest.php`). |
| phlix-myanimelist-033 | Monotonic-base deadline math survives clock steps (the HTTP-date `Retry-After` branch measures epoch-to-epoch before bridging). |
| phlix-myanimelist-034 | Host-contract stub drift tripwire: the stub-vs-server signature comparison that keeps the test stub honest (coordinate pinned; drift on either side reddens). |
| phlix-myanimelist-035 | Coverage arm ledger: the six uncovered arms exercised by named tests (no `@codeCoverageIgnore` needed). |
| phlix-myanimelist-036 | `.claude/rules/testing.md` coverage-upload claim corrected to mirror README and workflow (gated, fail-closed, same-repo only). |
| phlix-myanimelist-037 | Protocol note must show the fields param `buildSearchUrl()` really sends and the 3-page `SEARCH_MAX_PAGES` budget. |
| phlix-myanimelist-039 | `onEnable()` docblock reflects boot-time activation reality (server `73b51cdb` merged, no released tag carries it) instead of stale future tense. |
| phlix-myanimelist-041 | Manifest floor vs. consult capability (landed as S-mal-028): `phlix_min_server_version: "1.2.0"` covers install/configure/enable mechanics only; the owner decision to keep the floor and rely on the README disclosure is recorded under *Owner decisions* below. |
| phlix-myanimelist-043 | Every bare `CLAUDE.md` citation qualified to `phlix-server/CLAUDE.md` (with -044: both findings drove the one qualification pass). |
| phlix-myanimelist-044 | Second member of the bare-`CLAUDE.md`-citation pair qualified to `phlix-server/CLAUDE.md` (with -043). |
| phlix-myanimelist-045 | Create this ticket-ID legend (`docs/tickets.md`). |
| phlix-myanimelist-049 | Decompose the provider into `MyanimelistTransport`/`MyanimelistScorer`/`MyanimelistMapper`, keeping the public surface and every reflection-pinned seam as a delegating contract (landed as S-myanimelist-23). |
| phlix-myanimelist-050 | Single-flight covers the adapter's TWO-HOP path: `search()` = `findIdByTitle` then details, coalesced between the cold-cache check and the response. |
| phlix-myanimelist-051 | The stub's promised "byte-for-byte in sync" with the host interface is enforced, not prose-only (with -034). |
| phlix-myanimelist-065 | The three ID families conflate and this legend indexed only one of them: cross-index all of them, and correct the CHANGELOG's mislabeled decomposition ticket by append-only erratum (landed as S-mal-027). |

## Owner decisions — ruled posture on record

The rows below are owner rulings on open decisions: the alternatives weighed,
what was chosen, and why. They bind no code — they record that the question
was asked and answered, so a future reader does not re-open it as an oversight.

| Item | Decision and its basis |
|------|------------------------|
| myanimelist-041 — `phlix_min_server_version` floor vs. capability handshake (landed as S-mal-028; owner ruling 2026-12-28, board `go` per owner n22 bulk decision). | The manifest floor `1.2.0` (`plugin.json:4`) admits tagged 1.2.0–1.2.3 hosts where enabling this plugin is pure theater: no error, no log, no metadata, because no code in those builds consults registered plugin sources. The consult-capability truth cannot be keyed to any self-reported version: `PluginSourceConsultation` landed on `phlix-server` master 2026-07-21 (`aa16e46f`), *after* the `v1.2.3` tag (2026-07-12, `c17bb9ec`) — and that tag itself still reports `Version::STRING = '1.2.2'`; the `1.2.3` self-report first appears 2026-08-05 (`27847f93`). So 2026-07-21→08-04 builds carrying the capability while reporting `1.2.2` are indistinguishable from the incapable tagged hosts. **Ruled:** README-only posture — the *Phlix server (capability)* section (`README.md`) is the disclosure of record ("built after the `v1.2.3` tag"), the floor stays `1.2.0` covering install/configure/enable mechanics, and no manifest number can honestly key the consult era. **Deferred:** the capability-handshake alternative (server exposes a `metadata_sources_v1` flag on settings/GET; the plugin gates `onEnable` on it) — rejected for now as a cross-repo `phlix-server` change; if it ever lands, that gate is what makes a below-capability host refuse enable loudly instead of depending on the operator reading this disclosure. |

## Accepted posture — known costs on record

The rows below are behavior the estate has decided to live with rather than
fix. Each states the mechanism precisely enough that a future reader can tell
"documented ceiling" from "unnoticed bug", and names the code site that
carries the prose.

| Item | Accepted posture and its mechanism |
|------|-----------------------------------|
| myanimelist-005 — pool-timer and socket residue across a disable/re-enable cycle (current review generation; landed as S-mal-006; cited in `MyanimelistTransport::dropState()`). **Not** the older `phlix-myanimelist-005` single-flight row above — the bare ordinals collide across generations, which is why this row spells the family out. | `dropState()` drops the plugin's reference to the pooled `Workerman\Http\Client`, and that is the whole of what it can do: `workerman/http-client` registers each pool's sweep as a **persistent 1-second timer bound to the pool instance** (`vendor/workerman/http-client/src/ConnectionPool.php:266`, `Timer::add(1, [$this, 'closeTimeoutConnection'])`) and ships **no close API** for it — the concession is already in this repo's CHANGELOG next to phlix-myanimelist-027 ("sockets still not actively closed"). The event loop's callable holds the pool, so the pool and the TLS sockets it still lists outlive the reference drop. The only release is the vendor's own: a sweep tick that begins with both its idle and in-use maps empty deletes its timer (`ConnectionPool.php:144-147`), and the maps empty only as the sweep's age tests retire sockets — idle past `keepalive_timeout` (vendor default 15 s; the plugin sets only `timeout`/`connect_timeout`/`context`, so it stays at default) or in-flight past `connect_timeout` / `timeout`. **Normal drain:** the last request lands, connections recycle to idle, the 15 s test closes them, the next tick clears the timer. **Residue:** a connection left in the in-use map in a status the sweep does not test (`INITIAL`, `ENDING`, `CLOSING`, `CLOSED` — only `CONNECTING` and `ESTABLISHED` arms exist) keeps the map non-empty forever, so that pool's 1 Hz sweep — and its unconditional `gc_collect_cycles()` — ticks for the life of the resident worker. Every disable → same-process re-enable can therefore add one more pool and one more sweep. Accepted because the re-enable path is the rare MAL-11 self-heal, the expected residue drains in ~15 s, and the vendor exposes no hook to build a bounded drain on; S-mal-005's generation seal makes the overlap correctness-safe, which is not the same as making it free. |
