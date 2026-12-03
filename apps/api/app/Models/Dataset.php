<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Dataset extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id',
        'project_id',
        'name',
        'file_path',
        'status',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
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
}
