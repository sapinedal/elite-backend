<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos de la Bitácora de obra y la Programación de obra (bitacora.* ya es de las tareas).
 * Admin y Gerencia reciben todos; Técnica todo menos eliminar registros de la bitácora.
 */
return new class extends Migration
{
    protected array $permissions = [
        'bitacora_obra.ver', 'bitacora_obra.registrar', 'bitacora_obra.eliminar',
        'programacion.ver', 'programacion.editar',
    ];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach ($this->permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        Role::whereIn('name', ['admin', 'gerencia'])->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($this->permissions));

        Role::where('name', 'tecnica')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo(array_values(array_diff($this->permissions, ['bitacora_obra.eliminar']))));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->permissions)->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
