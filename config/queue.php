<?php

/*
| Mapa unico de colas: trabajo => nombre de la cola. Todo `onQueue()` sale de aqui (lo comprueba `Infra/QueueMapTest`).
|
| `uploads`, `notifications` y `background` las atiende el planificador (routes/console.php): no necesitan worker propio en el servidor.
| Las demas, el worker de cron o systemd descrito en deploy/hestia/README.md: cambiar su nombre exige cambiar ese worker.
*/
$map = [
    'publish' => env('PUBLISH_QUEUE', 'publish'), // publicar y el primer comentario
    'uploads' => env('UPLOADS_QUEUE', 'uploads'), // pasadas de una subida por partes (hasta 100 s cada una)
    'poll' => env('PUBLISH_POLL_QUEUE', 'poll'), // sondeos de lo que la red esta procesando
    'notifications' => env('NOTIFICATIONS_QUEUE', 'notifications'), // correos y avisos push
    'background' => env('BACKGROUND_QUEUE', 'background'), // tokens, webhooks, bandeja de comentarios y autolistas
    'metrics' => env('SOCIAL_ANALYTICS_QUEUE', 'metrics'),
    'reports' => env('REPORTS_QUEUE', 'reports'),
    'media' => env('MEDIA_IMPORT_QUEUE', 'media'), // importaciones, miniaturas y Canva
    'studio' => 'studio', // MP4/GIF y vistas previas; su unidad systemd fija el nombre
    'studio_render' => trim((string) env('STUDIO_RENDER_QUEUE')) ?: 'studio-render',
    'exports' => env('EXPORTS_QUEUE', 'exports'),
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'map' => $map,

    // Colas vigiladas (`App\Support\Queues`): todas las del mapa. QUEUE_NAMES las limita, p. ej. para omitir `studio` si no hay unidad.
    'names' => array_values(array_filter(array_map('trim', explode(',', (string) env('QUEUE_NAMES') ?: implode(',', $map))))),

    // Conexion de los trabajos del estudio que esperan turno en la tabla de trabajos; tiene que usar el driver `database`.
    'studio_connection' => env('STUDIO_QUEUE_CONNECTION', 'database'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            // Debe ser mayor que el --timeout del worker (120 s), que a su vez supera el $timeout de los jobs (110 s, tambien RunStudioAiJob de la IA del estudio).
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 180),
            'after_commit' => false,
        ],

        // Conexion propia de la cola `exports` (T-84): misma tabla `jobs`, pero con un `retry_after` mayor que el $timeout de su job (1 h). Asi
        // subirlo no retrasa el reintento de los jobs de publish/poll de la conexion `database` (que siguen con 180 s). Nunca baja de
        // EXPORTS_TIMEOUT + 60 s aunque EXPORTS_QUEUE_RETRY_AFTER se configure mal.
        'exports' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => 'exports',
            'retry_after' => max((int) env('EXPORTS_QUEUE_RETRY_AFTER', 3700), (int) env('EXPORTS_TIMEOUT', 3600) + 60),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            // Igual que database: margen para el worker de 120 s y los trabajos de hasta 110 s.
            'retry_after' => max(180, (int) env('REDIS_QUEUE_RETRY_AFTER', 180)),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
