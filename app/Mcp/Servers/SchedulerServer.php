<?php

namespace App\Mcp\Servers;

use App\Enums\Audience;
use App\Mcp\Tools\AddCommentNote;
use App\Mcp\Tools\ApprovePost;
use App\Mcp\Tools\AttachDesignAsset;
use App\Mcp\Tools\BatchDesigns;
use App\Mcp\Tools\BatchPosts;
use App\Mcp\Tools\CancelPost;
use App\Mcp\Tools\CompareCompetitors;
use App\Mcp\Tools\CreateDesign;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\DeleteMedia;
use App\Mcp\Tools\DeletePost;
use App\Mcp\Tools\DownloadMedia;
use App\Mcp\Tools\ExportDesign;
use App\Mcp\Tools\GenerateReport;
use App\Mcp\Tools\GenerateStudioImage;
use App\Mcp\Tools\GetAds;
use App\Mcp\Tools\GetBestTimes;
use App\Mcp\Tools\GetCalendar;
use App\Mcp\Tools\GetComposerPresets;
use App\Mcp\Tools\GetDesign;
use App\Mcp\Tools\GetInstagramAudio;
use App\Mcp\Tools\GetPost;
use App\Mcp\Tools\GetPostStats;
use App\Mcp\Tools\GetReport;
use App\Mcp\Tools\GetStats;
use App\Mcp\Tools\ImportMediaFromUrl;
use App\Mcp\Tools\ListAccounts;
use App\Mcp\Tools\ListBrands;
use App\Mcp\Tools\ListCalendarViews;
use App\Mcp\Tools\ListCampaigns;
use App\Mcp\Tools\ListComments;
use App\Mcp\Tools\ListDesigns;
use App\Mcp\Tools\ListMedia;
use App\Mcp\Tools\ListPendingApprovals;
use App\Mcp\Tools\ManageAutolist;
use App\Mcp\Tools\ManageBrandCollaborators;
use App\Mcp\Tools\ManageBrandKit;
use App\Mcp\Tools\ManageCanva;
use App\Mcp\Tools\ManageCompetitor;
use App\Mcp\Tools\ManageDesign;
use App\Mcp\Tools\ManageDesignCaptions;
use App\Mcp\Tools\ManageDesignCollaboration;
use App\Mcp\Tools\ManageDesignExport;
use App\Mcp\Tools\ManageDesignFolder;
use App\Mcp\Tools\ManagePostSeries;
use App\Mcp\Tools\ManageResources;
use App\Mcp\Tools\ManageSavedTexts;
use App\Mcp\Tools\ManageSite;
use App\Mcp\Tools\ManageSmartLink;
use App\Mcp\Tools\ManageStudioAudio;
use App\Mcp\Tools\ManageStudioDataset;
use App\Mcp\Tools\ManageStudioFont;
use App\Mcp\Tools\ManageTrash;
use App\Mcp\Tools\MarkPostPublished;
use App\Mcp\Tools\PreviewDesign;
use App\Mcp\Tools\ProcessStudioImage;
use App\Mcp\Tools\PublishPostNow;
use App\Mcp\Tools\RejectPost;
use App\Mcp\Tools\ReplyComment;
use App\Mcp\Tools\RequestPostApproval;
use App\Mcp\Tools\ReschedulePost;
use App\Mcp\Tools\RetryPost;
use App\Mcp\Tools\SearchInstagramAudio;
use App\Mcp\Tools\SuggestHashtags;
use App\Mcp\Tools\TriageComments;
use App\Mcp\Tools\UpdateDesign;
use App\Mcp\Tools\UpdatePost;
use App\Mcp\Tools\UpdatePostCampaign;
use App\Mcp\Tools\UpdatePostNotes;
use App\Services\InboxService;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Icon;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

