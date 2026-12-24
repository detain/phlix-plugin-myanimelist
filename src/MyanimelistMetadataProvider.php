<?php

/**
 * MyAnimeList metadata provider: resolves anime by title via the MAL API v2
 * search endpoint and maps detail responses onto the host metadata contract.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 *
 * ## Structure
 *
 * Request mechanics live in dedicated collaborators decomposed out of this
 * class per phlix-myanimelist-049 (S-myanimelist-23): MyanimelistTransport
 * (the HTTP machinery — transport chain, caches, rate limit, retries, and
 * coroutine regime), MyanimelistScorer (candidate ranking and the paged
 * search), and MyanimelistMapper (upstream response parsing and mapping).
 * This class keeps its public surface — the lifecycle and metadata-source
 * interfaces, the door guards, the httpGetJson() override seam, and every
 * reflection-pinned internal — as delegating contracts: the seams keep
 * their exact names here, their implementations live on the collaborators.
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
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
 * - MAL API v2 integration (search + details) over HTTP/JSON, with
 *   Client-ID authentication via the `X-MAL-CLIENT-ID` header
 * - Rate limiting (~1 req/s per resident worker), Retry-After back-off,
 *   in-memory + negative response caching, single-flight coalescing,
 *   coroutine-regime fail-fast refusal, and native coroutine await —
 *   all mechanics owned by MyanimelistTransport (phlix-myanimelist-001
 *   /-005/-025/-050; S-myanimelist-23 decomposition)
 * - NSFW default-deny: no `nsfw`/`nsfw_all` parameter is ever sent, so adult
 *   entries are excluded from search results and unresolvable via details;
 *   the details `rating` classification is surfaced as `adult_rating` for
 *   host-side gating
 * - Optional SSL verification toggle (`use_ssl_verification`) and optional
 *   CA-bundle trust anchor (`ca_bundle`, phlix-myanimelist-013) — honored
 *   via the HTTP client's TLS stream context; when disabled a warning is
 *   logged on client build (never silently unverified), and a pinned
 *   bundle keeps verification ON (it overrides the raw toggle; the toggle's
 *   accepted use is a broken system CA store, not a proxy — none is wired)
 * - No enable-time probe: the HTTP client is built lazily on first request
 *   (onEnable does zero network I/O, never waits on the rate limiter); a bad
 *   Client ID surfaces on the first lookup as a 4xx → "no results", never a
 *   boot-time failure
 * - Filename heuristics to extract a clean search query; poster (main_picture)
 *   and fanart (additional `pictures`) image extraction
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
 * The host loader builds this entry class bare (autowirable constructor)
 * and delivers the persisted map through {@see self::configure()} before
 * onEnable() — the vendored ConfigurableInterface intake is the canonical
 * settings boundary; the positional constructor argument stays accepted as
 * a compat door and validates identically.
 *
 * - client_id: MyAnimeList API Client ID (required, secret; must be a
 *   printable-ASCII string with no spaces — it is sent verbatim as the
 *   X-MAL-CLIENT-ID header, so anything else is refused at the boundary)
 * - use_ssl_verification: verify TLS certificates (optional, default true)
 * - ca_bundle: path to a PEM CA trust bundle pinning the MAL API's issuer
 *   (optional, default none = system CA store; a non-string or unreadable
 *   path is refused at the boundary, and setting it forces verification ON)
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
class MyanimelistMetadataProvider implements LifecycleInterface, MetadataSourceInterface, ConfigurableInterface
{
    /**
     * The transport collaborator: HTTP machinery, caches, rate limit, and the
     * coroutine regime rules (phlix-myanimelist-049 decomposition,
     * S-myanimelist-23).
     *
     * Null until a settings intake ({@see self::applySettings()}, driven by
     * the constructor's compat door or {@see self::configure()}) has
     * validated a client_id and wired it: the credential-bearing
     * collaborator cannot exist before the credential passes its boundary
     * rules. A bare, never-configured instance refuses every transport touch
     * through {@see self::transport()} instead of firing an uncredentialed
     * request (phlix-myanimelist-045).
     */
    private ?MyanimelistTransport $transport = null;

    /**
     * The scoring collaborator: candidate title scoring and page-walk host
     * pin (phlix-myanimelist-049 decomposition, S-myanimelist-23).
     */
    private MyanimelistScorer $scorer;

    /**
     * The mapping collaborator: upstream response shapes to internal metadata
     * keys (phlix-myanimelist-049 decomposition, S-myanimelist-23).
     */
    private MyanimelistMapper $mapper;
    /**
     * MAL API v2 base URL.
     */
    public const API_BASE = 'https://api.myanimelist.net/v2';

    /**
     * Minimum query length in CHARACTERS, enforced with mb_strlen
     * (phlix-myanimelist-036: the old byte count let a single multi-byte
     * character through the >= 2 door); see findIdByTitle door guard.
     */
    private const MIN_QUERY_LENGTH = 2;

    /**
     * Hard decimal-digit cap for accepted MAL ids (phlix-myanimelist-030).
     * Keeps every accepted id inside the integer range canonicalMalId()
     * guarantees; the digit ceiling and {@see MAX_MAL_ID_VALUE} stay one
     * law: 10**DIGITS - 1.
     */
    public const MAX_MAL_ID_DIGITS = 9;

    /**
     * Numeric ceiling implied by {@see MAX_MAL_ID_DIGITS}; derived, never
     * hand-set, so the pair can never drift apart.
     */
    public const MAX_MAL_ID_VALUE = (10 ** self::MAX_MAL_ID_DIGITS) - 1;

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
     * Lazily-built host-contract adapter, reused by both the legacy
     * {@see registerWithMetadataManager()} path and the
     * {@see MetadataSourceInterface} triad below so a single object owns the
     * external-id ⇄ MAL-id translation.
     */
    private ?MyanimelistMetadataProviderAdapter $adapter = null;

    /**
     * Cap on {@see self::$mapMemo} entries (phlix-myanimelist-030, S-mal-025).
     *
     * Mirrors the transport's CACHE_MAX_ENTRIES law: a resident worker bound
     * to a large library must not grow an unbounded second cache. Mapped
     * arrays are far smaller than the raw bodies the transport retains, so
     * the same bound is generous; FIFO eviction (oldest-inserted dropped
     * past the cap, see {@see storeMapMemo()}) keeps it O(1) per write.
     */
    private const MAP_MEMO_MAX_ENTRIES = 512;

    /**
     * Final-map memo (phlix-myanimelist-030, S-mal-025): cacheKey =>
     * [mapped metadata array, transport-clock reading at map time].
     *
     * The host triad can enter the details chain several times for one item
     * (search's enrichment hop, getDetails, getImages — and a UI pass over a
     * just-resolved item re-enters it again). The transport cache stops the
     * NETWORK re-fetch but not the CPU re-walk: every entry re-parsed the
     * cached body through parseAnimeResponse() and re-mapped it through
     * mapToMetadataReturn(). This memo short-circuits the whole details hop
     * on a hit, so one lookup parses+maps at most once.
     *
     * Keyed by md5(details URL) — byte-identical to the transport's own
     * cacheKey law, so the two layers can never disagree about which body a
     * memo entry stands for. Entries age against
     * {@see MyanimelistTransport::CACHE_TTL_SEC} read through the SAME clock
     * seam ({@see MyanimelistTransport::now()}) and are stamped at map time,
     * so a memo entry always stands for a map of a body that was fresh when
     * it was mapped; the transport's own read-time freshness law continues
     * to own the wire TTL, and this memo never serves anything the map-time
     * clock says is older than one TTL. Cleared wholesale by
     * {@see onDisable()} alongside transport->dropState(), and by every
     * settings re-delivery in {@see applySettings()}, so nothing mapped
     * under a rotated client_id survives a disable cycle or a credential
     * swap.
     *
     * @var array<string, array{0: array<string, mixed>, 1: float}>
     */
    private array $mapMemo = [];

    /**
     * Optional PSR-3 logger for debug output.
     */
    private ?LoggerInterface $logger = null;

    /**
     * Autowirable entry constructor (phlix-myanimelist-045, S-mal-008): every
     * parameter is optional so the host's PSR-11 container can build the
     * entry class bare; the persisted settings then arrive through
     * {@see self::configure()} before onEnable(), per the vendored
     * ConfigurableInterface contract. Passing the settings map positionally
     * stays accepted as a compat door (legacy callers, the test suite) and
     * runs the identical boundary validation through the same intake
     * ({@see self::applySettings()}). Construction performs zero network I/O
     * on either path; the HTTP client is only built lazily on first request.
     *
     * @param array{client_id?: mixed, use_ssl_verification?: mixed, ca_bundle?: mixed}|null $settings
     *        Settings map at a boundary — the per-key law is documented on
     *        {@see self::configure()}. Null is the autowire shape (intake
     *        deferred to configure()); an EMPTY array is not — it is an
     *        explicit delivery that fails the required-client_id rule exactly
     *        as before this contract landed.
     */
    public function __construct(?array $settings = null)
    {
        // The settings-independent collaborators are inert objects; build
        // them here so every seam has its peer regardless of intake timing.
        $this->scorer = new MyanimelistScorer(fn (): ?LoggerInterface => $this->logger);
        $this->mapper = new MyanimelistMapper();

        if ($settings !== null) {
            $this->applySettings($settings);
        }
    }

    /**
     * Receive the plugin's persisted settings from the host (S-mal-008).
     *
     * The loader calls this exactly once, between construction and
     * onEnable() (phlix-server PluginLoader::applyPersistedSettings). Every
     * fail-loud Client-ID rule — present but not a string, blank, non-
     * printable-ASCII — fires here, and the throw surfaces to the operator
     * as the loader's PluginEnableException carrying this message (the old
     * settings-constructor fallback swallowed it, phlix-myanimelist-045).
     * A later re-delivery replaces the transport under the new credential
     * and drops the final-map memo with it; the shipped host builds a fresh
     * instance per enable cycle, so re-delivery is the intake's own contract
     * for hosts/tests that drive it twice on one object.
     *
     * @param array{client_id?: mixed, use_ssl_verification?: mixed, ca_bundle?: mixed} $settings
     *        Raw persisted settings map. The MAP is tolerated in any partial
     *        or wrongly-typed shape — that is precisely what this boundary
     *        validates: client_id must arrive as a string (a non-string value
     *        throws; absent or null throws the required-client_id rule), and
     *        use_ssl_verification disables verification only when it is
     *        exactly boolean false — any other value of any type keeps
     *        verification on (fail-safe; coercion table on
     *        {@see MyanimelistTransport::$verifyTls}). ca_bundle is the
     *        optional trust anchor: absent or blank means the system CA
     *        store; a non-string or a path that is not a readable file
     *        throws at the boundary, and any accepted value keeps
     *        verification ON regardless of the raw toggle (precedence law on
     *        {@see MyanimelistTransport::$caBundle}).
     *
     * @throws \InvalidArgumentException
     */
    public function configure(array $settings): void
    {
        $this->applySettings($settings);
    }

    /**
     * The single settings intake behind BOTH boundaries (the constructor's
     * positional compat door and {@see self::configure()}): parses and
     * validates the plugin settings at the boundary (the fail-loud Client-ID
     * rules are documented inline below; the `use_ssl_verification`
     * coercion table lives on {@see MyanimelistTransport::$verifyTls} and
     * the `ca_bundle` trust-anchor law on {@see MyanimelistTransport::$caBundle}),
     * then wires the credential-bearing transport: MyanimelistTransport owns
     * every request, cache, rate-limit, retry, and coroutine-regime concern;
     * the logger and time-control seams on this class delegate inward to it.
     *
     * @param array{client_id?: mixed, use_ssl_verification?: mixed, ca_bundle?: mixed} $settings
     *
     * @throws \InvalidArgumentException
     */
    private function applySettings(array $settings): void
    {
        // phlix-myanimelist-010: a non-string delivery (a parsed list, a
        // YAML number) used to be laundered by the (string) cast into the
        // literal "Array" — printable ASCII, guard-passing, header-bound.
        // The type is now a boundary rule like blank and charset: refuse it
        // here, value-free (client_id is secret material), so a coerced
        // credential can never reach the wire at all.
        $rawClientId = $settings['client_id'] ?? null;
        if ($rawClientId !== null && !is_string($rawClientId)) {
            throw new \InvalidArgumentException(
                'MyAnimeList plugin "client_id" setting must be a string; received '
                . get_debug_type($rawClientId)
                . '. It is sent verbatim as the X-MAL-CLIENT-ID header, so a '
                . 'non-string value is refused at the boundary instead of '
                . 'stringified onto the wire.'
            );
        }

        $clientId = $rawClientId ?? '';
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

        // TLS posture boundary parse (coercion table on the
        // MyanimelistTransport::$verifyTls docblock):
        // strict identity against bool false, so only a genuine boolean
        // disable turns verification off — fail-safe for every other value.
        $verifyTls = ($settings['use_ssl_verification'] ?? true) !== false;

        // ca_bundle trust-anchor boundary parse (phlix-myanimelist-013,
        // law on MyanimelistTransport::$caBundle): absent or blank means the
        // system CA store — the pre-setting posture, unchanged. A delivered
        // value is trusted material, so it is policed like client_id:
        // non-string is refused rather than coerced (an array would stringify
        // to junk stream context bytes), and a path that is not a readable
        // regular file is refused at the boundary instead of failing every
        // handshake later with an opaque "cannot load CA file". A typo'd
        // bundle must never silently degrade to the system store: that is
        // the same advertised-vs-real bug class as the inert verify_ssl.
        $rawCaBundle = $settings['ca_bundle'] ?? null;
        $caBundle = null;
        if ($rawCaBundle !== null && $rawCaBundle !== '') {
            if (!is_string($rawCaBundle)) {
                throw new \InvalidArgumentException(
                    'MyAnimeList plugin "ca_bundle" setting must be a string path to a '
                    . 'PEM trust bundle; received ' . get_debug_type($rawCaBundle) . '.'
                );
            }

            $caBundle = trim($rawCaBundle);
            if ($caBundle === '') {
                // Whitespace-only is a blank delivery: system CA store.
                $caBundle = null;
            } elseif (!is_file($caBundle) || !is_readable($caBundle)) {
                throw new \InvalidArgumentException(
                    'MyAnimeList plugin "ca_bundle" points at "' . $caBundle
                    . '", which is not a readable file. The CA bundle is the TLS trust '
                    . 'anchor for the credential-bearing path — a broken path is refused '
                    . 'at the settings boundary instead of failing every handshake later. '
                    . 'Leave the setting blank to use the system CA store.'
                );
            }
        }

        $this->transport = new MyanimelistTransport($clientId, $verifyTls, fn (): ?LoggerInterface => $this->logger, $caBundle);

        // A re-delivery rotates the credential, and the final-map memo is
        // derived state over the PREVIOUS transport's cached bodies — drop it
        // here, not only at disable, so no map made under the old Client ID
        // outlives the swap (the memo's own rotation law, phlix-myanimelist-030).
        $this->mapMemo = [];
    }

    /**
     * The wired transport, or a loud refusal when the entry was used without
     * its settings ever being delivered — the host contract is construct
     * bare → configure() → onEnable(), and an instance that skipped intake
     * has no credential to speak with, so it fails loudly instead of firing
     * an uncredentialed request (phlix-myanimelist-045).
     */
    private function transport(): MyanimelistTransport
    {
        if ($this->transport === null) {
            throw new \LogicException(
                'MyAnimeList provider used before its settings were delivered: the host must'
                . ' call configure() (ConfigurableInterface) before onEnable(); this instance'
                . ' has no validated client_id and issues no MAL request.'
            );
        }

        return $this->transport;
    }

    /**
     * Inject an optional PSR-3 logger.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Test seam: installs a deterministic monotonic clock.
     * Delegates to MyanimelistTransport::setClockForTest.
     */
    public function setClockForTest(\Closure $clock): void
    {
        $this->transport()->setClockForTest($clock);
    }

    /**
     * Test seam: swaps the rate-limit sleep implementation.
     * Delegates to MyanimelistTransport::setTimerSleepForTest.
     */
    public function setTimerSleepForTest(\Closure $timerSleep): void
    {
        $this->transport()->setTimerSleepForTest($timerSleep);
    }

    /**
     * Test seam: swaps the flight-await wait tick.
     * Delegates to MyanimelistTransport::setWaitTickForTest.
     */
    public function setWaitTickForTest(\Closure $waitTick): void
    {
        $this->transport()->setWaitTickForTest($waitTick);
    }

    /**
     * Test seam: installs a coroutine-hooks regime probe (resets the memo
     * in the transport). Delegates to
     * MyanimelistTransport::setCoroutineHooksProbeForTest.
     */
    public function setCoroutineHooksProbeForTest(\Closure $probe): void
    {
        $this->transport()->setCoroutineHooksProbeForTest($probe);
    }

    /**
     * Test seam: installs the native-coroutine context probe.
     * Delegates to MyanimelistTransport::setCoroutineContextProbeForTest.
     */
    public function setCoroutineContextProbeForTest(\Closure $probe): void
    {
        $this->transport()->setCoroutineContextProbeForTest($probe);
    }

    /**
     * Enables the provider: clears the disabled latch, re-arms the regime
     * memo and warn-once latch on the transport, wires the host logger when
     * the container carries one, and registers the adapter with the metadata
     * manager when available.
     */
    public function onEnable(ContainerInterface $container): void
    {
        $this->disabled = false;

        // phlix-myanimelist-001: a (re-)enable re-measures the regime and
        // gets a fresh refusal-warning budget — one warning per enable
        // cycle, not one per process lifetime.
        $this->transport()->beginEnableCycle();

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
     * Best-effort adapter registration with the host MetadataManager when
     * the container carries one; failures degrade to enabled-but-not
     * registered, logged with the reason scrubbed for log safety.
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
     * Lazily builds the metadata adapter wrapping this provider; memoized
     * because the host treats the adapter instance as an identity.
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
     * `metadata.provider_priority` list to sequence this source among the
     * other plugin sources.
     *
     * Registration, not the priority list, is what makes the host consult
     * this source: `onEnable` registers the name and the background
     * enricher then consults it for newly added items regardless of the
     * lists. The name appears in the host's default priority map ONLY under
     * the `anime` entry (`['anidb', 'myanimelist', 'tvdb', 'fanart',
     * 'local']`), and per {@see supportedMediaTypes()} that entry is inert
     * for items: consultation is keyed to the ITEM's media type, and the
     * shipped `movie`/`series` defaults are `['tmdb', 'imdb']`
     * (`phlix-server/config/metadata.php`) — no `myanimelist`. Absence from
     * those lists changes only the plugin-vs-plugin consult order (listed
     * names first, remaining registered sources after), never whether this
     * source is reached, and no position outranks the built-in providers —
     * plugin records always merge under theirs (see the README's "After
     * enabling" section).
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
     * Answering for a type is not the same as being named in its priority
     * list: once the plugin is enabled, the host reaches this source for
     * new items of a type it supports — registration, not
     * `metadata.provider_priority`, is the gate — and the lists only
     * sequence it against the other plugin sources (see
     * {@see sourceName()} and the README's "After enabling"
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
     * MetadataSourceInterface search: ranked candidates for a title query.
     *
     * Rows are the adapter's rows with the host-triad gates applied (a usable
     * external id is mandatory). A `title` the adapter omitted stays omitted
     * here — see the absent-not-null note in the loop below
     * (phlix-myanimelist-047).
     *
     * @return array<int, array{id: non-empty-string, title?: string, overview?: string, poster_path?: string, score?: int}>
     */
    public function search(string $query, array $options = []): array
    {
        $results = [];
        foreach ($this->adapter()->search($query, $options) as $row) {
            $id = $row['id'] ?? '';
            if (!is_string($id) || $id === '') {
                continue; // a usable external id is mandatory for the host triad
            }
            /** @var array{id: non-empty-string, title?: string, overview?: string, poster_path?: string, score?: int} $entry */
            $entry = ['id' => $id];
            // Absent-not-null (phlix-myanimelist-047): the adapter leaves the
            // key off a row whose title never resolved (phlix-myanimelist-029
            // forbids persisting the query, -006 the present-empty shape), and
            // the former `(string) ($row['title'] ?? '')` re-materialized that
            // absence as `''` one frame later — which the host's
            // asNullableString reads back as "has title". Carry the absence.
            if (isset($row['title']) && is_string($row['title']) && $row['title'] !== '') {
                $entry['title'] = $row['title'];
            }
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
     * MetadataSourceInterface details for a canonical MAL id.
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        return $this->adapter()->getDetails($externalId, $options);
    }

    /**
     * MetadataSourceInterface images: canonical picture groups.
     */
    public function getImages(string $externalId): array
    {
        return $this->normalizeImageGroups($this->adapter()->getImages($externalId));
    }

    /**
     * Exact-or-null MAL id for a title (phlix-myanimelist-011: trim once,
     * lowercase; never re-normalizes per attempt). Returns null when the
     * query is too short, disabled, or nothing clears the match bar.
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

        if (mb_strlen($trimmed, 'UTF-8') < self::MIN_QUERY_LENGTH) {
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
     * Ranked candidate ids for a title, capped at $maxResults.
     * @param string $title      Anime title to search for.
     * @param int    $maxResults Upper bound on returned candidates.
     * @return list<array{id: int, title: string, score: int}> Ranked best-first.
     */
    public function findCandidatesByTitle(string $title, int $maxResults): array
    {
        if ($maxResults < 1 || $this->disabled) {
            return [];
        }

        $trimmed = trim($title);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') < self::MIN_QUERY_LENGTH) {
            return [];
        }

        return array_slice($this->searchRankedCandidates($trimmed), 0, $maxResults);
    }

    /**
     * Internal metadata shape for one canonical MAL id (empty on miss).
     *
     * The details hop behind this call is memoized by cacheKey
     * (phlix-myanimelist-030, S-mal-025): a triad that re-enters for the
     * same id inside the TTL window — search's enrichment hop, getDetails,
     * getImages, or a host pass over a just-resolved item — gets the
     * already-mapped array back without re-parsing or re-mapping the cached
     * body. See {@see self::$mapMemo} for the freshness law.
     *
     * @param int $malId MAL anime ID.
     * @return array<string, mixed> Mapped metadata array — resolved keys
     */
    public function fetchAnimeMetadata(int $malId): array
    {
        if ($this->disabled) {
            return [];
        }

        if ($malId <= 0) {
            return [];
        }

        $cacheKey = $this->detailsCacheKey($malId);

        $memo = $this->readMapMemo($cacheKey);
        if ($memo !== null) {
            return $memo;
        }

        $anime = $this->fetchAnimeDetails($malId);
        if ($anime === null) {
            return [];
        }

        $mapped = $this->mapToMetadataReturn($anime);
        $this->storeMapMemo($cacheKey, $mapped);

        return $mapped;
    }

    /**
     * Disables the provider and drops all per-connection state through the
     * transport (caches, in-flight joins, and the pooled HTTP client); see
     * phlix-myanimelist-023/-005/-050/-027 for the why behind the drop.
     *
     * The final-map memo (phlix-myanimelist-030) is dropped here too: it is
     * derived state over transport-cached bodies, and a purge that stopped
     * at the transport would leave maps of pre-rotation bodies readable.
     */
    public function onDisable(): void
    {
        $this->disabled = true;
        $this->mapMemo = [];
        $this->transport?->dropState();
    }

    /**
     * Event names this provider subscribes to (currently none).
     */
    public function subscribedEvents(): array
    {
        return [];
    }

    /**
     * Deprecated file-name lookup kept for legacy EXTERNAL callers only:
     * extracts a candidate title, finds the id, fetches details, maps to the
     * historical array shape. The host does not call it and the adapter's
     * live path is the triad (search/getDetails/getImages) — no interface
     * declares `lookup`, so its only callers are legacy external
     * integrations (PG-057).
     *
     * @deprecated since v0.3.0 — removal planned for v0.4.0 together with
     *     the filename corpus it alone exercises (PG-057).
     *
     * @param string $filePath Absolute filesystem path of the media item.
     * @return array<array-key, mixed> Historical metadata shape; unresolved
     *     fields absent (mapToMetadataReturn contract).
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
    // HTTP override seam and reflection-pinned delegating seams: the
    // implementations live on the collaborators (S-myanimelist-23)
    // -------------------------------------------------------------------------

    /**
     * The provider's single override seam: search and detail fetches flow their
     * requests through here, and the test suite replaces this method on an
     * anonymous subclass to pin the request flow and the page walk without a
     * live network.
     *
     * The implementation lives on MyanimelistTransport (S-myanimelist-23):
     * rate limiting, retries, the caches, and the coroutine regime rules. The
     * method itself deliberately stays non-final on this class — test drivers
     * override it and call parent::httpGetJson(), which now delegates inward.
     * @param string $url Absolute MAL API URL (already query-encoded).
     * @return array<string, mixed>|null Decoded JSON object or null on
     */
    protected function httpGetJson(string $url): ?array
    {
        return $this->transport()->httpGetJson($url);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::requestAndWait (S-myanimelist-23).
     * @param string $url
     * @return Response|null
     */
    protected function requestAndWait(string $url): ?Response
    {
        return $this->transport()->requestAndWait($url);
    }

    /** @internal Reflection-pinned seam; lives on MyanimelistTransport::getHttpClient (S-myanimelist-23). */
    protected function getHttpClient(): Client
    {
        return $this->transport()->getHttpClient();
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::enforceRateLimit (S-myanimelist-23).
     * @return bool true = the caller may issue; false = deferred by back-off
     *     or limiter degraded (S-mal-013).
     */
    protected function enforceRateLimit(): bool
    {
        return $this->transport()->enforceRateLimit();
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::recordRetryAfterFromResponse (S-myanimelist-23).
     * @param Response $response
     * @return void
     */
    protected function recordRetryAfterFromResponse(Response $response): void
    {
        $this->transport()->recordRetryAfterFromResponse($response);
    }

    /** @internal Reflection-pinned seam; lives on MyanimelistTransport::coroutineHooksActive (S-myanimelist-23). */
    protected function coroutineHooksActive(): bool
    {
        return $this->transport()->coroutineHooksActive();
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistScorer::scoreSearchResults (S-myanimelist-23).
     * @param array<string, mixed> $response
     * @param string $query
     * @return int|null
     */
    protected function scoreSearchResults(array $response, string $query): ?int
    {
        return $this->scorer->scoreSearchResults($response, $query);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistScorer::scoreCandidateTitles (S-myanimelist-23).
     * @param array<int, string> $titles
     * @param string $queryLower
     * @param int $queryLen
     * @return int
     */
    protected function scoreCandidateTitles(array $titles, string $queryLower, int $queryLen): int
    {
        return $this->scorer->scoreCandidateTitles($titles, $queryLower, $queryLen);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::formatByteSize (S-myanimelist-23).
     * @param int|numeric-string $bytes
     */
    protected static function formatByteSize(int|string $bytes): string
    {
        return MyanimelistTransport::formatByteSize($bytes);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::estimateRetainedBytes (S-myanimelist-23).
     * @param array<array-key, mixed> $data
     * @return int
     */
    protected static function estimateRetainedBytes(array $data): int
    {
        return MyanimelistTransport::estimateRetainedBytes($data);
    }

    /** @internal Reflection-pinned seam; lives on MyanimelistTransport::scrubForLog (S-myanimelist-23). */
    private function scrubForLog(string $message): string
    {
        return MyanimelistTransport::scrubForLog($message);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::readMemoryAnswer (S-myanimelist-23).
     * @param string $cacheKey
     * @return array{hit: bool, value: array<string, mixed>|null} Cached answer
     *     carrier; see MyanimelistTransport::readMemoryAnswer.
     */
    private function readMemoryAnswer(string $cacheKey): array
    {
        return $this->transport()->readMemoryAnswer($cacheKey);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::awaitFlight (S-myanimelist-23).
     * @param string $cacheKey
     * @return bool
     */
    private function awaitFlight(string $cacheKey): bool
    {
        return $this->transport()->awaitFlight($cacheKey);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistTransport::handleResponseObject (S-myanimelist-23).
     * @param string $cacheKey
     * @param Response $response
     * @return array<string, mixed>|null
     */
    private function handleResponseObject(string $cacheKey, Response $response): ?array
    {
        return $this->transport()->handleResponseObject($cacheKey, $response);
    }

    /** @internal Reflection-pinned seam; lives on MyanimelistTransport::detectCoroutineHooks (S-myanimelist-23). */
    private static function detectCoroutineHooks(): bool
    {
        return MyanimelistTransport::detectCoroutineHooks();
    }

    /** @internal Reflection-pinned seam; lives on MyanimelistTransport::detectNativeCoroutine (S-myanimelist-23). */
    private static function detectNativeCoroutine(): bool
    {
        return MyanimelistTransport::detectNativeCoroutine();
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::normalizeImageGroups (S-myanimelist-23).
     * @param array<array-key, array<array-key, array<string, mixed>>> $groups
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>>
     */
    private function normalizeImageGroups(array $groups): array
    {
        return $this->mapper->normalizeImageGroups($groups);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::parseAnimeResponse (S-myanimelist-23).
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    private function parseAnimeResponse(array $raw): ?array
    {
        return $this->mapper->parseAnimeResponse($raw);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::extractFanartUrl (S-myanimelist-23).
     * @param array<string, mixed> $raw
     * @return string|null
     */
    protected function extractFanartUrl(array $raw): ?string
    {
        return $this->mapper->extractFanartUrl($raw);
    }

    /** @internal Reflection-pinned seam; lives on MyanimelistMapper::extractAnimeName (S-myanimelist-23). */
    private function extractAnimeName(string $filePath): ?string
    {
        return $this->mapper->extractAnimeName($filePath);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::mapToMetadataReturn (S-myanimelist-23).
     * @param array<string, mixed> $anime
     * @return array<string, mixed>
     */
    private function mapToMetadataReturn(array $anime): array
    {
        return $this->mapper->mapToMetadataReturn($anime);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::mapType (S-myanimelist-23).
     * @param mixed $mediaType
     * @return string|null
     */
    protected function mapType(mixed $mediaType): ?string
    {
        return $this->mapper->mapType($mediaType);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::mapStatus (S-myanimelist-23).
     * @param mixed $status
     * @return string|null
     */
    protected function mapStatus(mixed $status): ?string
    {
        return $this->mapper->mapStatus($status);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::mapRuntimeTicks (S-myanimelist-23).
     * @param mixed $seconds
     * @return int|null
     */
    protected function mapRuntimeTicks(mixed $seconds): ?int
    {
        return $this->mapper->mapRuntimeTicks($seconds);
    }

    /**
     * @internal Reflection-pinned seam; lives on MyanimelistMapper::httpsUrl (S-myanimelist-23).
     * @param mixed $value
     * @return string|null
     */
    private function httpsUrl(mixed $value): ?string
    {
        return $this->mapper->httpsUrl($value);
    }

    /**
     * Internal: find a MAL anime ID by title via the search endpoint.
     *
     * Thin wrapper over {@see searchRankedCandidates()}: the single-winner
     * answer is the head of the ranked list. Scoring (all available titles:
     * main + English + Japanese + synonyms, exact > prefix > contains) and
     * the boundary table for the scorer's private `MIN_MATCH_SCORE` floor
     * live on {@see MyanimelistScorer::scoreSearchResults()}, which the page
     * walk delegates to.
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
     * Ranked candidates for a title. The page walk itself lives on
     * MyanimelistScorer::searchRankedCandidates(); this seam hands it the
     * httpGetJson() override path so test drivers keep dispatching
     * (implementation moved per S-myanimelist-23).
     * @param string $title Anime title to search for (already door-guarded).
     * @return list<array{id: int, title: string, score: int}> Ranked best-first.
     */
    private function searchRankedCandidates(string $title): array
    {
        return $this->scorer->searchRankedCandidates($title, fn (string $url): ?array => $this->httpGetJson($url));
    }

    /**
     * Fetch full anime details from MAL by ID.
     *
     * @param int $malId MAL anime ID.
     *
     * @return array<string, mixed>|null Parsed anime data or null on failure.
     */
    private function fetchAnimeDetails(int $malId): ?array
    {
        $response = $this->httpGetJson($this->detailsUrl($malId));
        if ($response === null) {
            return null;
        }

        return $this->parseAnimeResponse($response);
    }

    /**
     * The details endpoint URL for one canonical MAL id — the single place
     * the URL is composed, so the memo key below can never address a
     * different request than the one actually issued.
     *
     * @param int $malId MAL anime ID (positive; callers door-guard).
     *
     * @return non-empty-string
     */
    private function detailsUrl(int $malId): string
    {
        return self::API_BASE . '/anime/' . $malId . '?fields=' . MyanimelistMapper::DETAIL_FIELDS;
    }

    /**
     * The memo/cache key for one details request: md5 of the URL, the exact
     * key law {@see MyanimelistTransport::httpGetJson()} uses for its own
     * response cache (phlix-myanimelist-030).
     *
     * @param int $malId MAL anime ID (positive; callers door-guard).
     *
     * @return non-empty-string
     */
    private function detailsCacheKey(int $malId): string
    {
        return md5($this->detailsUrl($malId));
    }

    /**
     * Fresh memo hit for a cacheKey, or null on miss/expiry.
     *
     * Ages against {@see MyanimelistTransport::CACHE_TTL_SEC} read through
     * the transport's clock seam, so the same fake clock that drives every
     * other TTL in tests drives this one, and an expired entry is dropped
     * on read (never served stale, never resurrected).
     *
     * @param string $cacheKey md5 details URL (see {@see detailsCacheKey()}).
     *
     * @return array<string, mixed>|null The mapped array, or null when absent/expired.
     */
    private function readMapMemo(string $cacheKey): ?array
    {
        if (!isset($this->mapMemo[$cacheKey])) {
            return null;
        }

        [$mapped, $storedAt] = $this->mapMemo[$cacheKey];
        if ($this->transport()->now() - $storedAt >= MyanimelistTransport::CACHE_TTL_SEC) {
            unset($this->mapMemo[$cacheKey]);

            return null;
        }

        return $mapped;
    }

    /**
     * Record the final map for a cacheKey, capped at
     * {@see MAP_MEMO_MAX_ENTRIES} with oldest-inserted eviction — the same
     * bound law as the transport response cache (phlix-myanimelist-030).
     *
     * @param string               $cacheKey md5 details URL.
     * @param array<string, mixed> $mapped   Result of mapToMetadataReturn().
     */
    private function storeMapMemo(string $cacheKey, array $mapped): void
    {
        $this->mapMemo[$cacheKey] = [$mapped, $this->transport()->now()];

        // Cap the memo (same bound law as the transport cache): PHP arrays
        // preserve insertion order, so the first key is the oldest entry —
        // unlike the transport, a memo READ deliberately does not re-insert
        // the hit (the map is tiny and the re-hash costs more than the
        // ordering buys), so this is FIFO over map time, not LRU.
        if (count($this->mapMemo) > self::MAP_MEMO_MAX_ENTRIES) {
            $oldest = array_key_first($this->mapMemo);
            if ($oldest !== null) {
                unset($this->mapMemo[$oldest]);
            }
        }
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
}
