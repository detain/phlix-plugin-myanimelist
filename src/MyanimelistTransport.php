<?php

/**
 * HTTP transport collaborator for the MyAnimeList metadata provider.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

use Psr\Log\LoggerInterface;
use Workerman\Http\Client;
use Workerman\Http\Response;
use Workerman\Timer;

/**
 * HTTP transport collaborator for the MyAnimeList metadata provider.
 *
 * Owns every piece of request machinery the provider needed: the
 * httpGetJson()/requestAndWait()/getHttpClient()/tlsContext() transport
 * chain, the in-memory + negative caches, the rate limit and Retry-After
 * accounting, and the coroutine-regime rules (and its probes and latch).
 * Decomposed out of MyanimelistMetadataProvider per phlix-myanimelist-049
 * (S-myanimelist-23); the provider keeps its public surface and the
 * reflection-pinned seams, delegating inward.
 *
 * Internal ticket IDs cited in this file's prose (PG-###, MAL-##, item-5c3)
 * are indexed with one-line topics in `docs/tickets.md`.
 *
 * @internal Implementation detail of MyanimelistMetadataProvider; not part
 *           of the plugin's public surface.
 */
final class MyanimelistTransport
{
    /**
     * MAL API v2 hostname — the TLS peer identity pinned in the stream
     * context built by {@see tlsContext()}.
     */
    public const API_HOST = 'api.myanimelist.net';

    /**
     * Header name carrying the MAL Client ID on every request.
     */
    private const CLIENT_ID_HEADER = 'X-MAL-CLIENT-ID';

    /**
     * HTTP timeout budget in seconds — declared in three places, enforced in
     * two (advertised-vs-real posture, same discipline as the inert
     * per-request `verify_ssl` note in {@see requestAndWait()}).
     *
     * 1. Pool-level read timeout: the client constructor passes it to
     *    workerman/http-client's ConnectionPool, whose periodic sweep closes
     *    any in-use connection idle on a response for longer than this and
     *    fails it with a 'read ... timeout' error. REAL enforcement — on the
     *    VENDOR'S clock, not this one. Every pool stamp is wall-clock
     *    `time()` (`ConnectionPool.php:91` request_time, `:111` idle_time,
     *    `:149` the sweep's own reading, `:256` connect_time) while this
     *    class times every interval on `hrtime()` (the constructor's
     *    monotonic base), so the two clocks coexist and this plugin's timing
     *    law does not reach the pool: an NTP correction or a manual step
     *    ages live connections early or keeps dead ones past their budget,
     *    and a backward step can stall the sweep's age tests outright
     *    (myanimelist-026).
     * 2. Monotonic deadline: {@see requestAndWait()} bounds its cooperative
     *    wait at this value plus one second of grace, measured on the
     *    monotonic clock so a wall-clock step can neither stretch nor
     *    collapse the bound. REAL enforcement — of the WAIT only. The bound
     *    starts where its expression is evaluated, which is AFTER
     *    `Client::request()` has returned: a cold-address request runs
     *    `ConnectionPool::create()` → `AsyncTcpConnection::connect()` →
     *    `stream_socket_client()` synchronously inside that call, and name
     *    resolution happens there, outside this envelope — see
     *    {@see self::HTTP_CONNECT_TIMEOUT_SEC} for the leg it does not cover
     *    either. The envelope is therefore a FLOOR on worst-case latency,
     *    not a ceiling on total request time (myanimelist-015).
     * 3. Per-request `timeout` option on the request array: INERT — the
     *    vendored Request never reads it; only ConnectionPool consults the
     *    pool-level copy. Kept as declarative documentation of intent.
     *
     * Expiry ABANDONS, it never CANCELS: this vendor line has no cancel API,
     * so a lookup that runs the envelope out has already billed its limiter
     * slot and already spent the upstream call — the abandonment arm of
     * {@see requestAndWait()} states what that costs (myanimelist-025).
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
     *
     * The honest reach of that bound (myanimelist-015): it ages the
     * CONNECTING state, and it starts late. `ConnectionPool::create()` calls
     * `$connection->connect()` and stamps `connect_time` only AFTER that
     * returns (`ConnectionPool.php:255-256`), and `connect()` runs
     * `openSocket()` — a single `stream_socket_client()` call handed the
     * HOST (`AsyncTcpConnection.php:336`/`:339`) in which PHP's resolver
     * turns the name into an address. Resolution is bounded by the system
     * resolver's patience, not by this constant, and not by
     * {@see self::HTTP_TIMEOUT_SEC} either, since the plugin's deadline
     * expression is evaluated after the call returns. Under the Swoole hooks
     * the lookup yields to other coroutines instead of parking the worker,
     * but it still sits in FRONT of this call's budget: total latency is
     * resolution plus envelope, which is the floor assumption named on that
     * constant.
     *
     * First-address posture: one `stream_socket_client()` per connection,
     * and PHP dials the FIRST address the resolver returns — no
     * happy-eyeballs, no retry of a second A/AAAA record on failure. A stale
     * AAAA behind a host with no v6 route burns the whole connect budget
     * before v4 is ever attempted; the failure surfaces as a transport error
     * and the lookup answers no-result, and the next lookup resolves and
     * dials first-address again.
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
    public const USER_AGENT = 'phlix-plugin-myanimelist/0.3.0 (+https://github.com/detain/phlix-plugin-myanimelist)';

    /**
     * Minimum interval between API requests in seconds (rate protection).
     *
     * MAL suggests approximately one request per second. The enforcing floor
     * is MACHINE-WIDE since myanimelist-024: every reservation transacts one
     * shared token-bucket file ({@see MyanimelistRateLedger}, flock-guarded,
     * venue-resolved) inside {@see enforceRateLimit()}, so a fleet of N
     * resident workers that wakes at one instant is awarded slots stacked this
     * interval apart — ≈1/s aggregate — instead of each worker's private
     * ledger licensing its own 1/s and presenting the synchronized ~14-deep
     * burst (worker count is config-dependent; the estate-default server pool
     * runs ~14 workers) that the old process-local posture allowed.
     *
     * Honest residuals of the achieved aggregate:
     * - Degradation: when the state file cannot be opened, locked, read or
     *   written, the limiter falls back to the per-process floor — roughly
     *   N/s aggregate, one logged warning naming the path — never to unpaced
     *   issuing.
     * - Scope: the `Retry-After` window ($retryAfterUntil) stays
     *   process-local. A 429/503 parks only the worker that read the header;
     *   the shared bucket caps the fleet's RATE but deliberately does not
     *   broadcast one worker's server-named WINDOW (the law on
     *   {@see MyanimelistRateLedger} states why).
     */
    public const RATE_LIMIT_INTERVAL_SEC = 1.0;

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
     * RFC 7231 IMF-fixdate, e.g. `Sun, 06 Nov 1994 08:49:37 GMT` — the
     * canonical HTTP-date wire format a `Retry-After` header may carry.
     *
     * This is the verbatim value of {@see \DateTimeInterface::RFC7231},
     * which PHP 8.5 deprecates because the format hard-codes GMT and
     * ignores the associated timezone — exactly the behaviour the
     * Retry-After parse below documents and depends on. Spelling the
     * format as a literal keeps that parse/format round-trip identical on
     * every PHP line and sidesteps the deprecation without changing it.
     */
    public const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    /**
     * Upper bound (seconds) on the inline park a rate-limited leader takes
     * inside {@see enforceRateLimit()} before the lookup defers instead of
     * issuing (phlix-myanimelist-017, S-mal-013).
     *
     * A single recorded 429/503 back-off can legitimately name up to
     * {@see MAX_RETRY_AFTER_SEC}; parking every subsequent distinct miss
     * through that whole window, serially per worker, turned one rate-limit
     * event into 5-minute stalls. The leader's park is capped to the same
     * envelope a request itself is given — {@see HTTP_TIMEOUT_SEC} plus the
     * 1 s grace {@see awaitFlight()} allows a joiner. Past the cap the
     * lookup answers null, logged as 'deferred by back-off'; the deferring
     * lookup releases its own unissued reservation (r1: keeping it billed
     * an interval per miss and compounded the lockout without bound),
     * while the recorded deadline survives to gate whoever comes after
     * the window.
     */
    private const RATE_LIMIT_MAX_INLINE_PARK_SEC = self::HTTP_TIMEOUT_SEC + 1.0;

    /**
     * Consecutive {@see self::$timerSleep} throws tolerated before the
     * limiter degrades to REFUSING requests instead of issuing unpaced
     * (phlix-myanimelist-023, S-mal-013).
     *
     * The never-throw lookup posture stays: a lone throw (worker-teardown
     * race, hook edge case) is contained as before and the request
     * proceeds. A PERSISTENT thrower, though, silently degenerates the
     * limiter to zero spacing — fail-open. Counting consecutive throws
     * turns that degradation into a refusal (no-result answer) which
     * self-heals the moment one park actually runs.
     */
    private const RATE_LIMIT_MAX_SLEEP_FAILURES = 3;

