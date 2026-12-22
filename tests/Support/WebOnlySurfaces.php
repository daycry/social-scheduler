<?php

namespace Tests\Support;

use App\Connectors\Network;

/**
 * Clasificación de TODAS las herramientas del MCP y rutas de la API v1 frente a las redes que solo se gestionan desde la web. Las que tocan
 * redes tienen sus casos en `toolCases()` o `routeCases()`, que las pruebas de `tests/Feature/WebOnly` ejecutan; las demás dicen aquí por qué
 * no los necesitan. Una nueva sin clasificar hace fallar `CoverageTest`.
 */
final class WebOnlySurfaces
{
    private const STUDIO = 'Diseños, tipografías, audio, tablas y kit propios de la marca: no leen cuentas, publicaciones ni comentarios.';

    private const MEDIA = 'Archivos propios del usuario: sin datos de redes. Los motivos de rechazo al borrar son genéricos.';

    private const CANVA = 'Cuenta de Canva y sus diseños.';

    /** @var array<string, string> */
    public const UNRELATED_TOOLS = [
        'list_brands' => 'Nombre, descripción y zona horaria de las marcas.',
        'list_media' => self::MEDIA, 'import_media_from_url' => self::MEDIA, 'delete_media' => self::MEDIA, 'download_media' => self::MEDIA,
        'manage_site' => 'Sitios web propios.', 'manage_smartlink' => 'Bloques escritos por la persona y visitas del microsite.',
        'manage_saved_texts' => 'Fragmentos escritos por la persona.', 'manage_brand_collaborators' => 'Personas con acceso a la marca.',
        'get_ads' => 'Meta Ads.', 'manage_canva' => self::CANVA,
        'list_designs' => self::STUDIO, 'get_design' => self::STUDIO, 'create_design' => self::STUDIO, 'update_design' => self::STUDIO,
        'preview_design' => self::STUDIO, 'export_design' => self::STUDIO, 'manage_brand_kit' => self::STUDIO, 'attach_design_asset' => self::STUDIO,
        'manage_design' => self::STUDIO, 'manage_design_folder' => self::STUDIO, 'manage_studio_font' => self::STUDIO, 'process_studio_image' => self::STUDIO,
        'generate_studio_image' => self::STUDIO, 'manage_studio_audio' => self::STUDIO, 'manage_studio_dataset' => self::STUDIO,
        'manage_design_captions' => self::STUDIO, 'manage_design_collaboration' => self::STUDIO,
    ];

    /** @var array<string, string> Prefijo o nombre exacto (sin `api.`) de las rutas que no tocan redes. */
    public const UNRELATED_ROUTES = [
        'brands.index' => 'Nombre, descripción y zona horaria de las marcas.', 'brands.show' => 'Lo mismo de una marca.',
        'collaborators.' => 'Personas con acceso a la marca.', 'smartlinks.' => 'Bloques escritos por la persona y visitas del microsite.', 'sites.' => 'Sitios web propios.',
        'canva.' => self::CANVA, 'media.' => self::MEDIA, 'transfers.' => self::MEDIA,
        'brands.resources.index' => self::MEDIA, 'brands.resources.batch' => self::MEDIA, 'brands.resources.action' => self::MEDIA, 'brands.resources.upload' => self::MEDIA,
        'studio.ai' => 'IA con textos e imágenes de la persona y el kit de la marca.', 'studio.image-jobs.' => self::STUDIO,
        'studio.kit.' => self::STUDIO, 'studio.datasets.' => self::STUDIO, 'studio.assets.' => self::STUDIO, 'studio.audio.' => self::STUDIO, 'studio.folders.' => self::STUDIO,
        'studio.fonts.' => self::STUDIO, 'studio.designs.' => self::STUDIO, 'studio.templates.' => self::STUDIO, 'studio.captions.' => self::STUDIO, 'studio.collab.' => self::STUDIO,
        'studio.comments.' => self::STUDIO, 'studio.copies.' => self::STUDIO, 'studio.links.' => self::STUDIO, 'studio.shared.' => self::STUDIO, 'studio.shares.' => self::STUDIO,
        'studio.versions.' => self::STUDIO, 'studio.exports.index' => self::STUDIO, 'studio.exports.store' => self::STUDIO, 'studio.exports.show' => self::STUDIO,
        'studio.exports.cancel' => self::STUDIO, 'studio.exports.retry' => self::STUDIO,
        'studio.bulk.index' => 'Lotes de diseños: un lote externo no admite cuentas de YouTube y el Estudio no crea vídeos en lote.',
        'studio.bulk.show' => 'Igual que el listado de lotes.', 'studio.bulk.cancel' => 'Igual que el listado de lotes.', 'studio.bulk.retry' => 'Igual que el listado de lotes.',
    ];

