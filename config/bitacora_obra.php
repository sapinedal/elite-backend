<?php

return [

    // Disco y carpeta donde se guardan las fotos y documentos de la bitácora de obra (visible en Gestión Documental)
    'disk' => env('BITACORA_OBRA_DISK', 's3'),
    'folder' => env('BITACORA_OBRA_FOLDER', 'tecnica/BITACORA DE OBRA'),

    // Exportación a PDF: máximo de días por archivo y de fotos por día
    'pdf_max_days' => 31,
    'pdf_max_photos' => 6,

];
