<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListMediaRequest;
use App\Http\Requests\PostRequest;
use App\Http\Requests\Studio\AttachAssetRequest;
use App\Http\Requests\Studio\DuplicateDesignRequest;
use App\Http\Requests\Studio\EditorRequest;
use App\Http\Requests\Studio\ExportPostRequest;
use App\Http\Requests\Studio\FolderNameRequest;
use App\Http\Requests\Studio\ListDesignsApiRequest;
use App\Http\Requests\Studio\ListExportsRequest;
use App\Http\Requests\Studio\MoveDesignRequest;
use App\Http\Requests\Studio\StoreDesignApiRequest;
use App\Http\Requests\Studio\UpdateDesignRequest;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignFolder;
use App\Services\AuditLog;
use App\Services\ExternalAccess;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioAvControl;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioDesignRemoval;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioFrames;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioSharedFiles;
use App\Services\Studio\StudioTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudioApiController extends Controller
{
    public function __construct(private readonly StudioService $studio, private readonly StudioAssets $assets, private readonly StudioExports $exports, private readonly StudioCollab $collab, private readonly StudioSharedFiles $shared, private readonly StudioEditor $editor) {}

    public function index(ListDesignsApiRequest $request, Brand $brand): JsonResponse
    {
        return response()->json($this->studio->designs($request->user(), $brand, $this->studio->resolveFolder($request->user(), $brand->id, $request->validated())));
    }

    public function templates(StudioTemplates $templates): JsonResponse
    {
        return response()->json(['templates' => $templates->catalog()]);
    }

    public function store(StoreDesignApiRequest $request, Brand $brand, StudioTemplates $templates): JsonResponse
    {
        $data = $this->studio->resolveFolder($request->user(), $brand->id, $request->all());
        if ($request->has('template')) {
            $data['document'] = $templates->document($request->user(), $brand, $request->validated('template'));
        }

        return response()->json($this->studio->present($request->user(), $this->studio->create($request->user(), $brand, $data), true), 201);
    }

    public function show(EditorRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->editor->api($request->user(), $design, $request->exportsPage()));
    }

    public function sharedResources(ListMediaRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->shared->page($request->user(), $design, $request->validated(), api: true));
    }

    public function sharedAsset(Request $request, Design $design, string $media): StreamedResponse
    {
        $role = $this->collab->role($request->user(), $design);
        $owner = $this->collab->authorize($request->user(), $design, 'view');

        return $this->shared->asset($owner, $design, $role, $media, $request);
    }

    public function sharedFont(Request $request, Design $design, string $font): StreamedResponse
    {
        $role = $this->collab->role($request->user(), $design);
        $owner = $this->collab->authorize($request->user(), $design, 'view');

        return $this->shared->font($owner, $design, $role, $font, $request);
    }

    public function update(UpdateDesignRequest $request, Design $design): JsonResponse
    {

        return response()->json($this->studio->present($request->user(), $this->studio->update($request->user(), $design, $request->except('folder_id')), true));
    }

    public function destroy(Request $request, Design $design): JsonResponse
    {
        $this->studio->archive($request->user(), $design);

        return response()->json(['archived' => true]);
    }

    public function duplicate(DuplicateDesignRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->studio->present($request->user(), $this->studio->duplicate($request->user(), $design, $request->validated('name')), true), 201);
    }

    public function restore(Request $request, Design $design): JsonResponse
    {
        return response()->json($this->studio->present($request->user(), $this->studio->restore($request->user(), $design), true));
    }

    public function forceDestroy(Request $request, Design $design, StudioDesignRemoval $removal): JsonResponse
    {
        $removal->forever($request->user(), $design);

        return response()->json(['deleted' => true]);
    }

    public function releaseTemplate(Request $request, Design $design): JsonResponse
    {
        return response()->json(['design' => $this->studio->present($request->user(), $this->studio->releaseTemplate($request->user(), $design), true)]);
    }

    public function automation(Request $request, Design $design, string $operation, StudioAutomation $automation): JsonResponse
    {
        return response()->json($automation->perform($request->user(), $design, $operation, $request->all(), true),
            in_array($operation, ['resize', 'apply-kit'], true) ? 200 : 201);
    }

    public function kit(Request $request, Brand $brand): JsonResponse
    {
        return response()->json($this->studio->kit($request->user(), $brand));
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

    public function updateKit(Request $request, Brand $brand): JsonResponse
    {
        return response()->json($this->studio->updateKit($request->user(), $brand, $request->all()));
    }

    public function assets(ListMediaRequest $request, Brand $brand): JsonResponse
    {
        return response()->json($this->assets->page($request->user(), $brand, $request->validated(), true));
    }

    public function attachAsset(AttachAssetRequest $request, Brand $brand): JsonResponse
    {
        $asset = $this->assets->attachByUuid($request->user(), $brand, $request->validated('media_id'));

        return response()->json(['asset' => $this->assets->present($brand, $asset) + ['file_url' => route('api.studio.assets.file', ['brand' => $brand, 'media' => $asset->uuid], false)]], 201);
    }

    public function assetFile(Request $request, Brand $brand, string $media): StreamedResponse
    {
        return $this->assets->file($request->user(), $brand, $media, $request);
    }

    public function exports(ListExportsRequest $request, Design $design): JsonResponse
    {
        $data = $request->validated();
        $history = $this->exports->paginated($request->user(), $design, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 50));

        return response()->json(['exports' => $this->exports->presentMany($request->user(), $history->getCollection()), 'pagination' => $this->exports->pageMetadata($history)]);
    }

    public function export(Request $request, Design $design, StudioFrames $frames, StudioRenderer $renderer): JsonResponse
    {
        $frames->assertJsonList($request);
        $export = $renderer->export($request->user(), $design, $request->all());

        return response()->json($this->exports->present($request->user(), $export), 202);
    }

    public function showExport(Request $request, DesignExport $export): JsonResponse
    {
        return response()->json($this->exports->present($request->user(), $export));
    }

    public function cancelExport(Request $request, DesignExport $export, StudioAvControl $avControl): JsonResponse
    {
        $current = $avControl->cancel($request->user(), $export);

        return response()->json($this->exports->present($request->user(), $current));
    }

    public function retryExport(Request $request, DesignExport $export, StudioAvControl $avControl): JsonResponse
    {
        $current = $avControl->retry($request->user(), $export);

        return response()->json($this->exports->present($request->user(), $current), 202);
    }

    public function createPost(ExportPostRequest $request, DesignExport $export, AuditLog $audit): JsonResponse
    {
        $payload = PostRequest::internalPayload($request->user(), $request->validated('payload'));
        $audit->rejections($request->user(), 'create_post', 'design_export', $export->id, $export->brand_id, fn () => ExternalAccess::assertTargets($request->user(), $payload['targets'] ?? []));
        $post = $this->exports->createPost($request->user(), $export, $payload);

        return response()->json(['post' => ['id' => $post->uuid, 'status' => $post->status->value, 'edit_url' => route('posts.edit', $post, absolute: false)]], 201);
    }
}
