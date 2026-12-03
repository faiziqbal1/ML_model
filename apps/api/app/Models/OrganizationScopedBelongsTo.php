<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationScopedBelongsTo extends BelongsTo
{
    public function addConstraints()
    {
        parent::addConstraints();

        if (static::$constraints) {
            $this->query->where($this->related->qualifyColumn('organization_id'), '=', $this->child->getAttribute('organization_id'));
        }
    }

    public function getResults()
    {
        $result = parent::getResults();

        return $result instanceof Model && $this->organizationsMatch($this->child, $result) ? $result : null;
    }

    public function match(array $models, EloquentCollection $results, $relation)
    {
        $models = parent::match($models, $results, $relation);

        foreach ($models as $model) {
            if ($model->relationLoaded($relation)) {
                $related = $model->getRelation($relation);
                if (! $related instanceof Model || ! $this->organizationsMatch($model, $related)) {
                    $model->setRelation($relation, null);
                }
            }
        }

        return $models;
    }

    private function organizationsMatch(Model $left, Model $right): bool
    {
        $leftOrganization = $left->getAttribute('organization_id');
        $rightOrganization = $right->getAttribute('organization_id');

        return $leftOrganization !== null
            && $leftOrganization !== ''
            && $rightOrganization !== null
            && $rightOrganization !== ''
            && (string) $leftOrganization === (string) $rightOrganization;
    }
}