    /**
     * Hard ceiling on park rounds inside {@see enforceRateLimit()} — the
     * belt-and-braces bound on the wake re-check loop
     * (phlix-myanimelist-016) for drivers whose clock never advances; the
     * production bound is the {@see RATE_LIMIT_MAX_INLINE_PARK_SEC} budget
     * itself, which defers once a required park would overrun it.
     */
    private const RATE_LIMIT_MAX_PARK_ROUNDS = 4;

    /**
     * How long (seconds) an in-memory cached API response stays fresh.
     *
     * The provider lives in long-lived resident workers; without a TTL a URL
     * fetched once would be served from cache forever, silently defeating the
     * server's `metadata.cache_ttl_hours` policy.
     *
     * Public since S-mal-025: the provider's final-map memo
     * ({@see MyanimelistMetadataProvider::readMapMemo()}) ages against this
     * exact constant so the memo can never outlive the freshness law of the
     * body it was mapped from — one TTL, one clock, two cache layers.
     */
    public const CACHE_TTL_SEC = 3600.0;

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
    public const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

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
     * Dedup window (seconds) for the credential-class warning
     * (myanimelist-063, S-mal-026).
     *
     * 401/403 deliberately stay unbudgeted — every lookup retries them —
     * so a wrong Client ID speaks on every request. The first rejection
     * inside this window logs one distinct class warning; the rest of the
     * window keeps them per-request debug. 60 s mirrors
     * {@see NEGATIVE_CACHE_TTL_SEC}: long enough that a metadata pass
     * stops drowning the signal in its own repetition, short enough that
     * an operator who repaired the client_id sees a fresh failure
     * re-announce itself within a minute.
     */
    private const CREDENTIAL_WARN_WINDOW_SEC = 60.0;

    /**
     * Number of head entries each cache write inspects for expiry.
     *
     * phlix-myanimelist-022 (S-mal-016): a lapsed TTL used to bound only
     * freshness, never residency — the dead entry left memory only when a
     * read of that exact key dropped it or the 512-cap LRU eviction happened
     * to grind to it, one victim per write. So a keyspace that went cold
     * parked stale decoded structures (up to the full 512 × 256 KiB nominal
     * worst case) for the rest of the enable generation, and the disable path
     * ({@see dropState()}) was the only full purge. Every write now sweeps a
     * bounded sample from the insertion-order head of its map — the LRU end,
     * where never-touched entries sink because fresh reads re-insert their
     * hit at the back (phlix-myanimelist-024).
     *
     * The bound keeps the sweep O(1) per write: at 32 entries a fully dead
     * 512-entry map drains in 16 writes, while a fully fresh map pays only
     * 32 expiry comparisons.
     */
    private const EXPIRY_SWEEP_SAMPLE = 32;

    /**
     * Poll interval (seconds) of the cooperative-wait loop that awaits an
     * async HTTP response. 1ms matches the host convention in
     * phlix-server/CLAUDE.md.
     */
    private const WAIT_INTERVAL_SEC = 0.001;


    /**
     * Resolves the provider's current logger at call time; owned by the
     * provider and set by its setLogger().
     *
     * @var \Closure(): ?LoggerInterface
     */
    private \Closure $loggerProvider;

    /**
     * TLS certificate-verification posture, resolved ONCE at the constructor
     * boundary from the `use_ssl_verification` setting — the coercion table
     * is this docblock. Fail-safe: only a genuine boolean `false`
     * disables verification; every other value — absent, null, true, or any
     * mistyped/ambiguous non-bool — resolves to `true`. Consumed by
     * {@see getHttpClient()} when it builds the pooled client's stream
     * context; nothing re-reads the raw settings array afterwards. This is
     * the RAW toggle: the EFFECTIVE posture additionally turns verification
     * ON whenever {@see self::$caBundle} is set — precedence law on that
     * docblock.
     */
    private bool $verifyTls;

