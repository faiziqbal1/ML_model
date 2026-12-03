<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PredictionRun extends Model
{
    use HasUuids;

    public const TERMINAL_STATUSES = ['completed', 'failed'];

    protected $fillable = [
        'organization_id',
        'ml_job_id',
        'user_id',
        'name',
        'input_filename',
        'idempotency_key',
        'payload_fingerprint',
        'row_count',
        'status',
        'result',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'result' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function mlJob(): OrganizationScopedBelongsTo
    {
        $job = $this->newRelatedInstance(MlJob::class);

        return new OrganizationScopedBelongsTo($job->newQuery(), $this, 'ml_job_id', $job->getKeyName(), 'mlJob');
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
