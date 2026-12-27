<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use App\Http\Modules\Users\Models\User;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Limpiar la caché de permisos de Spatie
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->command->info('Configurando Permisos y Roles en el sistema...');

        // 1. Definición completa de permisos agrupados por módulo
        $permissions = [
            // Control de Obra / Interventoría
            'obra.ver',
            'obra.crear',
            'obra.editar',
            'obra.eliminar',

            // Seguimiento de pilas
            'pilas.ver',
            'pilas.registrar',
            'pilas.vaciado',
            'pilas.parametrizar',
            'pilas.sin_avance', // jornada sin metros excavados (nota obligatoria)

            // Bitácora y programación de obra
            'bitacora_obra.ver',
            'bitacora_obra.registrar',
            'bitacora_obra.eliminar',
            'programacion.ver',
            'programacion.editar',

            // Tablero resumen de la torre
            'tablero.ver',
            'tablero.editar',

            // Comparativo gerencia
            'comparativo_gerencia.ver',
            'comparativo_gerencia.cargar',

            // Bitácora de Tareas
            'bitacora.ver',
            'bitacora.crear',
            'bitacora.editar',
            'bitacora.eliminar',
            'bitacora.reporte_tiempos',
            'bitacora.reporte_tiempos_todas',

            // FTRA (Fichas Técnicas y Calidad)
            'ftra.ver',
            'ftra.crear',
            'ftra.editar',
            'ftra.eliminar',
            'ftra.revisar',
            'ftra.aprobar',
            'ftra.parametrizar',

            // Área Jurídica
            'juridica.ver',
            'juridica.crear',
            'juridica.editar',
            'juridica.eliminar',

            // Gestión Documental (Explorador S3)
            'documental.ver',
            'documental.subir',
            'documental.crear_carpeta',
            'documental.renombrar',
            'documental.eliminar',
            'documental.administrar',

            // KPIs y Evaluaciones
            'kpi.ver',
            'kpi.evaluar',
            'kpi.historial',
            'kpi.parametrizar',

            // Configuración y Administración General
            'usuarios.ver',
            'usuarios.crear',
            'usuarios.editar',
            'usuarios.eliminar',

            'proyectos.ver',
            'proyectos.crear',
            'proyectos.editar',
            'proyectos.eliminar',
            'proyectos.ver_todos', // Ve la información de todos los proyectos sin estar asignado

            'contratos.ver',
            'contratos.crear',
            'contratos.editar',
            'contratos.eliminar',

            // Módulo Contratación (contratos de obra, adjuntos S3 y pólizas)
            'contratacion.ver',
            'contratacion.crear',
            'contratacion.editar',
            'contratacion.eliminar',

            // Registro de Corte (radicación y flujo Interventor -> Director de Obra -> Gerencia)
            'cortes.ver',
            'cortes.crear',
            'cortes.ver_todos',
            'cortes.aprobar_interventor',
            'cortes.aprobar_director',
            'cortes.aprobar_gerencia',
            'cortes.facturar', // Cargar facturas a cortes aprobados (aviso a Multifox)
            'cortes.multifox', // Confirmar la carga en Multifox (también por cargo, ver config/cortes.php)
            'cortes.aprobar_contabilidad', // Aprobar en Contabilidad la factura cargada en Multifox (pasa a cuentas por pagar)
            'cortes.eliminar', // Eliminar cortes o facturas de corte cargados por error (reversa cuentas por pagar sin pagos)

            // Registro de Orden (aprobación Director de Obra -> Gerencia y documentos ERP / factura / entrada)
            'ordenes.ver',
            'ordenes.crear',
            'ordenes.ver_todos',
            'ordenes.aprobar_director',
            'ordenes.aprobar_gerencia',
            'ordenes.gestionar_almacen', // Orden de compra ERP y entrada (también por cargo, ver config/ordenes.php)
            'ordenes.facturar',          // Factura del proveedor
            'ordenes.aprobar_contabilidad', // Aprobar en Contabilidad la orden completada (pasa a cuentas por pagar)
            'ordenes.eliminar', // Eliminar órdenes o sus documentos (orden ERP, factura, entrada) cargados por error

            // Facturas del mes: eliminar las ya procesadas por obra (reversa lo que generaron)
            'facturacion.eliminar',

            // Cuentas por pagar (cuadro de pagos)
            'pagos.ver',
            'pagos.priorizar', // También por cargo, ver config/pagos.php
            'pagos.pagar',
            'pagos.registrar', // Cargue manual de cuentas
            'pagos.editar_valor', // Corregir el valor de una factura ya en cuentas por pagar

            'configuracion.ver',
            'configuracion.editar',

            // Proveedores (Configuración → Proveedores; se crean desde Contratación)
            'proveedores.ver',
            'proveedores.editar',
            'proveedores.eliminar',

            'roles.ver',
            'roles.editar',

            'permisos.ver',
        ];

        // Crear permisos en BD si no existen
        foreach ($permissions as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        }

        $this->command->info('Permisos registrados en el sistema: ' . count($permissions));

        // 2. Definición de los Roles del Sistema
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $gerenciaRole = Role::firstOrCreate(['name' => 'gerencia', 'guard_name' => 'web']);
        $tecnicaRole = Role::firstOrCreate(['name' => 'tecnica', 'guard_name' => 'web']);
        $juridicaRole = Role::firstOrCreate(['name' => 'juridica', 'guard_name' => 'web']);
        $transversalRole = Role::firstOrCreate(['name' => 'transversal', 'guard_name' => 'web']);
        $comercialRole = Role::firstOrCreate(['name' => 'comercial', 'guard_name' => 'web']);
        $mercadeoRole = Role::firstOrCreate(['name' => 'mercadeo', 'guard_name' => 'web']);
        $contableRole = Role::firstOrCreate(['name' => 'contable', 'guard_name' => 'web']);
        $carteraTramitesRole = Role::firstOrCreate(['name' => 'cartera_tramites', 'guard_name' => 'web']);

        // 3. Asignación de Permisos a Roles

        // Tareas para todos los roles
        $tareaPermissions = [
            'bitacora.ver',
            'bitacora.crear',
            'bitacora.editar',
            'bitacora.eliminar',
        ];

        // Gestión documental básica: consultar, subir y crear carpetas
        $documentalPermissions = [
            'documental.ver',
            'documental.subir',
            'documental.crear_carpeta',
        ];

        // ADMIN: Acceso total a todo el sistema
        $adminRole->syncPermissions(Permission::all());

        // GERENCIA: Acceso total a todo el sistema, salvo la jornada sin avance de pilas (se asigna por usuario)
        $gerenciaRole->syncPermissions(Permission::where('name', '!=', 'pilas.sin_avance')->get());

        // TÉCNICA: Tareas + Control de Obra / Interventoría + FTRA + Ver Proyectos
        $tecnicaRole->syncPermissions(array_merge($tareaPermissions, [
            'obra.ver',
            'obra.crear',
            'obra.editar',
            'obra.eliminar',
            'pilas.ver',
            'pilas.registrar',
            'pilas.vaciado',
            'bitacora_obra.ver',
            'bitacora_obra.registrar',
            'programacion.ver',
            'programacion.editar',
            'ftra.ver',
            'ftra.crear',
            'ftra.editar',
            'ftra.eliminar',
            'ftra.revisar',
            'ftra.aprobar',
            'ftra.parametrizar',
            'proyectos.ver',
            'contratacion.ver',
            'contratacion.crear',
            'contratacion.editar',
            'contratacion.eliminar',
            'cortes.ver',
            'cortes.crear',
            'ordenes.ver',
            'ordenes.crear',
        ], $documentalPermissions));

        // JURÍDICA: Tareas + Módulo Jurídica + Ver Contratos
        $juridicaRole->syncPermissions(array_merge($tareaPermissions, [
            'juridica.ver',
            'juridica.crear',
            'juridica.editar',
            'juridica.eliminar',
            'contratos.ver',
            'contratacion.ver',
        ], $documentalPermissions));

        // TRANSVERSAL: Tareas + Gestión Documental (Explorador S3)
        $transversalRole->syncPermissions(array_merge($tareaPermissions, [
            'documental.ver',
            'documental.subir',
            'documental.crear_carpeta',
            'documental.renombrar',
        ]));

        // COMERCIAL: Tareas + Gestión Documental
        $comercialRole->syncPermissions(array_merge($tareaPermissions, $documentalPermissions));

        // MERCADEO: Tareas + Gestión Documental
        $mercadeoRole->syncPermissions(array_merge($tareaPermissions, $documentalPermissions));

        // CONTABLE: Tareas + Gestión Documental + Facturación de cortes y órdenes
        $contableRole->syncPermissions(array_merge($tareaPermissions, $documentalPermissions, ['cortes.ver', 'cortes.facturar', 'cortes.aprobar_contabilidad', 'ordenes.ver', 'ordenes.facturar', 'ordenes.aprobar_contabilidad', 'pagos.ver', 'pagos.pagar', 'pagos.registrar'],
            // Permisos que crean las migraciones de anticipos, cuentas de cobro y aprobación contable: sin ellos el sync los quitaría
            array_values(array_filter(
                ['anticipos.ver', 'anticipos.contabilizar', 'anticipos.aprobar_contabilidad', 'cuentas_cobro.ver', 'cuentas_cobro.aprobar_contabilidad'],
                fn (string $name) => Permission::where('name', $name)->where('guard_name', 'web')->exists()
            ))));

        // CARTERA Y TRÁMITES: Tareas + Gestión Documental
        $carteraTramitesRole->syncPermissions(array_merge($tareaPermissions, $documentalPermissions));

        $this->command->info('Roles sincronizados con sus permisos correspondientes.');

        // 4. Asignación de nuevos roles a los usuarios existentes según su área y cargo
        $users = User::with(['position.area'])->get();
        foreach ($users as $user) {
            $posName = mb_strtolower(optional($user->position)->name ?? '', 'UTF-8');
            $areaName = mb_strtolower(optional($user->position?->area)->name ?? '', 'UTF-8');
            $email = mb_strtolower($user->email ?? '', 'UTF-8');
            $userName = mb_strtolower($user->name ?? '', 'UTF-8');

            // Usuarios Administrativos / Tecnología con acceso de superadministrador
            if (
                $email === 'admin@elite.com' ||
                $email === 'samuel.pineda@elite.com' ||
                str_contains($userName, 'samuel pineda') ||
                str_contains($userName, 'control y gesti') ||
                str_contains($userName, 'control y gestion') ||
                str_contains($posName, 'desarrollador') ||
                str_contains($posName, 'tecnología') ||
                str_contains($posName, 'tecnologia')
            ) {
                $user->syncRoles(['admin']);
            } elseif (
                str_contains($userName, 'laura gomez') ||
                str_contains($userName, 'santiago barón') ||
                str_contains($userName, 'santiago baron') ||
                str_contains($userName, 'nicolas quiceno') ||
                str_contains($email, 'nicolas.quiceno') ||
                ($areaName === 'administrativo' && str_contains($posName, 'gerente general'))
            ) {
                $user->syncRoles(['admin', 'gerencia']);
            } elseif (
                str_contains($userName, 'julian restrepo') ||
                str_contains($areaName, 'gerencia') ||
                $posName === 'gerente'
            ) {
                $user->syncRoles(['gerencia']);
            } elseif (
                str_contains($areaName, 'técnica') ||
                str_contains($areaName, 'tecnica') ||
                str_contains($areaName, 'operaciones')
            ) {
                $user->syncRoles(['tecnica']);
            } elseif (
                str_contains($areaName, 'jurídica') ||
                str_contains($areaName, 'juridica')
            ) {
                $user->syncRoles(['juridica']);
            } elseif (
                str_contains($areaName, 'comercial')
            ) {
                $user->syncRoles(['comercial']);
            } elseif (
                str_contains($areaName, 'contab')
            ) {
                $user->syncRoles(['contable']);
            } elseif (
                str_contains($areaName, 'trámite') ||
                str_contains($areaName, 'tramite') ||
                str_contains($areaName, 'escrituración') ||
                str_contains($areaName, 'escrituracion') ||
                str_contains($areaName, 'cartera')
            ) {
                $user->syncRoles(['cartera_tramites']);
            } elseif (
                str_contains($areaName, 'marketing') ||
                str_contains($areaName, 'mercadeo') ||
                str_contains($areaName, 'publicidad')
            ) {
                $user->syncRoles(['mercadeo']);
            } elseif (
                str_contains($areaName, 'transversal') ||
                str_contains($areaName, 'documental') ||
                str_contains($areaName, 'proceso') ||
                str_contains($areaName, 'archivo')
            ) {
                $user->syncRoles(['transversal']);
            } else {
                // Fallback para usuarios sin área definida
                $user->syncRoles(['transversal']);
            }
        }

        // 5. Limpieza de roles antiguos sin usuarios asignados
        $legacyRoles = ['director', 'residente', 'empleado'];
        foreach ($legacyRoles as $legacyName) {
            $legacyRole = Role::where('name', $legacyName)->first();
            if ($legacyRole && $legacyRole->users()->count() === 0) {
                $legacyRole->delete();
                $this->command->info("Rol legado '{$legacyName}' eliminado.");
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->command->info('Roles y permisos configurados y usuarios asignados exitosamente.');
    }
}
