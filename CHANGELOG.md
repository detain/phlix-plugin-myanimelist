# Changelog — phlix-plugin-myanimelist

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer. Catalog release entries are built
from git tags.

## [Unreleased]

- PHP 8.5 compatibility (owner directive 2026-12-27, upgrade wave): the
  suite is now deprecation-free on 8.5.14 and 8.3.38 — `composer update`
  under both platforms (phpunit 12.5.50 → 12.5.51, phpstan 2.4.0 → 2.4.1,
  no constraint changes needed: `require.php` was already `>=8.3` and
  there is no `config.platform.php` pin). Cures: `ReflectionProperty/
  Method::setAccessible(true)` calls removed from the tests (no-op since
  8.1, deprecated in 8.5) and the `Retry-After` HTTP-date format moved
  from the deprecated `\DateTimeInterface::RFC7231` constant to
  `MyanimelistTransport::HTTP_DATE_FORMAT`, a public constant carrying
  the identical verbatim format string, so the parse/format round-trip
  behaviour is unchanged on every PHP line. CI phpunit matrix extended
  to `['8.3', '8.4', '8.5']`.
- Restore the consulted-vs-answered rule prose in the provider docblocks:
  the S-myanimelist-22 refactor (be72f81) had reverted the reconciled
  `sourceName()`/`supportedMediaTypes()` docblocks back to a bare name and an
  "Anime only" claim contradicting the returned `['series', 'movie']`, so
  `sourceName()` again states it is the exact string an admin adds to a
  `metadata.provider_priority` list, and both docblocks now point at the same
  rule — consultation is keyed to the item's media type and the shipped
  movie/series defaults (`['tmdb', 'imdb']`) exclude `myanimelist`;
  answering for a type is not the same as being consulted for it
  (phlix-myanimelist-013, docs-only).
  - [S-myanimelist-23 erratum] 2026-12-23 — label correction, append-only
    per the verbatim-history law (the text above stays exactly as landed):
    this entry calls be72f81 "the S-myanimelist-22 refactor", but that
    commit's subject reads `[S-myanimelist-23]` (the provider
    decomposition, finding phlix-myanimelist-049); S-myanimelist-22 is the
    consulted-vs-answered docblock-restore step this entry describes
    (dcd0a4a / 134be68 / 9be9981). Reading corrected: "the
    [S-myanimelist-23] refactor (be72f81) had reverted the reconciled …
    docblocks". Cross-index of both ID families: docs/tickets.md
    (phlix-myanimelist-065, docs-only).
- Wire the host PSR-3 logger at enable: `onEnable()` now resolves
  `LoggerInterface` from the container and calls `setLogger()`, so the
  previously dead `$this->logger?->` warning paths (unverified-TLS notice,
  rate-limit/transport warnings) actually reach the log
  (phlix-myanimelist-003).
- Contain the registration last mile: a throw from `$container->get()` or
  `registerProvider()` in `registerWithMetadataManager()` no longer escapes
  `onEnable()` — it is logged as a one-line scrubbed warning and swallowed,
  keeping plugin boot alive in every resident worker (phlix-myanimelist-019).
- Drop the pooled HTTP client on disable: `onDisable()` nulls
  `$httpClient` so a re-enabled same instance rebuilds a fresh transport
  instead of reusing a pool built under the previous enable
  (phlix-myanimelist-027; sockets still not actively closed — the vendor
  client exposes no close API).
- Tests: +3 unit tests (fake container asserts the LoggerInterface fetch +
  setLogger landing; registration throw caught and logged; onDisable nulls
  httpClient with a fresh rebuild after). Suite 267 tests / 747 assertions
  green; phpstan level 9 clean.
