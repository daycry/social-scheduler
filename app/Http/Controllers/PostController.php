<?php

namespace App\Http\Controllers;

use App\Connectors\Google\YouTubeComments;
use App\Connectors\LinkedIn\LinkedInPostOptions;
use App\Connectors\LinkedIn\LinkedInPublisher;
use App\Connectors\Mastodon\MastodonLimits;
use App\Connectors\Mastodon\MastodonPostOptions;
use App\Connectors\Meta\Instagram\InstagramAudio;
use App\Connectors\Meta\Instagram\InstagramPostOptions;
use App\Connectors\Network;
use App\Connectors\Pinterest\PinterestPostOptions;
use App\Connectors\TikTok\TikTokPublisher;
use App\Enums\ContentType;
use App\Exceptions\PostValidationException;
use App\Http\Requests\ComposeResourcesRequest;
use App\Http\Requests\DuplicatePostRequest;
use App\Http\Requests\PostCampaignRequest;
use App\Http\Requests\PostNotesRequest;
use App\Http\Requests\PostRequest;
use App\Http\Requests\Studio\AttachAssetRequest;
use App\Http\Requests\ValidateComposerPostRequest;
use App\Models\Brand;
use App\Models\Campaign;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Services\AudioCapabilities;
use App\Services\CampaignService;
use App\Services\ComposerPresetService;
use App\Services\Media\DriveFileSource;
use App\Services\Media\GiphyClient;
use App\Services\MediaValidator;
use App\Services\Posts\ComposerPostDetails;
use App\Services\Posts\ComposerResources;
use App\Services\Posts\PostDuplicator;
use App\Services\PostService;
use App\Services\SavedTextService;
use App\Services\SocialAccountService;
use App\Support\LocalDateTime;
use App\Support\TargetMedia;
use App\Support\TextLength;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Compositor de publicaciones: crear, editar, programar y borrar pendientes de una marca. */
class PostController extends Controller
{
    use AuthorizesRequests;

    private const PUBLISHING_MESSAGE = 'Publicando ahora: se enviara en unos segundos.';

    private const PAUSED_MESSAGE = 'Hay destinos en pausa por la cuota o el limite de ritmo de la red: se enviaran cuando se libere, no ahora.';

    public function __construct(
        private readonly PostService $posts,
        private readonly ComposerPostDetails $details,
        private readonly SocialAccountService $accounts,
        private readonly MediaValidator $validator,
        private readonly ComposerPresetService $presets,
        private readonly SavedTextService $savedTexts,
        private readonly CampaignService $campaigns,
    ) {}

    public function create(ComposeResourcesRequest $request, Brand $brand, ComposerResources $resources): Response
    {
        $this->authorize('update', $brand);

        return $this->compose($request, $brand, null, $resources->ordered($request->user(), $brand, $request->validated('media_ids', [])));
    }

    public function store(PostRequest $request, Brand $brand): RedirectResponse
    {
        $this->authorize('update', $brand);

        try {
            $post = $this->posts->create($request->user(), $brand, $request->composerPayload($brand));
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        // Interruptores recordados por (marca, red): solo desde el compositor web (el MCP no los escribe).
        $this->presets->remember($request->user(), $brand, $post->targets);

        return $this->afterSave($post, $request->boolean('publish_now') ? $this->publishingMessage($post) : 'Publicacion programada.', $request->boolean('publish_now'));
    }

    public function linkResource(AttachAssetRequest $request, Brand $brand, ComposerResources $resources): JsonResponse
    {
        $this->authorize('update', $brand);

        return response()->json(['asset' => $resources->link($request->user(), $brand, $request->validated('media_id'))], 201);
    }

    public function edit(Request $request, Post $post): Response
    {
        $this->authorize('update', $post);

        return $this->compose($request, $post->brand, $post);
    }

    public function duplicate(DuplicatePostRequest $request, Post $post, PostDuplicator $duplicator): RedirectResponse
    {
        $brand = $request->destination();
        $this->authorize('update', $brand);

        try {
            $result = $duplicator->duplicate($request->user(), $post, $brand);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors(), 'duplicate');
        }
        $message = 'Publicación duplicada como borrador.';
        if ($result->omitted > 0) {
            $message .= ' '.$result->omitted.' destino'.($result->omitted === 1 ? '' : 's').' sin copiar: sin una cuenta compatible inequívoca o con contenido u opciones que ya no se admiten. Revisa las cuentas del borrador.';
        }
        $labels = ['instagram_audio' => 'el audio de Instagram', 'privacy_level' => 'la visibilidad de TikTok'];
        foreach ($result->resetOptions as $option) {
            $message .= ' Elige de nuevo '.($labels[$option] ?? 'las opciones de la cuenta').'.';
        }

        return redirect()->route('posts.edit', $result->post)->with('success', $message);
    }

