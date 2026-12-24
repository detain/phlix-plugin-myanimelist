<?php

/**
 * Cross-process (shared-flock) pacing bucket for the MyAnimeList transport.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Myanimelist;

/**
 * File-backed, flock-guarded inter-request pacing floor — the machine-wide
 * half of the transport's rate limiter (myanimelist-024).
 *
 * ## Why it exists
 *
 * MAL's ≈1 req/s etiquette is enforced against the client, and a resident
 * phlix server runs several worker processes. Pacing state that lives only in
 * one process's properties lets every worker pay its own 1/s and multiply the
 * aggregate past the venue constraint: the estate-default server pool runs
 * ~14 workers, so a fleet that wakes at one instant (boot, a library pass, a
 * SyncPlay-driven re-read) presents a synchronized ≈14-deep burst to MAL
 * whatever each worker's private ledger says. This ledger makes the ONE term
 * that has to be fleet-wide — the next-permitted-instant floor — a single
 * small file every actor transacts under one flock, so awards stack one
 * interval apart ACROSS processes instead of co-firing.
 *
 * Deliberately NOT shared: the `Retry-After` back-off window. A 429/503 is
 * recorded per-process by {@see MyanimelistTransport::recordRetryAfterFromResponse()}
 * and parks only the worker that read the header; the transport's bounded-park
 * re-check loop is built on that private reading and stays on it. The shared
 * floor is what caps the AGGREGATE rate (the finding); widening one worker's
 * server-named window into a machine-wide park would hand any single response
 * the power to stall every worker on the host, and the window's own clamp
 * ({@see MyanimelistTransport::MAX_RETRY_AFTER_SEC}) has no fleet-wide
 * analogue to bound that. The residual is disclosed in
 * {@see MyanimelistTransport::RATE_LIMIT_INTERVAL_SEC}'s docblock and in the
 * README's rate prose rather than papered over.
 *
 * ## Degradation law
 *
 * Every operation degrades honestly: when the state file cannot be opened,
 * locked, read or written, {@see self::reserve()} reports `unavailable` and
 * the caller paces per-process, exactly as it did before this class existed.
 * The ledger never throws for an I/O reason — a temp-dir hiccup must not turn
 * into a failed lookup. Corrupt bytes decode to the empty state, and a floor
 * further ahead than {@see self::STALE_HORIZON_SEC} is dropped.
 *
 * ## Time base
 *
 * Stamps are the CALLER's monotonic seconds (the same base the transport
 * times everything on: `hrtime()`, i.e. CLOCK_MONOTONIC, which is
 * system-wide, so the numbers written by one process mean the same instant to
 * its neighbours on the same machine). They are stored as integer
 * microseconds because a JSON float round-trip is not guaranteed to preserve
 * a stamp byte-for-byte, and the guarded undo in {@see self::lowerFloor()}
 * compares stamps for exactness. A process that fakes the clock must fake it
 * for every actor sharing one file — which is how this class is driven in the
 * suite; the suite's own transports do not share a file at all (see
 * {@see self::RATE_STATE_PATH_ENV}).
 *
 * @internal Implementation detail of MyanimelistTransport; not part of the
 *           plugin's public surface.
 *
 * @phpstan-type State array{floorUs: int|null}
 */
final class MyanimelistRateLedger
{
    /**
     * Largest distance a stored floor may legitimately lie ahead of "now".
     *
     * Every award pushes the floor one interval later, so a queue this deep
     * means one interval per concurrent actor: ~14 s of owed pacing for the
     * estate-default 14-worker pool, and this horizon leaves room for an order
     * of magnitude more. Anything further out cannot have been earned by the
     * live clock — the stamps are boot-relative monotonic readings, so a file
     * that survived a reboot (or that a foreign writer left junk in) reads as
     * a far-future floor and must never park every worker on the machine
     * forever. A dropped floor is not an error: the next award rewrites it in
     * live shape, and {@see self::reserve()} persists the drop so it is healed
     * on the first touch rather than re-dropped on every read.
     */
    public const STALE_HORIZON_SEC = 120.0;

