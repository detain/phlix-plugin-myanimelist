<?php

/**
 * Unit tests for the cross-process pacing bucket (myanimelist-024, S-mal-015).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist\Tests\Unit;

use Phlix\Myanimelist\MyanimelistRateLedger;
use PHPUnit\Framework\TestCase;

/**
 * Consequence tests for the shared token bucket itself.
 *
 * The transport-level fleet tests (MyanimelistTransportTest, myanimelist-024)
 * drive the bucket through `enforceRateLimit()`; this file pins the ledger's
 * own transactional law — awards stack one interval apart, refusals consume
 * nothing, the undo is guarded to the caller's own written floor, foreign or
 * far-future bytes heal to the empty state instead of parking the machine,
 * and an untransactable file reports `unavailable` rather than throwing.
 *
 * Every test points the ledger at its own scratch path; none of them can
 * touch the machine-wide temp-dir file the venue default resolves to (the
 * suite bootstrap additionally pins the venue default to `off`).
 */
final class MyanimelistRateLedgerTest extends TestCase
{
    /** scratch paths created by the current test, removed in tearDown */
    private array $scratch = [];

    protected function tearDown(): void
    {
        foreach ($this->scratch as $path) {
            @unlink($path);
        }

        $this->scratch = [];
    }

    private function makeLedger(): MyanimelistRateLedger
    {
        $path = sys_get_temp_dir() . '/mal-rate-' . bin2hex(random_bytes(6)) . '.json';
        $this->scratch[] = $path;

        return new MyanimelistRateLedger($path);
    }