    /** Lo que aparece en estas páginas lo publica la propia persona, también si es de YouTube; no son la API, el MCP ni la IA. */
    private const PUBLIC_PAGE = 'Página pública que configura la persona.';

    private const TEAM_LINK = 'Diseño compartido por enlace: '.self::STUDIO;

    private const NO_CONTENT = 'No devuelve contenido de la aplicación.';

    /**
     * Rutas de la web sin sesión, por nombre o, si no tienen, por dirección. `covered` = con prueba propia en `PublicTest`.
     *
     * @var array<string, string>
     */
    public const PUBLIC_ROUTES = [
        'calendar.feed' => 'covered', 'smartlinks.public' => 'covered',
        'smartlinks.go' => self::PUBLIC_PAGE, 'smartlinks.subscribe' => self::PUBLIC_PAGE, 'shortlinks.go' => self::PUBLIC_PAGE,
        'sites.public' => self::PUBLIC_PAGE, 'sites.public.page' => self::PUBLIC_PAGE, 'sites.unlock' => self::PUBLIC_PAGE, 'sites.contact' => self::PUBLIC_PAGE,
        'sites.media' => self::PUBLIC_PAGE, 'sites.vote' => self::PUBLIC_PAGE,
        'studio.link.show' => self::TEAM_LINK, 'studio.link.asset' => self::TEAM_LINK, 'studio.link.font' => self::TEAM_LINK,
        'studio.link.comments.index' => self::TEAM_LINK, 'studio.link.comments.store' => self::TEAM_LINK,
        'studio.exports.download' => self::STUDIO, 'studio.designs.thumbnail' => self::STUDIO,
        'reports.download' => 'Enlace firmado a un informe: la API y el MCP solo lo entregan tras `ExternalAccess::assertReport()`; el resto sale de la web o de su correo.',
        'report-schedules.unsubscribe.confirm' => self::NO_CONTENT, 'report-schedules.unsubscribe' => self::NO_CONTENT,
        'digest.unsubscribe.confirm' => self::NO_CONTENT, 'digest.unsubscribe' => self::NO_CONTENT,
        'legal.privacy' => self::NO_CONTENT, 'legal.terms' => self::NO_CONTENT, '/' => self::NO_CONTENT, 'health' => self::NO_CONTENT, 'up' => self::NO_CONTENT,
        'mcp' => 'GET y DELETE responden 405; POST exige clave.', 'mcp.oauth.' => self::NO_CONTENT, 'social.callback' => self::NO_CONTENT,
        'sanctum.csrf-cookie' => self::NO_CONTENT, 'security.csp-report' => self::NO_CONTENT, 'storage.local' => self::MEDIA, 'storage.local.upload' => self::MEDIA,
    ];

