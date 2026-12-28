# phlix-plugin-myanimelist

[![tests](https://github.com/detain/phlix-plugin-myanimelist/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-myanimelist/actions/workflows/test.yml)

> MyAnimeList metadata provider plugin for [Phlix](https://github.com/detain/phlix-server)
> — anime titles, descriptions, episodes, ratings via the MyAnimeList API v2.

## Overview

This plugin fetches structured anime metadata from [MyAnimeList](https://myanimelist.net/)
using the official **MAL API v2** (`https://api.myanimelist.net/v2`):

1. **Search** (`GET /anime?q=...&limit=100`, following `paging.next` within a small page budget) — resolve a title to a MAL anime ID (best match; an opt-in `candidates` option returns the ranked candidates instead)
2. **Details** (`GET /anime/{id}?fields=...`) — fetch titles, synopsis, episodes, rating, studio

Every request carries an `X-MAL-CLIENT-ID` header with your MyAnimeList Client ID.

## Features

- **Title search** — query MAL for the best-matching anime ID
- **Full metadata** — primary/English/Japanese titles, synonyms, genres, year, type, rating
- **Episode info** — episode count and average episode runtime
- **Synopsis** — long-form description text
- **No SDK** — plain HTTP/JSON against the MAL REST API via the composer-installed
  [`workerman/http-client`](https://github.com/workerman-php/http-client) async client
  (`Workerman\Http\Client` over pooled HTTPS), not PHP stream wrappers.

## Runtime requires

The full require set, verbatim from `composer.json` — a host missing any of it
fails at install or at first request, not silently:

- `php` `>=8.3`
- `detain/phlix-shared` `^0.60.0`
- `ext-mbstring` — scoring and title normalization (`mb_strtolower`,
  `mb_strlen`) fatal without it
- `ext-openssl` — the MAL API is HTTPS-only through the pooled client
- `psr/container` `^1.1 || ^2.0`
- `psr/log` `^1.0 || ^2.0 || ^3.0`
- `workerman/http-client` `^3.1`
- `workerman/workerman` `^5.1.11` — the async client's timer:
  `Workerman\Timer::sleep()` is used directly for rate-limit pauses

This is why Install step 4 runs `composer install --no-dev`. The async HTTP wait and the
rate-limit pauses additionally rely on the **Swoole coroutine runtime hooks**
(`ext-swoole`, suggested in `composer.json`) being active in the resident
worker; unhooked, both are real blocking calls — see *Coroutine regime gate*
under MAL API Notes.

**Phlix server (capability).** Separately from the require set, the host
capability to consult plugin metadata sources needs a Phlix server built
**after the `v1.2.3` tag**. `plugin.json` declares
`phlix_min_server_version: "1.2.0"`; that floor covers the install /
configure / enable mechanics only. The host code that consults and consumes
plugin sources landed on `phlix-server` master after the newest v1.2.x tag,
and the self-reported version constant trailed the tags: the v1.2.3 release
itself still reports `1.2.2`, and the `1.2.3` value first appears on builds
from 2026-08-05 onward. Builds carrying the consultation capability while
still reporting `1.2.2` (2026-07-21 through 2026-08-04) are indistinguishable
from the incapable tagged hosts, so no manifest floor keyed to the
self-reported version can cleanly separate the eras. **Owner decision
(2026-12-28, phlix-myanimelist-041):** the declared floor stays `1.2.0`
and this disclosure is the remedy of record; the capability-handshake
alternative (server exposes a `metadata_sources_v1` flag on settings/GET,
the plugin gates enable on it) was weighed and deferred as a cross-repo
`phlix-server` change. The decision row lives in
[`docs/tickets.md`](docs/tickets.md). On a 1.2.0–1.2.3 tagged host, an
installed, configured, enabled plugin errors nothing and logs nothing —
items simply
never receive MAL-sourced metadata, because no code in those builds consults
it. On a post-v1.2.3 build enabling is what activates consultation: see the
*After enabling* section below.

## Install

The plugin is unsigned by design. Install via the Phlix admin UI:

1. Log in to your Phlix server as an admin user (`users.is_admin = 1`).
2. Browse to `/app/admin/plugins`.
3. Paste this URL into the **Install from URL** form:

   ```
   https://raw.githubusercontent.com/detain/phlix-plugin-myanimelist/master/plugin.json
   ```

4. The server downloads and validates the manifest, runs `composer install --no-dev`, and stores a row in the `plugins` table.
5. Configure your MyAnimeList Client ID in the plugin settings form.
6. Enable the plugin.

### Getting a MyAnimeList Client ID

1. Sign in at [myanimelist.net](https://myanimelist.net/).
2. Go to [API → Create ID](https://myanimelist.net/apiconfig).
3. Create an app, choosing **App Type** "web" or "other".
4. MAL requires an **App Redirect URL**: any value works (e.g. `http://localhost`) —
   this plugin uses only the Client ID and never runs an OAuth redirect flow.
5. Copy the **Client ID** (the Client Secret is not needed for read-only metadata).

## Configuration

Configure these in the Phlix admin **Plugins → Configure** dialog; the
credential walkthrough is *Getting a MyAnimeList Client ID* under Install.

| Setting | Type | Required | Default | Tier | Description |
|---------|------|----------|---------|------|-------------|
| `client_id` | string (secret) | **Yes** | — | `standard` | Your MyAnimeList Client ID, sent verbatim as the `X-MAL-CLIENT-ID` header. Must be printable ASCII with no spaces (see the validation note below). |
| `use_ssl_verification` | boolean | No | `true` | `advanced` | Verify TLS certificates when calling the MAL API. Disable only as a last resort where the system CA store is broken and verification cannot pass for environment reasons — no proxy path is wired, so disabling does not route through one. Prefer `ca_bundle`, which keeps verification on. |
| `ca_bundle` | string | No | *(blank — system CA store)* | `advanced` | Path to a PEM CA trust bundle pinning the MAL API's issuer (the middle rung for a private-CA TLS terminator: verification stays **on** with `cafile` pinned). A non-string or unreadable path is refused at the settings boundary; setting it forces verification on even if `use_ssl_verification` was disabled. |

The plugin validates `client_id` at the settings boundary — the host loader
delivers the persisted map through `configure()` before enabling (and
legacy callers passing settings to the constructor hit the same rules):
enabling with a blank or missing Client ID throws immediately instead of
storing the credential and failing later on every request. A **non-string**
delivery throws too — an array used to stringify to the literal `"Array"`
and ride the header as a garbage credential. And because the value is sent
**verbatim** as the `X-MAL-CLIENT-ID` header, it must be printable ASCII
with no spaces: a **pasted Client ID with a trailing space is a
configure-time fatal**, not a silent 401 — the single most likely operator
mistake, and the one this guard exists to name. CR/LF or other control
bytes (a header-injection primitive) are refused by the same rule.

## After enabling

**Enabling the plugin is itself what activates background enrichment.**
`onEnable` registers the provider with the host MetadataManager under the
source name `myanimelist`, answering for the media types **`series`** and
**`movie`** — anime titles live in libraries as ordinary `series`/`movie`
items; `anime` is only a library/scanner label, never an item type. On any
build carrying the consultation capability (above), the enricher then walks
every source *registered* for a new item's type, so newly added `series` and
`movie` items do receive MAL requests and MAL-sourced gap-fill.

`metadata.provider_priority` — an ordered list of source names per media
type — does **not** gate that consultation, and the shipped defaults (the
`movie` and `series` lists are both `["tmdb", "imdb"]`, which exclude
`myanimelist`) change nothing about it. The setting only sequences plugin
sources that are already registered, and it does so below the built-ins: the
resolver merges plugin records **under** TMDb/IMDb, so plugin data fills only
the fields the built-ins leave empty. The default `anime` list does name
`myanimelist`, but because no media item ever has the `anime` type, that
entry is inert.

To order MAL against the *other plugin* sources (anidb, omdb, …), an admin
adds its name to the lists items actually use:

1. In the Phlix admin UI, open **Settings → Metadata** — the
   `metadata.provider_priority` control (*Metadata provider priority*).
2. Add `"myanimelist"` to the `movie` and/or `series` list. Position decides
   which listed plugin is consulted first; registered plugins the list does
   not name are still consulted afterwards. **No position outranks a
   built-in provider:** placing the name before `tmdb` does not prefer MAL
   for any field TMDb supplies, because plugin records merge under the
   built-ins.
3. Save. An override **replaces** the default list of every type it names
   outright (types it does not name keep their defaults), and the priority
   map is resolved once per worker — changes take effect after a server
   restart.

Minimal override (MAL named on both types — position matters only against
the other plugin names):

```json
{
  "movie":  ["tmdb", "imdb", "myanimelist"],
  "series": ["tmdb", "imdb", "myanimelist"]
}
```

Enrichment is additionally gated by the server build's capability: even a
registered plugin answers nothing on tagged 1.2.x hosts — see the
*Phlix server (capability)* note under Runtime requires.

## How It Works

`onEnable` registers the {@see MyanimelistMetadataProviderAdapter} with the host's
MetadataManager, which then drives the standard triad against the adapter:

1. **Search** — `GET /anime?q=<title>&limit=100&fields=id,title,alternative_titles` (MAL's window cap), following the server-advertised `paging.next` link for up to 3 pages so an exact match ranked below the first window is still reachable. Every candidate MAL returns is scored against all of its titles (exact > prefix > contains, including English/Japanese/synonym
   alternatives) and the single best match is returned — MAL's popularity ranking is not taken at
   face value. Callers that want the choice set pass `$options['candidates']` and receive every
   floor-clearing candidate ranked best-first with its `score` (head row enriched like the default).
2. **Details** — `GET /anime/{id}?fields=...` for full anime data.
3. **Images** — poster (`main_picture`) + fanart (first `pictures` entry).

The legacy `lookup($filePath)` entry point (filename parsing → search → details) is
**deprecated**: the host does not call it — the live path is the adapter triad above.
No interface declares `lookup`, so it is retained only for legacy external callers;
it (and the filename corpus it alone exercises) is scheduled for removal in v0.4.0.
Like the adapter-routed bridge calls, it honors the PG-171 disable latch: after
`onDisable()` it returns `[]` without touching the API.

## MAL API Notes

- **Protocol**: REST/JSON over HTTPS to `https://api.myanimelist.net/v2`
- **Auth**: every request sends `X-MAL-CLIENT-ID: <client_id>`
- **Redirects**: refused outright (`'allow_redirects' => ['max' => 0]`) — the credential header is never
  re-issued to a redirect target; a 3xx is treated as a failed lookup
- **Search**: `GET /anime?q=<query>&limit=100&fields=id,title,alternative_titles` → `{ "data": [ { "node": { "id", "title", ... } } ], "paging": { "next": ... } }`; a `paging.next` link is followed only when it is an absolute `https` URL on the pinned API host (the credential header is never re-issued to another origin), at most 3 pages per lookup
- **NSFW default-deny**: requests never send `nsfw`/`nsfw_all`, so MAL omits
  adult entries from search and refuses them via details — adult variants
  simply never match. The details `rating` classification (`g`, `pg-13`,
  `r-17`, `rx`) is still surfaced as `adult_rating` on the metadata map so a
  host that resolves entries by other means can apply its own gate
- **Details**: `GET /anime/{id}?fields=id,title,main_picture,alternative_titles,start_date,synopsis,mean,num_scoring_users,genres,num_episodes,media_type,status,studios,average_episode_duration,rating,pictures` (`pictures` is what makes `fanart_url` possible — drop it and the `fanart_url` key is simply absent, never present-null)
- **`fields=` is the headline MAL gotcha**: MAL returns nested data
  (`alternative_titles`, `genres`, `studios`, `pictures`, …) only for fields
  that are explicitly listed in the `fields=` parameter, on both the details
  and search endpoints. Trimming a field from the list fails SILENTLY —
  no error, no warning — the metadata just degrades: the `genres`/`studio`
  keys are absent, `fanart_url` is absent, scoring is reduced to
  main-title matching (English/Japanese/synonym alternatives disappear),
  and `adult_rating` vanishes. Every key
  the parsers read is requested; if you edit `DETAIL_FIELDS` or the search
  `fields=`, keep the consumed set complete.
- **Rate limiting**: ~1 request/second **machine-wide** (myanimelist-024). The
  inter-request floor is a shared token bucket — one flock-guarded state file
  every resident worker transacts (`MyanimelistRateLedger`), so a pool of N
  workers that wakes at one instant is awarded slots stacked one interval
  apart instead of each worker's private ledger licensing its own 1/s (the
  synchronized ~14-deep burst the estate-default 14-worker pool used to
  present). Honest residuals: the `Retry-After` window stays process-local, so
  a 429/503 parks only the worker that read the header (the shared bucket caps
  the fleet's rate, never broadcasts one worker's server-named window); and if
  the state file cannot be opened, locked, read or written the limiter
  degrades to per-process pacing — roughly N/s aggregate again — with one
  logged warning naming the path, never to unpaced issuing. The venue default
  is `sys_get_temp_dir()/phlix-myanimelist-rate.json`, overridable with
  `PHLIX_MAL_RATE_STATE` (a path, or `off` to decline cross-process pacing);
  a `Retry-After` on 429/503 is honored
  but clamped to 300s (non-finite header values fall back to the default
  interval) so one pathological response can never park a resident worker
  (the pause yields to the event loop only under Swoole runtime hooks; in an
  unhooked worker the regime gate below refuses the lookup before a pause is
  ever scheduled). A **title search is a two-hop path** (ID search, then
  details enrichment — two distinct URLs), so its effective limiter cost is
  **2×1/s per worker** — up to 2 slots and ~2 s of pacing per search. The ID
  hop may span up to 3 search pages when MAL advertises `paging.next`
  (window-100 walk, phlix-myanimelist-012), each page turn consuming its own
  slot, so the honest worst case for one search is 4 slots and ~4 s.
  Duplicate concurrent lookups of the **same** URL coalesce through a
  single-flight map: a joiner awaits the one in-progress flight and reads its
  parked answer instead of reserving its own slot and re-fetching (a failed
  or over-cap flight parks no answer, and the joiner then takes a fresh
  flight itself)
- **Coroutine regime gate**: every cooperative timing above assumes the Swoole
  runtime hooks (`ext-swoole`) are active in the resident worker — without
  them `usleep` and `Timer::sleep()` are real blocking calls. The provider
  probes the regime once per enable; in an unhooked runtime every MAL lookup
  is refused fail-fast — a single logged warning, no request, no wait loop,
  no sleep — instead of burning ~11s of worker time per query (fresh cache
  hits are still served). Run the server with coroutine hooks enabled or
  disable this plugin
- **Caching**: decoded 2xx bodies are cached per URL for 1h (TTL) with the
  cache capped at 512 entries (least-recently-**used** evicted — a fresh read
  renews the entry). Each entry is also bounded by a 256 KiB retained-decoded
  estimate: a decoded PHP array weighs roughly 2–5x its wire bytes, so a
  raw-body-only cap let one response park far more than the cache's nominal
  footprint — an over-cap decoded structure is served once but never
  retained (logged "response served, not cached"). A 404 additionally earns a 60-second negative
  cache tombstone, so a permanently dead id stops re-costing a live request
  and a rate-limiter slot on every metadata pass forever; both maps are
  dropped on disable, so bodies fetched under a rotated `client_id` are not
  replayed

See the [MAL API v2 reference](https://myanimelist.net/apiconfig/references/api/v2) for full details.

## Data Returned

The detail map carries **only resolved keys** — a field this source cannot
resolve is **absent, never present-null** (the shared
`MetadataSourceInterface::getDetails()` contract: absent keys signal "this
source has no value", so host `array_key_exists` consumers never see false
data). `mal_id` is always present on a match. A fully-resolved entry:

```php
[
    'title'         => 'Cowboy Bebop',         // Primary title
    'original_name' => 'カウボーイビバップ',   // Japanese title (falls back to title)
    'overview'      => 'In the year 2071...',  // Synopsis
    'year'          => 1998,                   // First-aired year
    'genres'        => ['Action', 'Sci-Fi'],   // Genre names
    'rating'        => 8.75,                   // MAL mean score (0-10)
    'vote_count'    => 900000,                 // Number of scoring users
    'poster_url'    => 'https://cdn.myanimelist.net/images/anime/4/19644l.jpg',
    'fanart_url'    => 'https://cdn.myanimelist.net/images/anime/1904/120844.jpg', // first `pictures` entry (large preferred, medium fallback); key absent when the anime has none
    'episodes'      => 26,                     // Episode count
    'type'          => 'tv',                   // tv / movie / ova / special / ona / music
    'mal_id'        => 1,                      // MyAnimeList anime ID
    'titles'        => ['Cowboy Bebop', 'カウボーイビバップ', 'Cowboy Bebop (1998)'],
    'status'        => 'Finished',             // Finished / Currently Airing / Upcoming
    'runtime_ticks' => 14400000000,            // Avg episode length in ticks (1s = 10,000,000)
    'studio'        => 'Sunrise',              // First studio name
    'adult_rating'  => 'pg-13',                // MAL classification: g / pg-13 / r-17 / rx — host-side gating input; key absent if `rating` was trimmed from `fields=`
    // Canonical host-wire aliases (phlix-myanimelist-043): the names the
    // server's FieldMappers::fromGeneric() reads, appended after the 17
    // internal keys above — each mirrors a resolved source key and is
    // absent exactly when that key is. Internal keys are never renamed.
    'backdrop_url'  => 'https://cdn.myanimelist.net/images/anime/1904/120844.jpg', // Same value as `fanart_url`
    'runtime'       => 24,                     // Avg episode length in MINUTES (host `runtime` unit); absent below one minute or when unknown
    'official_rating' => 'pg-13',              // Same value as `adult_rating`
    'imdb_rating'   => 8.75,                   // Same value as `rating` — the host's generic numeric-score slot; MAL mean is 0-10
    'imdb_votes'    => 900000,                 // Same value as `vote_count`
    'external_ids'  => ['mal_id' => '1'],      // Canonical external-id map (string values); `mal_id` is always present, so this map is too
]
```

A no-match returns `[]`.

## Fork as a Starter

This plugin is based on [`phlix-plugin-example`](https://github.com/detain/phlix-plugin-example). To create your own metadata provider:

1. Fork or copy this repository.
2. Edit `plugin.json` — pick a new `name` (must start with `phlix-plugin-`) and change `entry` to your FQCN. Set `version` to your own starting version (a new fork begins its own version line, e.g. `0.1.0`).
3. Edit `composer.json` — rename the package, update PSR-4 autoload prefix.
4. Replace all five `src/` files — each one speaks MyAnimeList today:
   - `src/MyanimelistMetadataProvider.php` — the provider core; replace with your own implementation.
   - `src/MyanimelistMetadataProviderAdapter.php` — same-namespace type-hints and static calls pin the provider FQCN (its only `use` is the host interface), so it must be replaced or renamed along with the provider it wraps.
   - `src/MyanimelistTransport.php` — the pooled async HTTP layer: the MAL-specific constants `API_HOST`, the `X-MAL-CLIENT-ID` header name and `USER_AGENT` must be retargeted to your upstream API.
   - `src/MyanimelistScorer.php` — search-candidate scoring: the `limit=100` window cap, the `paging.next` page-walk budget, the `node`/`data` search-row unwrap (`{ "data": [ { "node": ... } ] }`) and the next-URL host/port pin (which keeps the credential header from riding to another origin) are MAL protocol facts — retarget or remove them.
   - `src/MyanimelistMapper.php` — response mapping: the `fields=` detail-field list is MAL's and the detail response it parses is flat at the top level (the `node`/`data` search wrapper lives in the Scorer) — retarget every field path to your API's shapes.

   A forker who replaces only the provider and the adapter ships a plugin that still talks to MAL's servers.
5. Run tests: `composer install && vendor/bin/phpunit`.

## Testing

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpunit --testdox  # verbose output
```

The unit tests exercise the parse/map helpers via Reflection with fixture
JSON — no live network calls are made; the HTTP paths covered by
`tests/Unit/MyanimelistTransportTest.php` and
`tests/Unit/MyanimelistMetadataProviderAdapterTest.php` run through anonymous
`\Workerman\Http\Client` subclasses instead.

`phpunit.xml` declares a Cobertura report, so a run with a coverage driver also
writes `coverage.xml`. `.github/workflows/test.yml` runs the suite on PHP `8.3`
and `8.4`; it then uploads that file to Codacy **only when** the repository
custom variable `CODACY_COVERAGE_ENABLED` is set to `true`. That switch is
fail-closed and currently disarmed — the upload step renders as SKIPPED —
pending the owner restoring Codacy write access (see the rationale comment
in `.github/workflows/test.yml`).

### Static analysis (PHPStan level 9)

The CI workflow gates `src/` at PHPStan **level 9** with no exclusions:

```bash
vendor/bin/phpstan analyse src --level=9   # the CI command verbatim
vendor/bin/phpstan analyse -c phpstan.neon # same result, config-driven
```

`phpstan.neon` pins `level: 9`, `paths: [src]`, and bootstraps
`tests/Stub/MetadataProviderInterface.php` — the same verbatim test stub
`tests/bootstrap.php` loads — so the adapter (which implements the host
server's metadata contract, absent from this repo's dependencies) analyzes
cleanly instead of being excluded. Both invocations resolve the same
configuration: the explicit `--level=9` command still auto-loads
`phpstan.neon` for `bootstrapFiles`.

## Security Audit

`.github/workflows/test.yml` also runs a blocking `composer-audit` job that
executes `scripts/security-audit-check.php`. It audits the whole lock — both
`require` and `require-dev` — via `composer audit --locked --format=json`,
labels each finding `[require]` or `[require-dev]`, and fails if the audited
corpus drops below its floors:

```bash
php scripts/security-audit-check.php
```

There is no baseline file and no ignore list in the script; the only escape
hatch is `config.audit.ignore` in `composer.json`, which the gate reports back
as a loud IGNORED notice. `tests/Unit/SecurityAuditCheckTest.php` pins that
policy shut.

## License

MIT — see [`LICENSE`](LICENSE).
