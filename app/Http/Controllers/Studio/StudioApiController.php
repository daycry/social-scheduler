<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\PostRequest;
use App\Http\Requests\Studio\AttachAssetRequest;
use App\Http\Requests\Studio\DuplicateDesignRequest;
use App\Http\Requests\Studio\EditorRequest;
use App\Http\Requests\Studio\FolderNameRequest;
use App\Http\Requests\Studio\ListDesignsApiRequest;
use App\Http\Requests\Studio\ListExportsRequest;
use App\Http\Requests\Studio\MoveDesignRequest;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\DesignFolder;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioAutomation;
use App\Services\Studio\StudioAvControl;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioExports;
use App\Services\Studio\StudioFrames;
use App\Services\Studio\StudioRenderer;
use App\Services\Studio\StudioService;
use App\Services\Studio\StudioSharedFiles;
use App\Support\PublicId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudioApiController extends Controller
{
    public function __construct(private readonly StudioService $studio, private readonly StudioAssets $assets, private readonly StudioExports $exports, private readonly StudioCollab $collab, private readonly StudioSharedFiles $shared, private readonly StudioEditor $editor) {}

    public function index(ListDesignsApiRequest $request, Brand $brand): JsonResponse
    {
        return response()->json($this->studio->designs($request->user(), $brand, PublicId::resolveFields($request->validated(), DesignFolder::ownedBy($request->user()->id)->where('brand_id', $brand->id), ['folder_id'])));
    }

    public function store(Request $request, Brand $brand): JsonResponse
    {
        return response()->json($this->studio->present($request->user(), $this->studio->create($request->user(), $brand, PublicId::resolveFields($request->all(), DesignFolder::ownedBy($request->user()->id)->where('brand_id', $brand->id), ['folder_id'])), true), 201);
    }

    public function show(EditorRequest $request, Design $design): JsonResponse
    {
        return response()->json($this->editor->api($request->user(), $design, $request->exportsPage()));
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

    public function update(Request $request, Design $design): JsonResponse
    {
        $request->validate(['folder_id' => ['nullable', PublicId::FORMAT]]);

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
        $moved = $this->studio->moveDesign($request->user(), $design, PublicId::resolve(DesignFolder::ownedBy($request->user()->id)->where('brand_id', $design->brand_id), $request->validated('folder_id'), 'folder_id'));

        return response()->json(['design' => ['id' => $moved->uuid, 'folder_id' => $moved->folder?->uuid]]);
    }

    public function updateKit(Request $request, Brand $brand): JsonResponse
    {
        return response()->json($this->studio->updateKit($request->user(), $brand, $request->all()));
    }

    public function assets(Request $request, Brand $brand): JsonResponse
    {
        return response()->json(['assets' => $this->editor->apiAssets($request->user(), $brand)]);
    }

    public function attachAsset(AttachAssetRequest $request, Brand $brand): JsonResponse
    {
        $asset = $this->assets->attach($request->user(), $brand, MediaAsset::ownedBy($request->user()->id)->where('uuid', $request->validated('media_id'))->firstOrFail()->id);

        return response()->json(['asset' => $this->assets->present($brand, $asset) + ['file_url' => route('api.studio.assets.file', ['brand' => $brand, 'media' => $asset->uuid], false)]], 201);
    }

    public function assetFile(Request $request, Brand $brand, string $media): StreamedResponse
    {
        return $this->assets->file($request->user(), $brand, $media, $request->header('Range'));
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

    public function createPost(Request $request, DesignExport $export): JsonResponse
    {
        validator(['payload' => $request->all()], ['payload' => ['array:text,targets']])->validate();
        $post = $this->exports->createPost($request->user(), $export, PostRequest::internalPayload($request->user(), $request->only(['text', 'targets'])));

        return response()->json(['post' => ['id' => $post->uuid, 'status' => $post->status->value, 'edit_url' => route('posts.edit', $post, absolute: false)]], 201);
    }
}
