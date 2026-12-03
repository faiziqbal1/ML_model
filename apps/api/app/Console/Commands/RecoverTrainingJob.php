<?php

namespace App\Console\Commands;

use App\Models\MlJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

#[Signature('training:recover-job {job : Specific training job ID} {--confirmed-not-running : Confirm the job is no longer running before manual recovery}')]
#[Description('Explicitly recover one interrupted training job without touching artifacts')]
class RecoverTrainingJob extends Command
{
    public const RECOVERY_ERROR = 'Training was manually recovered after interruption; it was confirmed not to be running.';

    public function handle(): int
    {
        $jobId = $this->argument('job');
        if (! is_string($jobId) || trim($jobId) === '') {
            $this->error('A specific job ID is required.');

            return self::FAILURE;
        }

        if (! $this->option('confirmed-not-running')) {
            $this->error('Manual recovery requires --confirmed-not-running.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($jobId): void {
                $job = MlJob::query()
                    ->whereKey($jobId)
                    ->lockForUpdate()
                    ->first();

                if ($job === null) {
                    throw new RuntimeException('Training job not found.');
                }
                if ($job->job_type !== 'training') {
                    throw new RuntimeException('Only training jobs can be recovered.');
                }
                if (! in_array($job->status, ['queued', 'running'], true)) {
                    throw new RuntimeException('Training job is already terminal; recovery was refused.');
                }

                // Re-read under lock and require still-active state; preserve all other fields.
                // `whereIn` makes concurrent `completed`/`failed` state win instead of being overwritten.
                $recovered = DB::table('ml_jobs')
                    ->where('id', $job->id)
                    ->whereIn('status', ['queued', 'running'])
                    ->update([
                        'status' => 'failed',
                        'error_message' => self::RECOVERY_ERROR,
                        'finished_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($recovered !== 1) {
                    throw new RuntimeException('Training job changed state; recovery was refused.');
                }
            });
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info('Training job manually recovered as failed. No Python artifacts were modified.');

        return self::SUCCESS;
    }
}
