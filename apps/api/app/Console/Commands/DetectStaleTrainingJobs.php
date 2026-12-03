<?php

namespace App\Console\Commands;

use App\Models\MlJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('training:detect-stale-jobs {--age-minutes= : Only list jobs last updated at least this many minutes ago}')]
#[Description('List queued/running training jobs that are potentially stale; never modify jobs or artifacts')]
class DetectStaleTrainingJobs extends Command
{
    public function handle(): int
    {
        $ageOption = $this->option('age-minutes');
        $ageMinutes = null;

        if ($ageOption !== null && $ageOption !== '') {
            $age = (string) $ageOption;
            if (! ctype_digit($age)) {
                $this->error('Age minutes must be a non-negative integer.');

                return self::FAILURE;
            }
            $ageMinutes = (int) $age;
        }

        $query = MlJob::query()
            ->where('job_type', 'training')
            ->whereIn('status', ['queued', 'running'])
            ->orderBy('updated_at');

        if ($ageMinutes !== null) {
            $query->where('updated_at', '<=', now()->subMinutes($ageMinutes));
        }

        $jobs = $query->get();
        $this->warn('Results are potentially stale, not confirmed abandoned. No job status or artifacts were modified.');

        if ($jobs->isEmpty()) {
            $this->info('No matching training jobs.');

            return self::SUCCESS;
        }

        $this->table(
            ['Job ID', 'Organization', 'Project', 'User', 'Status', 'Queued at', 'Started at', 'Updated at'],
            $jobs->map(fn (MlJob $job): array => [
                $job->id,
                $job->organization_id,
                $job->project_id,
                $job->user_id,
                $job->status,
                $job->queued_at?->toISOString(),
                $job->started_at?->toISOString(),
                $job->updated_at?->toISOString(),
            ])->all(),
        );

        return self::SUCCESS;
    }
}