// Icono que muestran los clientes MCP que leen `serverInfo.icons` (rutas relativas: laravel/mcp las hace absolutas con APP_URL).
#[Icon('/icon-512.png', 'image/png', ['512x512'])]
#[Icon('/icon-192.png', 'image/png', ['192x192'])]
#[Icon('/favicon.svg', 'image/svg+xml', ['any'])]
#[Name('Social Scheduler')]
#[Version('1.0.0')]
class SchedulerServer extends Server
{
    /** Las redes del buzon salen de las fuentes de comentarios registradas: `boot()` rellena los marcadores. */
    protected string $instructions = 'Programa y consulta publicaciones en Instagram, Facebook, TikTok, Bluesky, Threads, LinkedIn (perfil y páginas) Pinterest (pines en un tablero obligatorio: pinterest_board_id), Mastodon (texto con imágenes; límites de la instancia de la cuenta, visibilidad mastodon_visibility) y canales de Telegram (mensaje de texto de hasta 4096 caracteres o una foto con pie de hasta 1024) (list_accounts dice cuales están disponibles en esta instalación y sus tipos de contenido; cada red cuenta el texto a su manera: Bluesky 300 grafemas, Threads 500 con el conteo conservador de emojis y 1 etiqueta de tema). YouTube solo se gestiona en la web de Social Scheduler: aquí no se leen ni se cambian sus cuentas, publicaciones, comentarios ni estadísticas, los totales no la incluyen y web_only_networks avisa de que falta en cuentas, publicaciones, campañas, usos de archivos, informes, hashtags y el resumen de get_stats. Audio de Instagram Reels: search_instagram_audio busca pistas autorizadas de Meta para account_id; get_instagram_audio consulta la pista y renueva su preescucha temporal. create_post/update_post aceptan targets[].options.instagram_audio={audio_id, audio_volume, video_volume}; solo Reels elegibles mediante Facebook, volúmenes 1-100 y null quita la pista. list_accounts anuncia instagram_audio.available. Nunca inventes un audio_id ni lo obtengas de una URL de Reel; la preescucha no es la mezcla final. Flujo: list_brands -> list_accounts (cuentas y tipos de contenido válidos) -> list_media (media:read; media ya subida; se referencia por UUID; import_media_from_url (media:write) importa desde una URL pública y queda pendiente: list_media con status=pendiente da su progreso y con status=invalido el motivo del fallo; solo la media «listo» se usa en un post) -> list_campaigns (opcional: campaign_id del post) -> create_post; update_post_notes edita las notas internas (nunca se publican) y update_post_campaign asigna o quita la campaña, ambas aunque el post ya esté publicado; publish_post_now publica ya un borrador o una programada. Estadísticas: get_stats (por marca o red y periodo, con comparación; null = no disponible, nunca 0) y get_post_stats; list_calendar_views lista las vistas guardadas del calendario (usa su UUID en get_calendar view=<uuid>); compare_competitors compara la cuenta con sus competidores de Instagram en un rango (ranking por métrica, top publicaciones; solo datos públicos recogidos); get_best_times da el engagement medio por día y hora para elegir cuando publicar; suggest_hashtags propone hashtags del histórico propio de la marca (sin IA). Informes: generate_report (encola y devuelve el UUID) -> get_report (estado y enlace firmado de descarga que caduca). Buzón: list_comments (comentarios de {inbox_networks}; TikTok no tiene API de comentarios; filtros network/unread/status/label/assigned) reply_comment, add_comment_note (nota interna que nunca se publica) y triage_comments (cerrar, leer en lote, etiquetas y asignar) (abilities inbox:read / inbox:write). Las fechas sin zona se interpretan en la zona horaria de la marca. Sitios propios: manage_site lista los sitios, devuelve su URL pública y los publica o despublica (sites:read / sites:write); el contenido se edita en la app. '
        .'Estudio por marca. Usa list_designs para buscar y get_design para leer el documento v1/v2 con su revisión. create_design acepta template para una plantilla de sistema. Para un documento propio, create_design acepta preset o document.width y document.height explícitos. '
        .'Usa preview_design para revisar la página guardada o una exportación lista. Actualiza con la revisión de get_design. Ante un 409, recarga y concilia los cambios. En v2 conserva timeline, transiciones y datos temporales de las capas. '
        .'Registra recursos listos con attach_design_asset y usa el UUID del recurso en asset_id dentro del documento. Recursos: pide upload en manage_resources, haz PUT sin Bearer, usa complete en R2/S3 y termina con attach. Descarga con download_media. Los enlaces caducan y quien los tenga puede usarlos. Si no puedes hacer el GET, dale el enlace de descarga a la persona. Para fuentes y audio remotos, prefiere import_url de manage_studio_font y manage_studio_audio. Con tickets binarios, envía las peticiones a URLs de almacenamiento sin Bearer. '
        .'Para texto, fontWeight acepta enteros de 100-900 en pasos de 100. Usa las familias del kit o de la biblioteca incluida. font_id indica el UUID de una cara privada. En el kit, alinea font_ids con fonts. '
        .'export_design encola el render. Consulta manage_design_export hasta ready o failed. La acción post crea un borrador y exige designs:write y posts:write. batch_designs crea un diseño (y un borrador con fecha propuesta) por fila de una tabla: slots, preview, create y get. Usa process_studio_image para quitar fondos. La generación de imágenes requiere designs:ai. Canva tiene su propia conexión y permisos canva:read/canva:write. '
        .'manage_smartlink (get, save, stats; smartlinks:read / smartlinks:write) gestiona el microsite de enlaces de la marca; get_ads (stats:read) lee Meta Ads sin modificar nada; manage_autolist gestiona las colas de contenido con franjas semanales; manage_competitor da de alta y baja competidores; manage_saved_texts gestiona los textos guardados (fragmentos y hashtags); get_composer_presets lee los interruptores recordados por marca y red; manage_trash lista, restaura y elimina para siempre las publicaciones de la papelera (lectura posts:read, cambios posts:write); triage_comments también oculta y muestra comentarios de {hide_networks} (hide, unhide). Los listados nuevos se paginan con limit y cursor (next_cursor). tools/list devuelve 30 herramientas por defecto. Envía nextCursor como cursor y acumula las páginas hasta el final. Los modelos se identifican con UUID en id, *_id y *_ids. Solo ves y modificas los datos del usuario dueño de la API key.';

