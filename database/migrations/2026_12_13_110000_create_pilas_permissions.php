<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos del Seguimiento de pilas.
 * Admin y Gerencia reciben todos; Técnica puede ver y registrar avances y vaciados.
 * Los demás se asignan desde Roles.
 */
return new class extends Migration
{
    protected array $permissions = ['pilas.ver', 'pilas.registrar', 'pilas.vaciado', 'pilas.parametrizar'];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach ($this->permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::whereIn('name', ['admin', 'gerencia'])->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($this->permissions));

        Role::where('name', 'tecnica')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo(['pilas.ver', 'pilas.registrar', 'pilas.vaciado']));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->permissions)->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