    /**
     * Name of the machine-wide shared pacing file the venue default resolves
     * to. The constraint it guards (MAL's per-client rate etiquette, felt
     * against this machine's egress) is machine-scoped, so the file lives in
     * the system temp dir rather than under any one plugin's data path.
     */
    public const SHARED_STATE_FILENAME = 'phlix-myanimelist-rate.json';

    /**
     * Environment override for the venue-resolved default path. The path is
     * resolved from the venue, not baked into a hard-coded temp-dir constant,
     * so a test run — or any embedder that must not touch the file the
     * resident fleet is pacing against — points the whole process somewhere
     * else, or declines the shared ledger outright with
     * {@see self::RATE_STATE_OFF}. Unset is the production posture: the
     * machine-wide file.
     */
    public const RATE_STATE_PATH_ENV = 'PHLIX_MAL_RATE_STATE';

    /**
     * The one non-path value of {@see self::RATE_STATE_PATH_ENV}: decline
     * cross-process pacing and keep every transport on its own per-process
     * interval. This is the unit-test venue — its limiter tests drive fake
     * clocks whose stamps are comparable only inside one test, so a file
     * shared across the run would make every timing assertion order-coupled.
     */
    public const RATE_STATE_OFF = 'off';

    /**
     * Microseconds per second: the state file's integer time unit.
     */
    private const MICROS_PER_SEC = 1000000.0;

    /**
     * @param string $statePath Absolute path of the shared state file. The
     *                          parent directory must exist and be writable;
     *                          the file itself is created lazily on the first
     *                          transaction.
     */
    public function __construct(private readonly string $statePath)
    {
    }

    /**
     * Resolve the machine-wide default ledger for this venue.
     *
     * @return self|null null only when the venue names
     *     {@see self::RATE_STATE_OFF}: the caller then paces per-process, the
     *     pre-myanimelist-024 posture, kept reachable as a documented opt-out
     *     rather than a mystery.
     */
    public static function defaultFromVenue(): ?self
    {
        $override = getenv(self::RATE_STATE_PATH_ENV);
        if (is_string($override) && trim($override) !== '') {
            $value = trim($override);
            if (strcasecmp($value, self::RATE_STATE_OFF) === 0) {
                return null;
            }

            return new self($value);
        }

        return new self(rtrim(sys_get_temp_dir(), '/') . '/' . self::SHARED_STATE_FILENAME);
    }

    /**
     * Absolute path of the state file this ledger transacts.
     *
     * Named in the transport's degrade warning so an operator can see WHICH
     * file the fleet failed to share — the path is the diagnosis.
     */
    public function statePath(): string
    {
        return $this->statePath;
    }

