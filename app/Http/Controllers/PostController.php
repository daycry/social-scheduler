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
use App\Http\Requests\PostRequest;
use App\Models\Brand;
use App\Models\Campaign;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Services\AudioCapabilities;
use App\Services\CampaignService;
use App\Services\ComposerPresetService;
use App\Services\Media\DriveFileSource;
use App\Services\Media\GiphyClient;
use App\Services\MediaValidator;
use App\Services\Posts\PostDuplicator;
use App\Services\PostService;
use App\Services\SavedTextService;
use App\Services\SocialAccountService;
use App\Support\LocalDateTime;
use App\Support\PublicId;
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
        private readonly SocialAccountService $accounts,
        private readonly MediaValidator $validator,
        private readonly ComposerPresetService $presets,
        private readonly SavedTextService $savedTexts,
        private readonly CampaignService $campaigns,
    ) {}

    public function create(Request $request, Brand $brand): Response
    {
        $this->authorize('update', $brand);

        return $this->compose($request, $brand, null);
    }

    public function store(PostRequest $request, Brand $brand): RedirectResponse
    {
        $this->authorize('update', $brand);

        try {
            $post = $this->posts->create($request->user(), $brand, PostRequest::internalPayload($request->user(), $request->validated()));
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        // Interruptores recordados por (marca, red): solo desde el compositor web (el MCP no los escribe).
        $this->presets->remember($request->user(), $brand, $post->targets);

        return $this->afterSave($post, $request->boolean('publish_now') ? $this->publishingMessage($post) : 'Publicacion programada.', $request->boolean('publish_now'));
    }

    public function edit(Request $request, Post $post): Response
    {
        $this->authorize('update', $post);

        return $this->compose($request, Brand::withoutUserScope()->findOrFail($post->brand_id), $post);
    }

    public function duplicate(Request $request, Post $post, PostDuplicator $duplicator): RedirectResponse
    {
        $this->authorize('update', $post);
        $data = $request->validateWithBag('duplicate', ['brand_id' => ['sometimes', 'required', PublicId::FORMAT]]);
        $brands = Brand::ownedBy($request->user()->id);
        $brand = isset($data['brand_id']) ? $brands->where('uuid', $data['brand_id'])->firstOrFail() : $brands->findOrFail($post->brand_id);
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
            $post = $this->posts->update($request->user(), $post, PostRequest::internalPayload($request->user(), $request->validated()));
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $this->presets->remember($request->user(), Brand::withoutUserScope()->findOrFail($post->brand_id), $post->targets);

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
    public function updateNotes(Request $request, Post $post): RedirectResponse
    {
        $this->authorize('update', $post);

        $data = $request->validate(['notes' => ['nullable', 'string', 'max:'.PostRequest::NOTES_MAX]]);
        $this->posts->updateNotes($request->user(), $post, $data['notes'] ?? null);

        return back()->with('success', 'Notas guardadas.');
    }

    /**
     * Campaña del post (C-03): metadato como las notas, asignable o quitable aunque el post ya tenga destinos publicados o en
     * vuelo. Misma marca, campaña no archivada; la carrera con un borrado de la campaña vuelve como error de validacion.
     */
    public function updateCampaign(Request $request, Post $post): RedirectResponse
    {
        $this->authorize('update', $post);

        $data = $request->validate(['campaign_id' => ['present', 'nullable', PublicId::FORMAT]]);

        try {
            $this->posts->updateCampaign($request->user(), $post, $data['campaign_id'] === null ? null : PublicId::resolve(Campaign::ownedBy($request->user()->id), $data['campaign_id'], 'campaign_id'));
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
    public function validatePost(PostRequest $request, Brand $brand): JsonResponse
    {
        $this->authorize('update', $brand);
        // Es una consulta en segundo plano: no debe gastar el aviso flash (p. ej. «Plantilla guardada.») que una
        // redirección acaba de dejar para la siguiente página, o el aviso se pierde si esta petición se cuela entre ambas.
        $request->session()->reflash();

        return response()->json(['errors' => $this->posts->validate($request->user(), $brand, PostRequest::internalPayload($request->user(), $request->validated()))]);
    }

    /** Programada -> al calendario, en la semana de la publicacion; borrador -> sigue en el compositor. */
    private function afterSave(Post $post, string $scheduledMessage, bool $publishedNow = false): RedirectResponse
    {
        if ($post->status->value === 'borrador' || $post->scheduled_at === null) {
            return redirect()->route('posts.edit', $post)->with('success', 'Borrador guardado.');
        }

        $brand = Brand::withoutUserScope()->findOrFail($post->brand_id);

        return redirect()->route('calendar.index', [
            'brand_id' => $brand->uuid,
            'view' => 'week',
            'date' => $post->scheduled_at->copy()->setTimezone($brand->timezone ?: 'UTC')->format('Y-m-d'),
        ])->with('success', $scheduledMessage)->with('publishing_post_id', $publishedNow ? $post->uuid : null);
    }

    private function compose(Request $request, Brand $brand, ?Post $post): Response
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
            'post' => $post ? $this->postProps($post) : null,
            'csrfToken' => fn () => $request->session()->token(),
        ]);
    }

    private function studioOriginUrl(Post $post): ?string
    {
        if ($post->design_export_id === null) {
            return null;
        }

        $designId = $post->designExport()->where('user_id', $post->user_id)->where('brand_id', $post->brand_id)
            ->whereHas('design', fn ($design) => $design->where('user_id', $post->user_id)
                ->where('brand_id', $post->brand_id)->whereNull('deleted_at'))
            ->with('design:id,uuid')->first()?->design?->uuid;

        return $designId === null ? null : route('studio.designs.edit', [
            'design' => $designId, 'brand_id' => $post->brand?->uuid, 'post_id' => $post->uuid,
        ]);
    }

    /** @return array<string, mixed> */
    private function postProps(Post $post): array
    {
        $brand = Brand::withoutUserScope()->findOrFail($post->brand_id);
        $post->loadMissing(['targets.account', 'targets.mediaItems', 'campaign', 'series']);
        $targets = $post->targets;
        $assets = MediaAsset::ownedBy($post->user_id)
            ->whereIn('id', $targets->flatMap(fn (PostTarget $t) => collect($t->media ?? [])->flatMap(fn ($m) => [$m['id'], $m['cover_id']]))->filter()->unique())->get();
        $mediaUuids = $assets->pluck('uuid', 'id')->all();

        return [
            'id' => $post->uuid,
            'text' => $post->text,
            'notes' => $post->notes,
            'campaign_id' => $post->campaign?->uuid,
            'approval_status' => $post->approval_status,
            'approval_comment' => $post->approval_comment,
            'series_id' => $post->series?->uuid,
            'studio_origin_url' => $this->studioOriginUrl($post),
            'status' => $post->status->value,
            'status_label' => $post->status->label(),
            // Valor de <input type="datetime-local"> en la zona de la marca.
            'scheduled_at' => $post->scheduled_at?->copy()->setTimezone($brand->timezone ?: 'UTC')->format('Y-m-d\TH:i'),
            'editable' => ! $targets->contains(fn (PostTarget $t) => $t->status->isInFlight() || $t->status->isFinal()),
            'media' => $post->media()->get()->map->toPublicArray()->values(),
            // Archivos que usa la media propia de algun destino (y sus portadas): el cliente los resuelve por id para mostrarlos (T-17).
            'target_media_assets' => $assets->map->toPublicArray()->values(),
            'targets' => $targets->map(fn (PostTarget $t) => [
                'id' => $t->uuid,
                'account_id' => $t->account?->uuid,
                'content_type' => $t->content_type->value,
                'text' => $t->text, // texto propio del destino (null = vinculado a la plantilla)
                'manual' => (bool) $t->manual, // publicacion manual (T-19): no se envia a la red
                'media' => TargetMedia::publicReferences($t->media, $mediaUuids), // media propia del destino: null = hereda la comun; lista {id, alt, cover_id} (T-17)
                'options' => $t->options ?? new \stdClass,
                'status' => $t->status->value,
                'status_label' => $t->status->label(),
                'error_message' => $t->error_message,
                'status_note' => $t->status_note,
                'external_url' => $t->external_url,
                // Primer comentario (C-01b) y su estado, independiente del estado de publicacion.
                'first_comment' => $t->first_comment,
                'first_comment_status' => $t->first_comment_status?->value,
                'first_comment_status_label' => $t->first_comment_status?->label(),
                'first_comment_error' => $t->first_comment_error,
                'first_comment_may_exist' => $t->first_comment_sent_at !== null,
            ])->values(),
        ];
    }
}
