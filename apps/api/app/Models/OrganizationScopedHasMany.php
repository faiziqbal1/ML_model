<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrganizationScopedHasMany extends HasMany
{
    public function addConstraints()
    {
        parent::addConstraints();

        if (static::$constraints) {
            $this->query->where($this->related->qualifyColumn('organization_id'), '=', $this->parent->getAttribute('organization_id'));
        }
    }

    public function getResults()
    {
        return $this->filterByOrganization(parent::getResults());
    }

    public function match(array $models, EloquentCollection $results, $relation)
    {
        $models = parent::match($models, $results, $relation);

        foreach ($models as $model) {
            $related = $model->getRelation($relation);
            if ($related instanceof EloquentCollection) {
                $model->setRelation($relation, $this->filterByOrganization($related, $model));
            }
        }

        return $models;
    }

    private function filterByOrganization(mixed $results, ?Model $parent = null): EloquentCollection
    {
        if (! $results instanceof EloquentCollection) {
            return new EloquentCollection;
        }

        $parent ??= $this->parent;

        return $results->filter(fn (Model $related): bool => $this->organizationsMatch($parent, $related))->values();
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
