<?php

namespace App\Http\Controllers;

use App\Enums\Audience;
use App\Http\Requests\ListMediaRequest;
use App\Http\Requests\ResourceActionRequest;
use App\Http\Requests\ResourceBatchRequest;
use App\Http\Requests\ResourceUploadRequest;
use App\Http\Requests\ResourceUsesRequest;
use App\Models\Brand;
use App\Services\AuditLog;
use App\Services\Media\DriveFileSource;
use App\Services\Media\GiphyClient;
use App\Services\Media\ResourceBatch;
use App\Services\Media\ResourceLibrary;
use App\Services\Media\ResourceUploads;
use App\Services\Media\ResourceUsage;
use App\Services\MediaListing;
use App\Services\MediaUploadService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class ResourceController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private ResourceLibrary $library, private AuditLog $audit) {}

    public function index(ListMediaRequest $request, Brand $brand, MediaListing $listing, MediaUploadService $uploads): Response|JsonResponse
    {
        $this->authorize('manageResources', $brand);
        $user = $request->user();
        $filters = ['brand_id' => $brand->uuid] + $request->validated();
        $web = ! $request->routeIs('api.*');
        $page = $listing->page($user, $filters['status'] ?? null, $filters['limit'] ?? null, $filters['cursor'] ?? null, $web, $filters['kind'] ?? null, $filters);
        if (empty($filters['cursor'])) {
            $page['folders'] = $this->library->folders($brand);
            if ($web) {
                $page['imports'] = $listing->imports($user, $brand);
            }
            if (in_array($filters['scope'] ?? 'folder', ['folder', 'unclassified'], true)) {
                $page['path'] = $this->library->ancestors($brand, $this->library->destination($brand, $filters['folder_id'] ?? null));
                $page['quota'] = $uploads->quota($user);
            }
            if (! $web || ! $request->ajax() || $request->header('X-Inertia')) {
                $this->audit->record($user, 'list_resource_folders', AuditLog::OK, 'brand', $brand->uuid, channel: $web ? 'web' : 'api', brandId: $brand->id);
            }
        }
        if (! $web || $request->expectsJson()) {
            return response()->json($page);
        }

        return Inertia::render('Resources/Index', [
            'brand' => ['id' => $brand->uuid, 'name' => $brand->name], 'initial' => $page, 'filters' => $filters, 'limits' => config('media.max_bytes'),
            'drivePicker' => DriveFileSource::pickerConfig(), 'giphy' => ['enabled' => GiphyClient::configured()],
        ]);
    }

    public function action(ResourceActionRequest $request, Brand $brand): JsonResponse
    {
        $this->authorize('manageResources', $brand);
        $data = $request->validated();
        $result = $this->library->change($request->user(), $brand, $data);
        $this->audit->record($request->user(), $data['action'], AuditLog::OK, 'resource', $result['id'], channel: $request->routeIs('api.*') ? 'api' : 'web', brandId: $brand->id);

        return response()->json($result);
    }

    public function uses(ResourceUsesRequest $request, Brand $brand, string $media, ResourceUsage $usage): JsonResponse
    {
        $this->authorize('manageResources', $brand);
        $web = ! $request->routeIs('api.*');
        $result = $usage->detail($request->user(), $brand, $media, $request->validated('scope', 'folder'), Audience::of($request));
        if ($web) {
            foreach ($result['uses'] as $use) {
                $use->url = ResourceUsage::url($use);
            }
        }
        $this->audit->record($request->user(), 'resource_uses', AuditLog::OK, 'media', $media, channel: $web ? 'web' : 'api', brandId: $brand->id);

        return response()->json($result);
    }

    public function batch(ResourceBatchRequest $request, Brand $brand, ResourceBatch $batch): JsonResponse
    {
        $this->authorize('manageResources', $brand);
        $result = $batch->run($request->user(), $brand, $request->validated(), $request->routeIs('api.*') ? 'api' : 'web');

        return response()->json($result, $batch::status($result));
    }

    public function upload(ResourceUploadRequest $request, Brand $brand, ResourceUploads $uploads): JsonResponse
    {
        $this->authorize('manageResources', $brand);
        $web = ! $request->routeIs('api.*');
        $result = $uploads->start($request->user(), $brand, $request->validated(), $web);
        $this->audit->record($request->user(), 'upload_resource', AuditLog::OK, 'media', $result['id'], channel: $web ? 'web' : 'api', brandId: $brand->id);

        return response()->json($result, 201);
    }
}
