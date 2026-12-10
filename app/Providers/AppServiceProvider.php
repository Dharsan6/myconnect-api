<?php

namespace App\Providers;

use App\Contracts\PlivoClient;
use App\Contracts\PushNotifier;
use App\Models\Call;
use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\Recording;
use App\Policies\CallPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\FollowUpPolicy;
use App\Policies\InteractionPolicy;
use App\Policies\LeadPolicy;
use App\Policies\RecordingPolicy;
use App\Services\Push\FirebasePushNotifier;
use App\Services\Push\NullPushNotifier;
use App\Services\Telephony\LivePlivoClient;
use App\Services\Telephony\NullPlivoClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PlivoClient::class, function ($app): PlivoClient {
            if ((bool) config('services.plivo.live_enabled', false)) {
                return $app->make(LivePlivoClient::class);
            }

            return $app->make(NullPlivoClient::class);
        });

        $this->app->bind(PushNotifier::class, function ($app): PushNotifier {
            if ((bool) config('services.firebase.live_enabled', false)) {
                return $app->make(FirebasePushNotifier::class);
            }

            return $app->make(NullPushNotifier::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        Gate::policy(Lead::class, LeadPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Call::class, CallPolicy::class);
        Gate::policy(FollowUp::class, FollowUpPolicy::class);
        Gate::policy(Interaction::class, InteractionPolicy::class);
        Gate::policy(Recording::class, RecordingPolicy::class);

        RateLimiter::for('auth', function (Request $request): Limit {
            $identifier = mb_strtolower(trim((string) $request->input('employee_identifier', '')));

            return Limit::perMinute(5)->by($identifier.'|'.$request->ip());
        });

        RateLimiter::for('calls', function (Request $request): Limit {
            $key = $request->user() !== null
                ? 'user:'.$request->user()->id
                : 'ip:'.$request->ip();

            return Limit::perMinute(10)->by($key);
        });
    }
}
