<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            \App\Contracts\SmsGateway::class,
            \App\Services\Sms\IndiaDltSmsGateway::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Support\SensitiveValue::assertConfigured($this->app->environment());

        // Super Admin holds every permission and cannot be locked out (Requirements §13.3).
        Gate::before(fn (User $user) => $user->hasRole('Super Admin') ? true : null);
    }
}
