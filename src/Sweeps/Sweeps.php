<?php

declare(strict_types=1);

namespace Bpmore\Sweep\Sweeps;

use Bpmore\Sweep\Content\Item;
use Bpmore\Sweep\Content\Scope;
use Bpmore\Sweep\Content\Search;
use Bpmore\Sweep\Content\Tally;
use Bpmore\Sweep\Engine\Query;
use Bpmore\Sweep\Engine\Result;
use Bpmore\Sweep\Jobs\ApplySweep;
use Bpmore\Sweep\Jobs\SearchSweep;
use Bpmore\Sweep\Jobs\UndoSweep;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Statamic\Contracts\Auth\User;
use Statamic\Facades\User as Users;
use Throwable;

/**
 * Starting sweeps and running their searches. The control panel and
 * `sweep:run` both come through here, so a sweep is the same thing whoever
 * started it.
 */
final class Sweeps
{
    /** How often, in items searched, a running search writes its progress. */
    private const PROGRESS_EVERY = 50;

    public function __construct(
        private readonly SweepStore $store,
        private readonly Search $search,
        private readonly Applier $applier,
    ) {}

    /**
     * Records a new sweep and queues its search. With `$now`, the search
     * runs before this returns, which is what Artisan wants.
     */
    public function start(Query $query, Scope $scope, ?User $user, bool $now = false): Sweep
    {
        $sweep = new Sweep(
            id: $this->store->newId(),
            status: Status::Searching,
            query: $query,
            scope: $scope,
            createdBy: self::person($user),
            createdAt: Carbon::now()->toIso8601String(),
            progress: ['phase' => 'search', 'done' => 0],
        );

        $this->store->save($sweep);

        $now ? SearchSweep::dispatchSync($sweep->id) : SearchSweep::dispatch($sweep->id);

        return $this->store->find($sweep->id) ?? $sweep;
    }

    /**
     * The search itself: items found are written a chunk at a time as the
     * search goes, so the control panel can show the first results while
     * the rest are still being looked for.
     */
    public function search(string $id): void
    {
        $sweep = $this->store->find($id);

        if ($sweep === null || $sweep->status !== Status::Searching) {
            return;
        }

        $user = $sweep->createdBy ? Users::find($sweep->createdBy['id']) : null;

        // A sweep started by a person is searched as that person. If they
        // have since been deleted, nothing is searched, rather than
        // everything.
        if ($sweep->createdBy !== null && $user === null) {
            $this->fail($sweep, __('sweep::messages.error_starter_gone'));

            return;
        }

        $buffer = [];

        try {
            $tally = $this->search->run(
                $sweep->query,
                $sweep->scope,
                $user,
                function (Item $item, Result $result, string $fingerprint) use (&$buffer, $sweep): void {
                    $buffer[] = SweepStore::record($item, $result, $fingerprint);

                    if (count($buffer) === SweepStore::CHUNK) {
                        $this->flush($sweep, $buffer);
                        $buffer = [];
                    }
                },
                function (Tally $tally) use ($sweep): void {
                    if (($tally->searched + $tally->skippedForPermission) % self::PROGRESS_EVERY === 0) {
                        $sweep->tally = $tally;
                        $sweep->progress = ['phase' => 'search', 'done' => $tally->searched + $tally->skippedForPermission];
                        $this->store->save($sweep);
                    }
                },
            );
        } catch (Throwable $e) {
            $this->fail($sweep, $e->getMessage());

            throw $e;
        }

        if ($buffer !== []) {
            $this->flush($sweep, $buffer);
        }

        $sweep->tally = $tally;
        $sweep->status = Status::Previewed;
        $sweep->progress = ['phase' => 'search', 'done' => $tally->searched + $tally->skippedForPermission];
        $this->store->save($sweep);
    }