    /**
     * Reserve the next pacing slot across every process sharing this file.
     *
     * The reservation IS the token bucket: the awarded slot is
     * `max(now, $localFloorSec, stored floor)` and the stored floor advances
     * to `slot + $intervalSec` — read, decided and written inside one LOCK_EX
     * critical section, so contending actors land one interval apart instead
     * of co-firing.
     *
     * `$localFloorSec` carries the caller's own per-process floor (its last
     * award plus the interval, and any window it recorded). Including it means
     * a shared award can never pace LESS than the private limiter would have:
     * the fleet floor is added to the per-process law, never substituted for
     * it, and the same expression is the fallback when the file is
     * unavailable.
     *
     * A refusal (the owed wait exceeds `$maxWaitSec`) consumes nothing by
     * default — mirroring the transport's law that a lookup which defers does
     * not bill pacing for a request that never happens (S-mal-013 r1), now
     * applied fleet-wide: a deferred worker used to add a second of owed
     * pacing to its own ledger, and with this file every worker's deferrals
     * would have compounded against the whole machine.
     *
     * @param float      $nowSec        The caller's monotonic reading.
     * @param float      $localFloorSec The caller's next-permitted instant per
     *                                  its own per-process state.
     * @param float      $intervalSec   Spacing one reserved slot bills onto
     *                                  the next.
     * @param float|null $maxWaitSec    Largest park the caller may honour;
     *                                  beyond it the reservation is refused.
     *                                  null parks without a cap.
     *
     * @return array{status: 'reserved'|'refused'|'unavailable', waitSec: float, slotSec: float, writtenFloorSec: float, priorFloorSec: float}
     *     `reserved`   — waitSec must elapse before this caller issues, at
     *                    slotSec; writtenFloorSec is the floor this award
     *                    wrote (what a later undo must name) and
     *                    priorFloorSec the floor it replaced (what it hands
     *                    back);
     *     `refused`    — waitSec is how far out the floor lies, and NOTHING
     *                    was written (writtenFloorSec/priorFloorSec are 0.0);
     *     `unavailable`— the file could not be transacted; waitSec is 0.0 and
     *                    the caller must pace per-process.
     */
    public function reserve(float $nowSec, float $localFloorSec, float $intervalSec, ?float $maxWaitSec): array
    {
        $nowUs = self::toUs($nowSec);

        /** @var array{status: 'reserved'|'refused', waitSec: float, slotSec: float, writtenFloorSec: float, priorFloorSec: float}|null $outcome */
        $outcome = $this->transact(
            /** @param State $state */
            static function (array $state) use ($nowUs, $localFloorSec, $intervalSec, $maxWaitSec): array {
                $localFloorUs = self::toUs($localFloorSec);
                $storedFloorUs = $state['floorUs'];
                $priorFloorUs = self::freshUs($storedFloorUs, $nowUs);

                $slotUs = max($nowUs, $localFloorUs, $priorFloorUs ?? $nowUs);
                $waitUs = $slotUs - $nowUs;

                if ($maxWaitSec !== null && $waitUs > self::toUs($maxWaitSec)) {
                    // Refused: no award, so no billing. The only write this
                    // arm can make is the horizon self-heal, and only when it
                    // actually found a stamp it had to drop.
                    $healed = $storedFloorUs !== $priorFloorUs;

                    return [
                        $healed ? ['floorUs' => $priorFloorUs] : null,
                        [
                            'status' => 'refused',
                            'waitSec' => self::toSec($waitUs),
                            'slotSec' => self::toSec($slotUs),
                            'writtenFloorSec' => 0.0,
                            'priorFloorSec' => 0.0,
                        ],
                    ];
                }

                $writtenFloorUs = $slotUs + self::toUs($intervalSec);

                return [
                    ['floorUs' => $writtenFloorUs],
                    [
                        'status' => 'reserved',
                        'waitSec' => self::toSec($waitUs),
                        'slotSec' => self::toSec($slotUs),
                        'writtenFloorSec' => self::toSec($writtenFloorUs),
                        'priorFloorSec' => $priorFloorUs === null ? 0.0 : self::toSec($priorFloorUs),
                    ],
                ];
            }
        );

        return $outcome ?? [
            'status' => 'unavailable',
            'waitSec' => 0.0,
            'slotSec' => 0.0,
            'writtenFloorSec' => 0.0,
            'priorFloorSec' => 0.0,
        ];
    }

    /**
     * Lower the stored floor, guarded to the caller's own award.
     *
     * The undo side of {@see self::reserve()} for the arms that DID reserve a
     * slot and then answered no-result anyway — the limiter's
     * sleep-failure refusal and its bounded-park clamp (S-mal-013). The write
     * happens only while the stored floor is still exactly the one this caller
     * wrote: once another actor has pushed the fleet queue past it, that
     * actor's pacing is real and this call is a no-op. That is the same guard
     * the per-process `MyanimelistTransport::releaseOwnReservation()` runs,
     * applied across processes, and it is why the caller names the floor it
     * wrote rather than the instant it wanted.
     *
     * The floor is never raised: an actor may hand back pacing it earned and
     * did not spend, never take more, so the guard also refuses a "lower"
     * whose target lies at or beyond the caller's own written award.
     *
     * @param float $expectedFloorSec This caller's `writtenFloorSec`.
     * @param float $newFloorSec      The floor to restore — its
     *                                `priorFloorSec`, or a window edge it is
     *                                deferring to. 0.0 means "no floor".
     *
     * @return bool True when the floor was lowered; false when it was not this
     *              caller's any more, the target was not lower, or the file
     *              could not be transacted.
     */
    public function lowerFloor(float $expectedFloorSec, float $newFloorSec): bool
    {
        $expectedUs = self::toUs($expectedFloorSec);
        $newUs = self::toUs($newFloorSec);
        if ($newUs >= $expectedUs) {
            return false;
        }

        /** @var bool|null $lowered */
        $lowered = $this->transact(
            /** @param State $state */
            static function (array $state) use ($expectedUs, $newUs): array {
                if ($state['floorUs'] !== $expectedUs) {
                    return [null, false];
                }

                return [['floorUs' => $newUs > 0 ? $newUs : null], true];
            }
        );

        return $lowered === true;
    }

