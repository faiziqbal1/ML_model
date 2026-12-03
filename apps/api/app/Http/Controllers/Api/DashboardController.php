<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dataset;
use App\Models\MlJob;
use App\Models\Organization;
use App\Models\PredictionRun;
use App\Models\Project;
use App\Services\OrganizationAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    public function index(Request $request)
    {
        $organizationIds = $request->user()->organizationMemberships()->where('status', 'active')->pluck('organization_id');
        $organizationCount = $organizationIds->count();
        $projectCount = Project::query()->whereIn('organization_id', $organizationIds)->count();

        return response()->json([
            'user' => ['id' => $request->user()->id, 'name' => $request->user()->name, 'email' => $request->user()->email],
            'summary' => ['organization_count' => $organizationCount, 'project_count' => $projectCount, 'subscription_mode' => 'trial', 'ml_jobs_active' => 0],
        ]);
    }

    /** Organization-scoped analytics for a selectable period. */
    public function analytics(Request $request, Organization $organization)
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null, 403, 'Access denied.');

        [$from, $to] = $this->period($request->query('period'), $request->query('from'), $request->query('to'));
        $orgId = $organization->id;

        $totalProjects = Project::query()->where('organization_id', $orgId)->count();
        $totalDatasets = Dataset::query()->where('organization_id', $orgId)->count();
        $totalTrainedModels = MlJob::query()->where('organization_id', $orgId)->where('job_type', 'training')->where('status', 'completed')->count();
        $totalPredictionRuns = PredictionRun::query()->where('organization_id', $orgId)->count();

        $training = MlJob::query()->where('organization_id', $orgId)->where('job_type', 'training');
        $predictions = PredictionRun::query()->where('organization_id', $orgId);

        $successfulTraining = (clone $training)->where('status', 'completed')->whereBetween('created_at', [$from, $to])->count();
        $failedTraining = (clone $training)->where('status', 'failed')->whereBetween('created_at', [$from, $to])->count();
        $successfulPredictions = (clone $predictions)->where('status', 'completed')->whereBetween('created_at', [$from, $to])->count();
        $failedPredictions = (clone $predictions)->where('status', 'failed')->whereBetween('created_at', [$from, $to])->count();

        $periodProjects = Project::query()->where('organization_id', $orgId)->whereBetween('created_at', [$from, $to])->count();
        $periodDatasets = Dataset::query()->where('organization_id', $orgId)->whereBetween('created_at', [$from, $to])->count();
        $periodTraining = (clone $training)->whereBetween('created_at', [$from, $to])->count();
        $periodPredictions = (clone $predictions)->whereBetween('created_at', [$from, $to])->count();

        return response()->json([
            'period' => ['from' => $from->toISOString(), 'to' => $to->toISOString(), 'days' => $from->diffInDays($to) + 1],
            'totals' => [
                'projects' => $totalProjects,
                'datasets' => $totalDatasets,
                'trained_models' => $totalTrainedModels,
                'prediction_runs' => $totalPredictionRuns,
                'successful_training' => $successfulTraining,
                'successful_predictions' => $successfulPredictions,
                'failed_runs' => $failedTraining + $failedPredictions,
            ],
            'activity' => $this->activitySeries($orgId, $from, $to),
            'projects_over_time' => $this->createdSeries(Project::query()->where('organization_id', $orgId), $from, $to),
            'datasets_over_time' => $this->createdSeries(Dataset::query()->where('organization_id', $orgId), $from, $to),
            'recent_activity' => $this->recentActivity($orgId, $from, $to),
            'insights' => [
                "Selected period: {$from->toDateString()} to {$to->toDateString()}.",
                "{$successfulTraining} training run(s) completed successfully in this period.",
                "{$successfulPredictions} prediction run(s) completed successfully in this period.",
                ($failedTraining + $failedPredictions) > 0 ? ($failedTraining + $failedPredictions).' run(s) failed in this period.' : 'No failed runs in this period.',
                $periodPredictions === 0 ? 'No prediction runs occurred during the selected period.' : "{$periodPredictions} prediction run(s) in this period.",
                "{$periodProjects} project(s) and {$periodDatasets} dataset(s) created in this period.",
            ],
        ]);
    }

    private function period(?string $period, ?string $from, ?string $to): array
    {
        $end = CarbonImmutable::now()->endOfDay();
        if ($period === 'custom' && $from && $to) {
            $start = CarbonImmutable::parse($from)->startOfDay();
            $end = CarbonImmutable::parse($to)->endOfDay();

            return $start->lessThanOrEqualTo($end) ? [$start, $end] : [$end->startOfDay(), $end];
        }
        $days = match ($period) {
            'last_7_days' => 7, 'last_90_days' => 90, default => 30,
        };
        if ($period === 'last_7_days' || $period === 'last_90_days' || $period === 'last_30_days' || $period === null) {
            return [$end->subDays($days - 1)->startOfDay(), $end];
        }

        return [$end->subDays(29)->startOfDay(), $end];
    }

    /** @return array<int, array{date: string, training: int, prediction: int, successful: int, failed: int}> */
    private function activitySeries(string $orgId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $buckets = [];
        for ($d = $from->startOfDay(); $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            $buckets[$d->toDateString()] = ['date' => $d->toDateString(), 'training' => 0, 'prediction' => 0, 'successful' => 0, 'failed' => 0];
        }

        $training = MlJob::query()->where('organization_id', $orgId)->where('job_type', 'training')->whereBetween('created_at', [$from, $to])->get(['status', 'created_at']);
        foreach ($training as $job) {
            $key = $job->created_at?->toDateString();
            if ($key === null || ! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['training']++;
            if ($job->status === 'completed') {
                $buckets[$key]['successful']++;
            }
            if ($job->status === 'failed') {
                $buckets[$key]['failed']++;
            }
        }
        $preds = PredictionRun::query()->where('organization_id', $orgId)->whereBetween('created_at', [$from, $to])->get(['status', 'created_at']);
        foreach ($preds as $run) {
            $key = $run->created_at?->toDateString();
            if ($key === null || ! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['prediction']++;
            if ($run->status === 'completed') {
                $buckets[$key]['successful']++;
            }
            if ($run->status === 'failed') {
                $buckets[$key]['failed']++;
            }
        }

        return array_values($buckets);
    }

    private function createdSeries($query, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $buckets = [];
        for ($d = $from->startOfDay(); $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            $buckets[$d->toDateString()] = 0;
        }
        foreach ($query->whereBetween('created_at', [$from, $to])->get(['created_at']) as $row) {
            $key = $row->created_at?->toDateString();
            if ($key !== null && isset($buckets[$key])) {
                $buckets[$key]++;
            }
        }

        return array_map(fn ($v, $k) => ['date' => $k, 'count' => $v], array_values($buckets), array_keys($buckets));
    }

    private function recentActivity(string $orgId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $items = [];
        foreach (Project::query()->where('organization_id', $orgId)->whereBetween('created_at', [$from, $to])->orderByDesc('created_at')->limit(20)->get() as $p) {
            $items[] = ['type' => 'project_created', 'label' => 'Project created', 'title' => $p->name, 'at' => $p->created_at?->toISOString()];
        }
        foreach (Dataset::query()->where('organization_id', $orgId)->whereBetween('created_at', [$from, $to])->orderByDesc('created_at')->limit(20)->get() as $d) {
            $items[] = ['type' => 'dataset_uploaded', 'label' => 'Dataset uploaded', 'title' => $d->name, 'at' => $d->created_at?->toISOString()];
        }
        foreach (MlJob::query()->where('organization_id', $orgId)->where('job_type', 'training')->whereBetween('created_at', [$from, $to])->orderByDesc('created_at')->limit(20)->get() as $j) {
            $items[] = ['type' => $j->status === 'completed' ? 'training_completed' : ($j->status === 'failed' ? 'training_failed' : 'model_created'), 'label' => $j->status === 'completed' ? 'Training completed' : ($j->status === 'failed' ? 'Training failed' : 'Model created'), 'title' => $j->model_name, 'at' => ($j->finished_at ?? $j->created_at)?->toISOString()];
        }
        foreach (PredictionRun::query()->where('organization_id', $orgId)->whereBetween('created_at', [$from, $to])->orderByDesc('created_at')->limit(20)->get() as $r) {
            $items[] = ['type' => $r->status === 'failed' ? 'prediction_failed' : 'prediction_completed', 'label' => $r->status === 'failed' ? 'Prediction failed' : 'Prediction completed', 'title' => $r->name, 'at' => ($r->completed_at ?? $r->created_at)?->toISOString()];
        }
        usort($items, fn ($a, $b) => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));

        return array_slice($items, 0, 20);
    }
}
