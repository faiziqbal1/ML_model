<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Project extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'organization_id',
        'name',
        'description',
        'status',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function datasets(): OrganizationScopedHasMany
    {
        $dataset = $this->newRelatedInstance(Dataset::class);

        return new OrganizationScopedHasMany($dataset->newQuery(), $this, $dataset->qualifyColumn('project_id'), $this->getKeyName());
    }

    public function jobs(): OrganizationScopedHasMany
    {
        $job = $this->newRelatedInstance(MlJob::class);

        return new OrganizationScopedHasMany($job->newQuery(), $this, $job->qualifyColumn('project_id'), $this->getKeyName());
    }
}
