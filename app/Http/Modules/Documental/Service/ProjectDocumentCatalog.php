<?php

namespace App\Http\Modules\Documental\Service;

/**
 * Módulos del menú de documentos del proyecto (propuesta Fase 2, sección 4), en el orden en que se muestran.
 */
class ProjectDocumentCatalog
{
    public const MODULES = [
        'planos' => ['Planos', 'Planos definitivos por especialidad'],
        'calidad' => ['Calidad y ensayos', 'Ensayos y resultados de laboratorio'],
        'actas_comite' => ['Actas de comité', 'Actas del comité de obra'],
        'entregas' => ['Entregas', 'Actas de entrega de apartamentos a comercial'],
        'posventas' => ['Posventas', 'Formularios de Inverconstrucción y CROMA'],
        'presupuesto' => ['Presupuesto', 'Presupuestos y memorias de cantidades, en modo lectura'],
        'control_costos' => ['Control de costos', 'Control presupuestal de cada mes'],
        'flujo_caja' => ['Flujo de caja', 'Cuadro de flujo de caja'],
        'pliegos' => ['Pliegos de condiciones', 'Pliegos por centro de costos'],
        'modelos_contratos' => ['Modelos de contratos', 'Plantillas de contratos'],
        'licencias' => ['Licencias', 'Cuadro de control y documentos de las licencias'],
        'polizas_generales' => ['Pólizas generales', 'Cuadro de control y documentos de las pólizas del proyecto'],
        'permisos' => ['Permisos y certificaciones', 'Servicios públicos, RETIE, bomberos y ocupación'],
        'especificaciones' => ['Especificaciones', 'Especificaciones de apartamentos y urbanismo'],
        'manuales' => ['Manuales', 'Tolerancias, mantenimiento, garantías y entregas'],
        'ftra_resumen' => ['FTRA resumen y recetas', 'Resumen y recetas del presupuesto'],
    ];

    /** Especialidades de planos. El orden importa: «hidrosanitarias gas urbanismo» es urbanismo, no gas. */
    public const PLANOS = [
        'Hidrosanitarias y gas urbanismo' => 'urbanismo',
        'Red provisional de energía' => 'provisional',
        'Sistema de red contra incendios' => 'incendio|\brci\b',
        'Sellados de licencias' => 'sellad|licencia',
        'Arquitectónicos' => 'arquitect',
        'Estructurales' => 'estructural',
        'Redes de gas' => '\bgas\b',
        'Hidrosanitarias' => 'hidrosanitari',
        'Redes eléctricas' => 'electric',
        'Topográficos' => 'topograf',
    ];

    /** Presupuestos: nombre que se muestra => patrón del nombre del archivo. */
    public const PRESUPUESTOS = [
        'Torre 1' => 'presupuesto proyectado.*torre 1\b',
        'Torre 2' => 'presupuesto.*torre 2\b.*aprobado',
        'Torre 3' => 'presupuesto.*torre 3\b',
        'Urbanismo' => 'presupuesto.*urbanismo',
        'Muro de contención M1 y M2' => 'presupuesto muro.*\bm1\b',
        'Muro de contención M3 y M4' => 'presupuesto muro.*\bm3\b',
        'Portería' => 'presupuesto.*porteria',
    ];

    public const MANUALES = [
        'Manual de tolerancias' => 'tolerancia',
        'Mantenimiento y funcionamiento' => 'mantenimiento|funcionamiento',
        'Garantías' => 'garantia',
        'Entregas' => 'entrega',
    ];
}