    /**
     * Casos por herramienta: `read` responde bien sin datos de YouTube; `denied` responde 403 sin cambiar nada.
     *
     * @return array<string, array{read?: list<array<string, mixed>>, denied?: list<array<string, mixed>>}>
     */
    public static function toolCases(WebOnlyFixture $f): array
    {
        $brand = ['brand_id' => $f->brand->uuid];
        $week = ['from' => '2026-12-01', 'to' => '2026-12-07'];
        $id = fn (object $model) => ['post_id' => $model->uuid];
        $unwritable = [$f->mixed, $f->draft, $f->scheduled, $f->only];
        $onEach = fn (array $extra) => array_map(fn ($post) => $id($post) + $extra, $unwritable);
        $youtube = $f->targetInput(Network::YouTube);
        $payload = $brand + ['text' => 'Hola', 'media_ids' => [$f->video->uuid], 'targets' => [$f->targetInput(Network::Instagram), $youtube]];
        $onlyInstagram = ['targets' => [$f->targetInput(Network::Instagram)]] + $payload;
        $series = ['frequency' => 'diaria', 'time_local' => '10:00', 'starts_on' => '2026-12-20', 'text' => 'Serie', 'media' => [$f->video->uuid]];

        return [
            'list_accounts' => ['read' => [$brand]],
            'list_campaigns' => ['read' => [$brand]],
            'get_calendar' => ['read' => [$brand + ['view' => 'month', 'date' => '2026-12-10'], ['view' => 'list'], ['view' => 'list', 'status' => 'fallida']],
                'denied' => [['view' => 'list', 'network' => 'youtube'], ['view' => $f->view->uuid]]],
            'list_calendar_views' => ['read' => [[]]],
            'get_post' => ['read' => [$id($f->mixed), $id($f->draft), $id($f->scheduled), $id($f->own)], 'denied' => [$id($f->only), $id($f->published)]],
            'create_post' => ['denied' => [$payload + ['schedule' => false], $payload + ['schedule' => true, 'scheduled_at' => '2026-12-20 10:00']]],
            'update_post' => ['denied' => [...$onEach($onlyInstagram + ['schedule' => false]), $id($f->own) + $payload + ['schedule' => false]]],
            'update_post_notes' => ['denied' => $onEach(['notes' => 'Nota'])],
            'update_post_campaign' => ['denied' => $onEach(['campaign_id' => null])],
            'reschedule_post' => ['denied' => $onEach(['scheduled_at' => '2026-12-21 10:00'])],
            'publish_post_now' => ['denied' => $onEach([])],
            'cancel_post' => ['denied' => $onEach([])],
            'delete_post' => ['denied' => $onEach([])],
            'get_stats' => ['read' => [$brand + $week + ['compare' => 'previous', 'include_series' => true], $week, $brand + $week + ['network' => 'instagram']],
                'denied' => [$brand + $week + ['network' => 'youtube'], ['network' => 'youtube']]],
            'get_post_stats' => ['read' => [$id($f->mixed)], 'denied' => [$id($f->only), $id($f->published)]],
            'get_best_times' => ['read' => [$brand + ['network' => 'instagram']], 'denied' => [$brand + ['network' => 'youtube']]],
            'generate_report' => ['read' => [$brand + $week + ['format' => 'csv']]],
            'get_report' => ['denied' => [['report_id' => $f->report->uuid]]],
            'list_comments' => ['read' => [$brand, []], 'denied' => [$brand + ['network' => 'youtube']]],
            'reply_comment' => ['denied' => [['comment_id' => $f->ytComment->uuid, 'text' => 'Gracias']]],
            'add_comment_note' => ['denied' => [['comment_id' => $f->ytComment->uuid, 'body' => 'Nota']]],
            'triage_comments' => ['denied' => array_map(fn (array $a) => $a + ['comment_id' => $f->ytComment->uuid],
                [['action' => 'label', 'label' => 'duda'], ['action' => 'unlabel', 'label' => 'duda'], ['action' => 'assign', 'assigned_user_id' => $f->user->uuid], ['action' => 'hide']])],
            'compare_competitors' => ['read' => [$brand + $week], 'denied' => [$brand + $week + ['network' => 'youtube']]],
            'manage_competitor' => ['denied' => [$brand + ['action' => 'add', 'network' => 'youtube', 'username' => '@canal'],
                ['action' => 'remove', 'competitor_id' => $f->ytCompetitor->uuid, 'confirm' => true]]],
            'suggest_hashtags' => ['read' => [$brand, $brand + ['network' => 'instagram']], 'denied' => [$brand + ['network' => 'youtube']]],
            'search_instagram_audio' => ['denied' => [['account_id' => $f->yt->uuid, 'q' => 'x']]],
            'get_instagram_audio' => ['denied' => [['account_id' => $f->yt->uuid, 'audio_id' => '11']]],
            'list_pending_approvals' => ['read' => [[]]],
            'request_post_approval' => ['denied' => $onEach([])],
            'approve_post' => ['denied' => [$id($f->draft) + ['signature' => 'firma-1']]],
            'reject_post' => ['denied' => [$id($f->draft) + ['signature' => 'firma-1', 'comment' => 'No']]],
            'mark_post_published' => ['denied' => [$id($f->scheduled) + ['target_id' => $f->target($f->scheduled, Network::Instagram)->uuid]]],
            'retry_post' => ['denied' => [$id($f->mixed)]],
            // El lote responde con el rechazo de cada publicación: `ChannelsTest` comprueba su contrato.
            'batch_posts' => ['read' => [['action' => 'cancel', 'post_ids' => [$f->only->uuid, $f->scheduled->uuid]]]],
            'manage_post_series' => ['read' => [['action' => 'list'], ['action' => 'get', 'series_id' => $f->mixedSeries->uuid]],
                'denied' => [['action' => 'get', 'series_id' => $f->onlySeries->uuid], $brand + $series + ['action' => 'create', 'targets' => [$youtube]],
                    ['action' => 'update', 'series_id' => $f->mixedSeries->uuid, 'targets' => [$f->targetInput(Network::Instagram)]] + $series,
                    ['action' => 'cancel', 'series_id' => $f->mixedSeries->uuid], ['action' => 'recover', 'series_id' => $f->mixedSeries->uuid]]],
            'manage_trash' => ['read' => [['action' => 'list']], 'denied' => [['action' => 'restore'] + $id($f->mixedTrashed), ['action' => 'restore'] + $id($f->onlyTrashed),
                ['action' => 'delete_forever', 'confirm' => true] + $id($f->mixedTrashed)]],
            'get_composer_presets' => ['read' => [$brand]],
            'manage_autolist' => ['read' => [['action' => 'list'] + $brand], 'denied' => [
                $brand + ['action' => 'create', 'name' => 'Nueva', 'targets' => [$youtube], 'slots' => [['day' => 1, 'time' => '10:00']]],
                ...array_map(fn (array $a) => $a + ['autolist_id' => $f->mixedAutolist->uuid], [['action' => 'update', 'name' => 'Otra'], ['action' => 'add_item', 'text' => 'Hola'],
                    ['action' => 'generate'], ['action' => 'delete']])]],
            'manage_resources' => ['read' => [$brand + ['action' => 'uses', 'media_id' => $f->video->uuid, 'scope' => 'unclassified']]],
            'manage_design_export' => ['denied' => [['action' => 'post', 'export_id' => $f->export->uuid, 'text' => 'Hola', 'targets' => [$youtube]]]],
            'batch_designs' => ['read' => [['action' => 'slots', 'design_id' => $f->export->design->uuid]], 'denied' => array_map(fn (string $action) => ['action' => $action,
                'design_id' => $f->export->design->uuid] + self::bulkInput($youtube), ['preview', 'create'])],
        ];
    }

