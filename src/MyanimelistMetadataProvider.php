<?php

/**
 * MyAnimeList metadata provider: resolves anime by title via the MAL API v2
 * search endpoint and maps detail responses onto the host metadata contract.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Workerman\Http\Client;
use Workerman\Http\Response;
use Workerman\Timer;

/**
 * MyAnimeList (MAL) metadata provider plugin for Phlix.
 *
 * Fetches anime metadata (titles, descriptions, episodes, ratings, images) from
 * the official MyAnimeList API v2 over HTTPS/JSON.
 * Internal ticket IDs cited in this file's prose (PG-###, MAL-##, item-5c3)
 * are indexed with one-line topics in `docs/tickets.md`.
 *
 * ## Features
 *
 * - MAL API v2 integration (search + details) over HTTP/JSON
 * - Client-ID authentication via the `X-MAL-CLIENT-ID` header
 * - Rate limiting — ~1 request/second PER RESIDENT WORKER, honoring MAL's
 *   implicit limit. The limiter state (`$lastRequestTimestamp`) and any
 *   recorded back-off deadline are process-local, so a pool of N resident
 *   workers presents roughly N requests/second aggregate against MAL (worker
 *   count is config-dependent; the estate-default server pool runs ~14
 *   workers, so roughly 14/s there) — not 1/s fleet-wide. `Retry-After`
 *   back-off from 429/503 is clamped to a finite
 *   cap so a resident worker can never be parked by an arbitrarily large
 *   header
 * - Coroutine-regime detection (phlix-myanimelist-001): the rate limiter and
 *   the async wait are only non-blocking under Swoole runtime hooks; the
 *   regime is probed ONCE per enable cycle and an unhooked worker is refused
 *   fail-fast — a single warning, every MAL lookup short-circuits to
 *   no-result instead of burning the request deadline or sleeping up to the
 *   back-off cap on the worker's own thread
 * - Native coroutine await (phlix-myanimelist-025): when the regime probe
 *   reports hooks active AND the calling context is a native coroutine,
 *   requestAndWait() hands the client no success/error callbacks and
 *   consumes its direct Response return — the vendor's own suspend/resume
 *   leg with zero poll ticks; every other topology keeps the callback+poll
 *   fallback the phlix-server/CLAUDE.md sanctions
 * - In-memory response caching — identical URLs are served from memory while
 *   fresh (1-hour TTL) and the cache is capped (512 entries, oldest evicted),
 *   so a resident worker's view of MAL cannot freeze at a stale snapshot
 * - Single-flight coalescing (phlix-myanimelist-005/-050): a URL that is
 *   already being fetched is never re-requested by a second concurrent
 *   lookup — joiners await the one flight and read its parked answer, so
 *   duplicate searches/details in the same worker cost one limiter slot and
 *   one round trip instead of each reserving its own
 * - NSFW default-deny: no `nsfw`/`nsfw_all` parameter is ever sent, so adult
 *   entries are excluded from search results and unresolvable via details;
 *   the details `rating` classification is surfaced as `adult_rating` for
 *   host-side gating
 * - Optional SSL verification toggle (`use_ssl_verification`) for self-hosted
 *   proxies — honored via the HTTP client's TLS stream context; when disabled
 *   a warning is logged on client build (never silently unverified)
 * - No enable-time probe: the HTTP client is built lazily on first request
 *   (onEnable does zero network I/O, never waits on the rate limiter); a bad
 *   Client ID surfaces on the first lookup as a 4xx → "no results", never a
 *   boot-time failure
 * - Filename heuristics to extract a clean search query
 * - Poster (main_picture) + fanart (additional `pictures`) image extraction
 * - Maps MAL responses to the legacy lookup() return contract (the live host
 *   path is the adapter triad; see {@see mapToMetadataReturn()})
 *
 * ## Registration model (era-bridging — PG-175)
 *
 * This provider reaches the host through TWO seams and both stay live on
 * purpose during the registration era:
 *
 * 1. The duck-typed legacy path — {@see registerWithMetadataManager()} sniffs
 *    the host container's `Phlix\Media\Metadata\MetadataManager` for a
 *    `registerProvider` method and pushes the adapter through it. That feed
 *    is consumed only while the server-side MetadataManager::refreshItemMetadata()
 *    still reads its internal providers/providers-by-type map.
 * 2. The interface path — the server's PluginLoader independently auto-registers
 *    this instance with the SourceRegistry whenever it satisfies
 *    {@see MetadataSourceInterface} (the class implements it above), no plugin
 *    cooperation required.
 *
 * The legacy map has no removal API server-side (MetadataManager exposes
 * registerProvider only — no removeProvider/deregister/unregister), which is
 * exactly why a runtime disable cannot un-register anything and
 * {@see onDisable()} carries the inert latch instead (PG-171). Retiring seam
 * 1 is tracked against the server-side migration off that map: when
 * refreshItemMetadata stops reading it, delete the
 * {@see registerWithMetadataManager()} leg and nothing else changes.
 *
 * ## Configuration (plugin.json settings)
 *
 * - client_id: MyAnimeList API Client ID (required, secret)
 * - use_ssl_verification: verify TLS certificates (optional, default true)
 *
 * ## Protocol notes
 *
 * MAL uses a REST/JSON API at https://api.myanimelist.net/v2.
 * Every request carries the `X-MAL-CLIENT-ID: <client_id>` header and
 * identifies itself with the `User-Agent: phlix-plugin-myanimelist/<version>
 * (+https://github.com/detain/phlix-plugin-myanimelist)` attribution header.
 * Search: `GET /anime?q=<query>&limit=100&fields=id,title,alternative_titles`,
 * following `paging.next` within a small page budget (at most
 * `SEARCH_MAX_PAGES` pages) so exact matches ranked below the first page are
 * still reachable (phlix-myanimelist-012).
 * Details: `GET /anime/{id}?fields=...`.
 *
 * @see https://myanimelist.net/apiconfig/references/api/v2
 * @package Phlix\Myanimelist
 * @since 0.2.0
 */
class MyanimelistMetadataProvider implements LifecycleInterface, MetadataSourceInterface
{
    /**
     * MAL API v2 base URL.
     */
    private const API_BASE = 'https://api.myanimelist.net/v2';

    /**
     * MAL API v2 hostname — the TLS peer identity pinned in the stream
     * context built by {@see tlsContext()}.
     */
    private const API_HOST = 'api.myanimelist.net';

    /**
     * Header name carrying the MAL Client ID on every request.
     */
    private const CLIENT_ID_HEADER = 'X-MAL-CLIENT-ID';

    /**
     * Maximum number of search results to request per page.
     *
     * MAL caps the `limit` query parameter at 100. The old value of 10 meant
     * every lookup was wire-truncated to the top-10 popularity page, so an
     * exact-title match ranked 11th or lower simply never reached the scorer
     * (phlix-myanimelist-012). Requesting the full window costs nothing
     * extra — it is still one slot on the 1/s limiter — and page turns
     * below {@see SEARCH_MAX_PAGES} cover the remainder.
     */
    private const SEARCH_LIMIT = 100;

    /**
     * How many search pages one lookup may follow via `paging.next`.
     *
     * Budget, not ambition: the answer to a well-formed query almost always
     * sits in the first 200 popularity-ranked rows, while MAL's own paging
     * is unbounded. The cap also bounds hostile payloads — a malicious or
     * looping `paging.next` chain stops after this many wire requests
     * (each one still consuming a 1/s limiter slot).
     */
    private const SEARCH_MAX_PAGES = 3;

    /**
     * Score reported for an exact (case-insensitive) title match through
     * the candidates seam ({@see findCandidatesByTitle()}).
     *
     * The scorer itself signals exactness with the -1 sentinel (it predates
     * the seam and must keep its `?int` contract); the seam surfaces real
     * integers, and 1000 sits strictly above every band (800/600 minus the
     * length delta), so exact rows always sort first.
     */
    private const EXACT_CANDIDATE_SCORE = 1000;

    /**
     * Minimum byte length of a query the live search door accepts.
     *
     * Mirrors the `strlen < 2` refusal the deprecated filename path applies
     * in {@see extractAnimeName()} (phlix-myanimelist-011): both entry doors
     * now share one stance, and neither hands the scorer a single-character
     * query — which the length-delta bands would otherwise bind to whatever
     * popular title happens to start with that letter ('g' scores 783 vs
     * "Ghost in the Shell"). Byte length is deliberate parity with the
     * mirrored guard: one multibyte character (>= 2 bytes) passes the door,
     * exactly as the legacy path has always passed it. The scored half of
     * the floor is {@see MIN_MATCH_SCORE}; the boundary table lives on
     * {@see scoreSearchResults()}.
     */
    private const MIN_QUERY_LENGTH_BYTES = 2;

    /**
     * Minimum absolute score a non-exact candidate must reach for
     * {@see scoreSearchResults()} to return it.
     *
     * The scorer used to accept ANY positive score, and with the bands being
     * 800/600 minus |queryLen - titleLen|, "positive" only meant "shares a
     * substring with a title at most 600 characters away" — a short query
     * buried deep inside a rambling title won the lookup. The floor gives
     * the contains band real teeth (accepted only while the title stays
     * within 20 characters of the query length); the prefix band needs a
     * 220-character delta to ever dip below it, so realistic prefixes are
     * untouched. Exact (case-insensitive) matches bypass the floor entirely,
     * and legitimate short queries such as the two-character "CB" synonym
     * score in the 790s via the reverse-prefix band.
     */
    private const MIN_MATCH_SCORE = 580;

    /**
     * Largest digit-count a MAL anime ID may have and still be canonical.
     *
     * Real MAL ids are 1-based naturals that sit in the low hundreds of
     * millions; nine digits caps the domain at 999,999,999 with enormous
     * headroom while making absurd payloads refuseable. Without a cap, an
     * arbitrarily long digit run passes any `ctype_digit` + positive check
     * and its `(int)` cast saturates at PHP_INT_MAX — phlix-myanimelist-017
     * watched a 30-digit host-supplied id burn a rate-limited fetch of
     * `/anime/9223372036854775807` exactly that way.
     *
     * @see self::canonicalMalId()
     */
    public const MAX_MAL_ID_DIGITS = 9;

    /**
     * Numeric ceiling implied by {@see MAX_MAL_ID_DIGITS}: 999,999,999.
     *
     * Bounds int-typed ids too, so the canonical domain is one interval
     * regardless of whether the candidate arrives as int or decimal string.
     */
    public const MAX_MAL_ID_VALUE = (10 ** self::MAX_MAL_ID_DIGITS) - 1;

    /**
     * HTTP timeout budget in seconds — declared in three places, enforced in
     * two (advertised-vs-real posture, same discipline as the inert
     * per-request `verify_ssl` note in {@see requestAndWait()}).
     *
     * 1. Pool-level read timeout: the client constructor passes it to
     *    workerman/http-client's ConnectionPool, whose periodic sweep closes
     *    any in-use connection idle on a response for longer than this and
     *    fails it with a 'read ... timeout' error. REAL enforcement.
     * 2. Monotonic deadline: {@see requestAndWait()} bounds its cooperative
     *    wait at this value plus one second of grace, measured on the
     *    monotonic clock so a wall-clock step can neither stretch nor
     *    collapse the bound. REAL enforcement.
     * 3. Per-request `timeout` option on the request array: INERT — the
     *    vendored Request never reads it; only ConnectionPool consults the
     *    pool-level copy. Kept as declarative documentation of intent.
     */
    private const HTTP_TIMEOUT_SEC = 10;

    /**
     * Pool-level connect timeout in seconds.
     *
     * workerman/http-client ships a 30-second connect budget by default —
     * three times our whole deadline, so a black-holed endpoint
     * would sit in SYN until long after {@see requestAndWait()} had already
     * given up. The constructor passes this tighter value so the pool's
     * sweep fails a stuck connection attempt ('connect ... timeout') inside
     * our own budget. REAL enforcement (ConnectionPool reads the option).
     */
    private const HTTP_CONNECT_TIMEOUT_SEC = 5;

    /**
     * User-Agent attribution header sent on every request, replacing the
     * vendor's default `workerman/http-client` stamp.
     *
     * The version segment is coupled to plugin.json by a test pin
     * (MyanimelistTransportTest::test_user_agent_version_is_coupled_to_plugin_json);
     * a release that bumps plugin.json without re-deriving this literal is
     * caught red, not silently misattributed.
     */
    private const USER_AGENT = 'phlix-plugin-myanimelist/0.3.0 (+https://github.com/detain/phlix-plugin-myanimelist)';

    /**
     * Minimum interval between API requests in seconds (rate protection).
     *
     * MAL suggests approximately one request per second. The enforcing
     * state ($lastRequestTimestamp / $retryAfterUntil) is process-local,
     * so this spaces each resident worker's OWN requests: a pool of N resident
     * workers presents roughly N/s aggregate against MAL (worker count is
     * config-dependent; the estate-default server pool runs ~14 workers),
     * not 1/s fleet-wide.
     */
    private const RATE_LIMIT_INTERVAL_SEC = 1.0;

    /**
     * Upper bound (seconds) applied to a `Retry-After` back-off read from a
     * 429/503 response.
     *
     * A malformed or hostile header (absurd seconds values, or numeric
     * strings like `1e999` that overflow to INF) must never park a resident
     * worker indefinitely: finite values are clamped to this cap and
     * non-finite values fall back to the default interval.
     */
    private const MAX_RETRY_AFTER_SEC = 300.0;

    /**
     * How long (seconds) an in-memory cached API response stays fresh.
     *
     * The provider lives in long-lived resident workers; without a TTL a URL
     * fetched once would be served from cache forever, silently defeating the
     * server's `metadata.cache_ttl_hours` policy.
     */
    private const CACHE_TTL_SEC = 3600.0;

    /**
     * Maximum number of entries kept in the in-memory response cache.
     *
     * Writes evict the least-recently-USED entry beyond this bound (fresh
     * cache reads re-insert the hit entry — phlix-myanimelist-024), capping
     * per-worker memory growth.
     */
    private const CACHE_MAX_ENTRIES = 512;

