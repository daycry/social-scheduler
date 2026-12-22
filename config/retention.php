<?php

/*
| Retencion de datos (A-08, A-07). `model:prune` (diario, routes/console.php) borra por lotes lo que supera estos plazos.
| Valores en dias salvo indicacion. `audit_logs` conserva un año por defecto: la pantalla de auditoria (F-01) la mostrara.
| Poner un plazo a 0 desactiva la poda de esa tabla.
*/
return [
    'audit_logs_days' => (int) env('RETENTION_AUDIT_LOGS_DAYS', 365),
    'publish_attempts_days' => (int) env('RETENTION_PUBLISH_ATTEMPTS_DAYS', 365),
    'notifications_days' => (int) env('RETENTION_NOTIFICATIONS_DAYS', 90),
    'studio_ai_jobs_days' => (int) env('RETENTION_STUDIO_AI_JOBS_DAYS', 90),
    'studio_image_jobs_days' => (int) env('RETENTION_STUDIO_IMAGE_JOBS_DAYS', 30),
    // Entregas de webhooks terminadas y sus eventos. Las pendientes no se podan.
    'webhooks_days' => (int) env('RETENTION_WEBHOOKS_DAYS', 90),
    // Metricas diarias de cuentas, publicaciones y competidores. Con menos de dos años se pierde la comparacion del periodo maximo de
    // Analitica (366 dias) con el anterior. De cada publicacion se conserva siempre la ultima.
    'metric_snapshots_days' => (int) env('RETENTION_METRIC_SNAPSHOTS_DAYS', 1095),
    'canva_jobs_days' => (int) env('RETENTION_CANVA_JOBS_DAYS', 90),
    // Solo exportaciones terminadas sin fichero (fallidas o canceladas); los ficheros de las listas caducan con `studio.export.files_days`.
    'studio_design_exports_days' => (int) env('RETENTION_STUDIO_EXPORTS_DAYS', 30),
    // Lotes terminados o cancelados: se borra el registro del lote, nunca los diseños ni los borradores que creó.
    'studio_bulk_runs_days' => (int) env('RETENTION_STUDIO_BULK_RUNS_DAYS', 90),
    'studio_av_steps_days' => (int) env('RETENTION_STUDIO_AV_STEPS_DAYS', 14),

    // Revisiones del estudio: se conservan las `keep_last` mas recientes de cada diseño y la ultima de cada dia hasta `daily_days`.
    'design_revisions' => [
        'keep_last' => (int) env('RETENTION_REVISIONS_KEEP_LAST', 50),
        'daily_days' => (int) env('RETENTION_REVISIONS_DAILY_DAYS', 90),
        // Minutos que se conserva la revision sustituida por un autoguardado (sigue sirviendo de base para exportar a otro cliente) antes de podarla.
        // Ademas, por diseño solo se conserva UNA sustituida: la siguiente sustitucion borra la anterior.
        'superseded_minutes' => (int) env('RETENTION_REVISIONS_SUPERSEDED_MINUTES', 15),
    ],
];
