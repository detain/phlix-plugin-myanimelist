# Changelog — phlix-plugin-myanimelist

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer. Catalog release entries are built
from git tags.

## [0.4.0] — 2026-12-28 (cut `v0.4.0`; this section's commit is the tagged one)

The S-mal-029 release ritual: the 81 commits merged since `v0.3.0` (tagged at
`7ae6fd5`, 2026-10-30) ship as `0.4.0`. A minor bump is the honest read of the
wave — it carries new user-facing behavior (`ca_bundle` as a third TLS rung,
S-mal-011; host-wire aliases and the memoized final map, S-mal-025; the
machine-wide token bucket, S-mal-015) and PHP 8.5 support, not a bugfix-only
patch. The bullets below are the former `## [Unreleased]` section, each kept
verbatim per the verbatim-history law and re-sorted newest-first by the commit
that introduced it; this paragraph is the only text the cut adds to them.
Newest-first holds at the section level (`0.4.0` sits atop the file) and within
it: the 2026-12-27 entry leads, the 2026-12-24 fix1 follows, then the
2026-12-10 entry with its append-only 2026-12-23 erratum nested beside it, and
the 2026-12-04 block — banked together in `e00b972` — in written order.

Release identity, aligned by this commit: `plugin.json` `version`
`0.3.0 → 0.4.0`, and `MyanimelistTransport::USER_AGENT` re-derived to
`phlix-plugin-myanimelist/0.4.0` together with the two literals in
`MyanimelistTransportTest` that pin it, so the coupling test
(`test_user_agent_version_is_coupled_to_plugin_json`) stays green and the wire
attribution names the release actually shipping rather than the last tagged
one. `phlix_min_server_version` is deliberately unchanged at `1.2.0`: the floor
decision is S-mal-028, still open on the board, and README's *Phlix server
(capability)* section already carries the honest prose for that value.

Two items in this acceptance are outside what a lane here can do, and are
recorded rather than pretended done. (1) **The tag.** Annotated `v0.4.0` is cut
locally at this commit; pushing it to `origin` is an owner release action — a
lane's one permitted push is `push origin master`, so the tag stays local until
the owner pushes it, and until then `v0.4.0` resolves only in this checkout.
(2) **The catalog pin.** Catalog release entries are built from git tags by
reading `plugin.json` at the tag, so the `detain/phlix-plugins` entry for this
plugin (its `ref`, `version`, `artifactSha256`) can only be re-pinned after the
tag is public — the checksum is not computable before then. That checkout is
also outside this step's lock scope.

One promise this cut overtakes, stated plainly: `lookup()` and the filename
corpus it alone exercises were announced as "scheduled for removal in v0.4.0"
(README:183, `MyanimelistMetadataProvider::lookup()`'s `@deprecated` at
`src/MyanimelistMetadataProvider.php:827`, and
`MyanimelistMapper.php:465-468`). Removing them is a behavior change, not
release hygiene, so this step did not do it and the code still ships them. The
removal window therefore moves to `0.5.0`; those three sites still name
`v0.4.0` and are now stale — they are outside this step's locks (CHANGELOG.md,
plugin.json) and need their own docs step to re-point them.

> **Note on the history above this section.** `v0.2.0` and `v0.3.0` exist as
> tags but have no sections in this file: it was first committed after both had
> already shipped, so those eras are undocumented here rather than missing from
> the release line. No history was reconstructed for them at this cut — an era
> section is written when its release is made, not back-filled from git.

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
- fix1 (S-mal-023 r1 review, 0C/0M/2min/3i): fork-guide step-4 attributions corrected against the code — the adapter bullet no longer claims its `use` statements pin the provider FQCN (its only import is the host interface at `MyanimelistMetadataProviderAdapter.php:15`; same-namespace type-hints and static calls are the pin), and the `node`/`data` search-row shape moved from the Mapper bullet to the Scorer bullet where the row-walk actually lives (`MyanimelistScorer.php` `$entry['node'] ?? null` and the `{ "data": [ { "node": … } ] }` docblock shape; the Mapper's `parseAnimeResponse()` consumes the flat-topped detail response). The intro's "the vendored `workerman/http-client`" now reads "the composer-installed" to match how it arrives (composer require `^3.1` resolved into gitignored `vendor/`). Also records, per the disclosed fix path, that landing commit d96aba3 carries the unedited template line "What changed, and why." as its body: its subject line is lawful and is what book keys on, and history rewrites are forbidden, so this note stands in place of an amend. README/CHANGELOG-only; zero executable lines changed.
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