    /**
     * Run one exclusive-locked read-modify-write over the state file.
     *
     * The whole section — open, flock(LOCK_EX), decode, mutate, encode, write
     * — holds one file handle, so the lock drops at fclose even if this
     * process dies mid-section. The lock is BLOCKING on purpose: every
     * critical section is a microsecond-scale small-file rewrite, and a
     * non-blocking arm would report `unavailable` under perfectly ordinary
     * contention, switching the aggregate cap off exactly when several
     * workers are busiest — the failure this class exists to prevent.
     *
     * @param \Closure(State): array{0: State|null, 1: mixed} $mutator
     *        Receives the decoded state and returns [newStateOrNull, result];
     *        a null newState skips the write-back.
     *
     * @return mixed The mutator's result, or null when the transaction could
     *               not run (open/lock/read/write failure) — the `unavailable`
     *               signal every public method degrades on.
     */
    private function transact(\Closure $mutator): mixed
    {
        $handle = @fopen($this->statePath, 'c+');
        if ($handle === false) {
            return null;
        }

        if (@flock($handle, LOCK_EX) === false) {
            fclose($handle);

            return null;
        }

        $state = self::decodeState($handle);
        /** @var array{0: State|null, 1: mixed} $outcome */
        $outcome = $mutator($state);
        [$newState, $result] = $outcome;

        if ($newState !== null && !self::writeState($handle, $newState)) {
            flock($handle, LOCK_UN);
            fclose($handle);

            return null;
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        return $result;
    }

    /**
     * Decode the state file, treating absent, unreadable, foreign or
     * half-written bytes as the empty state (self-heal on next write).
     *
     * @param resource $handle
     *
     * @return State
     */
    private static function decodeState($handle): array
    {
        rewind($handle);
        $raw = stream_get_contents($handle);
        if (!is_string($raw) || $raw === '') {
            return ['floorUs' => null];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['floorUs' => null];
        }

        $floorUs = $decoded['floorUs'] ?? null;
        if ($floorUs !== null && !is_int($floorUs)) {
            return ['floorUs' => null];
        }

        return ['floorUs' => $floorUs];
    }

    /**
     * Rewrite the whole state under the held lock.
     *
     * @param resource $handle
     * @param State $state
     */
    private static function writeState($handle, array $state): bool
    {
        $json = json_encode($state);
        if ($json === false) {
            return false;
        }

        rewind($handle);
        if (ftruncate($handle, 0) === false) {
            return false;
        }

        return fwrite($handle, $json) === strlen($json);
    }

    /**
     * The stored floor, or null when it is absent or lies further ahead of
     * $nowUs than the self-heal horizon.
     */
    private static function freshUs(?int $floorUs, int $nowUs): ?int
    {
        if ($floorUs === null) {
            return null;
        }

        return $floorUs <= $nowUs + (int) round(self::STALE_HORIZON_SEC * self::MICROS_PER_SEC)
            ? $floorUs
            : null;
    }

    /**
     * Monotonic seconds (the transport's unit) to the file's integer
     * microseconds.
     */
    private static function toUs(float $seconds): int
    {
        if (!is_finite($seconds)) {
            // An INF cap/interval must never become a garbage stamp; clamp to
            // the largest int the arithmetic can still add to.
            return $seconds > 0.0 ? PHP_INT_MAX >> 8 : 0;
        }

        return (int) round($seconds * self::MICROS_PER_SEC);
    }

    /**
     * The file's integer microseconds back to monotonic seconds.
     */
    private static function toSec(int $micros): float
    {
        return $micros / self::MICROS_PER_SEC;
    }
}
