<?php

namespace App\Http\Controllers;

use App\Enums\ContentType;
use App\Exceptions\PostValidationException;
use App\Models\Autolist;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\PostTemplate;
use App\Models\SocialAccount;
use App\Services\AutolistService;
use App\Support\CurrentBrand;
use App\Support\PublicId;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Planificacion · Autolistas (PA-09): colas de contenido con franjas semanales que generan publicaciones programadas. */
class AutolistController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly AutolistService $autolists) {}

    public function index(Request $request): Response
    {
        $brand = CurrentBrand::resolve($request);
        $lists = $brand ? $this->autolists->query($request->user(), $brand->id)->get() : collect();
        $accounts = $brand
            ? SocialAccount::query()->where('brand_id', $brand->id)->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)->orderBy('network')->orderBy('name')->get()
            : collect();

        return Inertia::render('Autolists/Index', [
            'brand' => $brand ? ['id' => $brand->uuid, 'name' => $brand->name, 'timezone' => $brand->timezone ?: 'UTC'] : null,
            'accounts' => $accounts->map(fn (SocialAccount $a) => [
                'id' => $a->uuid, 'network' => $a->network->value, 'name' => $a->name,
                'content_types' => collect(ContentType::forNetwork($a->network))->filter(fn (ContentType $t) => $t->isOffered())
                    ->map(fn (ContentType $t) => ['value' => $t->value, 'label' => $t->label()])->values(),
            ])->values(),
            'templates' => $brand ? PostTemplate::query()->where('brand_id', $brand->id)->orderBy('name')->limit(200)->get(['id', 'uuid', 'name'])->map(fn ($t) => ['id' => $t->uuid, 'name' => $t->name])->values() : [],
            'autolists' => $lists->map(fn (Autolist $l) => $this->autolists->present($l))->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['brand_id' => ['required', PublicId::FORMAT]] + (['targets.*.account_id' => ['required', PublicId::FORMAT]] + AutolistService::createRules()));
        $brand = Brand::query()->where('uuid', $data['brand_id'])->firstOrFail(); // UserScope: una marca ajena es 404

        $data = PublicId::resolveFields($data, SocialAccount::ownedBy($request->user()->id)->where('brand_id', $brand->id), ['targets.*.account_id'], ignoreMissing: true);
        try {
            $this->autolists->create($request->user(), $brand, $data['name'], $data['targets'], $data['slots'], (bool) ($data['recycle'] ?? false), $data['rss_url'] ?? null);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('autolists.index', ['brand_id' => $brand->uuid])->with('success', 'Autolista creada. Añade contenido a la cola.');
    }

    /** Activa/pausa la lista, cambia el reciclado o el feed RSS (vacio lo quita). */
    public function update(Request $request, Autolist $autolist): RedirectResponse
    {
        $this->authorize('update', $autolist);
        $data = $request->validate(['active' => ['sometimes', 'boolean'], 'recycle' => ['sometimes', 'boolean'], 'rss_url' => ['sometimes', ...AutolistService::RSS_URL_RULES]]);

        try {
            $this->autolists->update($autolist, $data);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Autolista actualizada.');
    }

    public function destroy(Autolist $autolist): RedirectResponse
    {
        $this->authorize('delete', $autolist);
        $brandId = Brand::query()->whereKey($autolist->brand_id)->value('uuid');
        $this->autolists->delete($autolist);

        return redirect()->route('autolists.index', ['brand_id' => $brandId])->with('success', 'Autolista eliminada. Las publicaciones ya generadas se conservan.');
    }

    public function addItem(Request $request, Autolist $autolist): RedirectResponse
    {
        $this->authorize('update', $autolist);
        $data = $request->validate(['post_template_id' => ['nullable', PublicId::FORMAT], 'media.*' => ['required', PublicId::FORMAT]] + AutolistService::itemRules());
        $data = PublicId::resolveFields($data, PostTemplate::ownedBy($request->user()->id)->where('brand_id', $autolist->brand_id), ['post_template_id']);
        $data = PublicId::resolveFields($data, MediaAsset::ownedBy($request->user()->id), ['media.*'], ignoreMissing: true);

        try {
            $this->autolists->addItem($request->user(), $autolist, isset($data['post_template_id']) ? (int) $data['post_template_id'] : null, $data['text'] ?? null, $data['media'] ?? []);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Añadido a la cola.');
    }

    public function removeItem(Autolist $autolist, string $item): RedirectResponse
    {
        $this->authorize('update', $autolist);
        $itemId = $autolist->items()->where('uuid', $item)->firstOrFail()->id;
        $this->autolists->removeItem($autolist, $itemId);

        return back()->with('success', 'Elemento quitado de la cola.');
    }

    /** «Generar ahora»: crea ya las publicaciones de los próximos días (el job diario hace lo mismo). */
    public function generate(Autolist $autolist): RedirectResponse
    {
        $this->authorize('update', $autolist);
        $result = $this->autolists->generate($autolist);

        $rss = isset($result['rss']) ? " Feed: {$result['rss']['added']} ".($result['rss']['added'] === 1 ? 'entrada nueva' : 'entradas nuevas').'.' : '';

        $failed = ($result['rss']['error'] ?? null) !== null ? $result['rss']['error'] : null;

        return back()->with('error', $failed)->with('success', "Generadas {$result['created']} publicaciones programadas".($result['skipped'] ? " ({$result['skipped']} franjas omitidas por contenido no válido)" : '').'.'.$rss);
    }
}
