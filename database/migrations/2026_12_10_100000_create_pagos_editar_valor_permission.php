<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permiso para corregir el valor de una factura que ya está en Cuentas por pagar (ej. se cargó con un valor errado).
 * El cambio queda en el historial de la cuenta con el valor anterior, el nuevo y el motivo.
 * Admin y Gerencia lo reciben de una vez; a los demás desde Roles.
 */
return new class extends Migration
{
    protected string $permission = 'pagos.editar_valor';

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => $this->permission, 'guard_name' => 'web']);

        Role::whereIn('name', ['admin', 'gerencia'])->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($this->permission));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', $this->permission)->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
