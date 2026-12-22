<?php

namespace App\Services\Export;

/**
 * Inventario de la exportación completa (T-84): qué tablas del usuario van en el ZIP, con qué columnas y qué se deja fuera a propósito.
 * Se parte de los modelos con `BelongsToUser`/`ownedBy()` (filas con `user_id`) más las tablas hijas que cuelgan de ellas (sin `user_id`).
 *
 * Cada entidad: `table`; `only` (lista blanca de columnas, en lo sensible) o `except` (lista negra); `json` (columnas que se guardan
 * como JSON y se escriben como estructura legible); `where` (filtro extra); `by` (columna del propietario, `user_id` por defecto);
 * `via` ([columna, tabla padre]) para tablas hijas; `order` (columnas) para las que no tienen `id`. Además `SECRET_COLUMN` descarta SIEMPRE por nombre cualquier columna con pinta de
 * credencial, aunque una lista se olvide de ella.
 */
final class ExportInventory
{
    /** Cualquier columna que case se omite de todas las entidades. */
    public const SECRET_COLUMN = '/token|secret|password|passkey|credential|signature|endpoint|api_key|remember/i';

    /** References stored without a database constraint, including identifiers in JSON fields. */
    public const REFERENCES = [
        'posts' => ['series_id' => 'post_series', 'recycle_family_id' => 'posts'],
        'reports' => ['schedule_id' => 'report_schedules'],
        'smart_link_blocks' => ['media_id' => 'media_assets'],
        'calendar_views' => ['filters.brand_id' => 'brands'],
        'autolists' => ['last_item_id' => 'autolist_items', 'targets.*.account_id' => 'social_accounts'],
        'autolist_items' => ['media.*' => 'media_assets'],
        'post_templates' => ['targets.*.account_id' => 'social_accounts'],
        'post_series' => [
            'payload.media.*' => 'media_assets', 'payload.targets.*.account_id' => 'social_accounts',
            'payload.targets.*.media.*.id' => 'media_assets', 'payload.targets.*.media.*.cover_id' => 'media_assets',
        ],
    ];

    /** @var array<string, array{table: string, only?: list<string>, except?: list<string>, json?: list<string>, where?: array<string, mixed>, by?: string, via?: array{0: string, 1: string}, order?: list<string>}> */
    public const ENTITIES = [
        'usuario' => [
            'table' => 'users', 'by' => 'id',
            'only' => ['id', 'name', 'email', 'notify_by_mail', 'notify_weekly_digest', 'weekly_digest_ai', 'notify_manual_reminder', 'notification_channels', 'single_key_shortcuts', 'onboarding_step', 'hide_marketing_dates', 'created_at'],
            'json' => ['notification_channels'],
        ],
        'marcas' => ['table' => 'brands'],
        'cuentas-conectadas' => ['table' => 'social_accounts', 'only' => ['id', 'brand_id', 'network', 'external_id', 'name', 'username', 'status', 'scopes', 'connected_at', 'created_at'], 'json' => ['scopes']],
        'publicaciones' => ['table' => 'posts', 'except' => ['approval_comment']],
        'destinos-de-publicacion' => ['table' => 'post_targets', 'json' => ['options']],
        'medios-de-publicacion' => ['table' => 'post_media', 'via' => ['post_id', 'posts']],
        'medios-de-destino' => ['table' => 'post_target_media', 'via' => ['post_target_id', 'post_targets']],
        'series' => ['table' => 'post_series', 'json' => ['weekdays', 'payload']],
        'medios-de-serie' => ['table' => 'post_series_media', 'via' => ['post_series_id', 'post_series']],
        'plantillas-de-publicacion' => ['table' => 'post_templates', 'json' => ['targets']],
        'medios-de-plantilla' => ['table' => 'post_template_media', 'via' => ['post_template_id', 'post_templates']],
        'campanas' => ['table' => 'campaigns'],
        'autolistas' => ['table' => 'autolists', 'json' => ['targets', 'slots', 'cursor']],
        'elementos-de-autolista' => ['table' => 'autolist_items', 'json' => ['media']],
        'medios-de-autolista' => ['table' => 'autolist_item_media', 'via' => ['autolist_item_id', 'autolist_items']],
        'huecos-de-autolista' => ['table' => 'autolist_slots'],
        'objetivos' => ['table' => 'goals'],
        'textos-guardados' => ['table' => 'saved_texts'],
        'vistas-de-calendario' => ['table' => 'calendar_views', 'json' => ['filters']],
        'ajustes-del-compositor' => ['table' => 'composer_presets', 'json' => ['options']],
        'competidores' => ['table' => 'competitors'],
        'respuestas-guardadas-del-buzon' => ['table' => 'inbox_saved_replies'],
        'comentarios-propios-del-buzon' => ['table' => 'inbox_comments', 'where' => ['is_own' => 1]],
        'notas-del-buzon' => ['table' => 'inbox_comment_notes'],
        'etiquetas-del-buzon' => ['table' => 'inbox_comment_labels'],
        'informes' => ['table' => 'reports', 'except' => ['path', 'source_account_ids', 'highlight_target_uuids', 'competitor_network', 'audience'], 'json' => ['blocks']],
        'plantillas-de-informe' => ['table' => 'report_templates', 'json' => ['blocks']],
        'programaciones-de-informe' => ['table' => 'report_schedules', 'json' => ['recipients']],
        'biblioteca-de-media' => ['table' => 'media_assets', 'except' => ['disk', 'path', 'upload_id', 'source_ref', 'import_state', 'origin']],
        'disenos' => ['table' => 'studio_designs', 'except' => ['document', 'thumbnail_path', 'approval_comment', 'copied_by_id']],
        'carpetas-de-disenos' => ['table' => 'studio_design_folders'],
        'exportaciones-del-estudio' => ['table' => 'studio_design_exports', 'except' => ['disk', 'path', 'render_state'], 'json' => ['pages', 'media_ids', 'options']],
        'lotes-de-disenos' => ['table' => 'studio_bulk_runs', 'except' => ['request_key', 'request_hash', 'document', 'kit_reference'], 'json' => ['columns', 'mapping', 'publication', 'export']],
        'filas-de-lotes' => ['table' => 'studio_bulk_items', 'via' => ['run_id', 'studio_bulk_runs'], 'json' => ['values']],
        'kits-de-marca' => ['table' => 'studio_brand_kits', 'json' => ['palette', 'fonts', 'logos', 'guidelines', 'voice', 'font_ids', 'watermark']],
        'tipografias-de-kits' => ['table' => 'studio_brand_kit_fonts', 'via' => ['kit_id', 'studio_brand_kits'], 'order' => ['kit_id', 'font_id']],
        'tablas-de-datos' => ['table' => 'studio_datasets'],
        'tipografias' => ['table' => 'studio_fonts', 'except' => ['disk', 'path', 'source_sha256']],
        'carpetas-de-recursos' => ['table' => 'resource_folders'],
        'recursos-del-estudio' => ['table' => 'studio_assets'],
        'sitios' => ['table' => 'sites', 'json' => ['draft', 'published']],
        'smart-links' => ['table' => 'smart_links'],
        'bloques-de-smart-link' => ['table' => 'smart_link_blocks', 'via' => ['smart_link_id', 'smart_links'], 'json' => ['data']],
        'visitas-de-smart-links' => ['table' => 'smart_link_views', 'via' => ['smart_link_id', 'smart_links']],
        'clics-de-smart-links' => ['table' => 'smart_link_clicks', 'via' => ['smart_link_id', 'smart_links']],
        'enlaces-cortos' => ['table' => 'short_links'],
        'clics-de-enlaces-cortos' => ['table' => 'short_link_clicks', 'via' => ['short_link_id', 'short_links']],
        'visitas-de-sitios' => ['table' => 'site_visits', 'via' => ['site_id', 'sites']],
        'webhooks' => ['table' => 'webhooks', 'only' => ['id', 'brand_id', 'name', 'events', 'enabled', 'created_at'], 'json' => ['events']],
        'metricas-de-cuentas' => ['table' => 'account_snapshots', 'json' => ['metrics']],
        'metricas-de-publicaciones' => ['table' => 'post_metric_snapshots', 'json' => ['metrics']],
    ];