    /**
     * CA-bundle trust anchor for the TLS middle rung (phlix-myanimelist-013),
     * resolved ONCE at the constructor boundary from the `ca_bundle`
     * setting: null means the system CA store (absent or blank delivery);
     * any non-null value is a path the provider's settings intake already
     * validated as a readable file.
     *
     * A bundle is an authentication posture, never a relaxation: when set,
     * the effective TLS arm is STRICT — `verify_peer`/`verify_peer_name`
     * stay on with the bundle pinned as the trust anchor — even if the raw
     * {@see self::$verifyTls} toggle arrived as boolean false. A setting
     * that ADDS trust must never be silently cancelled by the verify-off
     * escape hatch, and the hatch's accepted use (a broken system CA store
     * that verifies nothing correctly anyway) is exactly what the bundle
     * repairs — so a private CA never has to trade peer authentication
     * away on this credential-bearing path.
     */
    private ?string $caBundle;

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
     *
     * Only a caller that parks or issues publishes here: a lookup deferred
     * by the bounded-park or degradation arms releases its own reservation
     * instead of compounding owed pacing for a request that never happens
     * (S-mal-013 r1). Every published slot therefore corresponds to a
     * caller that issued or actually ran a park — the pacing ledger can no
     * longer run ahead of the clock without bound.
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
     * Consecutive throws of {@see self::$timerSleep} — one contained throw
     * keeps the never-throw posture, {@see RATE_LIMIT_MAX_SLEEP_FAILURES}
     * in a row degrade the limiter to refusal (phlix-myanimelist-023,
     * S-mal-013). Reset by any park that actually ran.
     */
    private int $rateLimitSleepFailures = 0;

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
     * retained decoded size (phlix-myanimelist-004). Lapsed entries are also
     * dropped opportunistically by {@see sweepExpiredCacheEntries()} on every
     * write, so residency tracks the LIVE keyspace, not merely freshness
     * (phlix-myanimelist-022).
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
     * and 401/403 keep their per-attempt REQUEST for diagnosability — an
     * authentication repair must take effect immediately, not after a TTL
     * (phlix-myanimelist-003 family). Only the credential-class LOG LINE is
     * deduplicated per window (myanimelist-063, S-mal-026; see
     * {@see self::$credentialWarnedUntil}). Cleared with the positive cache
     * on {@see dropState()}.
     *
     * Unlike {@see self::$cache}, reads here never re-insert: entries are
     * fixed-size stamps with an absolute expiry, so FIFO order is enough to
     * police the (shared) count bound. Aged stamps are additionally dropped
     * by {@see sweepExpiredTombstones()} on every 404 write
     * (phlix-myanimelist-022).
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
     * per-URL contract). Dropped by {@see dropState()} like every other
     * per-enable transport state.
     *
     * @var array<string, true>
     */
    private array $inFlight = [];

    /**
     * Enable-generation counter — the disable/re-enable seal (S-mal-005,
     * phlix-myanimelist-006/-007).
     *
     * Bumped by {@see dropState()} on every disable. A {@see httpGetJson()}
     * leader stamps this counter at flight registration and carries the
     * stamp through its response handling: every write the flight can make
     * into per-enable state — its finally-unset in the in-flight map, the
     * positive cache entry, the 404 tombstone, the Retry-After back-off —
     * is refused once the stamp no longer matches the live generation. A
     * leader that was in flight across a disable/re-enable cycle can then
     * neither kill the new enable's re-registered flight for its URL nor
     * leak its stale answer into the fresh generation's cache. Under the
     * cooperative regime the bump and the clears inside dropState() are one
     * atomic window, so the counter needs no locking.
     */
    private int $generation = 0;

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
     * runtime; in an UNHOOKED worker it parks the process for the delay
     * (capped on the leader leg at RATE_LIMIT_MAX_INLINE_PARK_SEC since
     * S-mal-013). That regime is refused upstream by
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
     * regime is refused by {@see coroutineHooksActive()} twice over: the
     * {@see httpGetJson()} gate for the lookup path, and the construction-
     * point check in {@see getHttpClient()} for direct requestAndWait()
     * callers (phlix-myanimelist-001/-004).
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
     * Monotonic instant until which the credential-class (401/403) warning
     * is deduplicated (myanimelist-063, S-mal-026).
     *
     * The first rejection at or after this stamp logs the distinct class
     * warning and opens a fresh {@see CREDENTIAL_WARN_WINDOW_SEC} window;
     * repeats inside the window log per-request debug only. Deliberately
     * NOT cleared by {@see dropState()} or {@see beginEnableCycle()} and
     * never generation-sealed: this is a log-rate throttle, not per-enable
     * correctness state — the window is the only reset, so a disable/
     * re-enable inside a live window cannot double-signal, and a sealed
     * stale flight that DID log its class line still owes the dedup.
     */
    private float $credentialWarnedUntil = 0.0;

    /**
     * Shared HTTP client instance for connection pooling.
     */
    private ?Client $httpClient = null;

    /**
     * Cross-process pacing bucket (myanimelist-024, S-mal-015): the one
     * machine-wide term of the limiter — the next-permitted-instant floor —
     * transacted under flock by {@see enforceRateLimit()}. Resolved from the
     * venue at construction via {@see MyanimelistRateLedger::defaultFromVenue()}:
     * the machine-wide temp-dir file in production, null when the venue
     * declines it (`PHLIX_MAL_RATE_STATE=off` — the unit-test posture, so no
     * test process ever stacks slots against the file the resident fleet is
     * pacing against, and every fake-clock pin stays order-independent).
     *
     * Deliberately NOT cleared by {@see dropState()} and never
     * generation-sealed: the ledger is machine-wide pacing, not per-enable
     * state — a disable/re-enable in one worker must not hand every other
     * worker back the interval it is still owed.
     */
    private ?MyanimelistRateLedger $rateLedger;

    /**
     * Whether the shared-ledger degradation warning has been emitted — once
     * per transport instance, naming the path the fleet failed to share.
     * A log-rate throttle like {@see self::$credentialWarnedUntil}: survives
     * dropState(), because a file that stays unopenable must not re-warn on
     * every single lookup.
     */
    private bool $rateLedgerDegradeWarned = false;


    /**
     * @param string   $clientId     The pre-validated, unmodified Client-ID.
     * @param bool     $verifyTls    The pre-parsed TLS verification toggle.
     * @param \Closure $loggerProvider Resolves the provider's current PSR-3
     *                                 logger at call time — null until the
     *                                 host wires one. Fan-out closure owned by
     *                                 the provider (phlix-myanimelist-049
     *                                 decomposition, S-myanimelist-23).
     * @param ?string  $caBundle     The pre-validated CA-bundle path, or null
     *                               for the system CA store (boundary law on
     *                               {@see self::$caBundle}).
     */
    public function __construct(string $clientId, bool $verifyTls, \Closure $loggerProvider, ?string $caBundle = null)
    {
        $this->clientId = $clientId;
        $this->verifyTls = $verifyTls;
        $this->loggerProvider = $loggerProvider;
        $this->caBundle = $caBundle;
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
        // myanimelist-024: the machine-wide pacing floor, resolved from the
        // venue (law on {@see self::$rateLedger}). null here — the `off`
        // venue — leaves the limiter exactly as process-local as it was
        // before this class existed.
        $this->rateLedger = MyanimelistRateLedger::defaultFromVenue();
    }

    /**
     * Resolves the provider's currently-wired logger, if any.
     */
    private function log(): ?LoggerInterface
    {
        return ($this->loggerProvider)();
    }

    /**
     * Re-arms the regime memo and the warn-once latch at enable time
     * (the provider's onEnable() calls this; S-myanimelist-23).
     */
    public function beginEnableCycle(): void
    {
        $this->coroutineHooksActiveMemo = null;
        $this->coroutineRefusalLogged = false;
    }

    /**
     * Drops the plugin's own per-connection state; the provider's
     * onDisable() calls this (S-myanimelist-23).
     *
     * ## What this cannot release (myanimelist-005)
     *
     * The ID is the current review generation's `myanimelist-005`, landed as
     * step S-mal-006 — not the older `phlix-myanimelist-005` single-flight
     * row indexed in `docs/tickets.md`; the bare ordinals collide across
     * generations, which is why the row below spells the family out.
     *
     * The clears below are the full extent of what this instance is able to
     * let go. Nulling `$httpClient` drops OUR reference to the vendored
     * `Workerman\Http\Client` and the `ConnectionPool` it owns; it does not
     * stop that pool's 1-second sweep timer, and `workerman/http-client`
     * ships no close API to ask it to. The timer is registered as a
     * persistent repeat bound to the pool instance —
     * `Timer::add(1, [$this, 'closeTimeoutConnection'])`
     * (`vendor/workerman/http-client/src/ConnectionPool.php:266`) — so the
     * event loop holds a callable that holds the pool: the pool outlives
     * this method by construction, and so do the pooled TLS sockets it still
     * lists.
     *
     * The only release path is the vendor's own, on the vendor's clock: a
     * sweep tick that BEGINS with both its idle and in-use maps empty
     * deletes its timer (`ConnectionPool.php:144-147`). Connections empty
     * those maps only through the sweep's age tests — idle past
     * `keepalive_timeout` (vendor default 15 s; this plugin does not set it)
     * or in-flight past `connect_timeout` / `timeout`
     * ({@see self::HTTP_CONNECT_TIMEOUT_SEC}, {@see self::HTTP_TIMEOUT_SEC}).
     * Those tests subtract one wall-clock `time()` stamp from another
     * (`ConnectionPool.php:111`, read at `:149` and compared at `:157`,
     * `:175`, `:191`), so the drain runs on the vendor's clock: a backward
     * step holds a pool open past its stated life and a forward step
     * retires it early, whatever this class's hrtime base says
     * (myanimelist-026).
     *
     * So a disable is a reference drop, not a release. A re-enable inside
     * that drain window runs two pools and two 1 Hz sweeps at once, and a
     * pool whose sockets the age tests never retire keeps its sweep ticking
     * for the life of the resident worker — one more per cycle. That is
     * accepted posture, recorded with its mechanism in `docs/tickets.md`;
     * the generation seal below is what makes the overlap harmless to
     * correctness (S-mal-005), not what makes it free.
     */
    public function dropState(): void
    {
        // S-mal-005 (phlix-myanimelist-006/-007): bump the enable generation
        // FIRST. Every in-flight leader stamped the counter at flight
        // registration, so from this instant its finally-unset and its three
        // state writes (cache, tombstone, Retry-After) are refused. The bump
        // and the clears below are one synchronous window — under the
        // cooperative regime no leader can observe a new generation holding
        // old state, or an old generation observing cleared state.
        $this->generation++;

        $this->cache = [];
        // phlix-myanimelist-023: tombstones die with the positive cache — a
        // re-enable must not inherit negative results earned under the
        // previous enable.
        $this->negativeCache = [];
        // phlix-myanimelist-005/-050: in-flight records drop with the rest of
        // the per-enable transport state; a parked leader's unset in its
        // finally is then a harmless no-op.
        $this->inFlight = [];
        // phlix-myanimelist-027: drop OUR reference to the pooled client so a
        // re-enabled same instance builds a fresh transport rather than
        // reusing one opened under the previous enable. This is a reference
        // drop, not a release: the pool's 1 s sweep timer and any socket it
        // still lists survive this line (myanimelist-005 — see the method
        // docblock for the drain mechanics).
        $this->httpClient = null;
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
     * The current reading of the transport's (possibly faked) monotonic clock.
     *
     * Exposed so the provider's final-map memo (phlix-myanimelist-030,
     * S-mal-025) ages against the SAME clock as the response cache it sits
     * above — one fake-clock seam governs both TTLs, and a memo can never
     * outlive the freshness law of the body it was mapped from.
     */
    public function now(): float
    {
        return ($this->clock)();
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
     * Visible test seam for the cross-process pacing ledger (myanimelist-024)
     * — NOT plugin API.
     *
     * Lets tests point two transports at one scratch file (the de-synchronised
     * reservation-window proof) or at a path that cannot be opened (the
     * degradation-to-per-process proof) without touching the machine-wide
     * temp-dir state the venue default names. Null declines the shared leg
     * outright, which is what the `off` venue resolves to in production too.
     *
     * @internal — no production consumer may bind on it.
     */
    public function setRateLedgerForTest(?MyanimelistRateLedger $ledger): void
    {
        $this->rateLedger = $ledger;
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
     * flight, and a leader bound-exceeded await answers no-result. What the
     * map buys is COALESCING, not immunity from re-spend: an await that
     * reaches its bound abandons a leader whose request is already on the
     * wire, so the quota is spent, the leader's late response runs its
     * handler and recycles its connection but caches nothing, and the next
     * lookup re-issues over a round trip the plugin has already paid for
     * (myanimelist-025 — the abandonment arm of {@see requestAndWait()}
     * carries the mechanism). The
     * limiter leg itself can now refuse the leader too (S-mal-013): a park
     * that would overrun the request's deadline envelope defers to null
     * ('deferred by back-off', phlix-myanimelist-017), a caller waking into
     * a newer recorded back-off re-parks against it bounded
     * (phlix-myanimelist-016), and a persistently throwing sleep degrades
     * the limiter to refusal instead of fail-open issuing
     * (phlix-myanimelist-023).
     *
     * @param string $url Absolute MAL API URL (already query-encoded).
     *
     * @return array<string, mixed>|null Decoded JSON object or null on
     *     transport/HTTP/JSON failure.
     *
     * Public on a final class (PG-177, post-decomposition): this is no longer
     * the override seam. When the HTTP leg was decomposed out of the provider
     * (S-myanimelist-23) this class became deliberately final and the seam
     * moved outward: every hermetic network double (the provider suite's
     * anonymous subclasses) replaces the provider's protected shim
     * {@see MyanimelistMetadataProvider::httpGetJson()}, which delegates to
     * this method. New code must not widen the provider's override set
     * without treating it as the provider's API contract.
     */
    public function httpGetJson(string $url): ?array
    {
        $cacheKey = md5($url);

        $memory = $this->readMemoryAnswer($cacheKey);
        if ($memory['hit']) {
            return $memory['value'];
        }

        // phlix-myanimelist-001: coroutine-regime gate. Every wait leg below
        // (enforceRateLimit's Timer::sleep and requestAndWait's deadline-loop
        // tick) assumes runtime hooks make blocking calls yield; without them
        // a lookup parks the RESIDENT worker — 11 s per call, at most the
        // inline-park envelope per recorded back-off (S-mal-013) — instead of honoring the
        // non-blocking MetadataSourceInterface contract. Refuse the regime
        // once, loudly, and short-circuit before a limiter slot is spent.
        // This gate is the lookup path's fail-fast, NOT the only guard:
        // getHttpClient() enforces the same regime check at the client-
        // construction point (phlix-myanimelist-004), so even a direct
        // requestAndWait() call refuses an unhooked worker instead of
        // lazily building a blocking pool. A non-null client here means
        // either a hermetic test double (which replaces the blocking
        // primitives) or an already-live hooked regime (hooks are boot-pinned
        // before the first lookup server-side) — both are safe, the gate is
        // for neither.
        if (!$this->coroutineHooksActive() && $this->httpClient === null) {
            if (!$this->coroutineRefusalLogged) {
                $this->coroutineRefusalLogged = true;
                $this->log()?->warning(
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
                $this->log()?->debug('MAL in-flight wait reached its bound; this lookup answers no-result while the leader flight may still be running');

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

        // S-mal-005: stamp the flight with the live generation, synchronously
        // with the registration, so a disable/re-enable cycle crossing the
        // rest of this flight seals its finally-unset and its response writes
        // against the new generation's state.
        $flightGeneration = $this->generation;
        $this->inFlight[$cacheKey] = true;
        try {
            // S-mal-013: the leader's park is capped to the request's own
            // deadline envelope — a recorded window that outlasts it answers
            // no-result ('deferred by back-off') instead of stalling every
            // distinct miss behind the full Retry-After, and a persistently
            // throwing sleep degrades the limiter to refusal rather than
            // issuing unpaced.
            if (!$this->enforceRateLimit(self::RATE_LIMIT_MAX_INLINE_PARK_SEC)) {
                return null;
            }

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
                $this->log()?->debug('MAL API produced no response; the next lookup will fetch again');

                return null;
            }

            return $this->handleResponseObject($cacheKey, $response, $flightGeneration);
        } finally {
            // S-mal-005 (phlix-myanimelist-006): a stale leader must leave
            // the new generation's re-registered flight for its own leader
            // to clear — unsetting it here would strand the fresh flight's
            // waiters and double-book the transport.
            if ($this->generation === $flightGeneration) {
                unset($this->inFlight[$cacheKey]);
            }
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
    public function readMemoryAnswer(string $cacheKey): array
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
     * True when a flight's generation stamp no longer matches the live enable
     * generation (S-mal-005): the flight crossed a disable/re-enable cycle and
     * must not touch per-enable state any more. A null stamp means the call is
     * not tied to a registered flight (direct seam use) and is never sealed.
     */
    private function sealed(?int $flightGeneration): bool
    {
        return $flightGeneration !== null && $flightGeneration !== $this->generation;
    }

    /**
     * Opportunistic expired-entry sweep on the positive-cache write leg
     * (phlix-myanimelist-022, S-mal-016).
     *
     * Drops entries whose TTL lapsed inside a bounded head sample of the map
     * ({@see EXPIRY_SWEEP_SAMPLE}) before the new entry is parked, so a keyspace
     * that went cold stops holding dead decoded structures until the next
     * disable cycle. The head is the LRU end — fresh reads re-insert their hit
     * at the back (phlix-myanimelist-024) — so never-touched entries sink
     * exactly where the sample looks. The expiry rule mirrors
     * {@see readMemoryAnswer()} (same test, same clock base), and the sweep
     * runs only under the same generation seal as the write beside it.
     */
    private function sweepExpiredCacheEntries(float $now): void
    {
        /** @var array<string, array{0: array<string, mixed>, 1: float}> $sample */
        $sample = array_slice($this->cache, 0, self::EXPIRY_SWEEP_SAMPLE, true);
        foreach ($sample as $key => $entry) {
            if ($now - $entry[1] >= self::CACHE_TTL_SEC) {
                unset($this->cache[$key]);
            }
        }
    }

    /**
     * Opportunistic expired-tombstone sweep on the negative-cache write leg
     * (phlix-myanimelist-022, S-mal-016).
     *
     * Same bounded head sample as {@see sweepExpiredCacheEntries()}; tombstones
     * are FIFO-ordered (reads never re-insert), so the head is where the
     * oldest — first-to-lapse — stamps sit. The expiry rule mirrors
     * {@see readMemoryAnswer()}'s aged-tombstone arm.
     */
    private function sweepExpiredTombstones(float $now): void
    {
        /** @var array<string, float> $sample */
        $sample = array_slice($this->negativeCache, 0, self::EXPIRY_SWEEP_SAMPLE, true);
        foreach ($sample as $key => $expiresAt) {
            if ($now >= $expiresAt) {
                unset($this->negativeCache[$key]);
            }
        }
    }

    /**
     * Cooperatively wait out the flight another caller started for this URL.
     *
     * Same deadline idiom as {@see requestAndWait()}: a leader whose flight
     * outlives the request budget plus grace is wedged, and a follower must
     * not spin forever behind one.
     *
     * The bound follows the CURRENT back-off horizon (phlix-myanimelist-018,
     * S-mal-014): a leader registered before a window was recorded may still
     * be legitimately parked behind it, and a joiner that abandons at the
     * plain envelope re-walks this whole chain once per 11 s for an answer
     * the flight will still produce. So the window still open at entry is
     * added to the request envelope — capped at the inline-park envelope
     * {@see enforceRateLimit()} grants the leader itself (S-mal-013): a
     * window past that cap is one the leader defers rather than parks, so
     * waiting it out would only spin behind a wedged leader.
     *
     * @return bool true = the flight finished (consult memory for its
     *     answer); false = the wait bound elapsed with the leader still in
     *     flight — the caller answers no-result rather than double-booking
     *     MAL with a request the leader may still be sending.
     */
    public function awaitFlight(string $cacheKey): bool
    {
        $now = ($this->clock)();

        // Horizon at entry, not per tick: a window re-opened mid-wait is
        // earned by some other flight, and this joiner's bound stays a
        // measurement made when it committed to waiting.
        $openWindow = max(0.0, $this->retryAfterUntil - $now);
        $deadline = $now
            + min($openWindow, self::RATE_LIMIT_MAX_INLINE_PARK_SEC)
            + self::HTTP_TIMEOUT_SEC
            + 1.0;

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
    public function coroutineHooksActive(): bool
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
     * {@see MyanimelistMetadataProvider::registerWithMetadataManager()} uses
     * for host lookups.
     */
    public static function detectCoroutineHooks(): bool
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
    public static function detectNativeCoroutine(): bool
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
     * Guards this method answers for itself (phlix-myanimelist-004): it is
     * public and $url is caller-supplied, so the URL's ORIGIN is pinned to
     * https://api.myanimelist.net (host, scheme and port — the same doctrine
     * nextPageUrl enforces, phlix-myanimelist-019/-022) before the
     * X-MAL-CLIENT-ID header is built (an off-origin URL is refused
     * outright, credential never attached), and {@see getHttpClient()}
     * enforces the coroutine-regime check at the client-construction point,
     * so a direct call from an unhooked worker never builds a pool either —
     * the httpGetJson() gate is the lookup path's fail-fast, not the only
     * guard. A hooked worker calling OUTSIDE a native coroutine takes the
     * fallback, whose hook-yielded tick is the poll pattern the
     * phlix-server/CLAUDE.md sanctions.
     *
     * ## What the deadline does NOT do (myanimelist-025/-027)
     *
     * The fallback loop's bound limits THIS caller's waiting, not the
     * request. Expiry returns null while the exchange is still live: the
     * limiter slot was billed before the call (httpGetJson's order of legs),
     * the request bytes are already on the wire so MAL's quota is spent, and
     * nothing on this vendor line pulls a sent flight back — the
     * success/error callbacks stay attached, so a response that lands late
     * still runs its handler and still recycles its connection — but (for a
     * leader) it caches nothing: the success closure writes
     * $state['response'] into the abandoned by-ref array, which no code
     * reads after this return, and httpGetJson has already answered
     * no-result before handleResponseObject, the sole response-cache
     * writer. An abandoned lookup is a paid-for no-result, and repeated
     * abandonment re-pays for the same fetch.
     *
     * The recycled connection is the sharper edge. `Client`'s success arm
     * routes through `ConnectionPool::recycle()`, which re-idles any
     * ESTABLISHED socket with no trace that its previous exchange was
     * abandoned (`ConnectionPool.php:109-114`); neither the vendor nor this
     * plugin has a "retire this one" hook. What stands between those idle
     * bytes and the next caller is only that recycle nulls `onMessage`:
     * bytes arriving after that take the protocol-less arm of `baseRead`
     * (`TcpConnection.php:852`), where invoking the null handler throws, the
     * throw is routed through the PREVIOUS request's still-attached
     * `errorHandler` — recycle clears the six `on*` properties but not that
     * one — and the buffer is then discarded. So leftovers are usually
     * dropped rather than bled, but they are dropped by an accident of
     * handler lifetime belonging to a different request, not by design: the
     * window myanimelist-027 records stays open, and closing it properly is
     * vendor-side work.
     *
     * @param string $url Full URL to request; must target
     *     {@see self::API_HOST} over 443-or-default https or the call is
     *     refused.
     *
     * @return Response|null The HTTP response, or null on a refused URL,
     *     transport error or timeout.
     */
    public function requestAndWait(string $url): ?Response
    {
        // phlix-myanimelist-004: credential-exfiltration last line. Every
        // request issued below carries X-MAL-CLIENT-ID; a caller (or a
        // future call site) that hands this method an off-API URL would ship
        // the Client ID to that origin. Refuse BEFORE the header array is
        // composed: no options carrying the credential are ever built and the
        // client is never consulted. The arms mirror the nextPageUrl doctrine
        // (phlix-myanimelist-019/-022): host is API_HOST (DNS is
        // case-insensitive), scheme is https (a downgrade sends the
        // credential in clear), and any explicit port is the 443 https
        // already implies (an off-port same-host URL is a different origin).
        // A malformed or hostless URL cannot satisfy the arms either —
        // parse_url answers null/false, refused by the is_string arms. The
        // refused URL is deliberately NOT echoed to the log: it is
        // caller-supplied bytes (see scrubForLog's rationale).
        $pinHost = parse_url($url, PHP_URL_HOST);
        $pinScheme = parse_url($url, PHP_URL_SCHEME);
        $pinPort = parse_url($url, PHP_URL_PORT);
        if (
            !is_string($pinHost)
            || strcasecmp($pinHost, self::API_HOST) !== 0
            || !is_string($pinScheme)
            || strcasecmp($pinScheme, 'https') !== 0
            || ($pinPort !== null && $pinPort !== 443)
        ) {
            $this->log()?->warning(
                'MAL plugin: requestAndWait refused a URL outside https://' . self::API_HOST
                . '; X-MAL-CLIENT-ID was not attached and no request was issued'
            );

            return null;
        }

        $headers = [
            self::CLIENT_ID_HEADER => $this->clientId,
            'Accept' => 'application/json',
            // No Accept-Encoding on this line, deliberately
            // (myanimelist-031): the vendor's built-in set is User-Agent +
            // Connection only (`Request.php:97-98`) and it ships no decoder,
            // so nothing here could inflate a `Content-Encoding: gzip` answer
            // — asking would hand the parser bytes it cannot read. Bodies
            // arrive UNCOMPRESSED: MAL search pages give up roughly 4x of
            // wire weight, a cost paid in latency and bandwidth, and the
            // honest flip side is that MAX_RESPONSE_BYTES and the per-entry
            // retained bound police raw bytes with no decompression ratio to
            // reason about.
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
            // Redirects are REFUSED outright: the vendored client (v3.1.4)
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
                $this->log()?->debug(
                    'MAL API transport error: ' . self::scrubForLog($e->getMessage())
                );

                return null;
            }

            if (!$result instanceof Response) {
                $this->log()?->debug('MAL API native await resolved without a Response');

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
            $this->log()?->debug('MAL API request threw: ' . self::scrubForLog($e->getMessage()));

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
        //
        // Two honest limits on this envelope. It starts HERE, after
        // `request()` returned, so any name resolution the cold-address
        // connect performed inside that call sits in FRONT of it — total
        // latency is resolution plus envelope (myanimelist-015, the floor
        // assumption on the constant). And expiry abandons rather than
        // cancels: the flight keeps running, the quota stays spent, and the
        // late response still recycles its connection into the idle pool
        // (myanimelist-025/-027 — this method's docblock carries both).
        $deadline = ($this->clock)() + self::HTTP_TIMEOUT_SEC + 1.0;
        while (!$state['done'] && ($this->clock)() < $deadline) {
            ($this->waitTick)();
        }

        if ($state['error'] !== null) {
            $this->log()?->debug(
                'MAL API transport error: ' . self::scrubForLog($state['error']->getMessage())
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
    public static function scrubForLog(string $message): string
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
     * @param ?int      $flightGeneration  Enable generation stamped at the
     *     caller's flight registration (S-mal-005); once sealed, the response
     *     is still served to this caller but writes no per-enable state.
     *     Null (a direct, flight-less call) is never sealed.
     *
     * @return array<string, mixed>|null Decoded JSON object on a cacheable 2xx,
     *     null otherwise.
     */
    public function handleResponseObject(string $cacheKey, Response $response, ?int $flightGeneration = null): ?array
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
            // myanimelist-063 (S-mal-026): the credential class names itself
            // ONCE per dedup window — the first 401/403 inside a window logs
            // the distinct class warning, repeats stay per-request debug (the
            // REQUESTS remain unbudgeted; only the log line is deduped, so an
            // auth repair still takes effect immediately).
            if ($status === 401 || $status === 403) {
                $warnNow = ($this->clock)();
                if ($warnNow >= $this->credentialWarnedUntil) {
                    $this->credentialWarnedUntil = $warnNow + self::CREDENTIAL_WARN_WINDOW_SEC;
                    $this->log()?->warning(
                        'MAL plugin: credential rejected by MAL — verify client_id '
                        . '(HTTP ' . $status . ' — revoked/invalid Client ID); this class logs once per '
                        . self::CREDENTIAL_WARN_WINDOW_SEC . 's window; request will not be cached.'
                    );
                } else {
                    $this->log()?->debug(
                        'MAL API returned HTTP ' . $status
                        . ' (credential class; class warning already logged this window)'
                    );
                }
            } else {
                $this->log()?->debug('MAL API returned HTTP ' . $status);
            }

            if ($status === 429 || $status === 503) {
                $this->recordRetryAfterFromResponse($response, $flightGeneration);
            }

            // phlix-myanimelist-023: a 404 parks a short negative-cache
            // tombstone so a permanently dead id stops re-costing one live
            // request per pass forever. Scope is deliberate (see
            // $negativeCache): 404 only — Retry-After already paces 429/503,
            // and 401/403 stay unbudgeted so an auth repair takes effect
            // immediately.
            if ($status === 404 && !$this->sealed($flightGeneration)) {
                // phlix-myanimelist-022 (S-mal-016): same bounded head-sample
                // sweep on the tombstone leg — lapsed stamps leave residency at
                // the next 404 write instead of riding the FIFO cap.
                $now = ($this->clock)();
                $this->sweepExpiredTombstones($now);
                $this->negativeCache[$cacheKey] = $now + self::NEGATIVE_CACHE_TTL_SEC;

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
        if (
            $declaredLength !== '' && ctype_digit($declaredLength)
            && (int) $declaredLength > self::MAX_RESPONSE_BYTES
        ) {
            $this->log()?->warning(
                'MAL API declared Content-Length: ' . self::formatByteSize($declaredLength)
                . ' body, over the ' . self::formatByteSize(self::MAX_RESPONSE_BYTES)
                . ' response cap; response rejected, not cached.'
            );

            return null;
        }

        $stream = $response->getBody();
        $streamSize = $stream->getSize();
        if ($streamSize !== null && $streamSize > self::MAX_RESPONSE_BYTES) {
            $this->log()?->warning(
                'MAL API stream size: ' . self::formatByteSize($streamSize)
                . ' body, over the ' . self::formatByteSize(self::MAX_RESPONSE_BYTES)
                . ' response cap; response rejected, not cached.'
            );

            return null;
        }

        $body = $stream->getContents();
        $bytesRead = strlen($body);
        if ($bytesRead > self::MAX_RESPONSE_BYTES) {
            $this->log()?->warning(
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
            $this->log()?->warning(
                'MAL API decoded body estimated at ' . self::formatByteSize($retained)
                . ', over the ' . self::formatByteSize(self::CACHE_MAX_ENTRY_DECODED_BYTES)
                . ' per-entry cache cap; response served, not cached.'
            );

            return $decoded;
        }

        // S-mal-005 (phlix-myanimelist-007): a sealed flight serves its answer
        // but never parks it — the response was earned under a previous
        // enable and must not populate the fresh generation's cache.
        if (!$this->sealed($flightGeneration)) {
            // phlix-myanimelist-022 (S-mal-016): every write first drops
            // expired entries from a bounded head sample, so lapsed-TTL
            // residue drains without waiting for the disable purge.
            $now = ($this->clock)();
            $this->sweepExpiredCacheEntries($now);
            $this->cache[$cacheKey] = [$decoded, $now];

            // Cap the cache: PHP arrays preserve insertion order, and fresh reads
            // re-insert the hit entry (phlix-myanimelist-024), so the first key is
            // the least-recently-USED entry and this evicts true LRU order.
            if (count($this->cache) > self::CACHE_MAX_ENTRIES) {
                $oldest = array_key_first($this->cache);
                if ($oldest !== null) {
                    unset($this->cache[$oldest]);
                }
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
    public static function estimateRetainedBytes(array $data): int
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
    public static function formatByteSize(int|string $bytes): string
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
     * {@see MyanimelistMetadataProvider::onEnable()} free of any socket
     * setup. The TLS verification
     * posture was already parsed at the constructor boundary into
     * {@see $verifyTls}; this is the single point that hands it to the
     * vendored pool (via the client-constructor `context`, the only TLS input
     * it consults), so it stays fixed for the life of this provider instance.
     *
     * Disabling verification is logged as a warning: the credential-bearing
     * HTTPS path silently loses peer authentication and must never go quiet.
     *
     * The coroutine-regime check is enforced HERE, at the construction arm
     * (phlix-myanimelist-004): this method is public and requestAndWait()
     * reaches it directly, so the httpGetJson() gate alone left an unhooked
     * direct caller a path to a pool whose every connect/read blocks the
     * resident worker. Building the client in an unhooked regime throws;
     * the early return above keeps both safe topologies untouched (an
     * injected hermetic double, or an already-built client under the hooked
     * regime), so only the lazy "connect" step is gated.
     *
     * @throws \RuntimeException when the regime probe reports hooks inactive
     *     and no client exists yet — the unhooked worker must never hold a
     *     blocking pool.
     */
    public function getHttpClient(): Client
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        // phlix-myanimelist-004: regime check at the construction point.
        // requestAndWait()'s two try/catch arms already contain this throw
        // (logged as a transport error, answered no-result); the throw is
        // the refusal for any other caller.
        if (!$this->coroutineHooksActive()) {
            throw new \RuntimeException(
                'myanimelist transport refuses to construct its HTTP client: coroutine runtime'
                . ' hooks are not active (ext-swoole with the runtime hooks enabled is'
                . ' required); a client built on an unhooked worker would block the'
                . ' resident worker on every connect and read'
            );
        }

        // The EFFECTIVE posture, not the raw toggle: a ca_bundle is an
        // authentication setting and forces verification on regardless of
        // use_ssl_verification (precedence law on self::$caBundle), so the
        // warning below can only fire on the genuine verify-off arm.
        if ($this->tlsVerifyOn() === false) {
            // Attribution: the channel is still TLS-encrypted; what is lost is
            // authentication of the PEER, so the credential reaches a server
            // whose identity nobody checked (MAL-09 wording).
            //
            // phlix-myanimelist-014: the accepted use is stated honestly. The
            // old text advised "behind a trusted self-hosted proxy", but
            // nothing on this path wires a proxy — the client is constructed
            // with timeout/context keys only and the vendored line has no
            // HTTP_PROXY handling, so an operator following that advice gets a
            // DIRECT connection to the API with peer authentication dropped:
            // strictly worse than the failure they were routing around. The
            // real accepted use is a broken system CA store (verification
            // cannot pass for environment reasons, not policy ones); the
            // proper repair is ca_bundle, which keeps verification ON with a
            // pinned trust anchor — this arm is the last resort below it.
            $this->log()?->warning(
                'MAL plugin: use_ssl_verification is disabled, so TLS certificate '
                . 'verification is OFF for ' . self::API_HOST . ' requests. This is '
                . 'accepted only where the system CA store is broken and cannot '
                . 'verify for environment reasons — set ca_bundle to a PEM trust '
                . 'bundle instead, which keeps verification on with a pinned anchor; '
                . 'no proxy path exists here, so disabling verification does not '
                . 'route through one. The X-MAL-CLIENT-ID credential then travels '
                . 'to a peer whose identity is not verified.'
            );
        }

        return $this->httpClient = new Client([
            // Pool-level options consumed by ConnectionPool's periodic sweep:
            // `timeout` bounds an in-use connection awaiting its response,
            // `connect_timeout` bounds the handshake itself (vendor default 30s
            // would outlive our deadline — see the constant). Both are aged on
            // the vendor's WALL clock (`time()` at ConnectionPool.php:91, read
            // at :149) while every plugin-side interval reads hrtime, at one
            // second's granularity: a clock step shifts pool aging without
            // touching the deadline arithmetic (myanimelist-026).
            // `keepalive_timeout` is left at the vendor's 15 s on purpose —
            // idle reuse is what this pool exists for; see the abandonment
            // arm of requestAndWait() for what that reuse carries.
            'timeout' => self::HTTP_TIMEOUT_SEC,
            'connect_timeout' => self::HTTP_CONNECT_TIMEOUT_SEC,
            'context' => self::tlsContext($this->tlsVerifyOn(), $this->caBundle),
        ]);
    }

    /**
     * The effective TLS verification posture: ON unless the raw toggle is
     * off AND no CA bundle is pinned.
     *
     * This is the single point where the ca_bundle precedence law (docblock
     * on {@see self::$caBundle}) is applied — every consumer (the warning
     * arm and the stream context in getHttpClient(), the context itself)
     * reads the effective value, so the bundle can never be cancelled by the
     * escape hatch on one path and honored on another.
     */
    private function tlsVerifyOn(): bool
    {
        return $this->verifyTls || $this->caBundle !== null;
    }

    /**
     * Build the complete `ssl` stream context for pooled HTTPS connections.
     *
     * workerman/http-client v3.1.4 ConnectionPool::create() defaults to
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
     * The floor applies to BOTH arms below: the verify-off escape hatch
     * (broken system CA store — see the warning in getHttpClient(); the
     * former "self-hosted proxy" justification was retracted by
     * phlix-myanimelist-014, no proxy is wired on this path) relaxes peer
     * AUTHENTICATION, never protocol version.
     *
     * ## ca_bundle — the middle rung (phlix-myanimelist-013)
     *
     * When a trust anchor is pinned, `cafile` enters the strict arm and
     * verification stays ON: an operator whose MAL endpoint terminates
     * behind a private CA pins that CA instead of dropping peer
     * authentication wholesale. The bundle REPLACES the system store for
     * this connection (PHP stream semantics), so the pinned anchor must
     * actually sign the chain — fail-loud at handshake, never silently
     * broadened. It is never added to the lax arm: the effective-posture
     * gate in getHttpClient() makes a non-null bundle force the strict arm
     * before this method is ever reached with $verifyTls false.
     *
     * @param bool    $verifyTls True to enforce certificate verification
     *     (the effective posture: raw toggle OR pinned bundle), false only
     *     for the documented broken-CA-store escape hatch.
     * @param ?string $caBundle  PEM trust-bundle path to pin as `cafile`,
     *     or null for the system CA store.
     *
     * @return array{ssl: array<string, mixed>} A complete `ssl` stream context.
     */
    private static function tlsContext(bool $verifyTls, ?string $caBundle = null): array
    {
        $ssl = [
            'verify_peer' => $verifyTls,
            'verify_peer_name' => $verifyTls,
            'allow_self_signed' => !$verifyTls,
            'SNI_enabled' => true,
            'peer_name' => self::API_HOST,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];

        if ($caBundle !== null) {
            $ssl['cafile'] = $caBundle;
        }

        return ['ssl' => $ssl];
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
     * @param ?int     $flightGeneration  Enable generation stamped at the
     *     caller's flight registration (S-mal-005); a sealed flight records no
     *     back-off. Null (a direct, flight-less call) is never sealed.
     *
     * @return void
     */
    public function recordRetryAfterFromResponse(Response $response, ?int $flightGeneration = null): void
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
                    self::HTTP_DATE_FORMAT,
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
                if ($when !== false && $when->format(self::HTTP_DATE_FORMAT) === $retryAfter) {
                    $candidate = (float) ($when->getTimestamp() - time());
                    if (is_finite($candidate) && $candidate > 0.0) {
                        $delaySeconds = min($candidate, self::MAX_RETRY_AFTER_SEC);
                    }
                }
            }
        }

        // S-mal-005 (phlix-myanimelist-007): the back-off is per-enable state
        // — a 429 answered across a disable/re-enable cycle must not pace the
        // new generation's limiter with a deadline earned under the old one.
        if ($this->sealed($flightGeneration)) {
            return;
        }

        $until = ($this->clock)() + $delaySeconds;
        if ($until > $this->retryAfterUntil) {
            $this->retryAfterUntil = $until;
        }
    }

    /**
     * Park, if necessary, so consecutive API requests stay below the rate
     * limit and honour any recorded `Retry-After` back-off — bounded, and
     * fail-safe against a broken timer (S-mal-013).
     *
     * Uses the injected sleep (Workerman's Timer::sleep() by default) so the
     * pause yields to the event loop rather than blocking the worker under the
     * Swoole runtime. The yield is HOOK-CONDITIONAL (phlix-myanimelist-001):
     * unhooked workers are refused upstream by the regime gate in
     * {@see httpGetJson()} — the leader leg that calls this method on the
     * lookup path — so a real 429 back-off can never park a worker for the
     * delay on its own thread.
     *
     * Three enforcement arms (phlix-myanimelist-016/-017/-023):
     *
     * 1. Bounded park (017): when $maxParkSec is given, a required wait
     *    that would overrun that budget is NOT partially slept — the
     *    caller defers immediately (false). Its own reservation is
     *    released (it never issues, so it owes no pacing) while the
     *    recorded deadline survives to gate whoever comes after the
     *    window. The leader leg passes the request's deadline envelope, so
     *    one recorded 429 can no longer stall every distinct miss for its
     *    full length.
     * 2. Wake re-check (016): after each park the recorded deadline is
     *    re-read; a NEWER back-off (one recorded while this caller slept)
     *    re-anchors the slot and re-parks against it — bounded by
     *    {@see RATE_LIMIT_MAX_PARK_ROUNDS} rounds and the same budget —
     *    instead of issuing one self-inflicted request into a window the
     *    server just re-opened.
     * 3. Fail-safe sleep (023): a throwing sleep is still contained (the
     *    lookup path's never-throw posture), but consecutive throws are
     *    counted: at {@see RATE_LIMIT_MAX_SLEEP_FAILURES} the call is
     *    REFUSED (false) instead of fail-open issuing unpaced, and it stays
     *    refused until a park actually runs — any successful sleep resets
     *    the streak, so a transient thrower (teardown race) self-heals.
     *
     * Reservation accounting (S-mal-013 r1): a caller's slot is published
     * only at a park it actually begins or when it hands the issue to the
     * transport. A caller that defers or is refused releases its own
     * reservation instead — it never issues, so it owes no pacing — while
     * any recorded Retry-After window it saw survives to gate whoever comes
     * next. A deferred lookup that kept its reservation would add a second
     * of owed pacing per miss, and sustained arrivals would compound that
     * debt without bound, locking the pipeline out far past the window the
     * server named: the 017 stall turned traffic-scaled.
     *
     * Cross-worker posture (myanimelist-024, S-mal-015): the reservation is
     * asked of the machine-wide bucket FIRST when a
     * {@see self::$rateLedger} is wired, so N workers waking at one instant
     * are awarded slots stacked {@see RATE_LIMIT_INTERVAL_SEC} apart instead
     * of each licensing its own 1/s — the synchronized ~14-deep burst the
     * purely process-local ledger used to present. A fleet refusal (the
     * shared floor outlasts this caller's envelope) takes the same Arm-1
     * answer as a local one, and every defer arm undoes its own shared award
     * under the same guarded law as {@see releaseOwnReservation()}. The
     * `Retry-After` window deliberately stays process-local, so a wake that
     * re-anchors to a newer local deadline can leave the shared floor behind
     * it: that costs the fleet nothing in rate (one interval is still billed
     * per award) — only this worker issues later than the bucket says. When
     * the file cannot be transacted the limiter degrades to the per-process
     * floor with one warning naming the path, never to unpaced issuing.
     *
     * @param ?float $maxParkSec Inline-park budget in seconds; null (the
     *     reflection-pinned seam default) parks without a budget cap.
     *
     * @return bool true = this caller may issue (slot reserved and slept
     *     out); false = deferred by back-off or limiter degraded — the
     *     caller must answer no-result without touching the transport
     *     (its own reservation is released, the recorded window is not).
     */
    public function enforceRateLimit(?float $maxParkSec = null): bool
    {
        // Reserve this caller's slot BEFORE yielding: the next permitted
        // instant honours both the inter-request interval and any recorded
        // Retry-After deadline — all terms are readings on the monotonic
        // base, so they remain comparable across any clock step. Publishing
        // it synchronously means a concurrent caller entering while we sleep
        // computes its own slot after ours. The defer arms below then undo
        // THIS caller's publication (S-mal-013 r1): a lookup that never
        // issues owes no pacing, and a published slot left standing per
        // deferral billed an interval for a request that never happened —
        // sustained traffic compounded that debt without bound. The undo is
        // guarded to the case where no later caller has pushed the ledger
        // past this slot, so a release can never rewind a reservation some
        // other caller is already queueing behind.
        $observedDeadline = $this->retryAfterUntil;
        $prev = $this->lastRequestTimestamp;
        $now = ($this->clock)();
        $localNext = max($now, $prev + self::RATE_LIMIT_INTERVAL_SEC, $observedDeadline);

        // myanimelist-024: the inter-request floor is the term that must be
        // machine-wide, so it is asked of the shared bucket before the
        // process-local one is credited. The local floor is handed in as a
        // term, so a shared award can never pace LESS than this worker's own
        // ledger would have — the fleet floor is added to the per-process
        // law, never substituted for it.
        $sharedAward = null;
        $next = $localNext;
        if ($this->rateLedger !== null) {
            $outcome = $this->rateLedger->reserve($now, $localNext, self::RATE_LIMIT_INTERVAL_SEC, $maxParkSec);
            if ($outcome['status'] === 'reserved') {
                $next = $outcome['slotSec'];
                $sharedAward = ['written' => $outcome['writtenFloorSec'], 'prior' => $outcome['priorFloorSec']];
            } elseif ($outcome['status'] === 'refused' && $maxParkSec !== null) {
                // The fleet floor lies further out than this caller's
                // envelope. Same honest answer as Arm 1 — defer at once,
                // without touching either ledger: the refusal consumed
                // nothing, and the pacing billed by requests that DID run is
                // untouched. (The ledger's refusal arm requires a cap, so
                // the guard is the contract made visible to static analysis;
                // a cap-less refusal — impossible today — would fall through
                // to the per-process floor, never to unpaced issuing.)
                $this->log()?->debug($this->deferralDiagnostic($outcome['waitSec'], $maxParkSec, $outcome['slotSec']));

                return false;
            } elseif ($outcome['status'] === 'refused') {
                // Contract edge: refused without a cap. Do not issue on the
                // shared award — pace per-process instead.
                $this->log()?->debug('MAL rate limiter: shared bucket refused without a park cap; pacing per-process');
            } else {
                // 'unavailable': degrade to the per-process floor below.
                $this->warnRateLedgerUnavailable();
            }
        }
        $this->lastRequestTimestamp = $next;

        // Arms 1 + 2: bounded park with wake re-check. Each round re-reads
        // the clock, and a wake into a strictly newer recorded deadline
        // re-anchors (and re-publishes) the slot before parking again.
        $budgetSpent = 0.0;
        $rounds = 0;

        while (true) {
            $wait = $next - ($this->clock)();
            if ($wait <= 0.0) {
                break;
            }

            // Arm 1: the owed wait does not fit inside this caller's
            // envelope. Do not burn the budget on a park that ends in the
            // same no-result answer — defer at once, releasing this
            // caller's own (unissued) reservation. The pacing billed by
            // requests that DID run is untouched, and the deadline is
            // deliberately NOT cleared: this caller never waited it out.
            if ($maxParkSec !== null && $budgetSpent + $wait > $maxParkSec) {
                $this->releaseOwnReservation($prev, $next);
                $this->releaseSharedAward($sharedAward, null);
                // Name the diagnosis honestly: the owed wait is
                // max(now, last+1, deadline), so plain inter-request queue
                // depth trips this arm with no back-off in force — the
                // message must not blame a "recorded window" for it
                // (S-mal-013 r1).
                $this->log()?->debug($this->deferralDiagnostic($wait, $maxParkSec, null));

                return false;
            }

            // (The slot was already published synchronously at entry,
            // before any yield; a park that runs — even one whose sleep
            // throws and is contained — leaves that publication standing:
            // the wait was real and this caller does issue.)
            try {
                ($this->timerSleep)($wait);
                // Arm 3: a park that actually ran proves the timer alive.
                $this->rateLimitSleepFailures = 0;
            } catch (\Throwable $e) {
                // Preserve the never-throw posture of the lookup path —
                // but count it, so a persistent thrower degrades to
                // refusal instead of fail-open zero spacing.
                $this->rateLimitSleepFailures++;
                $this->log()?->debug('MAL rate-limit sleep failed: ' . self::scrubForLog($e->getMessage()));

                if ($this->rateLimitSleepFailures >= self::RATE_LIMIT_MAX_SLEEP_FAILURES) {
                    // This caller issues nowhere, so it releases its own
                    // slot back (r1: a refused lookup must not keep billing
                    // pacing for a request that never happens). The
                    // recorded deadline still gates whoever comes next.
                    $this->releaseOwnReservation($prev, $next);
                    // And the same law fleet-wide (myanimelist-024): the
                    // shared award this caller booked but will never spend
                    // goes back under the same guarded undo.
                    $this->releaseSharedAward($sharedAward, null);
                    $this->log()?->debug('MAL rate limiter degraded: refusing request after ' . $this->rateLimitSleepFailures . ' consecutive rate-limit sleep failures');

                    return false;
                }
            }

            $budgetSpent += $wait;

            // Arm 2: did a fresh 429/503 re-open the window while we slept?
            // Only a deadline strictly newer than the one observed (at
            // entry or at the last re-anchor) extends the park; the
            // inter-request reservation never moves back.
            $currentDeadline = $this->retryAfterUntil;
            if ($currentDeadline > $observedDeadline) {
                if ($rounds >= self::RATE_LIMIT_MAX_PARK_ROUNDS) {
                    // The window keeps advancing under us past the round
                    // bound — same honest answer as the budget arm rather
                    // than an unpaced issue. The parks that ran are billed
                    // (this caller's publication stands), but its own slot
                    // must not run ahead of the window it is deferring to:
                    // clamp it down to the deadline — guarded to this
                    // caller's own publication, so a later caller's queue
                    // is never rewound (defensive: the re-anchor law
                    // normally leaves the slot at or under the window edge).
                    if ($this->lastRequestTimestamp === $next && $next > $currentDeadline) {
                        $this->lastRequestTimestamp = $currentDeadline;
                    }
                    // Same clamp fleet-wide (myanimelist-024): this caller's
                    // shared award must not sit further out than the window
                    // it is deferring to, and the undo is guarded to its own
                    // written floor, so a later actor's queue is never
                    // rewound.
                    $this->releaseSharedAward($sharedAward, $currentDeadline);
                    $this->log()?->debug('MAL lookup deferred by back-off: window re-opened past the bounded park limit');

                    return false;
                }

                $observedDeadline = $currentDeadline;
                $next = max($next, $currentDeadline);
                // Monotonic publish: a re-anchor may push the ledger
                // forward, never rewind a slot a later caller already
                // queued behind.
                if ($next > $this->lastRequestTimestamp) {
                    $this->lastRequestTimestamp = $next;
                }
                $rounds++;

                continue;
            }

            break;
        }

        // Clear the back-off only if it is still the deadline we observed; a
        // newer 429/503 recorded while we slept must survive. (Reached only
        // after a full park — the defer arms return before it.)
        if ($observedDeadline > 0.0 && $this->retryAfterUntil === $observedDeadline) {
            $this->retryAfterUntil = 0.0;
        }

        return true;
    }

    /**
     * Undo this caller's own limiter reservation on a defer/refusal return
     * (S-mal-013 r1).
     *
     * A lookup that answers no-result without touching the transport never
     * consumes pacing, so it must not leave an interval billed against the
     * next caller: N deferred misses would otherwise add N seconds of owed
     * pacing and the lockout would outlive the window the server named,
     * traffic-scaled.
     *
     * The release is guarded to the case where the ledger still sits at
     * exactly this caller's slot: if a concurrent caller entered while we
     * were here and published a later slot, that caller is queueing behind
     * us (and its own release is guarded the same way), so rewinding to
     * $prev would erase a reservation some real request still owes. In that
     * case the later slot stands and this caller's own term is subsumed by
     * it.
     *
     * @param float $prev  The ledger as this caller found it on entry.
     * @param float $mine  The slot this caller published.
     */
    private function releaseOwnReservation(float $prev, float $mine): void
    {
        if ($this->lastRequestTimestamp === $mine) {
            $this->lastRequestTimestamp = $prev;
        }
    }

    /**
     * Undo or clamp this caller's SHARED reservation on a defer/refusal
     * return — the fleet-wide twin of {@see releaseOwnReservation()}
     * (myanimelist-024, S-mal-015).
     *
     * No-op when no ledger is wired or when this caller never won a shared
     * award. The ledger's own guard is what makes the two call shapes safe:
     * the write is refused unless the stored floor is still exactly the one
     * this caller wrote, so an actor that has been overtaken by the fleet
     * queue cannot rewind a reservation some real request still owes — the
     * same subsumption law the per-process release applies.
     *
     * @param ?array{written: float, prior: float} $award    The award's
     *     written/prior floors as {@see MyanimelistRateLedger::reserve()}
     *     reported them, or null when this caller reserved nothing.
     * @param ?float $floorSec  The floor to restore: null hands back the
     *     prior floor (the caller never issues at all), a value clamps down
     *     to the window edge the caller is deferring to.
     */
    private function releaseSharedAward(?array $award, ?float $floorSec): void
    {
        if ($award === null || $this->rateLedger === null) {
            return;
        }

        $this->rateLedger->lowerFloor($award['written'], $floorSec ?? $award['prior']);
    }

    /**
     * The Arm-1 deferral diagnosis line, phrased against what actually owed
     * the wait (S-mal-013 r1, extended fleet-wide by myanimelist-024).
     *
     * The owed wait is max(now, last+1, deadline) — or, when a shared award
     * refused it, the machine-wide floor — so plain inter-request queue depth
     * trips the arm with no back-off in force, and the message must not blame
     * a "recorded window" for it.
     *
     * @param ?float $fleetFloorSec The shared floor that refused the
     *     reservation, or null when the owed wait came from this process's
     *     own ledger.
     */
    private function deferralDiagnostic(float $wait, float $maxParkSec, ?float $fleetFloorSec): string
    {
        if ($fleetFloorSec !== null) {
            $now = ($this->clock)();
            $liveDeadline = $this->retryAfterUntil;

            return 'MAL lookup deferred by back-off: owed pacing ' . \number_format($wait, 3) . 's exceeds the '
                . \number_format($maxParkSec, 3) . 's request deadline envelope (shared fleet floor at '
                . \number_format($fleetFloorSec, 3) . 's'
                . ($liveDeadline > $now
                    ? ', Retry-After window open for a further ' . \number_format($liveDeadline - $now, 3) . 's'
                    : ', no local Retry-After window in force')
                . ')';
        }

        $now = ($this->clock)();
        $liveDeadline = $this->retryAfterUntil;

        return 'MAL lookup deferred by back-off: owed pacing ' . \number_format($wait, 3) . 's exceeds the '
            . \number_format($maxParkSec, 3) . 's request deadline envelope ('
            . ($liveDeadline > $now
                ? 'Retry-After window open for a further ' . \number_format($liveDeadline - $now, 3) . 's'
                : 'no recorded Retry-After window in force')
            . ')';
    }

    /**
     * One-time warning that the machine-wide pacing leg is unavailable and
     * the limiter has degraded to per-process spacing (myanimelist-024).
     *
     * Warn-once per transport instance, like the regime gate's latch: a
     * permanently unopenable file must not add a line per lookup, but the
     * degradation must not be silent either — the aggregate cap is off and
     * only this line says so. The path is the diagnosis, so it is named,
     * scrubbed like every other log payload (a venue-supplied path is not
     * trusted bytes).
     */
    private function warnRateLedgerUnavailable(): void
    {
        if ($this->rateLedgerDegradeWarned || $this->rateLedger === null) {
            return;
        }

        $this->rateLedgerDegradeWarned = true;
        $this->log()?->warning(
            'myanimelist rate limiter degraded to per-process pacing: the shared pacing file at '
            . self::scrubForLog($this->rateLedger->statePath())
            . ' could not be transacted, so a fleet of N resident workers can again present roughly'
            . ' N/s to MAL instead of the machine-wide 1/s — check that the temp dir is writable'
        );
    }
}