- MyAnimeList: title search now requests up to 100 entries per page and follows same-host `paging.next` links up to a 3-page budget, so exact matches ranked below MAL's top-10 popularity cut are found; the adapter `search()` exposes a `candidates` option returning the ranked scored list while default callers keep the zero-or-one top-1 shape [S-myanimelist-11]
- `Fixed` `MyanimelistMetadataProviderAdapter::search()`: when the details hop blips to an
  empty map (e.g. transient MAL 5xx, no retry behind the call), the stub result row now
  carries the resolved `id` ONLY — the `title` key is absent instead of the user's search
  query. A query string is not metadata; persisting it stored the input blob as the display
  title. Absent (not null, not placeholder) per the phlix-myanimelist-006 shape law; the host
  fills the title from its own metadata, and `getDetails()` still resolves the row by id.
  `search()` docblock updated (was "usable stub"). Addresses phlix-myanimelist-029.
- Provider docblock prose truth + ticket-ID legend (phlix-myanimelist-026/-037/-039/-043/-044/-045): rate-limit prose now states the aggregate honestly and parameterized — the limiter is process-local, so an N-worker pool presents roughly N/s against MAL (config-dependent; the estate-default server pool runs ~14 workers), not 1/s fleet-wide; the protocol note now shows the fields param the search request really sends (built inline in `MyanimelistScorer::searchRankedCandidates()`: `&fields=id,title,alternative_titles`) and the 3-page `SEARCH_MAX_PAGES` budget; the `onEnable()` docblock reflects boot-time activation reality (server 73b51cdb merged to master, no released server tag carries it yet) instead of the stale "once F1 lands" future tense; every bare `CLAUDE.md` citation is qualified to `phlix-server/CLAUDE.md`; new `docs/tickets.md` indexes every bare internal ticket ID (PG-###, MAL-##, item-5c3) cited in src prose. Comment/doc-only: zero executable lines changed — suite 351 tests / 1615 assertions / 4 env-skips identical, phpstan level 9 clean. [S-myanimelist-20]
- fix1 (S-myanimelist-20 r1 review, 0C/0M/2min/1i): docs/tickets.md header now scopes coverage honestly to every prose surface the rows actually cite (src/, tests/, .github/workflows/, scripts/); added rows for the previously missing cited IDs MAL-02, MAL-06, MAL-08, MAL-15 (tests) and MAL-18 (scripts); MAL-04 row refreshed to the shipped truth — the live checkout pin is v7.0.1 `3d3c42e5aac5ba805825da76410c181273ba90b1` and the old v6.1.0 `d23441a4…` is named only as the retired predecessor rotated away by dc91e02. Docs-only; the stale inline comment at test.yml:22 (verdict INFO-1) stays report-only — workflows are outside this step's lock scope. Legend ↔ citation census verified both directions (every cited ID has a row; no orphan rows).
- Decomposed the metadata provider into transport/scoring/mapping collaborators, keeping the public surface and every reflection-pinned seam as a delegating contract (phlix-myanimelist-049).
- fix1 (S-mal-023 r1 review, 0C/0M/2min/3i): fork-guide step-4 attributions corrected against the code — the adapter bullet no longer claims its `use` statements pin the provider FQCN (its only import is the host interface at `MyanimelistMetadataProviderAdapter.php:15`; same-namespace type-hints and static calls are the pin), and the `node`/`data` search-row shape moved from the Mapper bullet to the Scorer bullet where the row-walk actually lives (`MyanimelistScorer.php` `$entry['node'] ?? null` and the `{ "data": [ { "node": … } ] }` docblock shape; the Mapper's `parseAnimeResponse()` consumes the flat-topped detail response). The intro's "the vendored `workerman/http-client`" now reads "the composer-installed" to match how it arrives (composer require `^3.1` resolved into gitignored `vendor/`). Also records, per the disclosed fix path, that landing commit d96aba3 carries the unedited template line "What changed, and why." as its body: its subject line is lawful and is what book keys on, and history rewrites are forbidden, so this note stands in place of an amend. README/CHANGELOG-only; zero executable lines changed.