    /**
     * Lo que NO va en el ZIP y por qué (se copia al LEEME.txt y a docs/usuario/exportar.md), con las tablas de cada motivo que tienen `user_id`.
     *
     * @var array<string, list<string>>
     */
    public const EXCLUDED = [
        'Credenciales y secretos: tokens de acceso y de renovación de las cuentas sociales y de Canva, las cuentas de Google con las que entras, contraseñas de aplicación, claves de API y tokens Sanctum, el enlace secreto del feed .ics del calendario, hash de la contraseña, secreto y códigos de recuperación del doble factor, passkeys, endpoints y claves de las notificaciones push, secretos y URL de los webhooks, acceso con contraseña de los sitios y la clave de la aplicación. Se vuelven a crear al conectar de nuevo.' => ['passkeys', 'push_subscriptions', 'oauth_auth_codes', 'canva_connections', 'social_identities'],
        'Datos de otras personas: las marcas de las que solo eres colaborador, los diseños que te han compartido, los colaboradores de tus marcas, los suscriptores de tus smart links, los mensajes recibidos en tus sitios y los enlaces de acceso a tus diseños.' => ['brand_collaborators', 'studio_design_shares', 'studio_design_links'],
        'Los comentarios que terceros han escrito en tus cuentas (buzón): son datos de esas personas. Sí van tus respuestas, tus notas y tus etiquetas.' => [],
        'Los comentarios de aprobación de tus publicaciones y diseños (los escribe un colaborador); sí va el estado de aprobación.' => [],
        'Los datos públicos de los competidores que sigues (publicaciones y seguidores): solo va la lista que has configurado.' => ['competitor_posts', 'competitor_snapshots'],
        'Registros técnicos: intentos de publicación, entregas de webhooks, actividad y auditoría, sesiones, claves de idempotencia, avisos de objetivos ya enviados, exportaciones anteriores, trabajos de Canva y de IA, imágenes, audio y vídeo del estudio, y el historial de revisiones de los diseños y de las tablas de datos con las tipografías que usaba cada una (va la versión actual).' => ['publish_attempts', 'webhook_events', 'webhook_deliveries', 'audit_logs', 'sessions', 'idempotency_keys', 'studio_ai_jobs', 'studio_ai_deleted_brand_usage', 'studio_image_jobs', 'studio_av_workspaces', 'studio_design_revisions', 'studio_dataset_revisions', 'studio_font_usages', 'canva_jobs', 'full_exports', 'goal_alert_events'],
        'Las miniaturas, que se vuelven a generar.' => [],
    ];
}
