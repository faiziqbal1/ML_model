<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverTrainingJob;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Exception\RuntimeException;
use Tests\TestCase;

class TrainingJobRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_detection_reports_queued_and_running_without_modifying_jobs_or_artifacts(): void
    {
        $job = $this->trainingJob('running', 'running');
        $queued = $this->trainingJob('queued', 'queued');
        $this->trainingJob('completed', 'completed');
        $this->trainingJob('failed', 'failed');
        Storage::fake('local');
        Storage::disk('local')->put($job->id.'.joblib', 'artifact');

        Artisan::call('training:detect-stale-jobs');
        $output = Artisan::output();

        $this->assertStringContainsString($job->id, $output);
        $this->assertStringContainsString($queued->id, $output);
        $this->assertStringContainsString('potentially stale', $output);
        $this->assertStringContainsString('not confirmed abandoned', $output);
        $this->assertStringContainsString($job->organization_id, $output);
        $this->assertStringContainsString($job->project_id, $output);
        $this->assertSame('running', $job->fresh()->status);
        $this->assertSame('queued', $queued->fresh()->status);
        $this->assertSame('artifact', Storage::disk('local')->get($job->id.'.joblib'));
        $this->assertSame(2, MlJob::query()->whereIn('status', ['queued', 'running'])->count());
    }

    public function test_age_filtering_and_invalid_age(): void
    {
        $old = $this->trainingJob('old-running', 'running');
        $old->forceFill(['updated_at' => now()->subMinutes(30)])->save();
        $recent = $this->trainingJob('recent-running', 'running');
        $recent->forceFill(['updated_at' => now()->subMinute()])->save();

        Artisan::call('training:detect-stale-jobs', ['--age-minutes' => 15]);
        $output = Artisan::output();
        $this->assertStringContainsString($old->id, $output);
        $this->assertStringNotContainsString($recent->id, $output);

        $this->artisan('training:detect-stale-jobs', ['--age-minutes' => 'nope'])->assertFailed();
        $this->artisan('training:detect-stale-jobs', ['--age-minutes' => '-1'])->assertFailed();
        $this->assertSame('running', $old->fresh()->status);
        $this->assertSame('running', $recent->fresh()->status);
    }

    public function test_manual_recovery_requires_valid_specific_id_and_explicit_confirmation(): void
    {
        $job = $this->trainingJob('running', 'running');
        Storage::fake('local');

        try {
            Artisan::call('training:recover-job', []);
            $this->fail('Missing required job argument was accepted.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
        $this->artisan('training:recover-job', ['job' => ''])->assertFailed();
        $this->artisan('training:recover-job', ['job' => 'not-a-uuid', '--confirmed-not-running' => true])->assertFailed();
        $this->artisan('training:recover-job', ['job' => $job->id])->assertFailed();
        $this->assertSame('running', $job->fresh()->status);
        $this->assertSame(1, MlJob::query()->count());
    }

    public function test_manual_recovery_rejects_non_training_job(): void
    {
        $job = $this->trainingJob('other', 'running', 'other');
        $this->artisan('training:recover-job', ['job' => $job->id, '--confirmed-not-running' => true])->assertFailed();
        $this->assertSame('running', $job->fresh()->status);
    }

    public function test_queued_and_running_jobs_are_manually_recovered_preserving_result_and_started_at(): void
    {
        foreach (['queued', 'running'] as $status) {
            $job = $this->trainingJob($status, $status);
            $startedAt = $status === 'running' ? now()->subMinute()->startOfSecond() : null;
            $result = ['source' => 'fastapi', 'message' => 'preserve me', 'nested' => ['x' => 1]];
            $job->forceFill(['started_at' => $startedAt, 'result' => $result, 'finished_at' => null])->save();

            $this->artisan('training:recover-job', ['job' => $job->id, '--confirmed-not-running' => true])->assertSuccessful();

            $fresh = $job->fresh();
            $this->assertSame('failed', $fresh->status);
            $this->assertSame(RecoverTrainingJob::RECOVERY_ERROR, $fresh->error_message);
            $this->assertNotNull($fresh->finished_at);
            $this->assertSame($result, $fresh->result);
            $this->assertSame($startedAt?->toISOString(), $fresh->started_at?->toISOString());
        }
    }

    public function test_completed_and_failed_jobs_are_protected_and_repeated_recovery_is_safe(): void
    {
        $completed = $this->trainingJob('completed', 'completed');
        $failed = $this->trainingJob('failed', 'failed');
        $completed->forceFill(['result' => ['source' => 'fastapi', 'status' => 'completed']])->save();
        $failed->forceFill(['error_message' => 'original safe error', 'result' => ['message' => 'original safe error']])->save();

        $this->artisan('training:recover-job', ['job' => $completed->id, '--confirmed-not-running' => true])->assertFailed();
        $this->artisan('training:recover-job', ['job' => $failed->id, '--confirmed-not-running' => true])->assertFailed();
        $this->assertSame('completed', $completed->fresh()->status);
        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertSame('original safe error', $failed->fresh()->error_message);

        $running = $this->trainingJob('running', 'running');
        $this->artisan('training:recover-job', ['job' => $running->id, '--confirmed-not-running' => true])->assertSuccessful();
        $this->artisan('training:recover-job', ['job' => $running->id, '--confirmed-not-running' => true])->assertFailed();
        $this->assertSame('failed', $running->fresh()->status);
    }

    public function test_no_python_artifacts_are_modified_during_recovery(): void
    {
        $job = $this->trainingJob('running', 'running');
        Storage::fake('local');
        Storage::disk('local')->put($job->id.'.joblib', 'artifact');
        Storage::disk('local')->put('.'.$job->id.'.joblib.tmp', 'temp');

        $this->artisan('training:recover-job', ['job' => $job->id, '--confirmed-not-running' => true])->assertSuccessful();
        $this->assertSame('artifact', Storage::disk('local')->get($job->id.'.joblib'));
        $this->assertSame('temp', Storage::disk('local')->get('.'.$job->id.'.joblib.tmp'));
    }

    public function test_concurrent_completion_is_not_overwritten_by_recovery(): void
    {
        $job = $this->trainingJob('running', 'running');
        $job->forceFill(['result' => ['source' => 'fastapi'], 'started_at' => now()->subMinute()])->save();

        // Simulate another completion committed before recovery's conditional update.
        DB::table('ml_jobs')->where('id', $job->id)->update(['status' => 'completed', 'finished_at' => now(), 'updated_at' => now()]);

        $this->artisan('training:recover-job', ['job' => $job->id, '--confirmed-not-running' => true])->assertFailed();
        $this->assertSame('completed', $job->fresh()->status);
        $this->assertNotSame(RecoverTrainingJob::RECOVERY_ERROR, $job->fresh()->error_message);
    }

    private function trainingJob(string $name, string $status, string $jobType = 'training'): MlJob
    {
        $organization = Organization::query()->create(['name' => $name, 'slug' => str()->slug($name).'-'.uniqid(), 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $project = Project::query()->create(['organization_id' => $organization->id, 'name' => $name, 'status' => 'draft']);

        return MlJob::query()->create([
            'organization_id' => $organization->id,
            'project_id' => $project->id,
            'job_type' => $jobType,
            'status' => $status,
            'model_name' => $name,
            'target_column' => 'target',
            'params' => [],
            'result' => [],
            'queued_at' => now()->subMinutes(5),
        ]);
    }
}