    /**
     * Selection and Apply share a lock. Renaming the YAML file protects a
     * reader from a partial write, but two writers can still read the same
     * old chunk and each replace the other writer's choices.
     */
    public function select(Sweep $sweep, int $item, bool $selected, ?int $change, ?int $hit): bool
    {
        if ($sweep->status !== Status::Previewed) {
            return false;
        }

        $save = function () use ($sweep, $item, $selected, $change, $hit): bool {
            $fresh = $this->store->find($sweep->id);
            if ($fresh === null || $fresh->pruned || $fresh->status !== Status::Previewed || $item >= $fresh->items) {
                return false;
            }

            $chunk = intdiv($item, SweepStore::CHUNK) + 1;
            $offset = $item % SweepStore::CHUNK;
            $records = $this->store->readChunk($sweep->id, $chunk);
            if (! isset($records[$offset])) {
                return false;
            }

            if ($change === null) {
                $records[$offset]['selected'] = $selected;
            } else {
                if (! isset($records[$offset]['changes'][$change]['hits'][$hit])) {
                    return false;
                }

                $records[$offset]['changes'][$change]['hits'][$hit]['selected'] = $selected;
                // Choosing a match in an item left out brings the item back.
                if ($selected) {
                    $records[$offset]['selected'] = true;
                }
            }

            $this->store->writeChunk($sweep->id, $chunk, $records);

            return true;
        };

        // Wait up to three seconds for another choice. Only a busy lock
        // returns null. A stale preview or missing hit must fail immediately.
        $saved = $this->store->withWriteLock($sweep->id, $save);
        for ($retry = 0; $saved === null && $retry < 30; $retry++) {
            Sleep::for(100)->milliseconds();
            $saved = $this->store->withWriteLock($sweep->id, $save);
        }

        return $saved === true;
    }

    /**
     * Queues a previewed sweep to be applied, as this person. Returns false,
     * changing nothing, when the sweep is not a preview waiting to be
     * applied: already applied, still searching, or being applied by
     * somebody else this moment.
     */
    public function apply(Sweep $sweep, ?User $user, bool $now = false): bool
    {
        // Two people pressing Apply at once: the lock lets one through, and
        // the other then finds the sweep already applying.
        $fresh = $this->store->withWriteLock($sweep->id, function () use ($sweep): ?Sweep {
            $fresh = $this->store->find($sweep->id);

            if ($fresh === null || $fresh->pruned || $fresh->status !== Status::Previewed) {
                return null;
            }

            $fresh->status = Status::Applying;
            $fresh->progress = ['phase' => 'apply', 'done' => 0, 'total' => $fresh->items];
            $this->store->save($fresh);

            return $fresh;
        });

        if (! $fresh instanceof Sweep) {
            return false;
        }

        $job = [$fresh->id, $user ? (string) $user->id() : null];
        try {
            $now ? ApplySweep::dispatchSync(...$job) : ApplySweep::dispatch(...$job);
        } catch (Throwable $error) {
            $this->writeFailed($fresh->id, Status::Applying, $error->getMessage());

            throw $error;
        }

        return true;
    }

    /** The queued half of apply(). */
    public function runApply(string $id, ?string $userId, bool $wait = false): bool
    {
        return $this->store->withWriteLock($id, function () use ($id, $userId): bool {
            $sweep = $this->store->find($id);

            if ($sweep === null || $sweep->status !== Status::Applying) {
                return true;
            }

            $user = $userId !== null ? Users::find($userId) : null;

            if ($userId !== null && $user === null) {
                $this->fail($sweep, __('sweep::messages.error_applier_gone'));

                return true;
            }

            try {
                $sweep->applyStartedAt ??= Carbon::now()->toIso8601String();
                $this->store->save($sweep);
                $this->applier->apply($id, $user);
            } catch (Throwable $e) {
                $this->fail($this->store->find($id) ?? $sweep, $e->getMessage());

                throw $e;
            }

            return true;
        }, $wait) === true;
    }

    public function writeFailed(string $id, Status $status, string $message): void
    {
        $this->store->withWriteLock($id, function () use ($id, $status, $message): void {
            $sweep = $this->store->find($id);

            if ($sweep?->status === $status) {
                $this->fail($sweep, $message);
            }
        });
    }

    public function undoable(Sweep $sweep): bool
    {
        return $this->canUndo($sweep) && (
            $sweep->status !== Status::Applying || ! $this->store->isWriteLocked($sweep->id)
        );
    }

    private function canUndo(Sweep $sweep): bool
    {
        if ($sweep->pruned || ! Carbon::parse($sweep->appliedAt ?? $sweep->applyStartedAt ?? $sweep->createdAt)
            ->addDays((int) config('sweep.undo_days', 30))->isFuture()) {
            return false;
        }

        return match ($sweep->status) {
            Status::Applied => $sweep->appliedAt !== null,
            Status::Failed, Status::Applying => $sweep->appliedAt !== null
                || ($sweep->applyTally[Applier::APPLIED] ?? 0) > 0
                || ($sweep->applyTally[Applier::INTERRUPTED] ?? 0) > 0
                || $this->store->hasApplyRecords($sweep->id),
            default => false,
        };
    }

