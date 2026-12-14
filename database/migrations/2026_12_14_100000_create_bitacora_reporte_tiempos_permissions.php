<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos del reporte de tiempos de la bitácora:
 * - bitacora.reporte_tiempos: descargar el reporte de su propia área.
 * - bitacora.reporte_tiempos_todas: descargar el reporte de cualquier área.
 * Admin y Gerencia reciben ambos; a los demás se les asignan desde Roles o por usuario.
 */
return new class extends Migration
{
    protected array $permissions = ['bitacora.reporte_tiempos', 'bitacora.reporte_tiempos_todas'];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach ($this->permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::whereIn('name', ['admin', 'gerencia'])->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($this->permissions));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->permissions)->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