    /**
     * The state file as the NEXT reader will decode it — read raw here (no
     * test-only accessor is added to the ledger, so src/ carries no
     * method.unused debt for the suite's convenience).
     *
     * @return array{floorUs: int|null}|null null when the file does not exist yet
     */
    private function readState(MyanimelistRateLedger $ledger): ?array
    {
        if (!file_exists($ledger->statePath())) {
            return null;
        }

        /** @var array{floorUs: int|null} $decoded */
        $decoded = json_decode((string) file_get_contents($ledger->statePath()), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * The finding's core claim, at the ledger level: actors that wake at the
     * SAME instant are awarded slots stacked one interval APART — the
     * reservation windows de-synchronize across the fleet instead of
     * co-firing. PRE-FIX (no shared bucket existed) every process's own
     * ledger licensed its own now, so N awards at one instant all landed at
     * the same slot.
     */
    public function test_contending_reservations_stack_one_interval_apart(): void
    {
        $ledger = $this->makeLedger();

        $slots = [];
        $waits = [];
        // Five "workers" waking together at t=1000.0 on one shared file.
        for ($i = 0; $i < 5; $i++) {
            $outcome = $ledger->reserve(1000.0, 1000.0, 1.0, null);
            $this->assertSame('reserved', $outcome['status']);
            $slots[] = $outcome['slotSec'];
            $waits[] = $outcome['waitSec'];
        }

        $this->assertSame([1000.0, 1001.0, 1002.0, 1003.0, 1004.0], $slots, 'awards must stack one interval apart across actors');
        $this->assertSame([0.0, 1.0, 2.0, 3.0, 4.0], $waits, 'each actor must be told the wait its own award owes');
        $this->assertSame(['floorUs' => 1005000000], $this->readState($ledger), 'the fleet floor sits one interval past the last award');
    }

    /**
     * The caller's own per-process floor is a TERM of the award, never a
     * loser: a worker that locally owes pacing until 1007 must be awarded at
     * 1007 even when the fleet floor is further back. The shared bucket is
     * added to the per-process law, not substituted for it.
     */
    public function test_local_floor_can_exceed_the_fleet_floor(): void
    {
        $ledger = $this->makeLedger();

        $first = $ledger->reserve(1000.0, 1000.0, 1.0, null);
        $this->assertSame(1000.0, $first['slotSec']);

        // A second actor whose LOCAL floor (its own window/queue) is 1007.
        $second = $ledger->reserve(1000.0, 1007.0, 1.0, null);
        $this->assertSame('reserved', $second['status']);
        $this->assertSame(1007.0, $second['slotSec'], 'the award must honour the higher local floor');
        $this->assertSame(7.0, $second['waitSec']);
        $this->assertSame(['floorUs' => 1008000000], $this->readState($ledger));
    }

    /**
     * A refusal consumes nothing (the S-mal-013 r1 law, fleet-wide): the
     * owed wait exceeds the caller's envelope, so the floor must not move —
     * N deferred workers must not stack N intervals of pacing for requests
     * that never happen.
     */
    public function test_refusal_consumes_nothing(): void
    {
        $ledger = $this->makeLedger();

        $before = $ledger->reserve(1000.0, 1000.0, 1.0, null);
        $this->assertSame('reserved', $before['status']);
        $stateBefore = $this->readState($ledger);

        // Fleet floor is 1001; now is 1000 → owed wait 1.0 > 0.5 envelope.
        $refused = $ledger->reserve(1000.0, 1000.0, 1.0, 0.5);
        $this->assertSame('refused', $refused['status']);
        $this->assertSame(1.0, $refused['waitSec'], 'the refusal names how far out the floor lies');
        $this->assertSame(0.0, $refused['writtenFloorSec'], 'a refusal reports no written floor');
        $this->assertSame($stateBefore, $this->readState($ledger), 'the refusal must not advance the fleet floor');
    }

    /**
     * The undo is guarded to the caller's own award: once another actor has
     * pushed the fleet queue past it, a hand-back is a no-op — rewinding
     * would erase pacing a real request still owes.
     */
    public function test_lower_floor_is_guarded_to_the_callers_own_award(): void
    {
        $ledger = $this->makeLedger();

        $mine = $ledger->reserve(1000.0, 1000.0, 1.0, null);
        $this->assertSame(1001.0, $mine['writtenFloorSec']);
        $this->assertSame(0.0, $mine['priorFloorSec'], 'no floor existed before the first award');

        // A later actor overtakes the queue.
        $theirs = $ledger->reserve(1000.0, 1001.0, 1.0, null);
        $this->assertSame(1002.0, $theirs['writtenFloorSec']);

        $this->assertFalse($ledger->lowerFloor($mine['writtenFloorSec'], $mine['priorFloorSec']), 'an overtaken award belongs to nobody to rewind');
        $this->assertSame(['floorUs' => 1002000000], $this->readState($ledger), 'the failed guard must not touch the state');

        // The current holder may still hand its own award back.
        $this->assertTrue($ledger->lowerFloor($theirs['writtenFloorSec'], $theirs['priorFloorSec']));
        $this->assertSame(['floorUs' => 1001000000], $this->readState($ledger), 'the hand-back restores the prior floor');
    }

    /**
     * The guard also refuses a "lower" that is not lower: an actor may hand
     * back pacing it earned and did not spend, never take more — raising the
     * floor through the undo door would let one worker park the fleet.
     */
    public function test_lower_floor_never_raises_the_fleet_floor(): void
    {
        $ledger = $this->makeLedger();

        $mine = $ledger->reserve(1000.0, 1000.0, 1.0, null);
        $this->assertFalse($ledger->lowerFloor($mine['writtenFloorSec'], 1099.0), 'an undo that would RAISE the floor is refused');
        $this->assertFalse($ledger->lowerFloor($mine['writtenFloorSec'], 1001.0), 'an equal target is not a lowering either');
        $this->assertSame(['floorUs' => 1001000000], $this->readState($ledger));
    }

    /**
     * A far-future floor cannot be live pacing: the stamps are boot-relative
     * monotonic readings, so a file that survived a reboot (or a foreign
     * writer's junk) must never park every worker on the machine forever.
     * The drop is PERSISTED, so the stale stamp self-heals on the first
     * touch instead of being re-dropped on every read.
     */
    public function test_a_floor_past_the_self_heal_horizon_is_dropped_and_healed(): void
    {
        $ledger = $this->makeLedger();

        // Seed a far-future stamp directly (simulating pre-reboot residue).
        $this->assertNotFalse(file_put_contents($ledger->statePath(), json_encode(['floorUs' => (int) ((1000.0 + MyanimelistRateLedger::STALE_HORIZON_SEC + 60.0) * 1000000)])));

        $outcome = $ledger->reserve(1000.0, 1000.0, 1.0, null);
        $this->assertSame('reserved', $outcome['status'], 'the garbage floor must not refuse a live reservation');
        $this->assertSame(1000.0, $outcome['slotSec'], 'the dropped floor contributes nothing to the award');
        $this->assertSame(['floorUs' => 1001000000], $this->readState($ledger), 'the transaction persists the healed floor');
    }

    /**
     * Corrupt, foreign and half-written bytes decode to the empty state —
     * the next award rewrites them in live shape. The limiter must never
     * fail because someone else's junk is in our file.
     */
    public function test_foreign_bytes_decode_to_the_empty_state(): void
    {
        foreach (['not json at all', '{"floorUs":"1000"}', '{"floorUs":1.5}', '[]', '["floorUs"=>1]'] as $junk) {
            $ledger = $this->makeLedger();
            $this->assertNotFalse(file_put_contents($ledger->statePath(), $junk));

            $outcome = $ledger->reserve(1000.0, 1000.0, 1.0, null);
            $this->assertSame('reserved', $outcome['status'], 'junk bytes must not wedge pacing: ' . $junk);
            $this->assertSame(1000.0, $outcome['slotSec'], 'junk must collapse to the empty floor: ' . $junk);
            $this->assertSame(['floorUs' => 1001000000], $this->readState($ledger));
        }
    }

    /**
     * The degradation law: an unopenable path reports `unavailable` — never
     * a throw, never a fake award — so the caller falls back to per-process
     * pacing. A temp-dir hiccup must not turn into a failed lookup.
     */
    public function test_an_untransactable_file_reports_unavailable_without_throwing(): void
    {
        $ledger = new MyanimelistRateLedger(sys_get_temp_dir() . '/mal-rate-no-such-dir-' . bin2hex(random_bytes(6)) . '/state.json');

        $outcome = $ledger->reserve(1000.0, 1000.0, 1.0, null);
        $this->assertSame('unavailable', $outcome['status']);
        $this->assertSame(0.0, $outcome['waitSec']);
        $this->assertFalse($ledger->lowerFloor(1001.0, 0.0), 'the undo degrades too');
        $this->assertNull($this->readState($ledger));
    }

    /**
     * The venue resolver: unset → the machine-wide temp-dir file; a path
     * override wins; `off` (case-insensitive) declines the shared leg with
     * null. The unit-test bootstrap relies on `off` and the suite's own
     * scratch wiring relies on the path override, so this pins the exact
     * surface both use.
     */
    public function test_venue_resolution(): void
    {
        $env = MyanimelistRateLedger::RATE_STATE_PATH_ENV;
        $saved = getenv($env);

        try {
            putenv($env . '=/scratch/mal-rate-test.json');
            $ledger = MyanimelistRateLedger::defaultFromVenue();
            $this->assertNotNull($ledger);
            $this->assertSame('/scratch/mal-rate-test.json', $ledger->statePath());

            putenv($env . '=OFF');
            $this->assertNull(MyanimelistRateLedger::defaultFromVenue(), 'the off posture must decline cross-process pacing case-insensitively');

            putenv($env);
            $ledger = MyanimelistRateLedger::defaultFromVenue();
            $this->assertNotNull($ledger);
            $this->assertSame(
                rtrim(sys_get_temp_dir(), '/') . '/' . MyanimelistRateLedger::SHARED_STATE_FILENAME,
                $ledger->statePath(),
                'the production default is the machine-wide temp-dir file'
            );
        } finally {
            if ($saved === false) {
                putenv($env);
            } else {
                putenv($env . '=' . $saved);
            }
        }
    }

    /**
     * The file's time unit is integer microseconds: a stamp aligned to the
     * microsecond survives the JSON round-trip exactly — a float would not —
     * and the guarded undo depends on that exactness. A finer-than-µs term
     * is quantized by the conversion, which is what the µs unit buys.
     */
    public function test_microsecond_aligned_stamps_round_trip_through_the_file(): void
    {
        $ledger = $this->makeLedger();

        $award = $ledger->reserve(1000.000001, 1000.000001, 1.0, null);
        $this->assertSame('reserved', $award['status']);
        $this->assertSame(1001.000001, $award['writtenFloorSec'], 'the written floor must round-trip without float drift');
        $this->assertSame(['floorUs' => 1001000001], $this->readState($ledger), 'the file carries integer microseconds');
        $this->assertTrue($ledger->lowerFloor($award['writtenFloorSec'], $award['priorFloorSec']), 'the guard must still recognize the exact stamp');
    }
}
