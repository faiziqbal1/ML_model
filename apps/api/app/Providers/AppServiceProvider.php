<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(5)
            ->by('login:'.$this->requestKey($request)));
        RateLimiter::for('register', fn (Request $request): Limit => Limit::perMinute(5)
            ->by('register:'.$this->requestKey($request)));

        // Targeted limits for sensitive organization administration; no global API throttle.
        RateLimiter::for('invitation-create', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->sensitiveKey($request, 'invitation-create')));
        RateLimiter::for('invitation-respond', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->sensitiveKey($request, 'invitation-respond')));
        RateLimiter::for('invitation-revoke', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->sensitiveKey($request, 'invitation-revoke')));
        RateLimiter::for('organization-user-create', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->sensitiveKey($request, 'organization-user-create')));
        RateLimiter::for('membership', fn (Request $request): Limit => Limit::perMinute(30)
            ->by($this->sensitiveKey($request, 'membership')));

        // Expensive upload/ML operations; no global API throttling.
        RateLimiter::for('dataset-upload', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->expensiveKey($request, 'dataset-upload')));
        RateLimiter::for('dataset-prepare', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->expensiveKey($request, 'dataset-prepare')));
        RateLimiter::for('training', fn (Request $request): Limit => Limit::perMinute(5)
            ->by($this->expensiveKey($request, 'training')));
        RateLimiter::for('prediction', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->expensiveKey($request, 'prediction')));
    }

    private function requestKey(Request $request): string
    {
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $ip = (string) $request->ip();

        return hash('sha256', $ip.'|'.$email);
    }

    private function sensitiveKey(Request $request, string $scope): string
    {
        $userId = (string) ($request->user()?->id ?? 'guest');
        $ip = (string) $request->ip();

        return hash('sha256', $scope.'|'.$ip.'|'.$userId.'|'.$request->path());
    }

    private function expensiveKey(Request $request, string $scope): string
    {
        $userId = (string) ($request->user()?->id ?? 'guest');
        $ip = (string) $request->ip();
        $organizationId = $this->organizationIdForKey($request);
        $projectId = $this->routeParameterId($request->route('project'));

        return hash('sha256', $scope.'|'.$ip.'|'.$userId.'|'.$organizationId.'|'.$projectId);
    }

    private function organizationIdForKey(Request $request): string
    {
        $organization = $request->route('organization') ?? $request->input('organization_id');
        $organizationId = $this->routeParameterId($organization);
        if ($organizationId !== '') {
            return $organizationId;
        }

        $project = $request->route('project');

        return is_object($project) && isset($project->organization_id) ? (string) $project->organization_id : '';
    }

    private function routeParameterId(mixed $value): string
    {
        if (is_object($value) && isset($value->id)) {
            return (string) $value->id;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
