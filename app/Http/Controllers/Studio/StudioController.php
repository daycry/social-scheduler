<?php

namespace App\Http\Controllers\Studio;

use App\Exceptions\PostValidationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListMediaRequest;
use App\Http\Requests\Studio\AttachAssetRequest;
use App\Http\Requests\Studio\DuplicateDesignRequest;
use App\Http\Requests\Studio\EditorRequest;
use App\Http\Requests\Studio\ExportPostRequest;
use App\Http\Requests\Studio\FolderNameRequest;
use App\Http\Requests\Studio\FromImageRequest;
use App\Http\Requests\Studio\ListDesignsRequest;
use App\Http\Requests\Studio\ListExportsRequest;
use App\Http\Requests\Studio\MoveDesignRequest;
use App\Http\Requests\Studio\SaveExportResourcesRequest;
use App\Http\Requests\Studio\UpdateDesignRequest;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignFolder;
use App\Services\Media\MediaThumbnails;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioAvControl;
use App\Services\Studio\StudioBatchExport;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioDesignRemoval;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioFrames;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioSharedFiles;
use App\Services\Studio\StudioThumbnails;
use App\Support\CurrentBrand;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class StudioController extends Controller
{
    private const WITHOUT_BRAND = ['brand' => null, 'designs' => ['designs' => [], 'has_more' => false, 'next_cursor' => null, 'total' => 0], 'folders' => [], 'filters' => []];

    public function __construct(private readonly StudioService $studio, private readonly StudioAssets $assets, private readonly StudioExports $exports, private readonly StudioCollab $collab, private readonly StudioSharedFiles $shared, private readonly StudioEditor $editor) {}

    public function index(ListDesignsRequest $request, StudioThumbnails $thumbnails): Response|JsonResponse
    {
        $brand = CurrentBrand::resolve($request);
        if ($brand === null) {
            return Inertia::render('Studio/Index', self::WITHOUT_BRAND + ['shared' => $this->collab->sharedWith($request->user())]);
        }

        return $this->indexBrand($request, $brand, $thumbnails);
    }

    public function indexBrand(ListDesignsRequest $request, Brand $brand, StudioThumbnails $thumbnails): Response|JsonResponse
    {
        $filters = $request->expectsJson() ? $request->validated() : $request->safe()->except('templates');
        $props = $this->listing($request, $brand, $thumbnails, $filters) + ['shared' => $this->collab->sharedWith($request->user())];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Studio/Index', $props);
    }

    public function templates(ListDesignsRequest $request, StudioThumbnails $thumbnails): Response
    {
        $brand = CurrentBrand::resolve($request);
        if ($brand === null) {
            return Inertia::render('Studio/Templates', self::WITHOUT_BRAND);
        }

        return Inertia::render('Studio/Templates', $this->listing($request, $brand, $thumbnails, $request->safe()->only(['query', 'cursor', 'limit']), ['templates' => true])
            + ['templateKit' => (object) $this->studio->systemTemplateKit($request->user(), $brand)]);
    }

    /** Listado de la marca con sus filtros visibles; `$fixed` son condiciones propias de la página. */
    private function listing(Request $request, Brand $brand, StudioThumbnails $thumbnails, array $filters, array $fixed = []): array
    {
        $user = $request->user();
        $designs = $this->studio->designs($user, $brand, $this->studio->resolveFolder($user, $brand->id, $filters + $fixed), withTotal: ! $request->expectsJson());
        $designs['designs'] = $thumbnails->decorate($user, $designs['designs']);

        return $this->editor->brandProps($user, $brand) + ['designs' => $designs, 'filters' => $filters];
    }

    public function store(Request $request, Brand $brand): JsonResponse|RedirectResponse
    {
        $design = $this->studio->create($request->user(), $brand, $this->studio->resolveFolder($request->user(), $brand->id, $request->all()));
        $message = 'Diseño creado.';

        return $request->expectsJson()
            ? response()->json(['design' => $this->studio->present($request->user(), $design), 'message' => $message], 201)
            : redirect()->route('studio.designs.edit', $design)->with('success', $message);
    }

    public function fromImage(FromImageRequest $request, Brand $brand): RedirectResponse
    {
        try {
            $design = $this->studio->openFromImage($request->user(), $brand, $request->validated());
        } catch (HttpExceptionInterface $e) {
            if ($request->expectsJson() || $e->getStatusCode() !== 409) {
                throw $e;
            }

            return redirect()->route('studio.designs.index', $brand)->with('error', 'El diseño se está abriendo en otra pestaña.');
        } catch (PostValidationException|ValidationException|ModelNotFoundException $e) {
            if ($e instanceof PostValidationException) {
                $e = ValidationException::withMessages($e->errors());
            }
            if ($request->expectsJson()) {
                throw $e;
            }
            $message = $e instanceof ValidationException ? $e->validator->errors()->first() : 'La imagen ya no está disponible.';

            return redirect()->route('studio.designs.index', $brand)->with('error', $message);
        }

        return redirect()->route('studio.designs.edit', $design);
    }

    public function show(EditorRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->editor->web($request->user(), $design, $request->exportsPage()));
    }

    public function edit(EditorRequest $request, Design $design): Response
    {
        $props = $this->editor->web($request->user(), $design, $request->exportsPage());

        if ($props['access']['is_owner']) {
            // Las props compartidas de Inertia leen la petición original, no el FormRequest.
            CurrentBrand::align(request(), (int) $design->brand_id);
        }

        $postId = $request->validated('post_id');
        if ($postId !== null && $props['access']['is_owner']) {
            $props['source_post_id'] = $this->exports->sourcePost($request->user(), $design, $postId);
            $props['source_post_unavailable'] = $props['source_post_id'] === null;
        }

        // Lectores y comentaristas revisan el diseño sin el editor: no pueden modificar nada, y el servidor lo impide igualmente.
        return Inertia::render($props['access']['can_edit'] ? 'Studio/Editor' : 'Studio/Review', $props);
    }

    public function sharedResources(ListMediaRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->shared->page($request->user(), $design, $request->validated()));
    }

    public function sharedThumbnail(Request $request, Design $design, string $media, MediaThumbnails $thumbnails): \Symfony\Component\HttpFoundation\Response
    {
        return $thumbnails->response($request, $this->shared->editorAsset($request->user(), $design, $media));
    }

    public function sharedAsset(Request $request, Design $design, string $media): StreamedResponse
    {
        $role = $this->collab->role($request->user(), $design);
        $owner = $this->collab->authorize($request->user(), $design, 'view');

        return $this->shared->asset($owner, $design, $role, $media, $request->header('Range'));
    }

    public function sharedFont(Request $request, Design $design, string $font): StreamedResponse
    {
        $role = $this->collab->role($request->user(), $design);
        $owner = $this->collab->authorize($request->user(), $design, 'view');

        return $this->shared->font($owner, $design, $role, $font);
    }

    public function update(UpdateDesignRequest $request, string $design): JsonResponse|RedirectResponse
    {
        $design = Design::query()->visibleTo($request->user()->id)->withoutDocument()->where('uuid', $design)->firstOrFail();
        $design = $this->studio->update($request->user(), $design, $request->except('folder_id'));

        return $request->expectsJson() ? response()->json(['design' => $this->studio->saved($design)])
            : redirect()->route('studio.designs.edit', $design)->with('success', 'Diseño guardado.');
    }

    public function destroy(Request $request, Design $design): JsonResponse|RedirectResponse
    {
        $this->studio->archive($request->user(), $design);

        return $request->expectsJson() ? response()->json(['archived' => true]) : redirect()->route('studio.index', ['brand_id' => $design->brand?->uuid]);
    }

    public function duplicate(DuplicateDesignRequest $request, Design $design): JsonResponse|RedirectResponse
    {
        $copy = $this->studio->duplicate($request->user(), $design, $request->validated('name'));

        return $request->expectsJson() ? response()->json(['design' => $this->studio->present($request->user(), $copy)], 201)
            : redirect()->route('studio.designs.edit', $copy);
    }

    public function restore(Request $request, Design $design): JsonResponse|RedirectResponse
    {
        $restored = $this->studio->restore($request->user(), $design);

        return $request->expectsJson() ? response()->json(['design' => $this->studio->present($request->user(), $restored)])
            : redirect()->route('studio.index', ['brand_id' => $design->brand?->uuid]);
    }

    public function forceDestroy(Request $request, Design $design, StudioDesignRemoval $removal): JsonResponse
    {
        $removal->forever($request->user(), $design);

        return response()->json(['deleted' => true]);
    }

    public function releaseTemplate(Request $request, Design $design): JsonResponse
    {
        return response()->json(['design' => $this->studio->present($request->user(), $this->studio->releaseTemplate($request->user(), $design))]);
    }

    public function automation(Request $request, Design $design, string $operation, StudioAutomation $automation): JsonResponse
    {
        return response()->json($automation->perform($request->user(), $design, $operation, $request->all()),
            in_array($operation, ['resize', 'apply-kit'], true) ? 200 : 201);
    }

    public function kit(Request $request, Brand $brand): JsonResponse
    {
        return response()->json(['kit' => $this->studio->kit($request->user(), $brand)]);
    }

    public function updateKit(Request $request, Brand $brand): JsonResponse
    {
        return response()->json(['kit' => $this->studio->updateKit($request->user(), $brand, $request->all())]);
    }

    public function attachAsset(AttachAssetRequest $request, Brand $brand): JsonResponse
    {
        $asset = $this->assets->attachByUuid($request->user(), $brand, $request->validated('media_id'));

        return response()->json(['asset' => $this->assets->present($brand, $asset)], 201);
    }

    public function assetFile(Request $request, Brand $brand, string $media): StreamedResponse
    {
        return $this->assets->file($request->user(), $brand, $media, $request->header('Range'));
    }

    public function folders(Request $request, Brand $brand): JsonResponse
    {
        return response()->json(['folders' => $this->studio->folders($request->user(), $brand)]);
    }

    public function storeFolder(FolderNameRequest $request, Brand $brand): JsonResponse
    {
        return response()->json(['folder' => $this->studio->createFolder($request->user(), $brand, $request->validated('name'))], 201);
    }

    public function updateFolder(FolderNameRequest $request, DesignFolder $folder): JsonResponse
    {
        return response()->json(['folder' => $this->studio->renameFolder($request->user(), $folder, $request->validated('name'))]);
    }

    public function destroyFolder(Request $request, DesignFolder $folder): JsonResponse
    {
        return response()->json(['deleted' => true, 'designs_moved' => $this->studio->deleteFolder($request->user(), $folder)]);
    }

    public function moveDesign(MoveDesignRequest $request, Design $design): JsonResponse
    {
        $moved = $this->studio->moveDesign($request->user(), $design, $this->studio->resolveFolder($request->user(), $design->brand_id, $request->validated())['folder_id']);

        return response()->json(['design' => ['id' => $moved->uuid, 'folder_id' => $moved->folder?->uuid]]);
    }

    public function exports(ListExportsRequest $request, Design $design): JsonResponse
    {
        $data = $request->validated();
        $history = $this->exports->paginated($request->user(), $design, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 50));

        return response()->json(['exports' => $this->exports->presentMany($request->user(), $history->getCollection()), 'pagination' => $this->exports->pageMetadata($history)]);
    }

    public function registerExport(Request $request, Design $design, StudioFrames $frames): JsonResponse
    {
        $frames->assertJsonList($request);
        $export = $this->exports->register($request->user(), $design, $request->all());

        return response()->json(['export' => $this->exports->present($request->user(), $export)], 201);
    }

    public function showExport(Request $request, DesignExport $export): JsonResponse
    {
        return response()->json(['export' => $this->exports->present($request->user(), $export)]);
    }

    public function renderExport(Request $request, Design $design, StudioFrames $frames, StudioRenderer $renderer): JsonResponse
    {
        $frames->assertJsonList($request);
        $export = $renderer->export($request->user(), $design, $request->all());

        return response()->json(['export' => $this->exports->present($request->user(), $export)], 202);
    }

    public function batchExport(Request $request, Design $design, StudioBatchExport $batch): JsonResponse
    {
        return response()->json($batch->start($request->user(), $design, $request->all()), 202);
    }

    public function cancelExport(Request $request, DesignExport $export, StudioAvControl $avControl): JsonResponse
    {
        $current = $avControl->cancel($request->user(), $export);

        return response()->json(['export' => $this->exports->present($request->user(), $current)]);
    }

    public function retryExport(Request $request, DesignExport $export, StudioAvControl $avControl): JsonResponse
    {
        $current = $avControl->retry($request->user(), $export);

        return response()->json(['export' => $this->exports->present($request->user(), $current)], 202);
    }

    public function saveResources(SaveExportResourcesRequest $request, DesignExport $export): JsonResponse
    {
        $this->exports->saveResources($request->user(), $export);

        return response()->json(['saved' => true]);
    }

    public function createPost(ExportPostRequest $request, DesignExport $export): JsonResponse|RedirectResponse
    {
        $post = $this->exports->createWebPost($request->user(), $export, $request->validated('payload'));

        return $request->expectsJson() ? response()->json(['post' => ['id' => $post->uuid, 'status' => $post->status->value, 'edit_url' => route('posts.edit', $post, absolute: false)]], $request->filled('post_id') ? 200 : 201)
            : redirect()->route('posts.edit', $post);
    }
}
