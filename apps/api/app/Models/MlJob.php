<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MlJob extends Model
{
    use HasUuids;

    public const TERMINAL_STATUSES = ['completed', 'failed'];

    protected $fillable = [
        'organization_id',
        'project_id',
        'dataset_id',
        'user_id',
        'job_type',
        'status',
        'model_name',
        'target_column',
        'params',
        'result',
        'error_message',
        'queued_at',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'params' => 'array',
        'result' => 'array',
        'queued_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function project(): OrganizationScopedBelongsTo
    {
        $project = $this->newRelatedInstance(Project::class);

        return new OrganizationScopedBelongsTo($project->newQuery(), $this, 'project_id', $project->getKeyName(), 'project');
    }

    public function dataset(): OrganizationScopedBelongsTo
    {
        $dataset = $this->newRelatedInstance(Dataset::class);

        return new OrganizationScopedBelongsTo($dataset->newQuery(), $this, 'dataset_id', $dataset->getKeyName(), 'dataset');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }
}
