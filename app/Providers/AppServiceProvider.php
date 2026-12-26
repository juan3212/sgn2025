<?php

namespace App\Providers;

use App\Models\Usuario;
use App\Policies\PermissionPolicy;
use App\Policies\RolePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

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
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Permission::class, PermissionPolicy::class);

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

            if (
                in_array($ability, ['update', 'delete'], true)
                && isset($arguments[0])
                && $arguments[0] instanceof Role
                && RolePolicy::isProtectedSystemRoleName((string) $arguments[0]->name)
            ) {
                return false;
            }

            if ($user->hasRole('Super-Admin')) {
                return true;
            }
        });
    }
}