    /**
     * Upper bound (bytes) for a response body this provider will decode.
     *
     * 8 MiB is orders of magnitude beyond any legitimate MAL detail/search
     * payload (tens of KiB), so real traffic never brushes it — but it bounds
     * what a hostile or broken endpoint can buy with ONE cacheable 2xx:
     * without a cap, an oversized body is json_decode()'d and then parked in
     * the response cache (up to {@see CACHE_MAX_ENTRIES} entries), turning a
     * single response into sustained decode and memory amplification.
     *
     * Honest scope (PG-173): the vendored client buffers the FULL peer body in
     * memory before the success callback runs, so this cap does not prevent
     * network-level buffering — it prevents the DECODE COST and the CACHE
     * RESIDENCY from multiplying the exposure. An over-cap response takes the
     * same path as invalid JSON: null, never cached.
     *
     * The raw cap alone does NOT bound residency (phlix-myanimelist-004):
     * json_decode(…, true) materializes a PHP array at roughly 2-5x its
     * source bytes, so the per-entry decoded bound below is what actually
     * caps what a cache entry retains.
     */
    private const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /**
     * Per-entry ceiling (bytes) on the RETAINED structure of a cached response.
     *
     * phlix-myanimelist-004: the count bound (512) and raw-body bound above
     * each police one axis, but a body under the raw cap still parks a
     * DECODED array two to five times its source size for up to
     * {@see CACHE_TTL_SEC}, so the old nominal worst case was hundreds of KiB
     * per entry x 512 — far past the intended residency. This bound measures
     * the retained structure itself via {@see estimateRetainedBytes()} and
     * declines to cache the entry; over-cap responses are SERVED once (the
     * parsed array still answers the caller) but never parked. The wire caps
     * above police response validity and reject outright; this one polices
     * only cache residency, so the raw-leg accept-at-cap contract stands.
     *
     * The value is a disclosed tightening: legitimate MAL detail/search
     * payloads decode to tens of KiB, so real traffic never brushes it; an
     * over-cap URL simply behaves like an uncached one and refetches each
     * pass. The cache's hard ceiling becomes 512 x 256 KiB = 128 MiB (was
     * unbounded per entry), while realistic fixture-shaped payloads keep the
     * working set at or below the nominal 8 MiB intent — pinned by
     * MyanimelistMetadataProviderTest's 512-entry weight test.
     */
    private const CACHE_MAX_ENTRY_DECODED_BYTES = 256 * 1024;

    /**
     * How long (seconds) a 404 negative-cache tombstone suppresses refetch.
     *
     * phlix-myanimelist-023: a dead/removed MAL id in the library cost a live
     * request AND a rate-limiter slot on every metadata pass, forever. One
     * 404 now parks a short tombstone: within this window the URL resolves to
     * null with zero transport and zero rate budget, after it the lookup is
     * tried again. Short by design — unlike a 1 h success TTL, absence can be
     * temporary (MAL restores, wrong id edited) and re-checking cheaply is
     * the point; only the per-request cost was the bug.
     */
    private const NEGATIVE_CACHE_TTL_SEC = 60.0;

    /**
     * Fields requested from the MAL anime-details endpoint.
     *
     * MAL returns nested data ONLY for fields listed here: trim
     * `alternative_titles`/`genres`/`studios`/`pictures` from the list and
     * the failure is silent, not loud — titles lose their English/Japanese/
     * synonym variants (scoring degrades to main-title matching only),
     * genres and studio come back empty, the `fanart_url` key disappears
     * from the detail map (absent, never present-null), and the
     * `adult_rating` gate input disappears. No error is raised anywhere;
     * metadata just quietly degrades. Keep every consumed field listed.
     */
    private const DETAIL_FIELDS = 'id,title,main_picture,alternative_titles,start_date,'
        . 'synopsis,mean,num_scoring_users,genres,num_episodes,media_type,status,'
        . 'studios,average_episode_duration,rating,pictures';

    /**
     * Number of ticks per second (host convention: 1s = 10,000,000 100ns ticks).
     */
    private const TICKS_PER_SECOND = 10_000_000;

    /**
     * Poll interval (seconds) of the cooperative-wait loop that awaits an
     * async HTTP response. 1ms matches the host convention in
     * phlix-server/CLAUDE.md.
     */
    private const WAIT_INTERVAL_SEC = 0.001;

    /**
     * TLS certificate-verification posture, resolved ONCE at the constructor
     * boundary from the `use_ssl_verification` setting (coercion table on
     * {@see __construct()}). Fail-safe: only a genuine boolean `false`
     * disables verification; every other value — absent, null, true, or any
     * mistyped/ambiguous non-bool — resolves to `true`. Consumed by
     * {@see getHttpClient()} when it builds the pooled client's stream
     * context; nothing re-reads the raw settings array afterwards.
     */
    private bool $verifyTls;

    /**
     * The Client ID exactly as validated by the constructor boundary —
     * non-empty, printable ASCII (RFC 9110 field-value). Request construction
     * uses this parsed value directly instead of re-trusting the settings
     * array with fresh null-coalesce hedges on every request.
     */
    private string $clientId;

    /**
     * Monotonic clock reading (seconds) at which the last API request's
     * reserved slot falls, for rate limiting. Same base as {@see self::$clock};
     * never a wall/epoch value.
     */
    private float $lastRequestTimestamp = 0.0;

    /**
     * Monotonic clock reading (same base as {@see self::$clock}) before which
     * no further request may be issued, set from a `Retry-After` header on a
     * 429/503 response.
     *
     * The recorded deadline is clamped: the header's delay never exceeds
     * {@see MAX_RETRY_AFTER_SEC} and never enters $this as a non-finite value.
     *
     * 0.0 means no back-off is currently in effect.
     */
    private float $retryAfterUntil = 0.0;

    /**
     * In-memory response cache: md5(url) => [decoded JSON object, monotonic
     * fetch stamp].
     *
     * Entries are checked against {@see CACHE_TTL_SEC} at read time and the
     * map is capped at {@see CACHE_MAX_ENTRIES} entries (least-recently-used
     * evicted on write — a fresh read re-inserts the hit entry,
     * phlix-myanimelist-024), so a resident worker's view of MAL cannot
     * freeze at a stale snapshot or grow without bound. Each cached entry is
     * additionally bounded by {@see CACHE_MAX_ENTRY_DECODED_BYTES} on its
     * retained decoded size (phlix-myanimelist-004).
     *
     * @var array<string, array{0: array<string, mixed>, 1: float}>
     */
    private array $cache = [];

    /**
     * 404 negative cache: md5(url) => monotonic expiry stamp (same base as
     * {@see self::$clock}).
     *
     * phlix-myanimelist-023: a fresh tombstone short-circuits
     * {@see httpGetJson()} to null with zero transport requests and zero
     * rate-limiter budget, so a permanently dead id stops re-costing one
     * request per metadata pass forever. Tombstone hits log nothing — the
     * single debug line at the 404 response is the whole record.
     *
     * Deliberate scope: ONLY 404 is tombstoned. 429/503 already carry a
     * server-paced Retry-After back-off ({@see recordRetryAfterFromResponse()})
     * and 401/403 keep their per-attempt warning for diagnosability — an
     * authentication repair must take effect immediately, not after a TTL
     * (phlix-myanimelist-003 family). Cleared with the positive cache on
     * {@see onDisable()}.
     *
     * Unlike {@see self::$cache}, reads here never re-insert: entries are
     * fixed-size stamps with an absolute expiry, so FIFO order is enough to
     * police the (shared) count bound.
     *
     * @var array<string, float>
     */
    private array $negativeCache = [];

    /**
     * Single-flight map of in-progress transports: md5(url) => true while a
     * {@see httpGetJson()} flight for that URL is between registration and
     * completion.
     *
     * phlix-myanimelist-005/-050: between the cold-cache check and the
     * transport response there are two cooperative yield legs (the limiter
     * sleep and the deadline-loop tick) — enough for other coroutines to
     * start the SAME lookup, each reserving its own limiter slot and issuing
     * its own request. Registering the flight SYNCHRONOUSLY before the first
     * yield makes that window atomic: a concurrent lookup of the same URL
     * finds the entry, waits the flight out via {@see awaitFlight()} and
     * answers from the memory the leader just populated. Under the
     * cooperative regime all code between yields is atomic, so the map needs
     * no locking; over-cap responses and failed flights leave no parked
     * answer, and the waiter then takes its own fresh flight (the documented
     * per-URL contract). Dropped on {@see onDisable()} like every other
     * per-enable transport state.
     *
     * @var array<string, true>
     */
    private array $inFlight = [];

    /**
     * PG-171 lifecycle latch, closed by {@see onDisable()}.
     *
     * {@see onEnable()} registers a host adapter with the server's
     * MetadataManager, whose provider map exposes NO removal API: after a
     * disable the adapter object stays registered and would otherwise keep
     * driving this instance's two public bridge calls
     * ({@see findIdByTitle()} / {@see fetchAnimeMetadata()}) — an orphan
     * consuming the MAL API with the stored Client ID behind the disabled
     * plugin's back. While latched, both bridge calls return empty without
     * touching transport, so the orphaned adapter surface goes inert
     * immediately. The latch is per-instance and only {@see onEnable()} opens
     * it again: re-enable normally builds a FRESH provider instance (the
     * server re-instantiates the entry class), for which that reset is a
     * no-op; should a host ever re-enable the SAME instance, the reset makes
     * it self-healing instead of leaving it silently inert (MAL-11). Nothing
     * else ever reopens the latch.
     */
    private bool $disabled = false;

    /**
     * Monotonic clock used for ALL measured intervals: rate-limit windows,
     * Retry-After back-off deadlines, cache-freshness ages and the
     * cooperative-wait bound.
     *
     * The default reading is `hrtime(true)` converted to seconds — immune to
     * NTP corrections and manual wall-clock steps, which could otherwise
     * stretch or collapse every interval above. The only wall-clock touch
     * anywhere is the HTTP-date `Retry-After` branch (distance measured
     * against `time()` at parse, then bridged onto this base).
     *
     * @var \Closure(): float
     */
    private \Closure $clock;

    /**
     * Sleep function for rate-limit delays. Allows injection of a no-op or
     * fake in tests when Workerman's Timer is not available.
     *
     * The default (`Timer::sleep`) is only non-blocking under a coroutine
     * runtime; in an UNHOOKED worker it parks the process for the full delay
     * (up to MAX_RETRY_AFTER_SEC). That regime is refused upstream by
     * {@see coroutineHooksActive()} in {@see httpGetJson()} — the sleep is
     * never reached on a real unhooked worker (phlix-myanimelist-001).
     *
     * @var \Closure(float): void
     */
    private \Closure $timerSleep;

    /**
     * Single tick of the cooperative-wait loop used while awaiting an async
     * HTTP response. Defaults to a 1ms `usleep`, which under the Swoole
     * runtime hook yields to the event loop rather than blocking the worker
     * (see phlix-server/CLAUDE.md "Async Patterns"). Injectable so tests can
     * drive the loop deterministically with a no-op.
     *
     * Without the hook the tick blocks the worker outright: a full
     * HTTP_TIMEOUT_SEC+1 deadline loop is ~11 seconds of hard stall. That
     * regime is refused upstream by {@see coroutineHooksActive()} in
     * {@see httpGetJson()} (phlix-myanimelist-001).
     *
     * @var \Closure(): void
     */
    private \Closure $waitTick;

    /**
     * One-shot probe for the Swoole coroutine-hook regime this provider's
     * async model (waitTick yield + Timer::sleep) depends on.
     *
     * Defaults to {@see detectCoroutineHooks()}; injectable so tests drive
     * both regimes through the real transport paths (phlix-myanimelist-001).
     *
     * @var \Closure(): bool
     */
    private \Closure $coroutineHooksProbe;

    /**
     * Per-call probe for a NATIVE coroutine context — the condition the
     * vendored HTTP client itself checks before taking its direct-return
     * suspend/resume branch (`!isset($options['success']) &&
     * Coroutine::isCoroutine()` in vendor Client::request()).
     *
     * Distinct from {@see $coroutineHooksProbe}: hook FLAGS say blocking
     * calls yield to the loop; the CONTEXT says THIS call can actually be
     * suspended and resumed. Both must hold before the native await can
     * replace the poll loop — handing a callback-less request to a client
     * that is NOT in a coroutine would let the response land nowhere
     * (phlix-myanimelist-025). Defaults to
     * {@see detectNativeCoroutine()}; injectable so tests drive both
     * topologies on the CLI, no Swoole needed.
     *
     * @var \Closure(): bool
     */
    private \Closure $coroutineContextProbe;

    /**
     * Memo for {@see coroutineHooksActive()} — null until first evaluated.
     * The regime is boot-pinned server-side (hooks are installed before any
     * lookup can run), so it is measured once and never re-polled.
     */
    private ?bool $coroutineHooksActiveMemo = null;

    /**
     * Whether the unhooked-regime refusal warning has been emitted for the
     * current enable cycle — the gate warns once, then refuses silently.
     */
    private bool $coroutineRefusalLogged = false;

    /**
     * Shared HTTP client instance for connection pooling.
     */
    private ?Client $httpClient = null;

    /**
     * Lazily-built host-contract adapter, reused by both the legacy
     * {@see registerWithMetadataManager()} path and the
     * {@see MetadataSourceInterface} triad below so a single object owns the
     * external-id ⇄ MAL-id translation.
     */
    private ?MyanimelistMetadataProviderAdapter $adapter = null;

    /**
     * Optional PSR-3 logger for debug output.
     */
    private ?LoggerInterface $logger = null;

    /**
     * @param array{client_id: string, use_ssl_verification?: bool} $settings
     *     Plugin settings from plugin.json. client_id is the MyAnimeList API
     *     Client ID, sent as the X-MAL-CLIENT-ID header on every request.
     *     use_ssl_verification toggles TLS certificate verification (default
     *     true). It is parsed here, once, into {@see $verifyTls} with this
     *     fail-safe coercion table (MAL-13 direction: an ambiguous value can
     *     never silently disable peer authentication):
     *
     *       | raw `use_ssl_verification` value          | $verifyTls |
     *       |-------------------------------------------|------------|
     *       | key absent / null                         | true       |
     *       | bool true                                 | true       |
     *       | bool false                                | false      |
     *       | any other value (e.g. "false", "0", 0,    | true       |
     *       |   "", "off", arrays — not a real bool)    |            |
     *
     *     Only the boolean `false` the plugin.json `"type": "boolean"`
     *     setting stores for an unticked toggle is a genuine disable.
     *
     * @throws \InvalidArgumentException
     *     when the required secret `client_id` is missing or blank. The
     *     setting is declared `required: true, secret: true` in plugin.json;
     *     accepting it empty would paper the absence over as an empty header
     *     value (silently "no results", the same invisible outage the
     *     transport-failure logging at {@see handleResponseObject()} exists
     *     to surface). Fail fast at the boundary instead.
     */
    public function __construct(array $settings)
    {
        $clientId = (string) ($settings['client_id'] ?? '');
        if (trim($clientId) === '') {
            throw new \InvalidArgumentException(
                'MyAnimeList plugin requires a non-empty "client_id" setting '
                . '(the MyAnimeList API Client ID, sent as the X-MAL-CLIENT-ID '
                . 'header). Configure it in the plugin settings before enabling.'
            );
        }

        // The value is interpolated into a request header verbatim, so it must
        // be printable ASCII (RFC 9110 field-value): a control character —
        // CR/LF above all — would be a header-injection primitive, and spaces
        // are not part of any MAL-issued Client ID. Reject the RAW stored
        // value (not the trim of it): the blank check above already covers
        // whitespace-only settings; anything else non-printable means the
        // config itself is malformed or hostile and no request may carry it.
        // The anchor is \z, not $: PCRE's $ also matches immediately before a
        // final newline, so "abc\n" would sail through a $-anchored guard and
        // reach the wire with a trailing LF inside the header value (PG-179).
        if (preg_match('/^[\x21-\x7E]+\z/', $clientId) !== 1) {
            throw new \InvalidArgumentException(
                'MyAnimeList "client_id" must contain only printable ASCII '
                . 'characters (no spaces, CR/LF or other control bytes) — '
                . 'it is sent verbatim as the X-MAL-CLIENT-ID header value.'
            );
        }

        $this->clientId = $clientId;

        // TLS posture boundary parse (coercion table in the docblock above):
        // strict identity against bool false, so only a genuine boolean
        // disable turns verification off — fail-safe for every other value.
        $this->verifyTls = ($settings['use_ssl_verification'] ?? true) !== false;
        // Monotonic base (hrtime, seconds since an arbitrary boot-pinned
        // origin) for ALL measured intervals: immune to NTP corrections and
        // manual wall-clock steps, so a clock jump can never stretch or
        // collapse a rate-limit window, back-off deadline or wait bound.
        $this->clock = static fn(): float => (float) hrtime(true) / 1_000_000_000.0;
        $this->timerSleep = static function (float $seconds): void {
            Timer::sleep($seconds);
        };
        $this->waitTick = static function (): void {
            // 1ms; hooked by the Swoole runtime to yield to the event loop.
            usleep((int) (self::WAIT_INTERVAL_SEC * 1_000_000));
        };
        $this->coroutineHooksProbe = static fn (): bool => self::detectCoroutineHooks();
        $this->coroutineContextProbe = static fn (): bool => self::detectNativeCoroutine();
    }