    public function update(PostRequest $request, Post $post): RedirectResponse
    {
        $this->authorize('update', $post);

        try {
            $post = $this->posts->update($request->user(), $post, $request->composerPayload($post->brand, $post));
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $this->presets->remember($request->user(), $post->brand, $post->targets);

        return $this->afterSave($post, $request->boolean('publish_now') ? $this->publishingMessage($post) : 'Publicacion actualizada.', $request->boolean('publish_now'));
    }

    public function destroy(Request $request, Post $post): RedirectResponse
    {
        $this->authorize('delete', $post);

        try {
            $this->posts->delete($request->user(), $post);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('brands.show', $post->brand)->with('success', 'Publicacion eliminada.');
    }

    /**
     * «Publicar ahora» desde fuera del compositor (calendario y lista): borradores y programadas, con la misma validacion y
     * las mismas defensas contra el doble despacho que el compositor. Un post ajeno es un 404 (UserScope + Policy).
     */
    public function publishNow(Request $request, Post $post): RedirectResponse
    {
        $this->authorize('update', $post);

        try {
            $post = $this->posts->publishNow($request->user(), $post);
        } catch (PostValidationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $this->publishingMessage($post));
    }

    /**
     * Notas internas (C-09): editables aunque el post ya no lo sea. Un post ajeno es un 404 (UserScope + Policy). No toca los destinos
     * ni se audita su contenido.
     */
    public function updateNotes(PostNotesRequest $request, Post $post): RedirectResponse
    {
        $this->posts->updateNotes($request->user(), $post, $request->validated('notes'));

        return back()->with('success', 'Notas guardadas.');
    }

    /**
     * Campaña del post (C-03): metadato como las notas, asignable o quitable aunque el post ya tenga destinos publicados o en
     * vuelo. Misma marca, campaña no archivada; la carrera con un borrado de la campaña vuelve como error de validacion.
     */
    public function updateCampaign(PostCampaignRequest $request, Post $post): RedirectResponse
    {
        try {
            $this->posts->updateCampaign($request->user(), $post, $request->campaignId());
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Campaña actualizada.');
    }

    /** Mensaje honesto: si algun destino sigue en pausa por cuota, no se promete «unos segundos». */
    private function publishingMessage(Post $post): string
    {
        return PostService::pausedTargets($post) > 0 ? self::PAUSED_MESSAGE : self::PUBLISHING_MESSAGE;
    }

    /** Validacion en vivo del formulario (sin guardar): errores de media y limites por red. */
    public function validatePost(ValidateComposerPostRequest $request, Brand $brand): JsonResponse
    {
        $this->authorize('update', $brand);
        // Es una consulta en segundo plano: no debe gastar el aviso flash (p. ej. «Plantilla guardada.») que una
        // redirección acaba de dejar para la siguiente página, o el aviso se pierde si esta petición se cuela entre ambas.
        $request->session()->reflash();

        return response()->json(['errors' => $this->posts->validate($request->user(), $brand, $request->composerPayload($brand, $request->editingPost($brand)))]);
    }

    /** Programada -> al calendario, en la semana de la publicacion; borrador -> sigue en el compositor. */
    private function afterSave(Post $post, string $scheduledMessage, bool $publishedNow = false): RedirectResponse
    {
        if ($post->status->value === 'borrador' || $post->scheduled_at === null) {
            return redirect()->route('posts.edit', $post)->with('success', 'Borrador guardado.');
        }

        $brand = $post->brand;

        return redirect()->route('calendar.index', [
            'brand_id' => $brand->uuid,
            'view' => 'week',
            'date' => $post->scheduled_at->copy()->setTimezone($brand->timezone ?: 'UTC')->format('Y-m-d'),
        ])->with('success', $scheduledMessage)->with('publishing_post_id', $publishedNow ? $post->uuid : null);
    }

    private function compose(Request $request, Brand $brand, ?Post $post, array $initialMedia = []): Response
    {
        $user = $request->user();
        $initialScheduledAt = null;
        $bestTimeNotice = null;
        if ($post === null && $request->query->has('best_time')) {
            $suggested = $request->query('best_time');
            $at = is_string($suggested) ? LocalDateTime::parseUnique($suggested, $brand->timezone ?: 'UTC') : null;
            if ($at !== null && $at->gt(now())) {
                $initialScheduledAt = $suggested;
            } else {
                $bestTimeNotice = 'La fecha sugerida del enlace no es válida. Elige otra fecha o consulta Mejor hora.';
            }
        }

        return Inertia::render('Posts/Compose', [
            'brand' => (['id' => $brand->uuid] + $brand->only(['name', 'timezone'])),
            'initialMedia' => $initialMedia,
            'initialScheduledAt' => $initialScheduledAt,
            'bestTimeNotice' => $bestTimeNotice,
            'accounts' => $this->accounts->listForBrand($user, $brand)->map(fn (SocialAccount $a) => [
                'id' => $a->uuid,
                'network' => $a->network->value,
                'network_label' => $a->network->label(),
                'name' => $a->name,
                'username' => $a->username,
                'status' => $a->status,
                'audio' => AudioCapabilities::forAccount($a),
                'instagram_presets' => $a->network === Network::Instagram ? InstagramPostOptions::capabilities() : null,
                'linkedin' => $a->network === Network::LinkedIn ? LinkedInPostOptions::capabilities($a) : null,
                'pinterest' => $a->network === Network::Pinterest ? PinterestPostOptions::capabilities($a) : null,
                'visibilities' => $a->network === Network::Mastodon ? MastodonPostOptions::capabilities() : null,
                // Limites propios de la cuenta (Mastodon: los de su instancia): mandan sobre `limits` del tipo en contadores y avisos.
                'limits' => $a->network === Network::Mastodon ? MastodonLimits::forComposer($a) : null,
                'instagram_audio' => $a->network === Network::Instagram ? [
                    'available' => InstagramAudio::unavailableReason($a) === null,
                    'reason' => InstagramAudio::unavailableReason($a),
                ] : null,
                'direct_post' => $a->network === Network::TikTok && TikTokPublisher::directPost($a),
                'publishing_notice' => match (true) {
                    $a->network !== Network::TikTok => null,
                    TikTokPublisher::directPost($a) => 'El contenido se publica directamente en tu perfil de TikTok con la visibilidad que elijas.',
                    default => 'El contenido se envía como borrador a tu bandeja de TikTok. Termina de publicarlo en la app.',
                },
                // Primer comentario (C-01b): YouTube lo necesita el permiso `youtube.force-ssl`; sin el, el canal debe reconectarse.
                'can_comment' => match ($a->network) {
                    Network::YouTube => YouTubeComments::canComment($a),
                    Network::LinkedIn => LinkedInPublisher::canComment($a),
                    default => true,
                },
                // Motivo visible cuando el primer comentario esta desactivado en esta cuenta (LinkedIn perfil sin r_member_social).
                'comment_note' => $a->network === Network::LinkedIn ? LinkedInPublisher::commentNote($a) : null,
                // Red apagada en esta instalacion (p. ej. BLUESKY_ENABLED=false): la cuenta sigue conectada pero no se puede elegir.
                'available' => $a->network->isAvailable(),
            ])->values(),
            // Tipos por red con sus limitaciones (T-21): el formulario las avisa al elegir el tipo.
            'contentTypes' => collect(Network::cases())->mapWithKeys(fn (Network $n) => [
                $n->value => array_map(fn (ContentType $t) => [
                    'value' => $t->value,
                    'label' => $t->label(),
                    'description' => $t->description(),
                    'limitations' => $t->limitations(),
                ], array_values(array_filter(ContentType::forNetwork($n), fn (ContentType $t) => $t->isOffered()))),
            ]),
            // Nombre de todos los tipos (incluidos los que ya no se ofrecen): un post guardado con uno de ellos lo muestra tal cual.
            'typeLabels' => collect(ContentType::cases())->mapWithKeys(fn (ContentType $t) => [$t->value => $t->label()]),
            // Maximos de texto y hashtags por tipo (de `media_specs`): los contadores del cliente usan los del servidor.
            'limits' => collect(ContentType::cases())->filter->isOffered()->mapWithKeys(function (ContentType $t) {
                $text = $this->validator->spec($t)['text'];

                // `count` solo viaja si no es el modo por defecto (chars): el cliente cuenta grafemas (Bluesky) o la regla de Threads.
                $mode = $text['count'] ?? TextLength::CHARS;

                return [$t->value => ['max_chars' => $text['max'], 'max_hashtags' => $text['max_hashtags'] ?? null]
                    + ($mode !== TextLength::CHARS ? ['count' => $mode] : [])
                    + (isset($text['advise_hashtags']) ? ['advise_hashtags' => $text['advise_hashtags']] : [])];
            }),
            // Que metadatos de media admite cada tipo (T-17): el panel «Personalizar media» solo ofrece alt y portada donde la red los publica.
            'mediaMeta' => collect(ContentType::cases())->filter->isOffered()->mapWithKeys(fn (ContentType $t) => [$t->value => ['alt' => TargetMedia::supportsAlt($t), 'cover' => TargetMedia::supportsCover($t)]]),
            'altMax' => TargetMedia::ALT_MAX,
            // Maximo del primer comentario por tipo (`media_specs`); los tipos que no lo admiten (TikTok, Stories) no aparecen (C-01b).
            'firstCommentMax' => collect(ContentType::cases())->filter->isOffered()
                ->mapWithKeys(fn (ContentType $t) => [$t->value => config("media_specs.types.{$t->value}.first_comment.max")])->filter(),
            // Google Picker (C-04b): sin `GOOGLE_PICKER_API_KEY`, `GOOGLE_PICKER_APP_ID` (con `drive.file` el Picker necesita `setAppId`; sin el el
            // fichero elegido da 404) o client id no se expone nada y la UI no muestra el boton. La clave del Picker es publica por diseno
            // (se restringe por dominio en Google Cloud); el token de Drive nunca pasa por aqui.
            'drivePicker' => DriveFileSource::pickerConfigured() ? [
                'api_key' => config('services.google.picker_api_key'),
                'app_id' => config('services.google.picker_app_id'),
                'client_id' => config('services.google.client_id'),
            ] : null,
            // Giphy (C-04b): solo un booleano. Sin `GIPHY_API_KEY` el boton «GIF» no aparece; la clave nunca llega a la pagina.
            'giphy' => ['enabled' => GiphyClient::configured()],
            'presets' => $this->presets->forBrand($user, $brand), // interruptores recordados por red: valores iniciales al activar una red
            'savedTexts' => $this->savedTexts->forBrand($user, $brand->id), // textos guardados de la marca + «Todas las marcas» (C-01a)
            // Campañas de la marca para el selector (C-03): las activas y, al editar, la del post aunque esté archivada.
            'campaigns' => $this->campaigns->listForBrand($user, $brand->id)
                ->filter(fn (Campaign $c) => ! $c->isArchived() || ($post && $c->id === $post->campaign_id))
                ->map(fn (Campaign $c) => ['id' => $c->uuid, 'name' => $c->name, 'color' => $c->color, 'archived' => $c->isArchived()])->values(),
            'post' => $post ? $this->details->present($post) : null,
            'csrfToken' => fn () => $request->session()->token(),
        ]);
    }
}
