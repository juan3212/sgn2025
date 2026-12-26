<?php

namespace App\Providers;

use App\Models\Usuario;
use Illuminate\Support\Facades\Gate;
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
        Gate::before(function ($user, $ability, array $arguments = []) {
            if (
                $ability === 'delete'
                && isset($arguments[0])
                && $arguments[0] instanceof Usuario
                && $user->id !== null
                && (int) $arguments[0]->id === (int) $user->id
            ) {
                return false;
            }

            if ($user->hasRole('Super-Admin')) {
                return true;
            }
        });
    }
}
