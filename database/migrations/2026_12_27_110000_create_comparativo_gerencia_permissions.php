<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Comparativo gerencia: información de costos, solo para admin y gerencia salvo que se asigne a otro rol. */
return new class extends Migration
{
    protected array $permissions = ['comparativo_gerencia.ver', 'comparativo_gerencia.cargar'];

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
