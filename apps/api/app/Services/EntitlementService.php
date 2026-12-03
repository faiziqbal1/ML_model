<?php

namespace App\Services;

use App\Exceptions\UsageQuotaExceeded;
use App\Models\Feature;
use App\Models\Organization;
use App\Models\PlanFeature;
use App\Models\UsageEvent;
use Illuminate\Support\Facades\DB;

class EntitlementService
{
    public const MAX_USAGE_QUANTITY = 10000;

    public function hasFeature(Organization $organization, string $featureKey): bool
    {
        $feature = Feature::query()->where('key', $featureKey)->where('is_active', true)->first();

        if (! $feature) {
            return false;
        }

        $featureOverrides = $organization->settings['feature_overrides'] ?? [];

        if (array_key_exists($featureKey, $featureOverrides)) {
            return (bool) $featureOverrides[$featureKey];
        }

        $activeSubscription = $organization->subscriptions()
            ->whereIn('status', ['trial', 'active'])
            ->orderByDesc('started_at')
            ->first();

        if (! $activeSubscription) {
            return false;
        }

        $planFeature = PlanFeature::query()
            ->where('plan_id', $activeSubscription->plan_id)
            ->whereHas('feature', fn ($query) => $query->where('key', $featureKey))
            ->first();

        if (! $planFeature) {
            return false;
        }

        return (bool) $planFeature->enabled;
    }

    public function getFeatureConfig(Organization $organization, string $featureKey): array
    {
        $featureOverrides = $organization->settings['feature_overrides'] ?? [];

        if (array_key_exists($featureKey, $featureOverrides)) {
            return $featureOverrides[$featureKey];
        }

        $activeSubscription = $organization->subscriptions()
            ->whereIn('status', ['trial', 'active'])
            ->orderByDesc('started_at')
            ->first();

        if (! $activeSubscription) {
            return ['enabled' => false, 'limit' => 0];
        }

        $planFeature = PlanFeature::query()
            ->where('plan_id', $activeSubscription->plan_id)
            ->whereHas('feature', fn ($query) => $query->where('key', $featureKey))
            ->first();

        if (! $planFeature) {
            return ['enabled' => false, 'limit' => 0];
        }

        return [
            'enabled' => (bool) $planFeature->enabled,
            'limit' => (int) ($planFeature->value['limit'] ?? 0),
        ];
    }

    public function canUseQuota(Organization $organization, string $featureKey, int $requestedAmount = 1): bool
    {
        $featureKey = trim($featureKey);
        if ($requestedAmount < 1 || $requestedAmount > self::MAX_USAGE_QUANTITY) {
            return false;
        }
        if (! Feature::query()->where('key', $featureKey)->where('is_active', true)->exists()) {
            return false;
        }

        $config = $this->getFeatureConfig($organization, $featureKey);

        if (! ($config['enabled'] ?? false)) {
            return false;
        }

        $limit = (int) ($config['limit'] ?? 0);

        if ($limit <= 0) {
            return true;
        }

        $used = UsageEvent::query()
            ->where('organization_id', $organization->id)
            ->where('feature_key', $featureKey)
            ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->sum('quantity');

        return ((int) $used + $requestedAmount) <= $limit;
    }

    public function recordUsage(Organization $organization, string $featureKey, int $quantity = 1, array $metadata = []): UsageEvent
    {
        $featureKey = trim($featureKey);
        if ($quantity < 1 || $quantity > self::MAX_USAGE_QUANTITY) {
            throw new \InvalidArgumentException('Usage quantity must be a positive integer within the configured limit.');
        }

        return DB::transaction(function () use ($organization, $featureKey, $quantity, $metadata): UsageEvent {
            // Serialize quota check + insertion for every caller on the same organization.
            $lockedOrganization = $organization->newQuery()->whereKey($organization->id)->lockForUpdate()->firstOrFail();

            if (! $this->canUseQuota($lockedOrganization, $featureKey, $quantity)) {
                throw new UsageQuotaExceeded('Quota limit reached for this feature.');
            }

            return UsageEvent::query()->create([
                'organization_id' => $lockedOrganization->id,
                'user_id' => auth()->id(),
                'feature_key' => $featureKey,
                'quantity' => $quantity,
                'metadata' => $metadata,
                'created_at' => now(),
            ]);
        });
    }

    public function getUsageSummary(Organization $organization): array
    {
        $events = UsageEvent::query()
            ->where('organization_id', $organization->id)
            ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
            ->get();

        $summary = [];

        foreach ($events as $event) {
            $summary[$event->feature_key] = ($summary[$event->feature_key] ?? 0) + (int) $event->quantity;
        }

        return $summary;
    }
}
