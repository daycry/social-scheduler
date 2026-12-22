<?php

/*
| Umbrales de salud (A-09). Los usa `App\Support\HealthCheck` (`app:health` y `/health`).
*/
return [
    // Vacío = nadie. Requiere correo verificado; no concede permisos editables desde la web.
    'admin_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('SYSTEM_ADMIN_EMAILS', ''))))),
    // Segundos que puede llevar esperando el job pendiente mas viejo de una cola antes de avisar de «cola atrasada».
    // Clave = la de `queue.map`. Las subidas y las colas de trabajo nativo (media, studio) toleran mas. Una cola sin entrada usa `default`.
    'queue_max_age' => [
        'default' => (int) env('HEALTH_QUEUE_MAX_AGE', 600),
        'uploads' => (int) env('HEALTH_QUEUE_MAX_AGE_NATIVE', 1800),
        'media' => (int) env('HEALTH_QUEUE_MAX_AGE_NATIVE', 1800),
        'studio' => (int) env('HEALTH_QUEUE_MAX_AGE_NATIVE', 1800),
        // Un solo worker: hasta 24 exportaciones de 110 s, con margen para el relevo del worker.
        'studio_render' => (int) env('HEALTH_QUEUE_MAX_AGE_STUDIO_RENDER', 3000),
        // Una exportacion de datos puede tardar hasta exports.timeout (1 h): otra pendiente detras no es una cola atrasada.
        'exports' => (int) env('HEALTH_QUEUE_MAX_AGE_EXPORTS', 4200),
    ],

    // Horas sin ningun snapshot nuevo de `CollectSnapshots` (diario) tras las que se avisa; solo si hay cuentas conectadas.
    'snapshots_max_age_hours' => (int) env('HEALTH_SNAPSHOTS_MAX_AGE_HOURS', 36),

    // Comprueba los binarios nativos (ffmpeg, ffprobe, Chromium, Python y modelo). Se apaga con HEALTH_NATIVE=false.
    'native' => (bool) env('HEALTH_NATIVE', true),

    // Segundos que se cachea el resultado de `native` para las peticiones HTTP (la CLI siempre comprueba). 0 = sin cache.
    'native_cache_seconds' => (int) env('HEALTH_NATIVE_CACHE_SECONDS', 300),

    // Version mensual de la API de LinkedIn (`social.linkedin.api_version`, AAAAMM): LinkedIn mantiene cada una unos 12 meses.
    // `app:health` avisa a partir de `linkedin_version_warn_months` y la da por retirada a partir de `linkedin_version_retired_months`.
    'linkedin_version_warn_months' => (int) env('HEALTH_LINKEDIN_VERSION_WARN_MONTHS', 10),
    'linkedin_version_retired_months' => (int) env('HEALTH_LINKEDIN_VERSION_RETIRED_MONTHS', 12),

    // Correo al que avisa `Queue::failing` (vacio = sin aviso) y minutos minimos entre dos avisos para no inundar.
    'alert_email' => env('HEALTH_ALERT_EMAIL'),
    'alert_throttle_minutes' => (int) env('HEALTH_ALERT_THROTTLE_MINUTES', 60),
];