    protected function boot(): void
    {
        $inbox = app(InboxService::class);
        $this->instructions = str_replace(['{inbox_networks}', '{hide_networks}'], [$inbox->networksLabel(), $inbox->hideNetworksLabel(Audience::External)], $this->instructions);
    }

    /** Clients follow nextCursor after each page. Laravel MCP caps a requested page at 50. */
    public int $defaultPaginationLength = 30;

    protected array $tools = [
        ListBrands::class,
        ListAccounts::class,
        ListMedia::class,
        ImportMediaFromUrl::class,
        ListCampaigns::class,
        GetCalendar::class,
        ListCalendarViews::class,
        GetPost::class,
        CreatePost::class,
        UpdatePost::class,
        UpdatePostNotes::class,
        UpdatePostCampaign::class,
        ReschedulePost::class,
        PublishPostNow::class,
        CancelPost::class,
        DeletePost::class,
        GetStats::class,
        GetPostStats::class,
        GetBestTimes::class,
        GenerateReport::class,
        GetReport::class,
        ListComments::class,
        ReplyComment::class,
        AddCommentNote::class,
        TriageComments::class,
        ManageSite::class,
        CompareCompetitors::class,
        SuggestHashtags::class,
        SearchInstagramAudio::class,
        GetInstagramAudio::class,
        ListDesigns::class,
        GetDesign::class,
        CreateDesign::class,
        UpdateDesign::class,
        PreviewDesign::class,
        ExportDesign::class,
        ManageBrandKit::class,
        AttachDesignAsset::class,
        ManageDesign::class,
        ManageDesignExport::class,
        BatchDesigns::class,
        ManageDesignFolder::class,
        ManageStudioFont::class,
        ProcessStudioImage::class,
        GenerateStudioImage::class,
        ManageCanva::class,
        ManageStudioAudio::class,
        ManageStudioDataset::class,
        ManageDesignCaptions::class,
        ManageDesignCollaboration::class,
        ListPendingApprovals::class,
        RequestPostApproval::class,
        ApprovePost::class,
        RejectPost::class,
        MarkPostPublished::class,
        RetryPost::class,
        BatchPosts::class,
        ManagePostSeries::class,
        ManageBrandCollaborators::class,
        ManageTrash::class,
        GetComposerPresets::class,
        ManageSavedTexts::class,
        ManageCompetitor::class,
        ManageAutolist::class,
        GetAds::class,
        ManageSmartLink::class,
        DeleteMedia::class,
        ManageResources::class,
        DownloadMedia::class,
    ];
}