    /**
     * Drops the items of every sweep older than the undo period, counted
     * from when it was applied, or started if it never was. The sweep itself
     * stays, so the history still says who changed what and when. A sweep a
     * job is working on is left alone.
     *
     * @return int how many sweeps were pruned
     */
    public function prune(): int
    {
        $cutoff = Carbon::now()->subDays((int) config('sweep.undo_days', 30));
        $pruned = 0;

        foreach ($this->store->all() as $sweep) {
            if ($sweep->pruned || $sweep->status->isWorking()) {
                continue;
            }

            if (Carbon::parse($sweep->appliedAt ?? $sweep->applyStartedAt ?? $sweep->createdAt)->isAfter($cutoff)) {
                continue;
            }

            $pruned += (int) $this->store->withWriteLock($sweep->id, function () use ($sweep, $cutoff): bool {
                $fresh = $this->store->find($sweep->id);
                if ($fresh === null || $fresh->pruned || $fresh->status->isWorking()
                    || Carbon::parse($fresh->appliedAt ?? $fresh->applyStartedAt ?? $fresh->createdAt)->isAfter($cutoff)) {
                    return false;
                }

                $this->store->deleteItems($fresh->id);
                $fresh->pruned = true;
                $this->store->save($fresh);

                return true;
            });
        }

        return $pruned;
    }

    /**
     * Queues an applied sweep to be undone, as this person. Returns false,
     * changing nothing, when it cannot be undone.
     */
    public function undo(Sweep $sweep, ?User $user, bool $now = false): bool
    {
        $fresh = $this->store->withWriteLock($sweep->id, function () use ($sweep): ?Sweep {
            $fresh = $this->store->find($sweep->id);

            if ($fresh === null || ! $this->canUndo($fresh)) {
                return null;
            }

            $fresh->status = Status::Undoing;
            $fresh->progress = ['phase' => 'undo', 'done' => 0, 'total' => $fresh->items];
            $this->store->save($fresh);

            return $fresh;
        });

        if (! $fresh instanceof Sweep) {
            return false;
        }

        $job = [$fresh->id, $user ? (string) $user->id() : null];
        try {
            $now ? UndoSweep::dispatchSync(...$job) : UndoSweep::dispatch(...$job);
        } catch (Throwable $error) {
            $this->writeFailed($fresh->id, Status::Undoing, $error->getMessage());

            throw $error;
        }

        return true;
    }

    /** The queued half of undo(). */
    public function runUndo(string $id, ?string $userId, bool $wait = false): bool
    {
        return $this->store->withWriteLock($id, function () use ($id, $userId): bool {
            $sweep = $this->store->find($id);

            if ($sweep === null || $sweep->status !== Status::Undoing) {
                return true;
            }

            $user = $userId !== null ? Users::find($userId) : null;

            if ($userId !== null && $user === null) {
                // Leave the sweep available for another person to undo.
                $sweep->status = $sweep->appliedAt === null ? Status::Failed : Status::Applied;
                $sweep->error = __('sweep::messages.error_undoer_gone');
                $this->store->save($sweep);

                return true;
            }

            try {
                $this->applier->undo($id, $user);
            } catch (Throwable $e) {
                $this->fail($this->store->find($id) ?? $sweep, $e->getMessage());

                throw $e;
            }

            return true;
        }, $wait) === true;
    }

    /**
     * @return array{id: string, name: string}|null
     */
    public static function person(?User $user): ?array
    {
        return $user ? ['id' => (string) $user->id(), 'name' => (string) ($user->name() ?: $user->email())] : null;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function flush(Sweep $sweep, array $records): void
    {
        $sweep->chunks++;
        $this->store->writeChunk($sweep->id, $sweep->chunks, $records);
        $sweep->items += count($records);
        $this->store->save($sweep);
    }

    private function fail(Sweep $sweep, string $message): void
    {
        $sweep->status = Status::Failed;
        $sweep->error = $message;
        $this->store->save($sweep);
    }
}
