<?php

/**
 * Test bootstrap for phlix-plugin-myanimelist.
 *
 * Requires Composer's autoloader. The plugin depends on detain/phlix-shared
 * which provides Phlix\Shared\Plugin\LifecycleInterface — no stub needed there.
 *
 * ## Server-interface stub
 *
 * MyanimelistMetadataProviderAdapter implements the HOST contract
 * `Phlix\Media\Metadata\MetadataProviderInterface`, which lives in the
 * `phlix-server` repo (PSR-4 `Phlix\` => `src/`) — NOT in phlix-shared and NOT
 * in this plugin's vendor. In the resident-memory server runtime the interface
 * resolves via the already-registered server autoloader (see the class docblock
 * on MyanimelistMetadataProviderAdapter). In CI the server is absent, so we
 * define a minimal stub of the EXACT same FQCN/signature here so the adapter
 * class can load and be exercised.
 *
 * Keep this signature byte-for-byte in sync with
 * phlix-server/src/Media/Metadata/MetadataProviderInterface.php.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

/**
 * Suite-scoped decline of the machine-wide pacing file (myanimelist-024,
 * S-mal-015).
 *
 * MyanimelistTransport wires a shared flock bucket resolved from the venue,
 * whose production default is the ONE temp-dir file every resident worker on
 * this machine contends for. Left at that default here, any test that drives
 * a real limiter leg would stack slots against the fleet's own pacing, and —
 * worse — against every OTHER test in the run: the suite's limiter pins drive
 * fake clocks whose stamps are comparable only inside one test (one pins
 * 1_000.0, another 1_760_000_000.5), so a file shared across the run makes
 * those assertions order-coupled and host-coupled, exactly the failure mode
 * phlix-plugin-musicbrainz's bootstrap documents for its own ledger.
 *
 * `off` is the documented opt-out the venue resolver already understands, so
 * the suite keeps the pre-024 per-process posture and the production posture
 * (unset env → machine-wide file) is untouched. The cross-worker tests name
 * their own scratch file through setRateLedgerForTest() instead.
 */
putenv(
    \Phlix\Myanimelist\MyanimelistRateLedger::RATE_STATE_PATH_ENV
    . '='
    . \Phlix\Myanimelist\MyanimelistRateLedger::RATE_STATE_OFF
);

if (!interface_exists(\Phlix\Media\Metadata\MetadataProviderInterface::class, false)) {
    require __DIR__ . '/Stub/MetadataProviderInterface.php';
}
