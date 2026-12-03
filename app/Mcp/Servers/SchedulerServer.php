<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AddCommentNote;
use App\Mcp\Tools\ApprovePost;
use App\Mcp\Tools\AttachDesignAsset;
use App\Mcp\Tools\BatchPosts;
use App\Mcp\Tools\CancelPost;
use App\Mcp\Tools\CompareCompetitors;
use App\Mcp\Tools\CreateDesign;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\DeletePost;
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
    protected string $instructions = 'Programa y consulta publicaciones en Instagram, Facebook, YouTube, TikTok, Bluesky, Threads, LinkedIn (perfil y paginas) Pinterest (pines en un tablero obligatorio: pinterest_board_id), Mastodon (texto con imagenes; limites de la instancia de la cuenta, visibilidad mastodon_visibility) y canales de Telegram (mensaje de texto de hasta 4096 caracteres o una foto con pie de hasta 1024) (list_accounts dice cuales estan disponibles en esta instalacion y sus tipos de contenido; cada red cuenta el texto a su manera: Bluesky 300 grafemas, Threads 500 con el conteo conservador de emojis y 1 etiqueta de tema). Audio de Instagram Reels: search_instagram_audio busca pistas autorizadas de Meta para account_id; get_instagram_audio consulta la pista y renueva su preescucha temporal. create_post/update_post aceptan targets[].options.instagram_audio={audio_id, audio_volume, video_volume}; solo Reels elegibles mediante Facebook, volumenes 1-100 y null quita la pista. list_accounts anuncia instagram_audio.available. Nunca inventes un audio_id ni lo obtengas de una URL de Reel; la preescucha no es la mezcla final. Flujo: list_brands -> list_accounts (cuentas y tipos de contenido validos) -> list_media (media:read; media ya subida; se referencia por id; import_media_from_url (media:write) importa desde una URL publica y queda pendiente: list_media con status=pendiente da su progreso y con status=invalido el motivo del fallo; solo la media «listo» se usa en un post) -> list_campaigns (opcional: campaign_id del post) -> create_post; update_post_notes edita las notas internas (nunca se publican) y update_post_campaign asigna o quita la campana, ambas aunque el post ya este publicado; publish_post_now publica ya un borrador o una programada. Estadisticas: get_stats (por marca o red y periodo, con comparacion; null = no disponible, nunca 0) y get_post_stats; list_calendar_views lista las vistas guardadas del calendario (usa su id en get_calendar view=<id>); compare_competitors compara la cuenta con sus competidores de Instagram en un rango (ranking por metrica, top publicaciones; solo datos publicos recogidos); get_best_times da el engagement medio por dia y hora para elegir cuando publicar; suggest_hashtags propone hashtags del historico propio de la marca (sin IA). Informes: generate_report (encola y devuelve el id) -> get_report (estado y enlace firmado de descarga que caduca). Buzon: list_comments (comentarios de {inbox_networks}; TikTok no tiene API de comentarios; filtros network/unread/status/label/assigned) reply_comment, add_comment_note (nota interna que nunca se publica) y triage_comments (cerrar, leer en lote, etiquetas y asignar) (abilities inbox:read / inbox:write). Las fechas sin zona se interpretan en la zona horaria de la marca. Sitios propios: manage_site lista los sitios, devuelve su URL publica y los publica o despublica (sites:read / sites:write); el contenido se edita en la app. Disenos nativos por marca: list_designs -> get_design (documento tipado v1/v2, revision, kit, assets y exports) -> create_design -> preview_design (devuelve una imagen de una página propia o de una exportación ready; max_side 1024 por defecto, máximo 2048) -> update_design (revision esperada; 409 exige recargar). create_design acepta template del catálogo indicado en tools/list, con name y la marca. Para enviar un documento propio, create_design acepta preset. Con preset puedes omitir document.width y document.height; si las incluyes, deben coincidir. Si envías document sin preset, indica ambas. Media: import_media_from_url -> list_media listo -> attach_design_asset -> asset_id en el documento; nunca URLs arbitrarias en elementos. manage_brand_kit edita colores, fuentes, logos y voz; font_ids alinea las fuentes privadas con fonts. manage_studio_font lista, sube, importa desde URL, archiva, restaura y elimina tipografias privadas por marca; list devuelve family y weight por archivo. En texto, fontWeight es entero de 100-900 en pasos de 100 (400 por defecto). font_id fija el archivo; sin ID, fontFamily y fontWeight eligen una cara privada activa de peso exacto, la biblioteca si cubre el peso o la cara privada más cercana, por orden. Si hay empate entre pesos privados, gana el más alto. Usa los IDs y familias devueltos; nunca inventes IDs ni URLs de fuentes. import_url acepta una URL pública directa (TTF/OTF/WOFF/WOFF2; family y weight opcionales). Prefiere esta acción a upload con base64. manage_design_captions get/export consulta subtítulos propios paginados o texto SRT/VTT por revision (designs:read); import/replace/upsert/delete/offset/style/clear modifican con revision optimista (designs:write). v1 requiere activate_temporal:true explícito; no genera voz ni traduce. manage_studio_audio import_url importa audio por marca desde una URL pública directa y devuelve el recurso listo con duración y códec validados. Para archivos locales, start devuelve el ticket binario y complete valida la transferencia. No envíes el Bearer a URLs de almacenamiento. list/get consultan recursos privados. process_studio_image start encola remove_background para media_id propio registrado en la marca; get consulta queued/processing/ready/failed hasta obtener output_asset nuevo, conservando el original. generate_studio_image (designs:ai) genera, edita (mascara), amplia (outpaint) o varia imagenes con el proveedor de IA configurado (OpenAI o Google): status lista proveedores y cuota, start encola, get consulta queued/processing/ready/failed; el resultado es un recurso nuevo de la marca. manage_canva (canva:read / canva:write; designs:read no basta) usa la cuenta de Canva conectada a la marca en la app: status da las funciones segun su plan, designs lista o busca disenos con su enlace explicito al editor, export importa un diseno como png/jpg/mp4 a la biblioteca con origen Canva (pdf devuelve el enlace temporal), send sube un recurso de la biblioteca a Canva y get consulta el trabajo; nunca compra ni publica. Estas herramientas requieren designs:read para consultas y designs:write para cambios. manage_design duplica, archiva y restaura sin perder revisiones/exportaciones. manage_design_folder lista, crea o elimina carpetas de una marca; list requiere designs:read, mutaciones designs:write. get_design pagina exports de 50 en 50 con exports_page y exports_pagination. export_design renderiza PNG/JPEG/WebP/SVG/PDF y MP4/GIF por cola studio. manage_design_export get consulta estado/progress/download_url; cancel/retry gestionan el trabajo nativo conservando revision/opciones y post crea solo un borrador en su marca (requiere designs:write y posts:write). MP4/GIF no admiten frame_times no vacio ni transparencia; escala/calidad y paginas se conservan. Consulta get_design o manage_design_export para estado real; no inventes archivos. El documento v2 conserva timeline.fps/audio_tracks y timeline.captions opcional, timing y metadatos de clip; nunca lo rebajes a v1 ni borres sus campos al actualizar. Los formatos disponibles son los anunciados por export_design; no inventes MP4/GIF antes de que el contrato los incluya. Estas herramientas no publican. Permisos designs:read/designs:write. manage_smartlink (get, save, stats; smartlinks:read / smartlinks:write) gestiona el microsite de enlaces de la marca; get_ads (stats:read) lee Meta Ads sin modificar nada; manage_autolist gestiona las colas de contenido con franjas semanales; manage_competitor da de alta y baja competidores; manage_saved_texts gestiona los textos guardados (fragmentos y hashtags); get_composer_presets lee los interruptores recordados por marca y red; manage_trash lista, restaura y elimina para siempre las publicaciones de la papelera (lectura posts:read, cambios posts:write); triage_comments tambien oculta y muestra comentarios de {hide_networks} (hide, unhide). Los listados nuevos se paginan con limit y cursor (next_cursor). tools/list esta paginado: sigue nextCursor hasta que desaparezca, conservando todas las herramientas. Solo ves y modificas los datos del usuario dueno de la API key.';

    protected function boot(): void
    {
        $inbox = app(InboxService::class);
        $this->instructions = str_replace(['{inbox_networks}', '{hide_networks}'], [$inbox->networksLabel(), $inbox->hideNetworksLabel()], $this->instructions);
    }

    /** Clients follow nextCursor after each page; studio tools bring the catalog above 30 entries. */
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
    ];
}