    /**
     * Lo mismo por nombre de ruta (sin `api.`): [método, ruta, cuerpo].
     *
     * @return array<string, array{read?: list<array{0: string, 1: string, 2?: array<string, mixed>}>, denied?: list<array{0: string, 1: string, 2?: array<string, mixed>}>}>
     */
    public static function routeCases(WebOnlyFixture $f): array
    {
        $brand = 'brands/'.$f->brand->uuid;
        $week = 'from=2026-12-01&to=2026-12-07';
        $youtube = $f->targetInput(Network::YouTube);
        $instagram = $f->targetInput(Network::Instagram);
        $payload = ['text' => 'Hola', 'schedule' => false, 'media' => [$f->video->uuid], 'targets' => [$instagram, $youtube]];
        $series = ['frequency' => 'diaria', 'time_local' => '10:00', 'starts_on' => '2026-12-20', 'text' => 'Serie', 'media' => [$f->video->uuid], 'targets' => [$instagram]];
        $onEach = fn (string $method, string $suffix = '', array $body = []) => array_map(fn ($post) => [$method, 'posts/'.$post->uuid.$suffix, $body], [$f->mixed, $f->draft, $f->scheduled, $f->only]);
        $manual = $f->target($f->scheduled, Network::Instagram)->uuid;
        $design = 'studio/designs/'.$f->export->design->uuid.'/bulk';

        return [
            'accounts.index' => ['read' => [['GET', $brand.'/accounts']]],
            'approvals.pending' => ['read' => [['GET', 'approvals']]],
            'analytics' => ['read' => [['GET', $brand.'/analytics?'.$week.'&compare=previous'], ['GET', $brand.'/analytics?'.$week.'&network=instagram']],
                'denied' => [['GET', $brand.'/analytics?'.$week.'&network=youtube']]],
            'best-times' => ['read' => [['GET', $brand.'/best-times?network=instagram']], 'denied' => [['GET', $brand.'/best-times?network=youtube']]],
            'comments.index' => ['read' => [['GET', $brand.'/comments']], 'denied' => [['GET', $brand.'/comments?network=youtube']]],
            'comments.reply' => ['denied' => [['POST', 'comments/'.$f->ytComment->uuid.'/reply', ['text' => 'Gracias']]]],
            'competitors' => ['read' => [['GET', $brand.'/competitors?'.$week]], 'denied' => [['GET', $brand.'/competitors?'.$week.'&network=youtube']]],
            'posts.index' => ['read' => [['GET', $brand.'/posts'], ['GET', $brand.'/posts?status=fallida']]],
            'posts.show' => ['read' => [['GET', 'posts/'.$f->mixed->uuid], ['GET', 'posts/'.$f->draft->uuid]], 'denied' => [['GET', 'posts/'.$f->only->uuid]]],
            'posts.store' => ['denied' => [['POST', $brand.'/posts', $payload]]],
            'posts.update' => ['denied' => [...$onEach('PATCH', body: ['targets' => [$instagram]] + $payload), ...$onEach('PUT', body: ['targets' => [$instagram]] + $payload),
                ['PATCH', 'posts/'.$f->own->uuid, $payload]]],
            'posts.destroy' => ['denied' => $onEach('DELETE')],
            'posts.cancel' => ['denied' => $onEach('POST', '/cancel')],
            'posts.publish' => ['denied' => $onEach('POST', '/publish')],
            'approval.request' => ['denied' => $onEach('POST', '/approval/request')],
            'approval.approve' => ['denied' => [['POST', 'posts/'.$f->draft->uuid.'/approval/approve', ['signature' => 'firma-1']]]],
            'approval.reject' => ['denied' => [['POST', 'posts/'.$f->draft->uuid.'/approval/reject', ['signature' => 'firma-1', 'comment' => 'No']]]],
            'manual.content' => ['read' => [['GET', 'posts/'.$f->scheduled->uuid.'/manual']], 'denied' => [['GET', 'posts/'.$f->only->uuid.'/manual']]],
            'manual.published' => ['denied' => [['POST', 'posts/'.$f->scheduled->uuid.'/targets/'.$manual.'/manual-published']]],
            'retry' => ['denied' => [['POST', 'posts/'.$f->mixed->uuid.'/retry']]],
            'batch' => ['read' => [['POST', 'posts/batch', ['action' => 'cancel', 'post_ids' => [$f->only->uuid, $f->scheduled->uuid]]]]],
            'reports.store' => ['read' => [['POST', $brand.'/reports', ['format' => 'csv', 'from' => '2026-12-01', 'to' => '2026-12-07']]]],
            'reports.show' => ['denied' => [['GET', 'reports/'.$f->report->uuid]]],
            'series.index' => ['read' => [['GET', 'series']]],
            'series.show' => ['read' => [['GET', 'series/'.$f->mixedSeries->uuid]], 'denied' => [['GET', 'series/'.$f->onlySeries->uuid]]],
            'series.store' => ['denied' => [['POST', $brand.'/series', ['targets' => [$youtube]] + $series]]],
            'series.update' => ['denied' => [['PATCH', 'series/'.$f->mixedSeries->uuid, $series]]],
            'series.cancel' => ['denied' => [['DELETE', 'series/'.$f->mixedSeries->uuid]]],
            'series.recover' => ['denied' => [['POST', 'series/'.$f->mixedSeries->uuid.'/recover']]],
            'brands.resources.uses' => ['read' => [['GET', $brand.'/resources/'.$f->video->uuid.'/uses?scope=unclassified']]],
            'studio.exports.post' => ['denied' => [['POST', 'design-exports/'.$f->export->uuid.'/post', ['text' => 'Hola', 'targets' => [$youtube]]]]],
            'studio.bulk.preview' => ['read' => [['POST', $design.'/preview']], 'denied' => [['POST', $design.'/preview', self::bulkInput($youtube)]]],
            'studio.bulk.store' => ['denied' => [['POST', $design, self::bulkInput($youtube)]]],
        ];
    }

    private static function bulkInput(array $youtube): array
    {
        return ['request_key' => 'lote-1', 'name' => 'Lote', 'revision' => 1, 'source' => ['columns' => ['Título'], 'rows' => [['Uno']]],
            'mapping' => ['slots' => [], 'name_column' => 'Título'], 'publication' => ['targets' => [['account_id' => $youtube['account_id']]]]];
    }
}
