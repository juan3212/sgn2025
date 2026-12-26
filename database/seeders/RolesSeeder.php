<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'ver materias',
            'ver notas',
            'ver usuarios',
            'administrar usuarios',
            'administrar roles',
            'administrar permisos',
            'administrar grados',
            'administrar grupos',
            'administrar actividades',
            'administrar notas',
            'administrar estudiantes',
            'administrar competencias',
            'administrar materias',
            'administrar periodos',
            'administrar pagos',
            'administrar facturacion',
            'administracion general',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        Role::firstOrCreate(['name' => 'profesor', 'guard_name' => 'web'])
            ->syncPermissions([
                'administrar grados',
                'administrar grupos',
                'administrar actividades',
                'administrar notas',
                'administrar competencias',
                'administrar materias',
            ]);

        Role::firstOrCreate(['name' => 'estudiante', 'guard_name' => 'web'])
            ->syncPermissions([
                'ver materias',
                'ver notas',
            ]);

        Role::firstOrCreate(['name' => 'padre', 'guard_name' => 'web'])
            ->syncPermissions([
                'administrar estudiantes',
            ]);

        Role::firstOrCreate(['name' => 'finanzas', 'guard_name' => 'web'])
            ->syncPermissions([
                'administrar usuarios',
                'administrar pagos',
                'administrar facturacion',
                'administracion general',
            ]);

        Role::firstOrCreate(['name' => 'administrador', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Super-Admin', 'guard_name' => 'web']);
    }
}