    /**
     * Inject an optional PSR-3 logger.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Visible test seam for the timing clock (PG-178) — NOT plugin API.
     *
     * The rate limiter, cache freshness and the cooperative-wait deadline all
     * read time through {@see self::$clock} (monotonic base); tests drive it
     * with a fake clock instead of sleeping wall time. The one epoch touch is
     * the HTTP-date `Retry-After` distance, measured at parse against
     * `time()` and recorded onto this base — so a stepped fake clock still
     * exercises single-base deadline math. These seams replace the former ReflectionProperty
     * injection of the private closures, which broke silently at runtime on
     * renames (phpstan analyses src/ only, and a renamed private property is
     * invisible to any static check over the test source).
     *
     * @param \Closure(): float $clock
     */
    public function setClockForTest(\Closure $clock): void
    {
        $this->clock = $clock;
    }

    /**
     * Visible test seam for the rate-limit sleep (PG-178) — NOT plugin API.
     *
     * @param \Closure(float): void $timerSleep
     */
    public function setTimerSleepForTest(\Closure $timerSleep): void
    {
        $this->timerSleep = $timerSleep;
    }

    /**
     * Visible test seam for the cooperative-wait tick (PG-178) — NOT plugin API.
     *
     * @param \Closure(): void $waitTick
     */
    public function setWaitTickForTest(\Closure $waitTick): void
    {
        $this->waitTick = $waitTick;
    }

    /**
     * Visible test seam for the coroutine-regime probe (phlix-myanimelist-001)
     * — NOT plugin API.
     *
     * Lets tests drive both regimes (hooks absent / hooks present) through
     * the REAL httpGetJson body without a Swoole installation. Replaces the
     * probe and clears the one-shot memo so the new value takes effect on
     * the next lookup.
     *
     * @param \Closure(): bool $probe
     */
    public function setCoroutineHooksProbeForTest(\Closure $probe): void
    {
        $this->coroutineHooksProbe = $probe;
        $this->coroutineHooksActiveMemo = null;
    }

    /**
     * Visible test seam for the native-coroutine-context probe
     * (phlix-myanimelist-025) — NOT plugin API.
     *
     * Unlike the regime probe this is deliberately NOT memoized: coroutine
     * context is a per-call property (timer callbacks and boot legs share a
     * resident worker with request coroutines), and the vendored client
     * re-evaluates its own gate on every request — the mirror must match
     * that cadence or it could promise an await the client will not perform.
     *
     * @param \Closure(): bool $probe
     */
    public function setCoroutineContextProbeForTest(\Closure $probe): void
    {
        $this->coroutineContextProbe = $probe;
    }

    /**
     * Called by the loader once when the plugin is enabled. Boot-time
     * activation on every worker start (server 73b51cdb, merged to master;
     * no released server tag carries it yet) additionally runs this across
     * the resident worker pool (worker count is config-dependent; the
     * estate-default server pool runs ~14 workers).
     *
     * This is the cheap **wire** step ONLY: it resolves the host
     * MetadataManager from the container and registers a lightweight adapter.
     * It performs NO network I/O, no DB migrations, no socket opens, no
     * credential probe and never waits on the rate limiter, so it can run at
     * boot in every worker without risking the item-5c3 boot-hang.
     *
     * The **connect** step — building the HTTP client and validating the MAL
     * Client ID — is deferred lazily to the first API call
     * ({@see getHttpClient()} / {@see httpGetJson()}), off the boot path.
     *
     * It first reopens the PG-171 lifecycle latch ({@see $disabled}): a
     * no-op for fresh instances, self-healing for a reused one — an
     * instance that went through {@see onDisable()} and is enabled again
     * goes live instead of staying silently inert (MAL-11).
     *
     * Then it pulls the host PSR-3 logger out of the container
     * ({@see setLogger()}): every {@code $this->logger?->} call site in the
     * HTTP/parse paths was dead code before this (phlix-myanimelist-003) —
     * the unverified-TLS warning and each rate-limit/transport notice were
     * emitted into null and vanished. A container that fails to resolve
     * LoggerInterface is swallowed silently: the logger is by definition
     * the thing that broke, so there is nothing left to report to, and
     * onEnable() must not abort boot in any of the resident workers.
     *
     * @param ContainerInterface $container Host PSR-11 container.
     */
    public function onEnable(ContainerInterface $container): void
    {
        $this->disabled = false;

        // phlix-myanimelist-001: a (re-)enable re-measures the regime and
        // gets a fresh refusal-warning budget — one warning per enable
        // cycle, not one per process lifetime.
        $this->coroutineHooksActiveMemo = null;
        $this->coroutineRefusalLogged = false;

        // phlix-myanimelist-003: wire the host logger so the plugin's
        // warning paths actually reach the log.
        try {
            if ($container->has(LoggerInterface::class)) {
                $logger = $container->get(LoggerInterface::class);
                if ($logger instanceof LoggerInterface) {
                    $this->setLogger($logger);
                }
            }
        } catch (\Throwable $e) {
            // Nothing to log to: the logger itself failed to resolve, so
            // the plugin boots unlogged exactly as it did before this
            // wiring existed. Boot must not die over a broken binding.
        }

        $this->registerWithMetadataManager($container);
    }

    /**
     * Resolve the host MetadataManager from the container and register an
     * adapter of this provider against it for the anime media type.
     *
     * The registration is best-effort: if the host does not expose a
     * MetadataManager (e.g. a stripped CLI bootstrap) we move on. Every
     * other failure is CONTAINED — a throw from the container's get() in
     * this last mile, or a registerProvider() blow-up, is logged as a
     * one-line warning and swallowed (phlix-myanimelist-019): it must never
     * escape {@see onEnable()} and abort plugin activation in a resident
     * worker.
     *
     * This is legacy seam 1 of the two-seam registration model documented in
     * the class header (PG-175): it stays only while the server's
     * MetadataManager map is still consumed, and it can never be retracted at
     * runtime (no server-side removal API — hence the onDisable() inert
     * latch, PG-171). The SourceRegistry leg needs nothing from here.
     *
     * @param ContainerInterface $container Host PSR-11 container.
     *
     * @return void
     */
    private function registerWithMetadataManager(ContainerInterface $container): void
    {
        $managerClass = 'Phlix\\Media\\Metadata\\MetadataManager';

        try {
            if (!$container->has($managerClass)) {
                return;
            }

            $manager = $container->get($managerClass);
            if (!is_object($manager) || !method_exists($manager, 'registerProvider')) {
                return;
            }

            $manager->registerProvider(
                MyanimelistMetadataProviderAdapter::SOURCE_NAME,
                $this->adapter(),
                $this->supportedMediaTypes(),
            );
        } catch (\Throwable $e) {
            // phlix-myanimelist-019: the last mile (container get +
            // registerProvider) is contained and leaves an audit line
            // instead of escaping into the boot path.
            $this->logger?->warning(
                'MAL plugin: registration with the host MetadataManager failed: '
                . $this->scrubForLog($e->getMessage())
            );
        }
    }

    /**
     * Lazily build (and cache) the host-contract adapter that bridges this
     * provider's filename/MAL-id lookup to the external-id triad.
     *
     * @return MyanimelistMetadataProviderAdapter
     */
    private function adapter(): MyanimelistMetadataProviderAdapter
    {
        return $this->adapter ??= new MyanimelistMetadataProviderAdapter($this);
    }

    // -------------------------------------------------------------------------
    // MetadataSourceInterface (Phlix\Shared\Metadata) — the first-class typed
    // contract the host SourceRegistry registers on plugin-enable and
    // deregisters on plugin-disable (Step 3.5). The triad delegates to the
    // existing adapter so there is a single source of truth for the
    // external-id ⇄ MAL-id lookup.
    // -------------------------------------------------------------------------

    /**
     * Canonical source name — the exact string an admin adds to a
     * `metadata.provider_priority` list to make the host consult this source.
     *
     * The name appears in the host's default priority map ONLY under the
     * `anime` entry (`['anidb', 'myanimelist', 'tvdb', 'fanart', 'local']`),
     * and per {@see supportedMediaTypes()} that entry is inert for items:
     * consultation is keyed to the ITEM's media type, and the shipped
     * `movie`/`series` defaults are `['tmdb', 'imdb']`
     * (`phlix-server/config/metadata.php`) — no `myanimelist`. Enabling the
     * plugin without adding this name to those lists changes nothing on any
     * lookup (see the README's "After enabling" section).
     *
     * @return non-empty-string Always `myanimelist`.
     */
    public function sourceName(): string
    {
        return MyanimelistMetadataProviderAdapter::SOURCE_NAME;
    }

    /**
     * Media types MAL answers for.
     *
     * Anime is deliberately NOT its own media type: `anime` is not a member of
     * the `media_items.type` ENUM (it is only a scanner/library label), so a
     * source indexed under `anime` is never consulted by the host resolver —
     * consultation is keyed to the ITEM's media type, and the shipped
     * `movie`/`series` defaults are `['tmdb', 'imdb']`
     * (`phlix-server/config/metadata.php`), which exclude `myanimelist`.
     * Answering for a type is therefore not the same as being consulted for
     * it: the host reaches this source only after an admin adds its name to
     * those lists (see {@see sourceName()} and the README's "After enabling"
     * section).
     *
     * MAL titles are stored as ordinary `series` (TV/OVA/ONA/special) or
     * `movie` items; the provider answers for both and matches by title.
     *
     * @return list<non-empty-string> Always `['series', 'movie']`.
     */
    public function supportedMediaTypes(): array
    {
        return ['series', 'movie'];
    }

    /**
     * @param string               $query   Free-text anime title.
     * @param array<string, mixed> $options Optional hints — `candidates` is
     *     honored by the adapter (scored multi-candidate mode, see
     *     {@see MyanimelistMetadataProviderAdapter::search()}); other keys are ignored.
     * @return list<array{id: non-empty-string, title: string, overview?: string, poster_path?: string, score?: int}>
     */
    public function search(string $query, array $options = []): array
    {
        $results = [];
        foreach ($this->adapter()->search($query, $options) as $row) {
            $id = $row['id'] ?? '';
            if (!is_string($id) || $id === '') {
                continue; // a usable external id is mandatory for the host triad
            }
            /** @var array{id: non-empty-string, title: string, overview?: string, poster_path?: string, score?: int} $entry */
            $entry = ['id' => $id, 'title' => (string) ($row['title'] ?? '')];
            if (isset($row['overview']) && is_string($row['overview'])) {
                $entry['overview'] = $row['overview'];
            }
            if (isset($row['poster_path']) && is_string($row['poster_path'])) {
                $entry['poster_path'] = $row['poster_path'];
            }
            if (isset($row['score']) && is_int($row['score'])) {
                $entry['score'] = $row['score'];
            }
            $results[] = $entry;
        }

        return $results;
    }

    /**
     * @param string               $externalId MAL anime ID as a decimal string.
     * @param array<string, mixed> $options    Optional hints (ignored).
     * @return array<string, mixed>
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        return $this->adapter()->getDetails($externalId, $options);
    }

    /**
     * @param string $externalId MAL anime ID as a decimal string.
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>>
     */
    public function getImages(string $externalId): array
    {
        return $this->normalizeImageGroups($this->adapter()->getImages($externalId));
    }

    /**
     * Re-shape adapter image groups into the host-facing list contract.
     *
     * The scheme allowlist (phlix-myanimelist-022) binds upstream at
     * parseAnimeResponse(); this loop only drops blank urls and carries
     * int-typed width/height through when an entry provides them.
     *
     * @param array<array-key, array<array-key, array<string, mixed>>> $groups Adapter-shaped groups.
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>>
     */
    private function normalizeImageGroups(array $groups): array
    {
        $images = [];
        foreach ($groups as $group => $entries) {
            $list = [];
            foreach ($entries as $entry) {
                $url = $entry['url'] ?? '';
                if (!is_string($url) || $url === '') {
                    continue;
                }
                /** @var array{url: non-empty-string, width?: int, height?: int} $image */
                $image = ['url' => $url];
                if (isset($entry['width']) && is_int($entry['width'])) {
                    $image['width'] = $entry['width'];
                }
                if (isset($entry['height']) && is_int($entry['height'])) {
                    $image['height'] = $entry['height'];
                }
                $list[] = $image;
            }
            if ($list !== []) {
                $images[(string) $group] = $list;
            }
        }

        return $images;
    }

