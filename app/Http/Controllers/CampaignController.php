<?php

namespace App\Http\Controllers;

use App\Connectors\Network;
use App\Http\Requests\CampaignRequest;
use App\Models\Brand;
use App\Models\Campaign;
use App\Services\CampaignAnalytics;
use App\Services\CampaignService;
use App\Support\CurrentBrand;
use App\Support\PublicId;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Campañas (C-03): CRUD por marca y archivo. La lista y el panel se añaden en T-26 y T-30. */
class CampaignController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CampaignService $campaigns, private readonly CampaignAnalytics $analytics) {}

    public function index(Request $request): Response
    {
        $request->validate(['brand_id' => ['nullable']]);

        $brand = CurrentBrand::resolve($request);

        return Inertia::render('Campaigns/Index', [
            'brand' => ($brand ? ['id' => $brand->uuid] + $brand->only(['name']) : null),
            'campaigns' => $brand
                ? $this->campaigns->listForBrand($request->user(), $brand->id)->map(fn (Campaign $c) => $this->campaigns->toArray($c))->values()
                : [],
        ]);
    }

    /** Panel de la campaña (C-03, CA-11): KPIs agregados, desglose por red, serie diaria y posts. La de otro usuario responde 404 (UserScope). */
    public function show(Request $request, string $id): Response
    {
        $campaign = $this->find($id);
        $this->authorize('view', $campaign);

        $summary = $this->analytics->summary($request->user(), $campaign);
        $summary['by_network'] = array_map(fn (array $row) => $row + ['network_label' => Network::from($row['network'])->label()], $summary['by_network']);
        foreach ($summary['posts'] as &$post) {
            $post['targets'] = array_map(fn (array $t) => $t + ['network_label' => Network::from($t['network'])->label()], $post['targets']);
        }
        unset($post);

        return Inertia::render('Campaigns/Show', [
            'campaign' => $this->campaigns->toArray($campaign),
            'brand' => $campaign->brand ? ['id' => $campaign->brand->uuid, 'name' => $campaign->brand->name] : null,
            'summary' => $summary,
        ]);
    }

    public function store(CampaignRequest $request): RedirectResponse
    {
        $this->campaigns->create($request->user(), PublicId::resolveFields($request->validated(), Brand::ownedBy($request->user()->id), ['brand_id']));

        return back()->with('success', 'Campaña creada.');
    }

    public function update(CampaignRequest $request, string $id): RedirectResponse
    {
        $campaign = $this->find($id);
        $this->authorize('update', $campaign);
        $this->campaigns->update($campaign, PublicId::resolveFields($request->validated(), Brand::ownedBy($request->user()->id), ['brand_id']));

        return back()->with('success', 'Campaña actualizada.');
    }

    public function archive(Request $request, string $id): RedirectResponse
    {
        $campaign = $this->find($id);
        $this->authorize('update', $campaign);
        $archived = $request->boolean('archived', true);
        $this->campaigns->archive($campaign, $archived);

        return back()->with('success', $archived ? 'Campaña archivada.' : 'Campaña restaurada.');
    }

    public function destroy(string $id): RedirectResponse
    {
        $campaign = $this->find($id);
        $this->authorize('delete', $campaign);
        $this->campaigns->delete($campaign);

        return back()->with('success', 'Campaña eliminada.');
    }

    /** Con UserScope, como el resto del proyecto: la campaña de otro usuario responde 404 (no revela que existe, CWE-204). */
    private function find(string $id): Campaign
    {
        return Campaign::query()->where('uuid', $id)->firstOrFail();
    }
}
