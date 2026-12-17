<?php

use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permiso para registrar una jornada sin metros excavados (p. ej. solo vaciado de anillo o día sin
 * excavación), con nota obligatoria. Lo tienen el rol admin y, de forma directa, la gerente Laura Gómez;
 * a otras personas se les asigna desde Usuarios o Roles.
 */
return new class extends Migration
{
    private const PERMISSION = 'pilas.sin_avance';

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::where('name', 'admin')->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo(self::PERMISSION));

        User::where('name', 'LAURA GOMEZ')->get()
            ->each(fn (User $user) => $user->givePermissionTo(self::PERMISSION));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', self::PERMISSION)->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