    /**
     * Public bridge: find a MAL anime ID by title via the search endpoint.
     *
     * Thin, host-facing wrapper over the internal search path. Consumed by
     * {@see MyanimelistMetadataProviderAdapter::search()}.
     *
     * @param string $title Anime title to search for.
     *
     * @return int|null Best-scoring MAL anime ID (scored across every candidate's
     *     titles), or null if none — including always after {@see onDisable()},
     *     which latches this instance against the orphaned host adapter
     *     ({@see $disabled}).
     */
    public function findIdByTitle(string $title): ?int
    {
        if ($this->disabled) {
            return null;
        }

        $trimmed = trim($title);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) < self::MIN_QUERY_LENGTH_BYTES) {
            // Best-match floor, length half (phlix-myanimelist-011): the
            // mirrored extractAnimeName() guard. A 1-char query can only
            // win by luck against the length-delta scoring bands, so it is
            // refused before transport. Boundary table on
            // {@see scoreSearchResults()}.
            return null;
        }

        // Use the existing private implementation
        return $this->findIdByTitleInternal($trimmed);
    }

    /**
     * Public seam: scored search candidates instead of a single winner.
     *
     * The single-winner contract of {@see findIdByTitle()} erased the
     * candidate choice entirely (phlix-myanimelist-012): callers got the
     * top-scoring MAL row or nothing, with no way to weigh runner-ups.
     * This method exposes the ranked list — every candidate that cleared
     * the {@see MIN_MATCH_SCORE} floor, ordered best first, exact titles
     * carrying {@see EXACT_CANDIDATE_SCORE}. Page turns follow
     * `paging.next` under the same {@see SEARCH_MAX_PAGES} budget as the
     * default path, so a rank-11+ exact match leads the list here too.
     *
     * The door guards mirror {@see findIdByTitle()} exactly: disabled
     * instance, empty query, or sub-floor query length all yield `[]`.
     * Default callers are untouched — this is a new opt-in path.
     *
     * @param string $title      Anime title to search for.
     * @param int    $maxResults Upper bound on returned candidates.
     *
     * @return list<array{id: int, title: string, score: int}> Ranked best-first.
     */
    public function findCandidatesByTitle(string $title, int $maxResults): array
    {
        if ($maxResults < 1 || $this->disabled) {
            return [];
        }

        $trimmed = trim($title);
        if ($trimmed === '' || strlen($trimmed) < self::MIN_QUERY_LENGTH_BYTES) {
            return [];
        }

        return array_slice($this->searchRankedCandidates($trimmed), 0, $maxResults);
    }

    /**
     * Public bridge: fetch full, host-shaped metadata for a MAL anime ID.
     *
     * Thin, host-facing wrapper over {@see fetchAnimeDetails()} +
     * {@see mapToMetadataReturn()}. Consumed by
     * {@see MyanimelistMetadataProviderAdapter::getDetails()} /
     * {@see MyanimelistMetadataProviderAdapter::getImages()}.
     *
     * @param int $malId MAL anime ID.
     *
     * @return array<string, mixed> Mapped metadata array — resolved keys
     *     only, absent-never-present-null (see {@see mapToMetadataReturn()})
     *     — or `[]` when not
     *     found — including always after {@see onDisable()}, which latches
     *     this instance against the orphaned host adapter ({@see $disabled}).
     */
    public function fetchAnimeMetadata(int $malId): array
    {
        if ($this->disabled) {
            return [];
        }

        if ($malId <= 0) {
            return [];
        }

        $anime = $this->fetchAnimeDetails($malId);
        if ($anime === null) {
            return [];
        }

        return $this->mapToMetadataReturn($anime);
    }

    /**
     * Called by the loader once when the plugin is disabled.
     *
     * Drops the in-memory response cache (defense-in-depth for credential
     * rotation: bodies fetched under the old Client ID are never replayed by
     * a later instance). What this hook CANNOT do is tear down the HTTP
     * transport: once the first API call built the shared
     * {@see Client} lazily, its pooled connections to api.myanimelist.net:443
     * outlive this method — the vendored client exposes no public close API
     * (ConnectionPool has only closeTimeoutConnection()), and dropping the
     * registration detaches the instance so the worker's next GC reclaims
     * it along with its pool. The "no open sockets" claim that used to live
     * here was true only pre-first-request.
     *
     * What the hook CAN still do about the transport is drop the reference
     * (phlix-myanimelist-027): nulls in {@see $httpClient} so a re-enabled
     * SAME instance (the MAL-11 self-healing path) cannot inherit a client
     * whose pool was built under the previous enable — the next API call
     * rebuilds it lazily. Sockets are still not actively closed (the vendor
     * offers no close API); the detached client simply becomes collectable
     * at the next GC instead of living on through re-enablement.
     *
     * The hook ALSO closes the PG-171 lifecycle latch: the host-side
     * MetadataManager has no provider-removal API, so the adapter registered
     * by {@see onEnable()} survives this call and remains reachable by host
     * metadata refreshes. Latching makes the two bridge calls the adapter
     * routes through ({@see findIdByTitle()} / {@see fetchAnimeMetadata()})
     * return empty without touching transport, so the orphaned registration
     * can no longer consume the API with this plugin's Client ID. The latch
     * is per-instance: a later re-enable normally operates on a fresh
     * instance built by the loader, and {@see onEnable()} reopens it should
     * the same instance ever be re-enabled.
     *
     * @return void
     */
    public function onDisable(): void
    {
        $this->disabled = true;
        $this->cache = [];
        // phlix-myanimelist-023: tombstones die with the positive cache — a
        // re-enable must not inherit negative results earned under the
        // previous enable.
        $this->negativeCache = [];
        // phlix-myanimelist-005/-050: in-flight records drop with the rest of
        // the per-enable transport state; a parked leader's unset in its
        // finally is then a harmless no-op.
        $this->inFlight = [];
        // phlix-myanimelist-027: drop the pooled client so a re-enabled
        // same instance builds a fresh transport rather than reusing one
        // opened under the previous enable.
        $this->httpClient = null;
    }

    /**
     * Return the PSR-14 listener subscriptions this plugin wants.
     *
     * The host invokes this plugin through the adapter registered in
     * {@see onEnable()} — search()/getDetails()/getImages() — rather than
     * through the PSR-14 event dispatcher, so no subscriptions.
     *
     * @return array<class-string, string|callable> Empty for this plugin.
     */
    public function subscribedEvents(): array
    {
        return [];
    }

    /**
     * Look up anime metadata by file path.
     *
     * Parses the filename to extract a clean anime title, searches MAL for a
     * matching anime ID, fetches full details, and returns structured metadata.
     *
     * @deprecated since v0.3.0 — the host does not call this entry point; the
     *     live path is the adapter triad ({@see MyanimelistMetadataProviderAdapter})
     *     plus SourceRegistry, as the README states. No interface declares
     *     `lookup` — not {@see MetadataSourceInterface}, not the host adapter
     *     contract — so this method is retained only for legacy external
     *     callers; removal is planned for the next minor release (v0.4.0), at
     *     which point the filename corpus it alone exercises goes too.
     *
     * @param string $filePath Absolute filesystem path of the media item.
     *
     * @return array{
     *     mal_id: int,
     *     title?: string,
     *     original_name?: string,
     *     overview?: string,
     *     year?: int,
     *     genres?: array<int, string>,
     *     rating?: float,
     *     vote_count?: int,
     *     poster_url?: string,
     *     fanart_url?: string,
     *     episodes?: int,
     *     type?: string,
     *     titles?: array<int, string>,
     *     status?: string,
     *     runtime_ticks?: int,
     *     studio?: string,
     *     adult_rating?: string
     * }|array{} Matched anime metadata or empty array when not found.
     *     Unresolved fields are ABSENT, never present-null (shared
     *     MetadataSourceInterface getDetails() law — see
     *     {@see mapToMetadataReturn()}); `mal_id` is always present on a
     *     match. Includes always empty after {@see onDisable()}, which
     *     latches this instance against the orphaned host adapter
     *     ({@see $disabled}).
     */
    public function lookup(string $filePath): array
    {
        if ($this->disabled) {
            return [];
        }

        // Step 1: Extract anime name from filename
        $animeName = $this->extractAnimeName($filePath);
        if ($animeName === null) {
            return [];
        }

        // Step 2: Find MAL ID via the search endpoint
        $malId = $this->findIdByTitleInternal($animeName);
        if ($malId === null) {
            return [];
        }

        if ($malId <= 0) {
            // Defensive boundary: MAL ids are 1-based, so 0/negative can only
            // be malformed API data. Never carry it into the details fetch
            // (`/anime/0` is not a thing) nor out as `mal_id` to the host.
            return [];
        }

        // Step 3: Fetch full anime details from MAL
        $anime = $this->fetchAnimeDetails($malId);
        if ($anime === null) {
            return [];
        }

        // Step 4: Map to this plugin's legacy lookup() return contract
        return $this->mapToMetadataReturn($anime);
    }

    // -------------------------------------------------------------------------
    // Private: HTTP
    // -------------------------------------------------------------------------

    /**
     * Perform a GET request against the MAL API and decode the JSON body.
     *
     * Applies rate limiting (≈1 req/s), an in-memory cache keyed by URL, and an
     * optional SSL-verification bypass.
     *
     * The HTTP status line is inspected before the body is trusted: only a
     * 2xx response carrying a well-formed JSON object is decoded and cached.
     * Cached bodies are served only while fresh ({@see CACHE_TTL_SEC}); an
     * expired entry is dropped and the URL refetched.
     * A 4xx/5xx error body (e.g. the JSON error MAL returns on a rejected
     * Client ID or unknown anime) is never decoded-and-cached as if it were
     * real data — it returns null. A 429/503 additionally records a back-off
     * from the `Retry-After` header so the next call waits before retrying.
     *
     * Waits through {@see requestAndWait()}: on the native-await leg (hooks
     * active and the calling context is a coroutine) the vendor's own
     * suspend/resume branch returns the Response directly with zero poll
     * ticks (phlix-myanimelist-025); every other topology takes the
     * canonical non-blocking cooperative-wait fallback (a `$state` array + a
     * `while (!$state['done'] ...)` loop; see phlix-server/CLAUDE.md), where
     * the request is issued with `success`/`error` callbacks and the loop
     * yields to the event loop until one of them fires. Either leg returns
     * the decoded body to THIS caller on THIS call — no "populate on the next
     * call" cache side-effect.
     *
     * Order of legs: fresh cache hit → fresh 404 tombstone → coroutine-regime
     * gate ({@see coroutineHooksActive()}) → single-flight join / flight
     * registration ({@see self::$inFlight}) → rate limiter → post-sleep memory
     * re-check → transport. The gate is the fail-fast for unhooked runtimes
     * (phlix-myanimelist-001): below it every wait leg (the deadline-loop
     * tick, the rate-limit sleep and the flight await) blocks the resident
     * worker outright, so an unhooked worker is refused with one warning
     * instead of burning 11 s per lookup / up to the back-off cap per 429.
     * Cache hits stay served — reading memory never blocks, and a fresh
     * tombstone answers before any budget is spent (phlix-myanimelist-023).
     * The flight map closes the window between the cold-cache check and the
     * response so concurrent lookups of one URL cost a single limiter slot
     * and a single round trip (phlix-myanimelist-005/-050); a follower whose
     * leader parked no answer (failure / over-cap uncached) takes a fresh
     * flight, and a leader bound-exceeded await answers no-result.
     *
     * @param string $url Absolute MAL API URL (already query-encoded).
     *
     * @return array<string, mixed>|null Decoded JSON object or null on
     *     transport/HTTP/JSON failure.
     *
     * Protected by design (PG-177): this is the class's ONLY protected method
     * and it is a load-bearing test-override seam — every hermetic network
     * double (the provider suite's anonymous subclasses, the transport file's
     * TransportDriver) replaces exactly this leg, which is also why the class
     * is deliberately not final. New code must not widen the protected
     * surface without treating the override set as its API contract.
     */
    protected function httpGetJson(string $url): ?array
    {
        $cacheKey = md5($url);

        $memory = $this->readMemoryAnswer($cacheKey);
        if ($memory['hit']) {
            return $memory['value'];
        }

        // phlix-myanimelist-001: coroutine-regime gate. Every wait leg below
        // (enforceRateLimit's Timer::sleep and requestAndWait's deadline-loop
        // tick) assumes runtime hooks make blocking calls yield; without them
        // a lookup parks the RESIDENT worker — 11 s per call, up to
        // MAX_RETRY_AFTER_SEC per recorded back-off — instead of honoring the
        // non-blocking MetadataSourceInterface contract. Refuse the regime
        // once, loudly, and short-circuit: getHttpClient() is only reachable
        // past this gate, so a real unhooked worker never builds a client and
        // the refusal is stable. A non-null client here means either a
        // hermetic test double (which replaces the blocking primitives) or an
        // already-live hooked regime (hooks are boot-pinned before the first
        // lookup server-side) — both are safe, the gate is for neither.
        if (!$this->coroutineHooksActive() && $this->httpClient === null) {
            if (!$this->coroutineRefusalLogged) {
                $this->coroutineRefusalLogged = true;
                $this->logger?->warning(
                    'myanimelist metadata disabled: coroutine runtime hooks are not active'
                    . ' (ext-swoole with the runtime hooks enabled is required); MAL lookups'
                    . ' are refused instead of blocking the resident worker — enable the'
                    . ' server coroutine runtime or disable this plugin'
                );
            }

            return null;
        }

        // phlix-myanimelist-005/-050: single-flight join. Registering the
        // flight below happens SYNCHRONOUSLY with the limiter reservation, so
        // "checked, not cached yet, fetching" is one atomic window: a
        // concurrent lookup of the same URL finds the entry here and waits
        // the flight out instead of burning its own rate-limiter slot and its
        // own round trip. Under the cooperative regime every step between
        // yields is atomic, so no locking is needed.
        if (isset($this->inFlight[$cacheKey])) {
            if (!$this->awaitFlight($cacheKey)) {
                $this->logger?->debug('MAL in-flight wait reached its bound; this lookup answers no-result while the leader flight may still be running');

                return null;
            }

            $memory = $this->readMemoryAnswer($cacheKey);
            if ($memory['hit']) {
                return $memory['value'];
            }

            // The leader's flight completed but parked no answer (a failed
            // lookup, or an over-cap response served uncached): this lookup
            // takes its own fresh flight — the map itself now guarantees no
            // two callers hit the transport for one URL at once.
        }

        $this->inFlight[$cacheKey] = true;
        try {
            $this->enforceRateLimit();

            // phlix-myanimelist-005: belt re-check AFTER the limiter sleep.
            // With the map above this window is already closed for same-URL
            // flights; it is kept as the literal repair for the original
            // race — a flight parked behind the limiter must wake to memory
            // first, not to the transport — and as robustness against future
            // reordering of the legs.
            $memory = $this->readMemoryAnswer($cacheKey);
            if ($memory['hit']) {
                return $memory['value'];
            }

            $response = $this->requestAndWait($url);
            if ($response === null) {
                $this->logger?->debug('MAL API produced no response; the next lookup will fetch again');

                return null;
            }

            return $this->handleResponseObject($cacheKey, $response);
        } finally {
            unset($this->inFlight[$cacheKey]);
        }
    }

    /**
     * This process's answer for a URL from resident memory only — the fresh
     * positive cache entry or a fresh 404 tombstone.
     *
     * The positive leg carries the LRU touch (phlix-myanimelist-024) and the
     * aged negative leg drops its tombstone, exactly as the inline reads in
     * {@see httpGetJson()} always did; expired residue is removed as a side
     * effect. Consumed at every memory decision point of the single-flight
     * flow: the top of a lookup, the post-wait read of a joined flight, and
     * the post-limiter belt (phlix-myanimelist-005). Never yields, so callers
     * can compose it into atomic windows.
     *
     * @return array{hit: bool, value: array<string, mixed>|null} `hit` means
     *     `value` IS the answer (null = fresh 404 tombstone); a miss means
     *     memory is silent and a transport leg must decide.
     */
    private function readMemoryAnswer(string $cacheKey): array
    {
        $now = ($this->clock)();

        if (isset($this->cache[$cacheKey])) {
            /** @var array{0: array<string, mixed>, 1: float} $entry */
            $entry = $this->cache[$cacheKey];
            if ($now - $entry[1] < self::CACHE_TTL_SEC) {
                // phlix-myanimelist-024: LRU touch — re-insert the hit entry
                // so eviction order tracks USAGE, not the fetch that happened
                // to come first. PHP arrays preserve insertion order, so the
                // re-set moves this key to the back and the front becomes the
                // least-recently-used entry the write leg evicts.
                unset($this->cache[$cacheKey]);
                $this->cache[$cacheKey] = $entry;

                return ['hit' => true, 'value' => $entry[0]];
            }

            // Fresh-window expired: drop the entry and refetch.
            unset($this->cache[$cacheKey]);
        }

        // phlix-myanimelist-023: fresh 404 tombstone — answer absence at zero
        // transport and zero rate-limiter cost, ahead of every wait/slot leg.
        if (isset($this->negativeCache[$cacheKey])) {
            if ($now < $this->negativeCache[$cacheKey]) {
                return ['hit' => true, 'value' => null];
            }

            // Tombstone aged out: the id gets another live attempt.
            unset($this->negativeCache[$cacheKey]);
        }

        return ['hit' => false, 'value' => null];
    }

    /**
     * Cooperatively wait out the flight another caller started for this URL.
     *
     * Same deadline idiom as {@see requestAndWait()}: a leader whose flight
     * outlives the request budget plus grace is wedged, and a follower must
     * not spin forever behind one.
     *
     * @return bool true = the flight finished (consult memory for its
     *     answer); false = the wait bound elapsed with the leader still in
     *     flight — the caller answers no-result rather than double-booking
     *     MAL with a request the leader may still be sending.
     */
    private function awaitFlight(string $cacheKey): bool
    {
        $deadline = ($this->clock)() + self::HTTP_TIMEOUT_SEC + 1.0;

        while (isset($this->inFlight[$cacheKey]) && ($this->clock)() < $deadline) {
            ($this->waitTick)();
        }

        return !isset($this->inFlight[$cacheKey]);
    }

    /**
     * Whether the Swoole coroutine-hook regime this provider's async model
     * requires is active — measured ONCE per enable cycle via the probe
     * seam, then memoized (phlix-myanimelist-001).
     *
     * The memo is what makes this a fail-FAST gate: the regime is fixed at
     * server boot, so there is nothing to re-poll and no per-lookup cost
     * beyond a bool read.
     */
    private function coroutineHooksActive(): bool
    {
        return $this->coroutineHooksActiveMemo ??= ($this->coroutineHooksProbe)();
    }

    /**
     * Default regime probe: honest detection of the two documented UNHOOKED
     * server states (phlix-myanimelist-001) —
     *
     *   (a) ext-swoole absent: start.php logs "coroutine runtime will not be
     *       active" and Workerman runs its plain Select loop; and
     *   (b) ext-swoole present but the server installed no runtime hooks
     *       (`coroutine.enabled => false`): blocking calls stay blocking.
     *
     * Hooked runtimes report non-zero hook flags. The class name is assembled
     * at runtime so the swoole-less CI phpstan (src-only, level 9) never
     * resolves an extension-conditional symbol — the same string-class idiom
     * {@see registerWithMetadataManager()} uses for host lookups.
     */
    private static function detectCoroutineHooks(): bool
    {
        if (!extension_loaded('swoole')) {
            return false;
        }

        $runtimeClass = implode('\\', ['Swoole', 'Runtime']);
        if (!class_exists($runtimeClass)) {
            return false;
        }

        $flags = $runtimeClass::getHookFlags();

        return is_int($flags) && $flags > 0;
    }

    /**
     * Default context probe: whether the CURRENT call sits inside a native
     * coroutine the vendored HTTP client can suspend and resume —
     * `Workerman\Coroutine::isCoroutine()` (phlix-myanimelist-025).
     *
     * Every failure mode — package absent, driver never initialized, any
     * throw from the driver gate — reports false, which keeps the
     * callback+poll fallback. The probe can only ever SELECT the native
     * leg, never break the wait.
     */
    private static function detectNativeCoroutine(): bool
    {
        $coroutineClass = implode('\\', ['Workerman', 'Coroutine']);
        if (!class_exists($coroutineClass)) {
            return false;
        }

        try {
            return $coroutineClass::isCoroutine() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Issue an async HTTP GET and wait for the response.
     *
     * TWO WAIT TOPOLOGIES, selected per call (phlix-myanimelist-025):
     *
     * 1. NATIVE AWAIT — when the regime probe reports Swoole runtime hooks
     *    active AND the context probe confirms this call runs inside a
     *    native coroutine, the client is handed the request options with NO
     *    `success`/`error` callbacks. That is precisely the condition under
     *    which the vendored `Client::request()` takes its coroutine branch:
     *    it suspends the current coroutine, resumes it when the response
     *    (or a transport throw) arrives, and RETURNS the {@see Response}
     *    directly. The wait is the event loop's own — zero tick-seam calls
     *    — and its in-flight bound is the pool-level `timeout` the client
     *    constructor carries (see {@see getHttpClient()}), the same sweep
     *    that already bounds fallback requests whose callbacks arrive late.
     * 2. CALLBACK+POLL FALLBACK — every other topology (hermetic doubles,
     *    hooked contexts the context probe declines): the canonical
     *    phlix-server/CLAUDE.md pattern the transport has always used — `success`/`error`
     *    callbacks flip a shared `$state` flag and a monotonic-clock
     *    deadline loop yields via the tick seam until one fires or the
     *    budget is exhausted, so a lost callback can never wedge the caller.
     *
     * The real lookup path reaches either topology only past the regime
     * gate in {@see httpGetJson()}, which refuses unhooked workers outright
     * (phlix-myanimelist-001); a hooked worker calling OUTSIDE a native
     * coroutine takes the fallback, whose hook-yielded tick is the poll
     * pattern the phlix-server/CLAUDE.md sanctions.
     *
     * @param string $url Full URL to request.
     *
     * @return Response|null The HTTP response, or null on transport error or
     *     timeout.
     */
    private function requestAndWait(string $url): ?Response
    {
        $headers = [
            self::CLIENT_ID_HEADER => $this->clientId,
            'Accept' => 'application/json',
            // Attribution replaces the vendor's default `workerman/http-client`
            // stamp: Request::end() applies these headers over the built-in
            // set key-by-key, so this User-Agent wins on the wire.
            'User-Agent' => self::USER_AGENT,
        ];

        /** @var array<string, mixed> $options */
        $options = [
            'method'  => 'GET',
            'headers' => $headers,
            // DECLARATIVE ONLY — the vendored Request never reads a per-request
            // `timeout`; ConnectionPool's sweep enforces the pool-level copy
            // (constructor option), and requestAndWait()'s monotonic-clock
            // deadline bounds the fallback wait — the same pool sweep is what
            // bounds the native await. The same constant names all three (see its
            // docblock); keeping it here documents intent at the call site.
            'timeout' => self::HTTP_TIMEOUT_SEC,
            // Redirects are REFUSED outright: the vendored client (v3.1.3)
            // defaults to following up to 5, and Request::redirect() re-issues
            // the SAME options — our `headers` with X-MAL-CLIENT-ID included —
            // against whatever Location the server names, cross-origin
            // included. max 0 makes the first 3xx surface to the success
            // callback, where handleResponseObject() treats it as the non-2xx
            // failure it is. MAL API v2 does not redirect JSON endpoints.
            'allow_redirects' => ['max' => 0],
        ];

        // TLS posture is NOT controlled here: workerman/http-client never
        // reads a `verify_ssl` request option. The `use_ssl_verification`
        // toggle is honored once, at the client/pool layer, by
        // {@see getHttpClient()} — the only place the vendored
        // ConnectionPool::create() actually consults (its `context` option).

        // Native await (phlix-myanimelist-025): the vendor takes its
        // direct-return coroutine branch precisely when NO `success` option
        // is set and the calling context IS a coroutine — so both probes are
        // consulted before the callbacks below are attached. A throw is the
        // coroutine branch's error surface (vendor Client::request()
        // re-throws after resume); a non-Response return is the belt for a
        // vendor that declined to await despite the probes: no callback was
        // attached, so THIS call answers no-result and the next lookup
        // re-fetches rather than waiting on a response that lands nowhere.
        if ($this->coroutineHooksActive() && ($this->coroutineContextProbe)()) {
            try {
                $result = $this->getHttpClient()->request($url, $options);
            } catch (\Throwable $e) {
                $this->logger?->debug(
                    'MAL API transport error: ' . $this->scrubForLog($e->getMessage())
                );

                return null;
            }

            if (!$result instanceof Response) {
                $this->logger?->debug('MAL API native await resolved without a Response');

                return null;
            }

            return $result;
        }

        /** @var array{done: bool, response: Response|null, error: \Throwable|null} $state */
        $state = ['done' => false, 'response' => null, 'error' => null];

        $options['success'] = static function (mixed $response) use (&$state): void {
            $state['response'] = $response instanceof Response ? $response : null;
            $state['done'] = true;
        };
        $options['error'] = static function (mixed $error) use (&$state): void {
            $state['error'] = $error instanceof \Throwable
                ? $error
                : new \RuntimeException('MAL HTTP transport error');
            $state['done'] = true;
        };

        try {
            $this->getHttpClient()->request($url, $options);
        } catch (\Throwable $e) {
            $this->logger?->debug('MAL API request threw: ' . $this->scrubForLog($e->getMessage()));

            return null;
        }

        // Cooperative wait — yields to the event loop so other tasks proceed
        // while the response is in flight. Bounded by the MONOTONIC clock (one
        // HTTP_TIMEOUT_SEC plus a small grace — the deadline is the REAL
        // bound; the per-request `timeout` option above is declarative only)
        // so a lost callback can never wedge the worker: tick-counting would let
        // any runtime that coalesces or fast-forwards ticks stretch the bound to
        // arbitrary elapsed time. The monotonic base keeps the bound a true
        // measurement of elapsed time even across NTP corrections or manual
        // wall-clock steps (a backward step must not extend the wait, a forward
        // step must not cut it short).
        $deadline = ($this->clock)() + self::HTTP_TIMEOUT_SEC + 1.0;
        while (!$state['done'] && ($this->clock)() < $deadline) {
            ($this->waitTick)();
        }

        if ($state['error'] !== null) {
            $this->logger?->debug(
                'MAL API transport error: ' . $this->scrubForLog($state['error']->getMessage())
            );

            return null;
        }

        return $state['response'];
    }

    /**
     * Sanitize a transport exception message for the log line.
     *
     * These messages are NOT purely local text: the vendored transport
     * composes them from REMOTE bytes — e.g. Request::onMessage throws
     * `Invalid response string: <start-line>` and unexpected-close errors
     * embed the peer address. Control characters (NUL, ESC sequences, raw
     * CR/LF beyond the line break our logger itself appends) would enter the
     * log file verbatim, enabling terminal/log injection for anyone who
     * later `cat`s or greps it. Keep printable ASCII, cap the length: the
     * diagnosis survives, the payload does not.
     */
    private function scrubForLog(string $message): string
    {
        $truncated = substr($message, 0, 200);

        return preg_replace('/[^\x20-\x7E]/', '?', $truncated) ?? $truncated;
    }

    /**
     * Apply the status-inspection, back-off and cache-only-on-2xx policy to a
     * Workerman HTTP Response object.
     *
     * Called by {@see httpGetJson()} once {@see requestAndWait()} resolves a
     * response. It reads the status code directly from the Response object and
     * extracts the body string for JSON decoding, preserving the 429/503
     * back-off, non-2xx → null, and cache-on-2xx-only JSON-object validation
     * policy. Objecthood is enforced strictly (PG-174): a decoded top-level
     * list — including '{}' (the empty array) — is the failure path, never a
     * cacheable value. The body is size-bounded against
     * {@see self::MAX_RESPONSE_BYTES} before decode or cache (PG-173).
     *
     * @param string    $cacheKey  In-memory cache key (md5 of URL).
     * @param Response  $response  Workerman HTTP Response object.
     *
     * @return array<string, mixed>|null Decoded JSON object on a cacheable 2xx,
     *     null otherwise.
     */
    private function handleResponseObject(string $cacheKey, Response $response): ?array
    {
        $status = $response->getStatusCode();

        // Treat any non-2xx status as failure: never decode or cache the error
        // body. Record a back-off on 429/503 so the next request honours MAL's
        // Retry-After before trying again.
        if ($status < 200 || $status >= 300) {
            // Surface the failure with its status code (never headers or body)
            // so a wrong/revoked Client ID (401/403) is diagnosable instead of
            // a silent, forever "no results". A rejected credential is the
            // operator-error case worth a warning; everything else is debug.
            if ($status === 401 || $status === 403) {
                $this->logger?->warning(
                    'MAL API returned HTTP ' . $status . ' — check the configured client_id '
                    . '(revoked/invalid Client ID); request will not be cached.'
                );
            } else {
                $this->logger?->debug('MAL API returned HTTP ' . $status);
            }

            if ($status === 429 || $status === 503) {
                $this->recordRetryAfterFromResponse($response);
            }

            // phlix-myanimelist-023: a 404 parks a short negative-cache
            // tombstone so a permanently dead id stops re-costing one live
            // request per pass forever. Scope is deliberate (see
            // $negativeCache): 404 only — Retry-After already paces 429/503,
            // and 401/403 stay unbudgeted so an auth repair takes effect
            // immediately.
            if ($status === 404) {
                $this->negativeCache[$cacheKey] = ($this->clock)() + self::NEGATIVE_CACHE_TTL_SEC;

                // Fixed-size stamps; FIFO order is enough to police the cap.
                if (count($this->negativeCache) > self::CACHE_MAX_ENTRIES) {
                    $oldest = array_key_first($this->negativeCache);
                    if ($oldest !== null) {
                        unset($this->negativeCache[$oldest]);
                    }
                }
            }

            return null;
        }

        // PG-173: bound the body before it is decoded or cached. A declared
        // Content-Length over the cap is rejection on its own terms — the
        // header itself is hostile or broken — whatever the body turns out to
        // be. Never log body content, only sizes (repo logging posture).
        $declaredLength = $response->getHeaderLine('Content-Length');
        if ($declaredLength !== '' && ctype_digit($declaredLength)
            && (int) $declaredLength > self::MAX_RESPONSE_BYTES) {
            $this->logger?->warning(
                'MAL API declared Content-Length: ' . self::formatByteSize($declaredLength)
                . ' body, over the ' . self::formatByteSize(self::MAX_RESPONSE_BYTES)
                . ' response cap; response rejected, not cached.'
            );

            return null;
        }

        $stream = $response->getBody();
        $streamSize = $stream->getSize();
        if ($streamSize !== null && $streamSize > self::MAX_RESPONSE_BYTES) {
            $this->logger?->warning(
                'MAL API stream size: ' . self::formatByteSize($streamSize)
                . ' body, over the ' . self::formatByteSize(self::MAX_RESPONSE_BYTES)
                . ' response cap; response rejected, not cached.'
            );

            return null;
        }

        $body = $stream->getContents();
        $bytesRead = strlen($body);
        if ($bytesRead > self::MAX_RESPONSE_BYTES) {
            $this->logger?->warning(
                'MAL API bytes read: ' . self::formatByteSize($bytesRead)
                . ' body, over the ' . self::formatByteSize(self::MAX_RESPONSE_BYTES)
                . ' response cap; response rejected, not cached.'
            );

            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($body, true);

        // PG-174: only a JSON OBJECT is a valid MAL response. json_decode(…,
        // true) hands a top-level list back as an array too, and the old
        // is_array-only gate accepted it — the array<string,mixed> stamp then
        // laundered the lie into the cache and every downstream key read.
        // Disclosed tightening: '{}' decodes to the empty array, which is
        // list-shaped, so an empty body now takes the failure path (null,
        // uncached). The real zero-results shape is {"data":[]} — a keyed
        // object — and is unaffected.
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        // Boundary type (now earned, not laundered): with the list gate above
        // passed, the document was a JSON object, and JSON object keys are
        // strings by definition.
        /** @var array<string, mixed> $decoded */

        // phlix-myanimelist-004: police the RETAINED structure, not just the
        // wire bytes — a decoded array weighs two to five times its source,
        // and residency (not transfer) is what the count x size cap protects.
        // An over-cap entry is disclosed once (sizes only) and served WITHOUT
        // caching: this leg bounds what the cache holds, it does not re-adjudicate
        // response validity — that is the raw caps' job above.
        $retained = self::estimateRetainedBytes($decoded);
        if ($retained > self::CACHE_MAX_ENTRY_DECODED_BYTES) {
            $this->logger?->warning(
                'MAL API decoded body estimated at ' . self::formatByteSize($retained)
                . ', over the ' . self::formatByteSize(self::CACHE_MAX_ENTRY_DECODED_BYTES)
                . ' per-entry cache cap; response served, not cached.'
            );

            return $decoded;
        }

        $this->cache[$cacheKey] = [$decoded, ($this->clock)()];

        // Cap the cache: PHP arrays preserve insertion order, and fresh reads
        // re-insert the hit entry (phlix-myanimelist-024), so the first key is
        // the least-recently-USED entry and this evicts true LRU order.
        if (count($this->cache) > self::CACHE_MAX_ENTRIES) {
            $oldest = array_key_first($this->cache);
            if ($oldest !== null) {
                unset($this->cache[$oldest]);
            }
        }

        return $decoded;
    }

    /**
     * Estimate the bytes a decoded JSON document retains as a PHP array.
     *
     * phlix-myanimelist-004: json_decode(…, true) materializes a PHP array at
     * roughly 2-5x its source bytes (hash buckets, zvals, per-string
     * allocation headers), so a gate measured on the wire alone under-bounds
     * what a cacheable entry actually holds. This walker sums string content
     * plus per-element overhead so {@see handleResponseObject()} can refuse
     * entries beyond {@see CACHE_MAX_ENTRY_DECODED_BYTES} BEFORE parking them.
     *
     * The figure is a heuristic sized to its job — order-of-magnitude fidelity
     * on real payloads, not an allocator-exact measurement — which is why the
     * constant carries margin alongside it instead of pretending to precision,
     * and why exceeding it only declines the cache write (the parsed array is
     * still returned to the caller unchanged).
     *
     * @param array<mixed, mixed> $data Decoded JSON document (object-shaped at
     *     the call site; recursion reaches nested lists and objects alike).
     *
     * @return int Estimated retained bytes for the structure.
     */
    private static function estimateRetainedBytes(array $data): int
    {
        // Base allocation of the hash table backing this level.
        $bytes = 64;

        foreach ($data as $key => $value) {
            // Key text plus its zval/Bucket share.
            $bytes += strlen((string) $key) + 32;

            if (is_array($value)) {
                $bytes += self::estimateRetainedBytes($value);
                continue;
            }

            // String leaves carry their content; int/float/bool/null zvals
            // cost the fixed slot regardless of the encoded text.
            $bytes += is_string($value) ? strlen($value) : 8;
        }

        return $bytes;
    }

    /**
     * Render a byte count for the body-cap warnings as
     * 'N,NNN,NNN-byte (M MiB)' — the exact count stays readable, the MiB
     * figure gives scale at a glance. A non-whole MiB value is rounded to
     * two decimals and marked '~' so a one-byte overshoot never reads as
     * equal to the cap without the exact count beside it.
     *
     * Accepts the raw declared Content-Length digit string as well as an
     * int, so an over-PHP_INT_MAX header is rendered verbatim (grouped)
     * instead of being silently clamped by an (int) cast.
     *
     * @param int|numeric-string $bytes Non-negative byte count.
     */
    private static function formatByteSize(int|string $bytes): string
    {
        $digits = ltrim((string) $bytes, '0');
        if ($digits === '') {
            $digits = '0';
        }

        $grouped = strrev(implode(',', str_split(strrev($digits), 3)));

        $mib = (float) $digits / 1048576;
        $rounded = round($mib, 2);
        $mibText = rtrim(rtrim(number_format($rounded, 2, '.', ','), '0'), '.');
        if ($rounded * 1048576 !== (float) $digits) {
            $mibText = '~' . $mibText;
        }

        return $grouped . '-byte (' . $mibText . ' MiB)';
    }

    /**
     * Get or create the shared HTTP client instance.
     *
     * This is the lazy "connect" step: the client is built on first use (the
     * first real API call), never at plugin-enable / worker-boot, keeping
     * {@see onEnable()} free of any socket setup. The TLS verification
     * posture was already parsed at the constructor boundary into
     * {@see $verifyTls}; this is the single point that hands it to the
     * vendored pool (via the client-constructor `context`, the only TLS input
     * it consults), so it stays fixed for the life of this provider instance.
     *
     * Disabling verification is logged as a warning: the credential-bearing
     * HTTPS path silently loses peer authentication and must never go quiet.
     */
    private function getHttpClient(): Client
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        if ($this->verifyTls === false) {
            // Attribution: the channel is still TLS-encrypted; what is lost is
            // authentication of the PEER, so the credential reaches a server
            // whose identity nobody checked (MAL-09 wording).
            $this->logger?->warning(
                'MAL plugin: use_ssl_verification is disabled, so TLS certificate '
                . 'verification is OFF for ' . self::API_HOST . ' requests. Only use '
                . 'this behind a trusted self-hosted proxy; the X-MAL-CLIENT-ID '
                . 'credential then travels to a peer whose identity is not verified.'
            );
        }

        return $this->httpClient = new Client([
            // Pool-level options consumed by ConnectionPool's periodic sweep:
            // `timeout` bounds an in-use connection awaiting its response,
            // `connect_timeout` bounds the handshake itself (vendor default 30s
            // would outlive our deadline — see the constant).
            'timeout' => self::HTTP_TIMEOUT_SEC,
            'connect_timeout' => self::HTTP_CONNECT_TIMEOUT_SEC,
            'context' => self::tlsContext($this->verifyTls),
        ]);
    }

    /**
     * Build the complete `ssl` stream context for pooled HTTPS connections.
     *
     * workerman/http-client v3.1.3 ConnectionPool::create() defaults to
     * `verify_peer => false, verify_peer_name => false, allow_self_signed =>
     * true` and SHALLOW-merges a client-constructor `context` over those
     * defaults, so the whole `ssl` section must be stated explicitly — a
     * partial one would let the lax defaults be replaced by a sparser block
     * and leave flags unset. `peer_name` is pinned to the MAL API host and
     * SNI is sent explicitly because the vendor only auto-sets peer_name on
     * proxy paths. Mirrors the estate idiom shipped for the same vendor
     * family by phlix-hub (519c0c0) and phlix-plugin-anilist (983a6e7).
     *
     * ## TLS floor (crypto_method) — where it binds, honestly
     *
     * `crypto_method` declares a TLS 1.2/1.3 floor. Its operative force
     * depends on the handshake path (probe-verified on this vendor):
     * - Context-consumed paths (stream context honored at handshake, e.g.
     *   tls://-style auto-negotiation): the floor BINDS — a below-floor
     *   server is refused.
     * - The vendored pooled path, where workerman performs a manual
     *   stream_enable_crypto call with its own hardcoded async mask: the
     *   ctx option is NOT consulted — there the mask plus host OpenSSL
     *   policy is the operative floor. The declaration is a belt: it holds
     *   the posture on any path that does read the context, and survives a
     *   vendor switch to ctx-driven negotiation, without pretending to
     *   force the wire on the manual path today.
     * The floor applies to BOTH arms below: the self-hosted-proxy escape
     * hatch relaxes peer AUTHENTICATION, never protocol version.
     *
     * @param bool $verifyTls True to enforce certificate verification, false
     *     only for the documented self-hosted-proxy escape hatch.
     *
     * @return array{ssl: array<string, mixed>} A complete `ssl` stream context.
     */
    private static function tlsContext(bool $verifyTls): array
    {
        return ['ssl' => [
            'verify_peer' => $verifyTls,
            'verify_peer_name' => $verifyTls,
            'allow_self_signed' => !$verifyTls,
            'SNI_enabled' => true,
            'peer_name' => self::API_HOST,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]];
    }

    /**
     * Record a back-off window from a 429/503 response's Retry-After header
     * (extracted from a Workerman Response object).
     *
     * RFC 9110 allows two forms and both are honored: delta-seconds
     * (`Retry-After: 30`) and an HTTP-date (`Retry-After: Wed, 21 Oct 2026
     * 07:28:00 GMT`), parsed strictly against the RFC 7231 fixed shape —
     * deliberately NOT a loose `strtotime()` grammar, which accepts relative
     * junk a server should never send.
     *
     * Malformed and non-canonical dates — weekday contradicting the calendar
     * fields, stray spacing — are refused exactly like unparseable ones: the
     * parse must reproduce the header verbatim on a canonical RFC 7231
     * re-render to be accepted.
     *
     * The recorded delay is bounded: non-finite numeric strings (e.g.
     * `1e999`, which overflows to INF), unparseable dates and dates already
     * in the past fall back to the default interval, and finite values are
     * clamped into [0, {@see MAX_RETRY_AFTER_SEC}] before they reach
     * {@see enforceRateLimit()} — a single header must never be able to park
     * a resident worker for an arbitrary duration.
     *
     * @param Response $response Workerman HTTP Response object.
     *
     * @return void
     */
    private function recordRetryAfterFromResponse(Response $response): void
    {
        $delaySeconds = self::RATE_LIMIT_INTERVAL_SEC;

        $retryAfter = $response->getHeaderLine('Retry-After');
        if ($retryAfter !== '') {
            if (is_numeric($retryAfter)) {
                $candidate = (float) $retryAfter;
                if (is_finite($candidate)) {
                    $delaySeconds = min(max($candidate, 0.0), self::MAX_RETRY_AFTER_SEC);
                }
            } else {
                // HTTP-date form: the header names an ABSOLUTE wall instant,
                // so its distance must be measured against the epoch clock
                // (`time()`), never the monotonic base — the two origins are
                // unrelated and mixing them yields a meaningless delta. The
                // resulting distance is then bridged onto the monotonic base
                // below ($until = clock() + delay), keeping every deadline
                // comparison single-base. A past date means the server already
                // released us, so keep the safe default.
                // The timezone argument is REQUIRED, not decorative: RFC 7231
                // dates are by definition GMT, but createFromFormat's `\G\M\T`
                // is a literal — without an explicit UTC the wall-clock
                // fields would be read in the host timezone, shifting every
                // instant by the host offset (a +14400s "wait" in NY).
                $when = \DateTimeImmutable::createFromFormat(
                    \DateTimeInterface::RFC7231,
                    $retryAfter,
                    new \DateTimeZone('UTC')
                );
                // Strictness made real (PG-060): createFromFormat resolves a
                // contradictory weekday by shifting the DAY forward to the
                // next date matching the named weekday — silently yielding a
                // different instant than the calendar fields describe. A
                // truthful RFC 7231 parse must be canonical: accept the
                // result only when the formatted round-trip reproduces the
                // header verbatim. Contradictory or non-canonical dates then
                // take the same safe-default path as unparseable ones.
                if ($when !== false && $when->format(\DateTimeInterface::RFC7231) === $retryAfter) {
                    $candidate = (float) ($when->getTimestamp() - time());
                    if (is_finite($candidate) && $candidate > 0.0) {
                        $delaySeconds = min($candidate, self::MAX_RETRY_AFTER_SEC);
                    }
                }
            }
        }

        $until = ($this->clock)() + $delaySeconds;
        if ($until > $this->retryAfterUntil) {
            $this->retryAfterUntil = $until;
        }
    }

    /**
     * Sleep, if necessary, so consecutive API requests stay below the rate
     * limit and honour any recorded `Retry-After` back-off.
     *
     * Uses the injected sleep (Workerman's Timer::sleep() by default) so the
     * pause yields to the event loop rather than blocking the worker under the
     * Swoole runtime. The yield is HOOK-CONDITIONAL (phlix-myanimelist-001):
     * unhooked workers are refused upstream by the regime gate in
     * {@see httpGetJson()} — this method's only call path — so a real 429
     * back-off can never park a worker for the delay on its own thread.
     *
     * @return void
     */
    private function enforceRateLimit(): void
    {
        $now = ($this->clock)();

        // Reserve this caller's slot BEFORE yielding: the next permitted
        // instant honours both the inter-request interval and any recorded
        // Retry-After deadline — all terms are readings on the monotonic
        // base, so they remain comparable across any clock step. Publishing
        // it synchronously means a concurrent caller entering while we sleep
        // computes its own slot after ours.
        $observedDeadline = $this->retryAfterUntil;
        $next = max($now, $this->lastRequestTimestamp + self::RATE_LIMIT_INTERVAL_SEC, $observedDeadline);
        $this->lastRequestTimestamp = $next;

        $wait = $next - $now;
        if ($wait > 0.0) {
            try {
                ($this->timerSleep)($wait);
            } catch (\Throwable $e) {
                // Preserve the never-throw posture of the lookup path.
                $this->logger?->debug('MAL rate-limit sleep failed: ' . $this->scrubForLog($e->getMessage()));
            }
        }

        // Clear the back-off only if it is still the deadline we observed; a
        // newer 429/503 recorded while we slept must survive.
        if ($observedDeadline > 0.0 && $this->retryAfterUntil === $observedDeadline) {
            $this->retryAfterUntil = 0.0;
        }
    }

    // -------------------------------------------------------------------------
    // Private: Title Lookup
    // -------------------------------------------------------------------------

    /**
     * Internal: find a MAL anime ID by title via the search endpoint.
     *
     * Thin wrapper over {@see searchRankedCandidates()}: the single-winner
     * answer is the head of the ranked list. Scoring (all available titles:
     * main + English + Japanese + synonyms, exact > prefix > contains) and
     * the {@see MIN_MATCH_SCORE} boundary table live on
     * {@see scoreSearchResults()}, which the page walk delegates to.
     *
     * @param string $title Anime title to search for (already door-guarded).
     *
     * @return int|null Best-scoring MAL anime ID, or null if no match found.
     */
    private function findIdByTitleInternal(string $title): ?int
    {
        $ranked = $this->searchRankedCandidates($title);

        return $ranked === [] ? null : $ranked[0]['id'];
    }

    /**
     * Walk the search pages and return every floor-clearing candidate.
     *
     * The wire contract (phlix-myanimelist-012): MAL ranks by popularity and
     * caps `limit` at {@see SEARCH_LIMIT}, so an exact-title match ranked 11th
     * or lower used to be truncated away before the scorer ever saw it, and
     * `paging.next` was ignored entirely. This walks page 1 through at most
     * {@see SEARCH_MAX_PAGES} pages (following server-advertised `paging.next`
     * links, host-pinned via {@see nextPageUrl()}) and merges every
     * floor-clearing row into one score-ranked list, best first; an exact
     * match short-circuits further paging because no band can outrank it.
     *
     * Page turns are still ordinary {@see httpGetJson()} calls, so each
     * consumes exactly one slot of the 1/s limiter and each honors the
     * transport's failure semantics: a null page (error or no body) ends the
     * walk with whatever earlier pages produced.
     *
     * @param string $title Anime title to search for (already door-guarded).
     *
     * @return list<array{id: int, title: string, score: int}> Ranked best-first.
     */
    private function searchRankedCandidates(string $title): array
    {
        $url = self::API_BASE . '/anime?q=' . rawurlencode($title)
            . '&limit=' . self::SEARCH_LIMIT . '&fields=id,title,alternative_titles';
        $visited = [$url => true];
        /** @var array<int, array{id: int, title: string, score: int}> $map */
        $map = [];

        for ($page = 1; $page <= self::SEARCH_MAX_PAGES; $page++) {
            $response = $this->httpGetJson($url);
            if ($response === null) {
                break;
            }

            $scored = $this->scoreSearchPage($response, $title);
            $exact = $scored['exact'];
            $rows = $scored['rows'];
            foreach ($rows as $row) {
                $id = $row['id'];
                // First wire occurrence wins; a cross-page repeat is the same
                // advertisement of the same entry, and ties keep wire order
                // because usort is stable since PHP 8.0.
                $map[$id] ??= $row;
            }

            if ($exact !== null) {
                $map[$exact['id']] = $exact;
                // An exact match dominates every band — paging further could
                // only reorder rows beneath it, so stop on the wire.
                break;
            }

            $next = $this->nextPageUrl($response);
            if ($next === null || isset($visited[$next])) {
                // Absent, off-host, malformed, or looping: honest stop.
                break;
            }
            $visited[$next] = true;
            $url = $next;
        }

        $ranked = array_values($map);
        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $ranked;
    }

    /**
     * Extract the next-page URL a search response advertises, if trustworthy.
     *
     * `paging.next` is remote-controlled bytes, and every follow inherits the
     * `X-MAL-CLIENT-ID` header — so it is accepted only as an absolute https
     * URL on the pinned API host. This mirrors the transport's
     * `allow_redirects = false` posture and the scheme allowlist of
     * phlix-myanimelist-022: a hostile or misconfigured payload can never
     * turn a page turn into a client-id leak to another origin.
     *
     * @param array<string, mixed> $response Decoded search JSON from MAL.
     *
     * @return string|null Absolute on-host next URL, or null to stop paging.
     */
    private function nextPageUrl(array $response): ?string
    {
        $paging = $response['paging'] ?? null;
        if (!is_array($paging)) {
            return null;
        }

        $next = $paging['next'] ?? null;
        if (!is_string($next) || $next === '') {
            return null;
        }

        $parts = parse_url($next);
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['host'] ?? null) !== self::API_HOST
        ) {
            $this->logger?->debug(
                'MAL paging.next refused (off-host or non-https): ' . $this->scrubForLog($next)
            );

            return null;
        }

        return $next;
    }

    /**
     * Score one search page: the exact winner (first one) and floor-clearing rows.
     *
     * @param array<string, mixed> $response Decoded search JSON from MAL.
     * @param string               $query    Original search query (user intent).
     *
     * @return array{
     *     exact: array{id: int, title: string, score: int}|null,
     *     rows: list<array{id: int, title: string, score: int}>
     * }
     */
    private function scoreSearchPage(array $response, string $query): array
    {
        $data = $response['data'] ?? null;
        if (!is_array($data) || $data === []) {
            return ['exact' => null, 'rows' => []];
        }

        $queryLower = mb_strtolower($query, 'UTF-8');
        $queryLen = mb_strlen($queryLower, 'UTF-8');

        $exact = null;
        $rows = [];

        foreach ($data as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $node = $entry['node'] ?? null;
            if (!is_array($node) || !isset($node['id'])) {
                continue;
            }

            $id = is_numeric($node['id']) ? (int) $node['id'] : 0;
            if ($id <= 0) {
                // No usable MAL id: non-numeric, zero or negative nodes can
                // never be fetched for details — scoring them would let a
                // junk row win and surface id 0 to the caller.
                continue;
            }

            // Collect all titles for this candidate
            $titles = [];

            // Main title
            if (isset($node['title']) && is_string($node['title']) && $node['title'] !== '') {
                $titles[] = $node['title'];
            }

            // Alternative titles
            $altTitles = is_array($node['alternative_titles'] ?? null) ? $node['alternative_titles'] : [];
            if (isset($altTitles['en']) && is_string($altTitles['en']) && $altTitles['en'] !== '') {
                $titles[] = $altTitles['en'];
            }
            if (isset($altTitles['ja']) && is_string($altTitles['ja']) && $altTitles['ja'] !== '') {
                $titles[] = $altTitles['ja'];
            }
            if (isset($altTitles['synonyms']) && is_array($altTitles['synonyms'])) {
                foreach ($altTitles['synonyms'] as $synonym) {
                    if (is_string($synonym) && $synonym !== '') {
                        $titles[] = $synonym;
                    }
                }
            }

            // Score this candidate's titles
            $candidateScore = $this->scoreCandidateTitles($titles, $queryLower, $queryLen);

            // Advertised title for the seam (a malformed node may lack one —
            // the string-gated main title, never a mixed cast).
            $nodeTitle = isset($node['title']) && is_string($node['title']) ? $node['title'] : '';

            if ($candidateScore === -1) {
                // Exact match found — first one wins outright (legacy
                // short-circuit semantics), while the walk continues so the
                // candidates seam still sees this page's runner-up rows.
                $exact ??= [
                    'id' => $id,
                    'title' => $nodeTitle,
                    'score' => self::EXACT_CANDIDATE_SCORE,
                ];
                continue;
            }

            // Floor half (phlix-myanimelist-011): keep only a confident
            // score, not "any positive score" — see the boundary table on
            // {@see scoreSearchResults()}.
            if ($candidateScore >= self::MIN_MATCH_SCORE) {
                $rows[] = [
                    'id' => $id,
                    'title' => $nodeTitle,
                    'score' => $candidateScore,
                ];
            }
        }

        return ['exact' => $exact, 'rows' => $rows];
    }

    /**
     * Score each search result against all its titles and return the best match.
     *
     * MAL search returns results ranked by popularity, which may not correspond
     * to the user's intent when querying by a subtitle, short name, or
     * alternative title. This method evaluates every candidate across all of its
     * available titles (main, English, Japanese, synonyms) using the
     * exact/prefix/contains scoring algorithm:
     *
     * - Exact match (case-insensitive): return immediately (highest confidence)
     * - Prefix match (query starts title): score = 800 - |query_len - title_len|
     * - Contains match (query inside title): score = 600 - |query_len - title_len|
     *
     * Best-match floor (phlix-myanimelist-011) — the boundary table. Bands
     * subtract only the length delta from 800/600, so ANY positive score
     * used to win; the floor gates both doors and every band:
     *
     * | trimmed query < 2 bytes  | refused at the live door        |
     * |                          | ({@see findIdByTitle()}) — the  |
     * |                          | mirrored extractAnimeName()     |
     * |                          | guard; 'g' would otherwise      |
     * |                          | score 783 vs "Ghost in the      |
     * |                          | Shell" via the prefix band.     |
     * | exact title match        | immediate winner, floor-exempt. |
     * | prefix / reverse-prefix  | accepted at >= 580 (needs a     |
     * |                          | 220-char delta to fail — no     |
     * |                          | realistic title is that far).   |
     * | contains / rev-contains  | accepted at >= 580: title must  |
     * |                          | stay within 20 chars of the     |
     * |                          | query; deep junk ('gto' inside  |
     * |                          | a 28-char title, 600-25=575)    |
     * |                          | now returns null.               |
     * | best score < 580         | null — no confident match.      |
     *
     * {@see MIN_QUERY_LENGTH_BYTES} and {@see MIN_MATCH_SCORE} are the two
     * halves of this floor; 2-char legitimate titles and synonyms (e.g. the
     * "CB" reverse-prefix at 790) sit far above both lines.
     *
     * The node walk lives on {@see scoreSearchPage()}; this method is the
     * single-response scorer (and the `?int` contract the unit tests pin).
     * The live search path reaches the same policy through
     * {@see searchRankedCandidates()}, which applies it across pages.
     *
     * Response shape: `{ "data": [ { "node": { "id", "title", "alternative_titles": {en, ja, synonyms} } }, ... ] }`.
     *
     * @internal Test seam (PG-177 family): the single-response scorer stays
     *           reachable for the boundary-table pins below; production reads
     *           the same policy through {@see scoreSearchPage()} inside the
     *           page walk. Protected, not private, because the live path no
     *           longer calls it — this method's callers are the pins.
     *
     * @param array<string, mixed> $response Decoded search JSON from MAL.
     * @param string              $query    Original search query (user intent).
     *
     * @return int|null Highest-scoring MAL ID, or null when no candidate matches.
     */
    protected function scoreSearchResults(array $response, string $query): ?int
    {
        $page = $this->scoreSearchPage($response, $query);
        if ($page['exact'] !== null) {
            return $page['exact']['id'];
        }

        $rows = $page['rows'];
        usort($rows, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $rows === [] ? null : $rows[0]['id'];
    }

    /**
     * Score a single candidate's titles against the query.
     *
     * Matching is symmetric (PG-172): the query sitting inside/starting the
     * title and the title sitting inside/starting the query score on the
     * same 800-prefix / 600-contains bands, length-difference-penalized.
     *
     * @param array<int, string> $titles      All titles for this candidate.
     * @param string             $queryLower  Lowercased query string.
     * @param int                $queryLen    Length of the lowercased query.
     *
     * @return int -1 on exact match (signal to stop searching), >0 score
     *     for prefix/contains matches, 0 when no match.
     */
    private function scoreCandidateTitles(array $titles, string $queryLower, int $queryLen): int
    {
        $bestScore = 0;

        foreach ($titles as $title) {
            $titleLower = mb_strtolower($title, 'UTF-8');
            $titleLen = mb_strlen($titleLower, 'UTF-8');

            // Exact match (case-insensitive) — checked FIRST, before prefix
            if ($titleLower === $queryLower) {
                return -1;
            }

            // Prefix match: query starts the title
            if (str_starts_with($titleLower, $queryLower)) {
                $score = 800 - abs($queryLen - $titleLen);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }
            }

            // Contains match: query inside title
            if (str_contains($titleLower, $queryLower)) {
                $score = 600 - abs($queryLen - $titleLen);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }
            }

            // PG-172: symmetric bands. A registered title that is itself the
            // query's prefix or substring used to score zero, so the
            // sequel-shaped lookup ("One Piece TV" against candidate
            // "One Piece") silently lost the match. Mirroring the forward
            // bands at the same strengths fixes that. An EMPTY title is
            // never a reverse prefix of any query — without the guard, one
            // blank alternative-title entry would make its candidate score
            // 800 - |queryLen| against EVERY query.
            if ($titleLower !== '') {
                if (str_starts_with($queryLower, $titleLower)) {
                    $score = 800 - abs($queryLen - $titleLen);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                    }
                }

                if (str_contains($queryLower, $titleLower)) {
                    $score = 600 - abs($queryLen - $titleLen);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                    }
                }
            }
        }

        return $bestScore;
    }

    // -------------------------------------------------------------------------
    // Private: Anime Details Fetch & Parse
    // -------------------------------------------------------------------------

    /**
     * Fetch full anime details from MAL by ID.
     *
     * @param int $malId MAL anime ID.
     *
     * @return array<string, mixed>|null Parsed anime data or null on failure.
     */
    private function fetchAnimeDetails(int $malId): ?array
    {
        $url = self::API_BASE . '/anime/' . $malId . '?fields=' . self::DETAIL_FIELDS;

        $response = $this->httpGetJson($url);
        if ($response === null) {
            return null;
        }

        return $this->parseAnimeResponse($response);
    }

    /**
     * Canonicalise a candidate MAL anime ID to a positive int, or null.
     *
     * The single numeric source of truth for "is this a usable MAL id",
     * shared by {@see parseAnimeResponse()}'s response gate and the
     * host-facing adapter's external-id parse. The old `is_numeric` gate
     * laundered `'1.5'` into 1 and `'1e3'` into 1000, rebinding a fetched
     * record to the wrong rows (phlix-myanimelist-018); the old `ctype_digit`
     * gate had no width cap, so a 30-digit run cast to a PHP_INT_MAX
     * saturation and was fetched anyway (phlix-myanimelist-017).
     *
     * Accepted: an int in `1..MAX_MAL_ID_VALUE`, or a plain decimal string of
     * at most {@see MAX_MAL_ID_DIGITS} digits whose value is positive —
     * `'007'` is 7, because leading zeros are host-side padding, not a lie
     * about magnitude. Rejected: floats and exponent notation (`21.0`
     * included — a MAL id that arrives as a float arrived corrupt), signed
     * or whitespace-padded numeric strings, zero, negatives, and anything
     * wider than the cap.
     *
     * @param mixed $value Candidate id from a wire payload or host input.
     *
     * @return int|null Canonical id, or null when the value is not usable.
     */
    public static function canonicalMalId(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value > 0 && $value <= self::MAX_MAL_ID_VALUE) ? $value : null;
        }

        if (!is_string($value) || strlen($value) > self::MAX_MAL_ID_DIGITS || !ctype_digit($value)) {
            return null;
        }

        $malId = (int) $value;
        return $malId > 0 ? $malId : null;
    }

    /**
     * Parse a MAL anime-details response into a flat structured array.
     *
     * Pulls each field out of the raw JSON with null-safe fallbacks so
     * mapToMetadataReturn() can rely on a stable internal key set.
     *
     * @param array<string, mixed> $raw Decoded anime-details JSON.
     *
     * @return array<string, mixed>|null Parsed fields or null when there is
     *     no usable ID.
     */
    private function parseAnimeResponse(array $raw): ?array
    {
        // The docblock contract, enforced through the canonical id domain:
        // no usable ID -> null. MAL ids are 1-based naturals bounded by
        // MAX_MAL_ID_DIGITS, so '1.5' and '1e3' are refused outright rather
        // than laundered into 1/1000, and an oversized digit run cannot
        // sneak past as a saturating cast (phlix-myanimelist-017/-018).
        $malId = self::canonicalMalId($raw['id'] ?? null);
        if ($malId === null) {
            return null;
        }

        $altTitles = is_array($raw['alternative_titles'] ?? null) ? $raw['alternative_titles'] : [];

        $synonyms = [];
        if (isset($altTitles['synonyms']) && is_array($altTitles['synonyms'])) {
            foreach ($altTitles['synonyms'] as $synonym) {
                if (is_string($synonym) && $synonym !== '') {
                    $synonyms[] = $synonym;
                }
            }
        }

        $enTitle = isset($altTitles['en']) && is_string($altTitles['en']) && $altTitles['en'] !== ''
            ? $altTitles['en']
            : null;
        $jaTitle = isset($altTitles['ja']) && is_string($altTitles['ja']) && $altTitles['ja'] !== ''
            ? $altTitles['ja']
            : null;

        $mainPicture = is_array($raw['main_picture'] ?? null) ? $raw['main_picture'] : [];
        // Scheme allowlist (phlix-myanimelist-022): only a non-empty `https://`
        // URL survives — MAL's CDN is https-only, so anything else (`http:`,
        // `data:`, `javascript:`, a bare relative path) is hostile or corrupt
        // payload and is dropped here rather than forwarded to hosts. The
        // empty-string law rides inside httpsUrl(): '' must fall through to
        // the `??` fallbacks, never paint "poster exists but is blank".
        $pictureLarge = $this->httpsUrl($mainPicture['large'] ?? null);
        $pictureMedium = $this->httpsUrl($mainPicture['medium'] ?? null);

        $genres = [];
        if (isset($raw['genres']) && is_array($raw['genres'])) {
            foreach ($raw['genres'] as $genre) {
                if (is_array($genre) && isset($genre['name']) && is_string($genre['name'])
                    && $genre['name'] !== ''
                ) {
                    $genres[] = $genre['name'];
                }
            }
        }

        $studio = null;
        if (isset($raw['studios']) && is_array($raw['studios']) && $raw['studios'] !== []) {
            $firstStudio = $raw['studios'][0] ?? null;
            if (is_array($firstStudio) && isset($firstStudio['name']) && is_string($firstStudio['name'])) {
                $studio = $firstStudio['name'];
            }
        }

        // MAL's adult `rating` classification (g, pg-13, r-17, rx) — requested
        // via DETAIL_FIELDS and surfaced for host-side gating. Distinct from
        // the mean user score, which the internal 'rating' key already holds.
        $adultRating = isset($raw['rating']) && is_string($raw['rating']) && $raw['rating'] !== ''
            ? $raw['rating']
            : null;

        // Parse year from start_date "YYYY-MM-DD" or "YYYY"
        $year = null;
        if (isset($raw['start_date']) && is_string($raw['start_date']) && strlen($raw['start_date']) >= 4) {
            $yearStr = substr($raw['start_date'], 0, 4);
            if (ctype_digit($yearStr)) {
                $year = (int) $yearStr;
            }
        }

        $title = isset($raw['title']) && is_string($raw['title']) ? $raw['title'] : '';

        return [
            // Canonicalised by the gate at the top of this method.
            'id'             => $malId,
            'title'          => $title,
            'en_title'       => $enTitle,
            'ja_title'       => $jaTitle,
            'synonyms'       => $synonyms,
            'synopsis'       => isset($raw['synopsis']) && is_string($raw['synopsis']) && $raw['synopsis'] !== ''
                ? $raw['synopsis']
                : null,
            'year'           => $year,
            'genres'         => $genres,
            'rating'         => isset($raw['mean']) && is_numeric($raw['mean']) ? (float) $raw['mean'] : null,
            'vote_count'     => isset($raw['num_scoring_users']) && is_numeric($raw['num_scoring_users'])
                ? (int) $raw['num_scoring_users']
                : null,
            'poster_url'     => $pictureLarge ?? $pictureMedium,
            'fanart_url'     => $this->extractFanartUrl($raw),
            'episodes'       => isset($raw['num_episodes']) && is_numeric($raw['num_episodes'])
                ? (int) $raw['num_episodes']
                : null,
            'media_type'     => isset($raw['media_type']) && is_string($raw['media_type'])
                ? $raw['media_type']
                : null,
            'status'         => isset($raw['status']) && is_string($raw['status']) ? $raw['status'] : null,
            'studio'         => $studio,
            'adult_rating'   => $adultRating,
            'episode_length' => isset($raw['average_episode_duration']) && is_numeric($raw['average_episode_duration'])
                ? (int) $raw['average_episode_duration']
                : null,
        ];
    }

    /**
     * Derive a fanart/backdrop URL from a MAL anime's additional `pictures`.
     *
     * MAL's `main_picture` is the poster; the `pictures` array carries extra
     * artwork. We take the first entry (preferring its large size) as fanart,
     * and only when it passes the https scheme allowlist (httpsUrl()).
     *
     * @param array<string, mixed> $raw Decoded anime-details JSON.
     *
     * @return string|null First additional picture URL, or null when absent.
     */
    private function extractFanartUrl(array $raw): ?string
    {
        if (!isset($raw['pictures']) || !is_array($raw['pictures']) || $raw['pictures'] === []) {
            return null;
        }

        $first = $raw['pictures'][0] ?? null;
        if (!is_array($first)) {
            return null;
        }

        $large = $this->httpsUrl($first['large'] ?? null);
        if ($large !== null) {
            return $large;
        }

        $medium = $this->httpsUrl($first['medium'] ?? null);
        if ($medium !== null) {
            return $medium;
        }

        return null;
    }

    /**
     * Enforce the mapper's image-URL scheme allowlist.
     *
     * Defense-in-depth for phlix-myanimelist-022: MAL's CDN serves artwork
     * over https only, so a picture field carrying any other scheme
     * (`http:`, `data:`, `javascript:`, a scheme-relative or bare relative
     * path) indicates a hostile or corrupted payload. Such values are
     * dropped here, at the single boundary where upstream artwork enters the
     * internal metadata shape, instead of reaching hosts that render them.
     * The prefix test is strict-lowercase on purpose: `HTTPS://` is not a
     * value MAL ever emits, and fail-closed is the safe reading.
     *
     * @param mixed $value Raw picture-field value from decoded MAL JSON.
     *
     * @return string|null The URL when it is a non-empty `https://` URL, else null.
     */
    private function httpsUrl(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        if (!str_starts_with($value, 'https://')) {
            return null;
        }

        return $value;
    }

    // -------------------------------------------------------------------------
    // Private: Filename Parsing
    // -------------------------------------------------------------------------

    /**
     * Extract a likely anime title from a file path.
     *
     * Uses heuristics: strips S##E## patterns, group tags, file extensions,
     * resolution suffixes, etc.
     *
     * @deprecated since v0.3.0 — exercised only by the legacy
     *     {@see lookup()} path the host no longer calls (PG-057); removal is
     *     planned for v0.4.0 together with it.
     *
     * @param string $filePath Absolute path to media file.
     *
     * @return string|null Extracted title or null if no clear match.
     */
    private function extractAnimeName(string $filePath): ?string
    {
        /** @var string $filename pathinfo() returns string|false, never null for PATHINFO_FILENAME */
        $filename = pathinfo($filePath, PATHINFO_FILENAME) ?: '';

        // Every strip coerces its result to string: preg_replace() returns
        // null only on a PCRE runtime error, and (string) null === '' —
        // byte-identical to the per-step `?? ''` hedges these lines carried
        // (PG-058). Subjects are therefore string by construction.
        // Strip common release group patterns: [GroupName], (TX), (...)
        $clean = (string) preg_replace('/\[[^\]]+\]/', '', $filename);
        $clean = (string) preg_replace('/\(TX\)/', '', $clean);
        $clean = (string) preg_replace('/\([^\)]+\)/', '', $clean);

        // Strip episode patterns: S01E02, 01x02, Episode 01, Episode.01
        // (standalone episode strip happens AFTER resolution/codec/source strip below).
        // PG-172: the previous per-letter-optional construction
        // ([Ee]p?[i]?[t]?[.]?) could never cross the 'sode' remainder or a
        // space separator, so the very "Episode 01" form this comment
        // promises survived polluted ("Show Episode 01" → "Show Episode"
        // after the later trailing-number shave). Word-form alternatives
        // under a separator class — with 'e'/'ep' still covering the short
        // 'E13'/'EP04' corpus shapes — make the claimed behavior real.
        $clean = (string) preg_replace('/[Ss]\d{1,2}[Ee]\d{1,4}/', '', $clean);
        $clean = (string) preg_replace('/\d{1,2}[Xx]\d{1,4}/', '', $clean);
        $clean = (string) preg_replace('/(?:^|[.\-_ ])(?:episode|ep|e)[ ._-]*\d{1,4}\b/i', '', $clean);

        // Strip common suffixes: 720p, 1080p, BluRay, HDTV, etc.
        // MUST run before standalone-episode strip so episode numbers become genuinely trailing
        $clean = (string) preg_replace(
            '/(720p|1080p|2160p|480p|BluRay|BRRip|HDRip|HDTV|DVDRip|x264|x265|HEVC|AAC|AC3)/i',
            '',
            $clean
        );

        // Collapse any consecutive dots left behind by resolution/codec stripping
        // (e.g. ".720p.BluRay.x264" → "..." then → ".")
        $clean = (string) preg_replace('/\.{2,}/', '.', $clean);

        // Strip year patterns: (2016), trailing 2001/2023
        $clean = (string) preg_replace('/\(\d{4}\)/', '', $clean);
        $clean = (string) preg_replace('/\s+\d{4}$/', '', $clean);

        // Strip resolution and codec patterns (e.g. 1920x1080)
        $clean = (string) preg_replace('/\d{3,4}[xX]\d{3,4}/', '', $clean);

        // Strip leading/trailing dashes, dots, underscores, spaces
        // Must happen BEFORE standalone-episode strip so trailing separators don't block episode detection
        $clean = trim($clean, '.-_ ');

        // Strip standalone episode numbers: leading separator before 1-4 digits at end
        // Now genuinely trailing after resolution/codec/source has been stripped
        $clean = (string) preg_replace('/[.\- ][0-9]{1,4}$/', '', $clean);

        // Re-trim: the strips above (episode number most visibly) detach text
        // from the right end and can leave a dangling separator —
        // 'My Hero Academia - 05' becomes 'My Hero Academia -' here, which the
        // pre-episode trim (running BEFORE these strips) could not have caught.
        // Without this, the dangling ' -' rides into the MAL query verbatim.
        $clean = trim($clean, '.-_ ');

        // Replace remaining dots with spaces (common in anime filenames)
        $clean = str_replace('.', ' ', $clean);

        // If result is too short or looks like garbage, skip
        if (strlen($clean) < 2) {
            return null;
        }

        return $clean;
    }

    // -------------------------------------------------------------------------
    // Private: Response Mapping
    // -------------------------------------------------------------------------

    /**
     * Map a parsed MAL anime array to the detail-payload return contract.
     *
     * Shared {@see \Phlix\Plugin\MetadataSourceInterface} getDetails() law:
     * the returned map carries ONLY resolved keys — "never a partially
     * `null`-filled map (absent keys signal 'this source has no value')".
     * Present-null/false-empty entries would make host `array_key_exists`
     * consumers see data that does not exist (finding phlix-myanimelist-006).
     *
     * Key ORDER and the values of resolved keys are unchanged from the former
     * 17-fixed-key shape: the filter below drops a key exactly when its value
     * would have been null, '' or [], so every present key is byte-identical.
     *
     * @param array<string, mixed> $anime Parsed from parseAnimeResponse().
     *     Every key read below is set by that boundary (PG-058), so values
     *     are trusted as-is — no post-condition coalescing.
     *
     * @return array<string, mixed> Mapped metadata; unresolved fields absent.
     *     `mal_id` is always present (parseAnimeResponse gates it positive).
     */
    private function mapToMetadataReturn(array $anime): array
    {
        /** @var string $title */
        $title = $anime['title'];
        /** @var string|null $enTitle */
        $enTitle = $anime['en_title'];
        /** @var string|null $jaTitle */
        $jaTitle = $anime['ja_title'];
        /** @var array<int, string> $synonyms */
        $synonyms = $anime['synonyms'];

        // Build the title list: primary, English, Japanese, synonyms (de-duplicated)
        $allTitles = array_filter(array_merge(
            [$title],
            $enTitle !== null ? [$enTitle] : [],
            $jaTitle !== null ? [$jaTitle] : [],
            $synonyms
        ));

        /** @var array<string, mixed> $mapped */
        $mapped = [
            'title'         => $title,
            'original_name' => $jaTitle ?? ($title !== '' ? $title : null),
            'overview'      => $anime['synopsis'],
            'year'          => $anime['year'],
            'genres'        => $anime['genres'],
            'rating'        => $anime['rating'],
            'vote_count'    => $anime['vote_count'],
            'poster_url'    => $anime['poster_url'],
            'fanart_url'    => $anime['fanart_url'],
            'episodes'      => is_int($anime['episodes']) && $anime['episodes'] > 0 ? $anime['episodes'] : null,
            'type'          => $this->mapType($anime['media_type']),
            'mal_id'        => $anime['id'],
            'titles'        => array_values(array_unique($allTitles)),
            'status'        => $this->mapStatus($anime['status']),
            'runtime_ticks' => $this->mapRuntimeTicks($anime['episode_length']),
            'studio'        => $anime['studio'],
            'adult_rating'  => $anime['adult_rating'],
        ];

        // Absent, never present-null: drop unresolved keys (null), false-empty
        // strings ('' title/studio) and empty lists ([] genres/titles) alike.
        return array_filter(
            $mapped,
            static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []
        );
    }

    /**
     * Map a MAL `media_type` value to a normalized type string.
     *
     * Normalization is intentionally pass-through-lowercase: the MAL v2
     * media_type vocabulary (tv, ova, movie, special, ona, music) already
     * arrives lowercase, so the former named match-arms were all identity
     * (PG-059 — documented as prose, not as a no-op table). A future mapping
     * onto the host media-type vocabulary (e.g. MAL tv → host series) belongs
     * HERE, as a real transformation with its own pinned tests.
     *
     * @param mixed $mediaType Raw MAL media_type (e.g. "tv", "movie").
     *
     * @return string|null Normalized type or null when unknown/absent.
     */
    private function mapType(mixed $mediaType): ?string
    {
        if (!is_string($mediaType)) {
            return null;
        }

        if ($mediaType === '') {
            return null;
        }

        return strtolower($mediaType);
    }

    /**
     * Map a MAL `status` value to Phlix's status vocabulary.
     *
     * Mirrors AnidbMetadataProvider's status strings:
     * finished_airing → 'Finished', currently_airing → 'Currently Airing',
     * not_yet_aired → 'Upcoming'.
     *
     * @param mixed $status Raw MAL status string.
     *
     * @return string|null Mapped status or null when unknown/absent.
     */
    private function mapStatus(mixed $status): ?string
    {
        if (!is_string($status)) {
            return null;
        }

        if ($status === '') {
            return null;
        }

        return match (strtolower($status)) {
            'finished_airing'  => 'Finished',
            'currently_airing' => 'Currently Airing',
            'not_yet_aired'    => 'Upcoming',
            default            => null,
        };
    }

    /**
     * Convert a MAL average episode duration (seconds) to runtime ticks.
     *
     * Uses the host tick convention (1 second = 10,000,000 100ns ticks).
     * Durations at or beyond the largest safely-multipliable int are reported
     * as unknown (PG-176): parseAnimeResponse() saturates an out-of-range
     * numeric string to PHP_INT_MAX through its is_numeric cast, and under
     * strict_types an overflowing product would leave this `: ?int` as a
     * TypeError thrown inside the metadata refresh, not a null runtime.
     *
     * @param mixed $seconds Average episode duration in seconds.
     *
     * @return int|null Runtime in ticks, or null when duration is unknown/zero.
     */
    private function mapRuntimeTicks(mixed $seconds): ?int
    {
        if (!is_int($seconds)) {
            return null;
        }

        if ($seconds <= 0) {
            return null;
        }

        if ($seconds > intdiv(PHP_INT_MAX, self::TICKS_PER_SECOND)) {
            return null;
        }

        return $seconds * self::TICKS_PER_SECOND;
    }
}
