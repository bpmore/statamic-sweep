<?php

declare(strict_types=1);

namespace Bpmore\Sweep\Jobs;

use Bpmore\Sweep\Sweeps\Status;
use Bpmore\Sweep\Sweeps\Sweeps;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;

/**
 * A redelivered job can reconcile its journal and continue a stopped apply.
 */
class ApplySweep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 3600;

    public function __construct(
        public readonly string $sweepId,
        public readonly ?string $userId,
    ) {}

    public function handle(Sweeps $sweeps): void
    {
        if (! $sweeps->runApply($this->sweepId, $this->userId, $this->job instanceof SyncJob)) {
            $this->release(5);
        }
    }

    public function failed(?Throwable $error): void
    {
        app(Sweeps::class)->writeFailed($this->sweepId, Status::Applying, $error?->getMessage() ?? __('sweep::messages.error_apply_interrupted'));
    }
}
