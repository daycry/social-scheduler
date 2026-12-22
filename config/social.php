<?php

return [

    /*
    | Margen (horas) con que el job RefreshTokens renueva las credenciales antes de que caduquen.
    | Meta: token de usuario de ~60 dias -> 7 dias de margen. TikTok: access de 24 h.
    */
    'refresh_margin_hours' => [
        'meta' => (int) env('SOCIAL_REFRESH_MARGIN_META_HOURS', 168),
        'google' => (int) env('SOCIAL_REFRESH_MARGIN_GOOGLE_HOURS', 1),
        'tiktok' => (int) env('SOCIAL_REFRESH_MARGIN_TIKTOK_HOURS', 6),
        // El accessJwt de Bluesky dura horas; se renueva con margen de 1 h (RefreshTokens corre cada 30 min).
        'bluesky' => (int) env('SOCIAL_REFRESH_MARGIN_BLUESKY_HOURS', 1),
        // El token largo de Threads dura 60 dias y solo se renueva con >= 24 h de antiguedad: 7 dias de margen, como Meta.
        'threads' => (int) env('SOCIAL_REFRESH_MARGIN_THREADS_HOURS', 168),
        // LinkedIn: el token dura 60 dias (7 dias de margen). Pinterest: 30 dias el acceso y 60 el refresh (3 dias de margen).
        'linkedin' => (int) env('SOCIAL_REFRESH_MARGIN_LINKEDIN_HOURS', 168),
        'pinterest' => (int) env('SOCIAL_REFRESH_MARGIN_PINTEREST_HOURS', 72),
    ],

    /*
    | Fallos TRANSITORIOS (5xx, red, timeouts) seguidos tras los que una cuenta pasa a requiere_reconexion.
    | El job corre cada 30 min: 12 ~ 6 h de Graph/Google/TikTok caidos. Los permanentes (invalid_grant,
    | token revocado, acceso a datos o refresh token caducados) escalan al instante.
    */
    'max_transient_failures' => (int) env('SOCIAL_REFRESH_MAX_TRANSIENT_FAILURES', 12),

    /* Timeout HTTP de los conectores (segundos). */
    'http_timeout' => (int) env('SOCIAL_HTTP_TIMEOUT', 15),

    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),
        /* Intercambio de codigo/token: `post` (secretos en el cuerpo, por defecto) o `get` (en la query; ultimo recurso). */
        'oauth_method' => env('META_OAUTH_METHOD', 'post'),
        /* Tope de paginas que se siguen en `paging.next` (100 elementos por pagina). */
        'max_pages' => (int) env('META_MAX_PAGES', 10),
        'scopes' => array_values(array_unique(array_filter(array_merge([
            'business_management',
            'pages_show_list',
            'pages_read_engagement',
            'pages_manage_posts',
            'read_insights',
            'instagram_basic',
            'instagram_content_publish',
            'instagram_manage_insights',
            'instagram_manage_contents',
            // Inbox de Instagram y moderacion de la Pagina (P3): activados en los casos de uso de la app.
            'instagram_manage_comments',
            'pages_manage_engagement',
        ],
            /*
             * Permisos OPCIONALES (Fase P3): Meta rechaza TODO el login («Invalid Scopes») si se pide un permiso que no esta
             * activado en un caso de uso de la app. Por eso solo se piden si se declaran aqui, tras activarlos en
             * developers.facebook.com y antes de reconectar: `pages_read_user_content` (comentarios de Facebook en el Inbox)
             * y `ads_read` (Meta Ads). Sin ellos esas secciones muestran «no disponible» con la instruccion de activarlos.
             */
            array_map('trim', explode(',', (string) env('META_EXTRA_SCOPES', ''))),
        )))),
    ],

    /*
    | Cuadricula de Instagram (C-02): lo ya publicado se lee en vivo de `/{ig}/media` y NO se persiste (las URLs del CDN de Meta
    | caducan). `grid_cache_minutes`: cache por cuenta; `grid_error_cache_minutes`: cuanto se recuerda un error de Graph para no
    | repetir 1-3 llamadas de hasta `http_timeout` s en cada visita; `grid_published`: elementos publicados (3 columnas x 10 filas).
    */
    'instagram' => [
        'grid_cache_minutes' => (int) env('SOCIAL_IG_GRID_CACHE_MINUTES', 10),
        'grid_error_cache_minutes' => (int) env('SOCIAL_IG_GRID_ERROR_CACHE_MINUTES', 2),
        'grid_published' => (int) env('SOCIAL_IG_GRID_PUBLISHED', 30),
    ],

    'google' => [
        'scopes' => [
            // Data API: publicación, miniaturas, comentarios y lectura del canal.
            'https://www.googleapis.com/auth/youtube.force-ssl',
            // Analytics reports.query requiere también acceso de lectura a YouTube.
            'https://www.googleapis.com/auth/youtube.readonly',
            'https://www.googleapis.com/auth/yt-analytics.readonly',
        ],
    ],

    /*
    | Publicacion en YouTube (T-26, decision G1 = A). La cuota de la API es POR PROYECTO de Google (no por canal):
    | 10.000 unidades/dia y ~1.600 por subida (~6 subidas). Se cuenta localmente (cache) para no gastar llamadas
    | que la API rechazaria; al agotarse se aplica `PUBLISH_QUOTA_POLICY` (reprogramar o fallar). El dia de cuota
    | de YouTube acaba a medianoche de Pacifico.
    */
    'youtube' => [
        'retention_daily_units' => (int) env('YOUTUBE_RETENTION_DAILY_UNITS', 300),
        'daily_quota' => (int) env('YOUTUBE_DAILY_QUOTA', 10000),
        'upload_cost' => (int) env('YOUTUBE_UPLOAD_COST', 1600),
        /* Trozos de la subida reanudable: multiplo de 256 KiB (requisito de Google). 8 MiB. */
        'chunk_bytes' => (int) env('YOUTUBE_CHUNK_BYTES', 8 * 1024 * 1024),
        /* Segundos de subida por pasada del job (< timeout de 110 s); si no acaba, se continua en el sondeo. */
        'upload_budget_seconds' => (int) env('YOUTUBE_UPLOAD_BUDGET', 80),
        /* No se empieza otro PUT si queda menos de esto del presupuesto (un trozo de 8 MiB necesita unos segundos). */
        'upload_min_slice_seconds' => (int) env('YOUTUBE_UPLOAD_MIN_SLICE', 10),
        /* Marca DURA de la pasada (< `$timeout` 110 s del job): el timeout HTTP de cada llamada se acota a lo que queda. */
        'pass_seconds' => (int) env('YOUTUBE_PASS_SECONDS', 100),
        /* Tope de UN PUT de trozo (siempre acotado ademas por lo que quede hasta `pass_seconds`). */
        'upload_timeout' => (int) env('YOUTUBE_UPLOAD_TIMEOUT', 60),

        /*
        | Idempotencia (`findPublished`): paginas de la playlist de subidas que se recorren desde `since` (50 por pagina). Cada
        | pagina cuesta 1 ud de cuota (playlistItems.list) + 1 (videos.list): como mucho 2 x paginas = 6 uds por comprobacion.
        */
        'lookup_max_pages' => (int) env('YOUTUBE_LOOKUP_MAX_PAGES', 3),
    ],

    /*
    | Bluesky (D1: app password cifrada). `entryway`: resolucion de handles; el PDS de cada cuenta sale de su documento DID
    | (`plc_directory`). Topes de media: imagen 2 MB (lexicon vigente; bajar a 1.000.000 si un PDS antiguo lo exige) y video
    | unos 50 MB (decision del usuario 2026-10-27; el lexicon admite 300 MB, pero la subida es UNA peticion dentro de los 85 s
    | del paso). Un video mayor se rechaza al guardar.
    */
    'bluesky' => [
        /* Apagar Bluesky sin tocar codigo: la red desaparece de Conexiones, el compositor y los filtros. */
        'enabled' => (bool) env('BLUESKY_ENABLED', true),
        'entryway' => env('BLUESKY_ENTRYWAY', 'https://bsky.social'),
        'plc_directory' => env('BLUESKY_PLC_DIRECTORY', 'https://plc.directory'),
        'appview' => env('BLUESKY_APPVIEW', 'https://public.api.bsky.app'),
        'video_service' => env('BLUESKY_VIDEO_SERVICE', 'https://video.bsky.app'),
        /* Hosts FIJOS permitidos (entryway, PLC, AppView, video): un .env equivocado no puede apuntar el trafico a otro sitio (SSRF). */
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('BLUESKY_ALLOWED_HOSTS', 'bsky.social,plc.directory,public.api.bsky.app,api.bsky.app,video.bsky.app'))))),
        'default_langs' => array_values(array_filter(array_map('trim', explode(',', (string) env('BLUESKY_DEFAULT_LANGS', 'es'))))),
        'image_max_bytes' => (int) env('BLUESKY_IMAGE_MAX_BYTES', 2_000_000),
        'video_max_bytes' => (int) env('BLUESKY_VIDEO_MAX_BYTES', 52_428_800),
        /* Timeout (s) de la subida del video: UNA peticion dentro de los 85 s del paso (job de 110 s). */
        'upload_timeout' => (int) env('BLUESKY_UPLOAD_TIMEOUT', 80),
    ],

    /*
    | Mastodon (T-87): se conecta con la URL de la instancia y un token personal (scopes `write:statuses`, `write:media` y `read:accounts`); no caduca
    | ni se renueva. Los limites (caracteres, imagenes, peso, tipos y texto alternativo) son de CADA instancia: se leen de `GET /api/v2/instance` al
    | conectar y se refrescan al publicar si el dato tiene mas de `limits_ttl_hours`. Sin dato se aplican los `default_*` (prudentes, no son los de la
    | instancia). El estado de una imagen que Mastodon aun procesa (202) se sondea `media_poll_attempts` veces, `media_poll_delay_ms` entre cada una.
    */
    'mastodon' => [
        /* Apagar Mastodon sin tocar codigo: la red desaparece de Conexiones, el compositor y los filtros. */
        'enabled' => (bool) env('MASTODON_ENABLED', true),
        'limits_ttl_hours' => (int) env('MASTODON_LIMITS_TTL_HOURS', 24),
        'default_max_characters' => 500,
        'default_max_media' => 4,
        'default_image_bytes' => 8 * 1024 * 1024,
        'default_mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'media_poll_attempts' => (int) env('MASTODON_MEDIA_POLL_ATTEMPTS', 5),
        'media_poll_delay_ms' => (int) env('MASTODON_MEDIA_POLL_DELAY_MS', 1500),
        /* Tope (bytes) del cuerpo de cualquier respuesta de una instancia: una instancia hostil no puede agotar la memoria del worker. */
        'max_response_bytes' => (int) env('MASTODON_MAX_RESPONSE_BYTES', 1_048_576),
    ],

    /*
    | Telegram (T-87): el bot publica en UN canal (el bot debe ser administrador con permiso para publicar). La Bot API es siempre `https://api.telegram.org`
    | (no es configurable); el token del bot viaja en la ruta de cada peticion y nunca se registra.
    */
    'telegram' => [
        /* Apagar Telegram sin tocar codigo: la red desaparece de Conexiones, el compositor y los filtros. */
        'enabled' => (bool) env('TELEGRAM_ENABLED', true),
    ],

    /*
    | Aviso de caducidad de conexiones (T-23): dias de antelacion (coma-separados, de mayor a menor) con que se avisa una sola vez por umbral
    | de que hay que reconectar una cuenta cuya caducidad el sistema no puede renovar (acceso a datos de Meta de 90 dias, token de LinkedIn
    | sin refresh_token). El umbral mayor es tambien la ventana del «Reconecta antes de» de Conexiones. Hora de la pasada diaria en `expiry_notice_at`.
    */
    'expiry_notice_days' => array_values(array_filter(array_map('intval', explode(',', (string) env('SOCIAL_EXPIRY_NOTICE_DAYS', '7,1'))))),
    'expiry_notice_at' => env('SOCIAL_EXPIRY_NOTICE_AT', '09:00'),
    'expiry_notice_interval_hours' => 24, // la pasada es diaria; ver `ConnectionExpiry::intervalSeconds()`

    /*
    | Threads (C-02, T1: conector propio). Hosts verificados en la documentacion de Meta el 2026-10-27 y configurables por si vuelven a
    | cambiar (la doc admite tambien graph.threads.net). Valores de T-54 en docs/referencia/decisiones-por-red.md. El plazo de procesado es el de `config/publishing.php` (`poll_max_minutes`).
    */
    /*
    | LinkedIn (T-18). Versionado mensual de la API REST (`LinkedIn-Version: AAAAMM`, hay que subirlo cuando LinkedIn retire la vigente).
    | `scopes` del perfil personal: openid/profile (nombre) y w_member_social (publicar). Las paginas piden ademas los de Community
    | Management (`page_scopes`), que LinkedIn aprueba aparte: sin ellos solo se conecta el perfil personal.
    */
    'linkedin' => [
        'enabled' => (bool) env('LINKEDIN_ENABLED', true),
        'auth_host' => env('LINKEDIN_AUTH_HOST', 'https://www.linkedin.com'),
        'api_host' => env('LINKEDIN_API_HOST', 'https://api.linkedin.com'),
        'api_version' => env('LINKEDIN_API_VERSION', '202610'),
        'scopes' => ['openid', 'profile', 'w_member_social'],
        'page_scopes' => ['w_organization_social', 'r_organization_social', 'rw_organization_admin'],
        // Community Management API (paginas): LinkedIn la aprueba aparte. Sin ella (por defecto) solo se pide el perfil y no se listan paginas.
        'community_management' => (bool) env('LINKEDIN_COMMUNITY_MANAGEMENT', false),
        // `r_member_social` (leer publicaciones/comentarios del perfil): LinkedIn solo lo da a apps aprobadas. Sin el no hay busqueda de
        // idempotencia ni primer comentario en perfiles personales.
        'member_read' => (bool) env('LINKEDIN_R_MEMBER_SOCIAL', false),
        'text_max' => 3000,
        /* Tope (s) de UNA parte de video (LinkedIn las fija en 4 MB; se respeta firstByte/lastByte de la respuesta). */
        'upload_timeout' => (int) env('LINKEDIN_UPLOAD_TIMEOUT', 60),
        /* Presupuesto BLANDO (s) de subida por pasada y marca DURA (< `$timeout` 110 s del job): ver UploadPassBudget. */
        'upload_budget_seconds' => (int) env('LINKEDIN_UPLOAD_BUDGET', 80),
        'upload_min_slice_seconds' => (int) env('LINKEDIN_UPLOAD_MIN_SLICE', 10),
        'pass_seconds' => (int) env('LINKEDIN_PASS_SECONDS', 100),
    ],

    /*
    | Pinterest (T-18): API v5. Los pines exigen un tablero (`board_id`). El token de acceso dura 30 dias y el de refresco 60.
    */
    'pinterest' => [
        'enabled' => (bool) env('PINTEREST_ENABLED', true),
        'auth_host' => env('PINTEREST_AUTH_HOST', 'https://www.pinterest.com'),
        'api_host' => env('PINTEREST_API_HOST', 'https://api.pinterest.com'),
        'scopes' => ['boards:read', 'boards:write', 'pins:read', 'pins:write', 'user_accounts:read'],
        'title_max' => 100,
        'description_max' => 800,
        'link_max' => 2048,
        /* Segundos de UNA subida de video en streaming: dentro de los 110 s del job (el tope de `media_specs.pinterest_video` esta calculado para ello). */
        'upload_timeout' => (int) env('PINTEREST_UPLOAD_TIMEOUT', 100),
        /* Minimo (s) de subida para intentarla: con menos presupuesto en el paso se reprograma sin registrar un media nuevo. */
        'upload_min_seconds' => 15,
        /* Vigencia (min) de la URL prefirmada guardada para reutilizarla en un reintento: pasada, se registra otro media. */
        'upload_url_ttl_minutes' => (int) env('PINTEREST_UPLOAD_URL_TTL', 20),
    ],

    'threads' => [
        /* Apagar Threads sin tocar codigo: la red desaparece de Conexiones, el compositor, los filtros, el MCP y la reprogramacion. */
        'enabled' => (bool) env('THREADS_ENABLED', true),
        'auth_host' => env('THREADS_AUTH_HOST', 'https://threads.com'),
        'graph_host' => env('THREADS_GRAPH_HOST', 'https://graph.threads.com'),
        /* Version de la API en las rutas (`/v1.0/...`); el canje de tokens va sin version. */
        'api_version' => env('THREADS_API_VERSION', 'v1.0'),
        'scopes' => ['threads_basic', 'threads_content_publish', 'threads_manage_insights', 'threads_read_replies', 'threads_manage_replies'],
        /* El token de las llamadas a la API va como documenta Meta (cuerpo en los POST, query en los GET). `true` lo manda en `Authorization: Bearer`
           (no documentado para Threads: probarlo en el smoke, T-64, y activarlo si funciona para sacar el token de la URL). */
        'token_in_header' => (bool) env('THREADS_TOKEN_HEADER', false),
        /* Cuota de publicacion por 24 h si la API no devuelve `config.quota_total` (se lee en `threads_publishing_limit`). */
        'publish_quota' => (int) env('THREADS_PUBLISH_QUOTA', 250),
    ],

    'tiktok' => [
        // video.publish solo es util tras la auditoria de TikTok (decision G1: borrador por defecto).
        'scopes' => ['user.info.basic', 'video.upload', 'video.publish'],

        /*
        | Scopes ADICIONALES que se piden al conectar (coma-separados), p. ej. `user.info.stats,video.list` para la analitica
        | (decision G1). Solo ponerlos cuando TikTok los haya aprobado en la auditoria de la app, o el consentimiento falla;
        | las cuentas ya conectadas hay que RECONECTARLAS para que el token los incluya. Se ignora lo que no sea un scope valido.
        */
        'extra_scopes' => array_values(array_filter(array_map('trim', explode(',', (string) env('TIKTOK_EXTRA_SCOPES', ''))), fn ($s) => preg_match('/^[a-z][a-z0-9_.]*$/D', $s) === 1)),

        /*
        | Dominio VERIFICADO en TikTok (URL prefix) que sirve la media por PULL_FROM_URL. Solo con esto se ofrece el tipo
        | foto/carrusel (T-27): la subida de archivos (FILE_UPLOAD) solo existe para video. Vacio = foto desactivada.
        */
        'verified_domain' => env('TIKTOK_VERIFIED_DOMAIN'),

        /* Sufijos de host permitidos para la `upload_url` que devuelve TikTok (evita subir a un host arbitrario). */
        'upload_hosts' => ['tiktokapis.com', 'tiktokcdn.com', 'tiktokcdn-us.com', 'tiktokv.com'],

        /* Tamano de trozo de FILE_UPLOAD cuando el video supera `single_chunk_max_bytes` (el ultimo absorbe el resto). */
        'chunk_bytes' => (int) env('TIKTOK_CHUNK_BYTES', 10 * 1024 * 1024),
        'single_chunk_max_bytes' => 64 * 1024 * 1024,
        'upload_timeout' => (int) env('TIKTOK_UPLOAD_TIMEOUT', 100),

        /* Presupuesto BLANDO (s) de subida por pasada y marca DURA (< `$timeout` 110 s del job): ver TikTokPublisher. */
        'upload_budget_seconds' => (int) env('TIKTOK_UPLOAD_BUDGET', 80),
        'upload_min_slice_seconds' => (int) env('TIKTOK_UPLOAD_MIN_SLICE', 15),
        'pass_seconds' => (int) env('TIKTOK_PASS_SECONDS', 100),

        /*
        | La `upload_url` de FILE_UPLOAD vale 1 hora desde que se emite (doc. de TikTok): pasados estos minutos (con margen) se
        | reinicia la subida con un `init` nuevo, hasta `upload_restarts` veces; luego falla pidiendo reprogramar.
        | `upload_max_minutes` acota la fase de subida de TikTok (sustituye a `publishing.upload_max_minutes`): sesion inicial
        | + reinicio; las esperas de reconexion reinician el reloj.
        */
        'upload_url_ttl_minutes' => (int) env('TIKTOK_UPLOAD_URL_TTL', 55),
        'upload_restarts' => (int) env('TIKTOK_UPLOAD_RESTARTS', 1),
        'upload_max_minutes' => (int) env('TIKTOK_UPLOAD_MAX_MINUTES', 120),

        /* Borrador en `PROCESSING_UPLOAD` tras la subida completa: pasados estos minutos se da por publicado con nota. */
        'inbox_grace_minutes' => (int) env('TIKTOK_INBOX_GRACE_MINUTES', 10),
    ],

    /*
    | Analitica (fase 7, T-31..T-37). Cola `metrics`; los jobs tienen $timeout < 120 (timeout del worker).
    */
    /*
    | Exportacion CSV de publicaciones (C-03c): tope de filas por descarga. Por encima se recorta y se avisa (cabecera y aviso en la lista).
    */
    'export' => [
        'max_rows' => (int) env('SOCIAL_EXPORT_MAX_ROWS', 5000),
    ],

    /*
    | Feed .ics del calendario (T-90): tope de publicaciones por feed. Si se supera, se priorizan las proximas y el pasado reciente usa el cupo que quede.
    */
    'calendar_feed' => [
        'max_posts' => (int) env('SOCIAL_CALENDAR_FEED_MAX_POSTS', 1000),
    ],

    'analytics' => [
        /* Minutos que se cachea «Todas las marcas» por usuario y periodo (0 = sin cache). */
        'all_brands_cache_minutes' => (int) env('SOCIAL_ALL_BRANDS_CACHE_MINUTES', 5),
        /* Al conectar una cuenta se encola el historico inicial (T-36). */
        'backfill_on_connect' => (bool) env('SOCIAL_BACKFILL_ON_CONNECT', true),
        /*
        | Hora UTC del job diario. Meta y YouTube Analytics definen el dia en el huso del Pacifico (America/Los_Angeles),
        | que cierra a las 07:00/08:00 UTC: a las 12:00 UTC el dia anterior del Pacifico ya esta cerrado y Meta ha
        | publicado sus valores. (A las 03:30 UTC aun no habia terminado ese dia.) Lo que tarde mas (YouTube: 1-3 dias)
        | lo recogen los reintentos de `settle_days`.
        */
        'daily_at' => env('SOCIAL_ANALYTICS_DAILY_AT', '12:00'),
        /* Zona en la que cada red define el "dia" de sus metricas; el ultimo dia cerrado se calcula en ella. */
        'timezones' => [
            'instagram' => 'America/Los_Angeles',
            'facebook' => 'America/Los_Angeles',
            'youtube' => 'America/Los_Angeles',
            'tiktok' => 'UTC',
            'bluesky' => 'UTC',
            // Los valores de la serie diaria de Threads acaban a las 08:00 UTC (medianoche del Pacifico) ⚠️ a confirmar en el smoke.
            'threads' => 'America/Los_Angeles',
            // Sin lector de metricas todavia (T-18): la zona es la de referencia.
            'linkedin' => 'UTC',
            'pinterest' => 'UTC',
            // Mastodon y Telegram solo publican (T-87): sin lector de metricas, la zona es la de referencia.
            'mastodon' => 'UTC',
            'telegram' => 'UTC',
        ],
        /*
        | Dias anteriores al ultimo cerrado que se reintentan mientras su snapshot no este completo (faltan flujos
        | diarios esperados de la red: latencia de YouTube, caidas, limites de uso). Pasada la ventana el snapshot se
        | da por asentado aunque le falten metricas (la API no las ofrece) y no se vuelve a pedir.
        */
        'settle_days' => (int) env('SOCIAL_ANALYTICS_SETTLE_DAYS', 3),
        /* Publicaciones recientes cuyo snapshot se toma en el job diario. */
        'recent_post_days' => (int) env('SOCIAL_ANALYTICS_RECENT_POST_DAYS', 30),
        'max_posts_per_account' => (int) env('SOCIAL_ANALYTICS_MAX_POSTS', 50),
        /* Presupuesto (s) de una pasada de lectura de publicaciones (< $timeout 90 s del job); si no acaba, se encadena otra. */
        'posts_budget_seconds' => (int) env('SOCIAL_ANALYTICS_POSTS_BUDGET', 60),
        /* Publicaciones que lista el dashboard por red (las de mas interacciones); los KPIs cubren TODAS las del periodo. */
        'dashboard_posts' => (int) env('SOCIAL_ANALYTICS_DASHBOARD_POSTS', 50),
        /* Refresco frecuente de publicaciones nuevas: cada `refresh_hours` durante `refresh_window_hours`. */
        'refresh_hours' => (int) env('SOCIAL_ANALYTICS_REFRESH_HOURS', 6),
        'refresh_window_hours' => (int) env('SOCIAL_ANALYTICS_REFRESH_WINDOW', 72),
        /*
        | Dias de historico que se piden al conectar. Decision (T-36): Instagram 30 (limite de 30 dias por consulta de la
        | API de insights de usuario, y sus metricas total_value exigen una llamada por dia); Facebook 90 (se lee por
        | rangos de <= 30 dias, 3 llamadas por rango); YouTube 365 (un solo informe `dimensions=day` por tramo de 90
        | dias); TikTok ninguno (la Display API no da serie historica). Tope duro: Period::MAX_DAYS.
        */
        'backfill_days' => [
            'instagram' => (int) env('SOCIAL_BACKFILL_DAYS_INSTAGRAM', 30),
            'facebook' => (int) env('SOCIAL_BACKFILL_DAYS_FACEBOOK', 90),
            'youtube' => (int) env('SOCIAL_BACKFILL_DAYS_YOUTUBE', 365),
            'tiktok' => 0,
            // Bluesky no ofrece historico de cuenta: solo el stock de hoy.
            'bluesky' => 0,
            // La serie de cuenta de Threads admite rango (desde 2024-04-13); se pide por tramos.
            'threads' => (int) env('SOCIAL_BACKFILL_DAYS_THREADS', 30),
            'linkedin' => 0,
            // Pinterest (T-21): `user_account/analytics` admite rango (<= 90 dias atras y de rango); se piden 30 y por tramos de 30.
            'pinterest' => (int) env('SOCIAL_BACKFILL_DAYS_PINTEREST', 30),
            'mastodon' => 0,
            'telegram' => 0,
        ],
        /* Presupuesto (s) de una pasada de backfill; si no acaba, el job se reencola y continua. */
        'backfill_budget_seconds' => (int) env('SOCIAL_BACKFILL_BUDGET', 80),
    ],

    /*
    | Mejores horas (PA-05): ventana de analisis y minimo de publicaciones con metricas para mostrar el mapa.
    */
    'best_times' => [
        'days' => (int) env('SOCIAL_BEST_TIMES_DAYS', 90),
        'min_posts' => (int) env('SOCIAL_BEST_TIMES_MIN_POSTS', 10),
        /* Cache corta (min) del mapa de calor por usuario/marca/red; 0 = sin cache. */
        'cache_minutes' => (int) env('SOCIAL_BEST_TIMES_CACHE_MINUTES', 10),
    ],

    /*
    | Sugerencias de hashtags (C-04a, D5: SIN IA). Salen del historico propio de la marca: hashtags de lo publicado, cruzados con la
    | ultima lectura de metricas de cada destino. Solo se ofrecen los usados al menos `min_uses` veces; `limit` sugerencias;
    | `days` de ventana y cache corta (minutos).
    */
    'hashtags' => [
        'min_uses' => (int) env('SOCIAL_HASHTAGS_MIN_USES', 2),
        'limit' => (int) env('SOCIAL_HASHTAGS_LIMIT', 15),
        'days' => (int) env('SOCIAL_HASHTAGS_DAYS', 365),
        'cache_minutes' => (int) env('SOCIAL_HASHTAGS_CACHE_MINUTES', 60),
    ],

    /*
    | Buscador de GIFs de Giphy (C-04b, D4). La clave esta en `services.giphy.api_key`; el servidor hace de proxy (la clave no sale) con cache
    | corta, un tope de llamadas reales por hora y un throttle por usuario. Se importa el MP4 por el camino de `ImportRemoteMedia`.
    */
    'giphy' => [
        'rating' => env('SOCIAL_GIPHY_RATING', 'pg-13'),
        'limit' => (int) env('SOCIAL_GIPHY_LIMIT', 24),
        'cache_minutes' => (int) env('SOCIAL_GIPHY_CACHE_MINUTES', 10),
        /* Llamadas reales por hora a Giphy (la clave beta da 100; el margen deja sitio a otras llamadas). Una respuesta cacheada no cuenta. */
        'hourly_limit' => (int) env('SOCIAL_GIPHY_HOURLY_LIMIT', 90),
        /* Llamadas reales por usuario y hora: uno solo no agota el tope global de todos (CWE-770). */
        'per_user_hourly_limit' => (int) env('SOCIAL_GIPHY_PER_USER_HOURLY_LIMIT', 30),
        /* Busquedas por usuario y minuto (limitador con nombre `giphy`, en AppServiceProvider). */
        'per_user_per_minute' => (int) env('SOCIAL_GIPHY_PER_USER_PER_MINUTE', 20),
        /* Hosts desde los que se descarga el MP4 elegido (lista cerrada, https y 443). Cualquier otro se rechaza ANTES de pedir nada. */
        'media_host_pattern' => '/^(?:media\d{0,2}|i)\.giphy\.com$/',
    ],

    /*
    | Competidores de Instagram (PA-08, Business Discovery). Hora UTC del snapshot diario (tras el de cuentas) y tope por marca.
    */
    'competitors' => [
        'daily_at' => env('SOCIAL_COMPETITORS_DAILY_AT', '13:00'),
        /* Actualizaciones manuales de publicaciones: 1 cada N minutos por competidor y un tope por hora y usuario (< 200/h de Graph). */
        'refresh_cooldown_minutes' => 10,
        'refresh_per_hour' => (int) env('SOCIAL_COMPETITORS_REFRESH_PER_HOUR', 60),
        'posts_limit' => (int) env('SOCIAL_COMPETITORS_POSTS_LIMIT', 25),
        'posts_at' => env('SOCIAL_COMPETITORS_POSTS_AT', '13:30'),
        'max_per_brand' => (int) env('SOCIAL_COMPETITORS_MAX', 10),
        /* YouTube (T-25): unidades de cuota/dia que pueden gastar los competidores (channels/playlistItems/videos.list = 1 ud cada una),
           aparte del cupo global de `YouTubeQuota`, para no dejar sin cupo las subidas (~1.600 ud). */
        'youtube_daily_units' => (int) env('SOCIAL_COMPETITORS_YOUTUBE_UNITS', 300),
        /* Tope POR USUARIO dentro del global: un usuario no agota el cupo de los demas (~3 ud por competidor y dia: ~20 competidores). */
        'youtube_user_daily_units' => (int) env('SOCIAL_COMPETITORS_YOUTUBE_USER_UNITS', 60),
    ],

    /*
    | Series recurrentes (T-32). `recovery_days`: margen (1-7 dias) dentro del cual «Recuperar fechas perdidas» rehace una fecha que no se
    | pudo generar mientras la serie fallaba; mas antiguas no se reconstruyen. `manual_reminder_minutes`: antelacion del recordatorio de
    | un destino de publicacion manual (en la app y, con `notify_by_mail`, por correo).
    */
    'series' => [
        'recovery_days' => max(1, min(7, (int) env('SOCIAL_SERIES_RECOVERY_DAYS', 2))),
        'manual_reminder_minutes' => max(5, (int) env('SOCIAL_MANUAL_REMINDER_MINUTES', 60)),
    ],

    /*
    | Autolistas (PA-09): el job diario genera las publicaciones programadas de los proximos `horizon_days` dias.
    */
    'autolists' => [
        'daily_at' => env('SOCIAL_AUTOLISTS_DAILY_AT', '02:00'),
        'horizon_days' => (int) env('SOCIAL_AUTOLISTS_HORIZON_DAYS', 7),
    ],

    /*
    | Reciclado inteligente (T-92): propone los posts publicados con mejor engagement. `min_views` = visualizaciones minimas del ultimo snapshot
    | de un destino; `min_age_days` = dias desde la publicacion para que sus metricas hayan madurado; `min_interval_days` = dias minimos entre dos
    | usos del MISMO contenido (publicacion, reciclado o descarte); `window_days` = antiguedad maxima de lo que se mira; `limit` = propuestas mostradas; `max_targets` = tope de destinos analizados por peticion (los mas recientes primero).
    */
    'recycle' => [
        'min_views' => max(1, (int) env('SOCIAL_RECYCLE_MIN_VIEWS', 100)),
        'min_age_days' => max(0, (int) env('SOCIAL_RECYCLE_MIN_AGE_DAYS', 14)),
        'min_interval_days' => max(1, (int) env('SOCIAL_RECYCLE_MIN_INTERVAL_DAYS', 60)),
        'window_days' => max(1, (int) env('SOCIAL_RECYCLE_WINDOW_DAYS', 365)),
        'limit' => max(1, (int) env('SOCIAL_RECYCLE_LIMIT', 20)),
        'max_targets' => max(1, (int) env('SOCIAL_RECYCLE_MAX_TARGETS', 2000)),
    ],

    /*
    | Origen RSS/Atom de las autolistas (T-88). El feed lo escribe el usuario: `max_bytes` es el tope del cuerpo (se corta la descarga al pasarlo),
    | `timeout` / `connect_timeout` (s) el limite de la peticion y `max_entries` cuantas entradas (las mas recientes) se leen por sondeo y
    | `initial_entries` cuantas de ellas entran en la cola en el primer sondeo (las demas se dan por vistas, sin generar elementos).
    */
    'rss' => [
        'max_bytes' => max(1024, (int) env('SOCIAL_RSS_MAX_BYTES', 1_048_576)),
        'timeout' => max(1, (int) env('SOCIAL_RSS_TIMEOUT', 10)),
        'connect_timeout' => max(1, (int) env('SOCIAL_RSS_CONNECT_TIMEOUT', 5)),
        'max_entries' => max(1, (int) env('SOCIAL_RSS_MAX_ENTRIES', 20)),
        'initial_entries' => max(0, (int) env('SOCIAL_RSS_INITIAL_ENTRIES', 3)),
    ],

    /*
    | Buzon de comentarios de Instagram/Facebook (PA-10): sincronizacion periodica en la cola `poll`. Solo publicaciones
    | propias publicadas en los ultimos `post_days` dias (y como mucho `max_posts` por cuenta) para acotar las llamadas.
    */
    /* SmartLinks: contacto al que enviar denuncias de una pagina publica (por defecto, el remitente del correo). */
    'smartlinks' => [
        /* Tope de suscriptores por formulario de email (el formulario es publico: acota el abuso). */
        'max_subscribers' => (int) env('SMARTLINKS_MAX_SUBSCRIBERS', 5000),
        'report_email' => env('SMARTLINKS_REPORT_EMAIL'),
    ],

    'inbox' => [
        'post_days' => (int) env('SOCIAL_INBOX_POST_DAYS', 30),
        'max_posts' => (int) env('SOCIAL_INBOX_MAX_POSTS', 25),
        'comments_per_post' => (int) env('SOCIAL_INBOX_COMMENTS_PER_POST', 50),
        /* Paginas de Graph que se siguen por publicacion (comentarios) y por hilo (respuestas). */
        'max_pages' => (int) env('SOCIAL_INBOX_MAX_PAGES', 5),
        'max_reply_pages' => (int) env('SOCIAL_INBOX_MAX_REPLY_PAGES', 3),
        /* Presupuesto (s) por pasada del job de sincronizacion; < $timeout (90 s). Al agotarlo continua en otra pasada. */
        'budget_seconds' => (float) env('SOCIAL_INBOX_BUDGET_SECONDS', 60),
        'sync_minutes' => (int) env('SOCIAL_INBOX_SYNC_MINUTES', 15),
        'reply_max_chars' => 2200,
        /* YouTube: unidades de cupo al dia (dia del Pacifico) que puede gastar el inbox; el resto queda para subir. Videos y frecuencia acotados. */
        'youtube_daily_units' => (int) env('SOCIAL_INBOX_YOUTUBE_UNITS', 2000),
        'youtube_max_posts' => (int) env('SOCIAL_INBOX_YOUTUBE_MAX_POSTS', 10),
        'youtube_sync_minutes' => (int) env('SOCIAL_INBOX_YOUTUBE_SYNC_MINUTES', 60),
        /* Profundidad de respuestas que se lee de un hilo de Bluesky. */
        'bluesky_depth' => (int) env('SOCIAL_INBOX_BLUESKY_DEPTH', 6),
        /* Tope de acciones en lote (marcar leido / cerrar) por peticion. */
        'batch_max' => 100,
        'labels_max' => 10,
        'saved_replies_max' => 30,
    ],

    /*
    | Primer comentario: busqueda ACOTADA del comentario propio (idempotencia). Pocas paginas, comentarios de nivel superior y un
    | presupuesto (s) por debajo del timeout del job (110 s). Si se agota sin llegar al final, el job no crea otro a ciegas.
    */
    'first_comment' => [
        'find_pages' => (int) env('SOCIAL_FIRST_COMMENT_FIND_PAGES', 3),
        'find_per_page' => (int) env('SOCIAL_FIRST_COMMENT_FIND_PER_PAGE', 100),
        'find_budget_seconds' => (float) env('SOCIAL_FIRST_COMMENT_FIND_BUDGET', 80),
    ],

    /* Meta Ads solo lectura (PA-11): cache corta de las respuestas de Graph (minutos) y topes de listado. */
    'ads' => [
        'cache_minutes' => (int) env('SOCIAL_ADS_CACHE_MINUTES', 10),
        'max_accounts' => 25,
        'max_campaigns' => 50,
    ],

    /*
    | Asistente IA opcional (T-14). Desactivado por defecto: solo se ofrece con AI_ASSISTANT_ENABLED=true Y ANTHROPIC_API_KEY.
    | Usa un único modelo de Anthropic mediante Http con respuestas JSON con esquema. Los datos de entrada se redactan
    | antes del envío. Las mejores horas del plan se consultan en el servidor. El resumen semanal usa las cifras agregadas de siempre.
    */
    'ai' => [
        'enabled' => (bool) env('AI_ASSISTANT_ENABLED', false),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('AI_ASSISTANT_MODEL', 'claude-sonnet-5-6'),
        /* Los presupuestos de salida visible se suman al margen de razonamiento en cada petición. */
        'max_tokens' => (int) env('AI_ASSISTANT_MAX_TOKENS', 1500),
        'thinking_tokens' => (int) env('AI_ASSISTANT_THINKING_TOKENS', 2000),
        /* Dejar vacío para modelos que no admitan effort. */
        'effort' => env('AI_ASSISTANT_EFFORT', 'low'),
        /* Nginx corta la petición web a los 60 segundos (fastcgi_read_timeout). */
        'timeout' => min(55, (int) env('AI_ASSISTANT_TIMEOUT', 50)),
        /* «Adaptar a cada red» (T-82): tope de tokens de salida de una adaptacion (se dimensiona por la entrada y las redes, sin pasar de esto). */
        'adapt_max_tokens' => (int) env('AI_ASSISTANT_ADAPT_MAX_TOKENS', 8000),
        /* Limite por usuario: peticiones al dia. */
        'daily_limit' => (int) env('AI_ASSISTANT_DAILY_LIMIT', 20),
        /* Cuota UTC compartida por usuario: una unidad por petición de texto o variante de imagen. */
        'shared_daily_limit' => (int) env('AI_SHARED_DAILY_LIMIT', env('AI_ASSISTANT_DAILY_LIMIT', 20)),
        /* Tope diario GLOBAL (todos los usuarios) de sugerencias; 0 = sin tope. Protege el gasto de la clave compartida. */
        'global_daily_limit' => (int) env('AI_ASSISTANT_GLOBAL_DAILY_LIMIT', 200),
        /* «Escribe cuando» (C-04c): la fecha propuesta no puede quedar a mas de estos dias. */
        'schedule_max_days' => (int) env('AI_ASSISTANT_SCHEDULE_MAX_DAYS', 365),
        /* Plan de contenido (T-93): maximo de publicaciones de un plan (propuesta y confirmacion); nunca pasa de 20 (el limite de tokens de salida reduciria el texto de cada una). */
        'plan_max_items' => (int) env('AI_ASSISTANT_PLAN_MAX_ITEMS', 10),
    ],
];
