<?php

namespace App\Http\Middleware;

use App\Connectors\Network;
use App\Http\Controllers\OAuth\OAuthController;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\Site;
use App\Models\SmartLink;
use App\Models\SocialAccount;
use App\Models\Studio\Design;
use App\Services\InboxService;
use App\Support\CurrentBrand;
use App\Support\SystemAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** Grupo de `config/ziggy.php` que se vuelca en la página; null si van todas las de la aplicación. */
    public static function routeGroup(Request $request): ?string
    {
        return $request->user() === null ? 'guest' : null;
    }

    /**
     * Define the props that are shared by default.
     *
     * Aditivo (shell): `shell` trae las marcas del usuario, la marca actual y sus cuentas por red. Es lazy
     * (solo se evalua si hay sesion) y hace como mucho 2 consultas, sin N+1.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'canViewSystemStatus' => fn () => SystemAccess::allows($request->user()),
            'flash' => Inertia::always(fn () => [
                'success' => $request->hasSession() ? $request->session()->get('success') : null,
                'error' => $request->hasSession() ? $request->session()->get('error') : null,
                'publishing_post_id' => $request->hasSession() ? $request->session()->get('publishing_post_id') : null,
            ]),
            // Contador de avisos sin leer para la barra de navegacion.
            'unreadNotifications' => fn () => $request->user() ? $request->user()->unreadNotifications()->count() : 0,
            // Comentarios sin leer del Inbox (una sola consulta COUNT, lazy y solo con sesion).
            'unreadInbox' => fn () => $request->user() ? app(InboxService::class)->unreadCount($request->user()) : 0,
            // Registro publico abierto: oculta los enlaces «Crear cuenta» cuando REGISTRATION_ENABLED=false.
            'registrationEnabled' => (bool) config('app.registration_enabled', true),
            'shell' => fn () => $request->user() ? $this->shell($request) : null,
            'onboarding' => fn () => $this->onboarding($request),
            // Marcas con un OAuth de varias cuentas sin confirmar: aviso en toda la app hasta que se elijan (o se descarten).
            'pendingConnections' => fn () => $request->user() ? $this->pendingConnections($request) : [],
            ...$this->sessionRoutes($request),
        ];
    }

    /**
     * Quien acaba de entrar sin recargar la página solo tiene las rutas públicas, y lo dice con la cabecera: ver lib/sessionRoutes.js.
     *
     * @return array<string, mixed>
     */
    private function sessionRoutes(Request $request): array
    {
        if (! $request->hasHeader('X-Guest-Routes') || self::routeGroup($request) !== null) {
            return [];
        }

        return ['sessionRoutes' => Inertia::always(fn () => (new Ziggy)->toArray()['routes'])];
    }

    private function onboarding(Request $request): ?string
    {
        $user = $request->user();
        if ($user === null || ! $user->hasVerifiedEmail()) {
            return null;
        }
        if ($user->onboarding_step !== null) {
            return $user->onboarding_step;
        }
        if (CurrentBrand::brands($request)->isNotEmpty()) {
            return null;
        }
        foreach ([Post::class, SocialAccount::class, Design::class, MediaAsset::class, SmartLink::class, Site::class] as $model) {
            if ($model::ownedBy($user->id)->exists()) {
                return null;
            }
        }

        return 'welcome';
    }

    /** @return array<string, mixed> */
    /** @return list<array{brand_id: int, brand_name: string}> */
    private function pendingConnections(Request $request): array
    {
        $pending = $request->session()->get(OAuthController::PENDING_KEY, []);
        if (! is_array($pending) || $pending === []) {
            return [];
        }

        return CurrentBrand::brands($request)
            ->filter(fn ($b) => array_key_exists($b->id, $pending))
            ->map(fn ($b) => ['brand_id' => $b->uuid, 'brand_name' => $b->name])
            ->values()
            ->all();
    }

    private function shell(Request $request): array
    {
        $brands = CurrentBrand::brands($request);
        $current = CurrentBrand::resolve($request);

        // Avatares de las marcas: URL ESTABLE (`brands.avatar`, autorizada, que redirige a la imagen con cache privada de 1 h), para que el
        // `src` no cambie en cada navegacion. Si el disco no puede firmar, esa ruta da 404 y el selector muestra la inicial.
        $avatars = [];
        foreach ($brands as $b) {
            if ($b->avatar_media_id) {
                $avatars[$b->id] = route('brands.avatar', $b, false);
            }
        }

        $accounts = [];
        if ($current) {
            // Una consulta; sin tokens (lista explicita de columnas).
            SocialAccount::query()
                ->where('brand_id', $current->id)
                ->where('status', '!=', SocialAccount::STATUS_DISCONNECTED)
                ->orderBy('id')
                ->get(['uuid', 'brand_id', 'network', 'name', 'username', 'status'])
                ->each(function (SocialAccount $a) use (&$accounts): void {
                    $accounts[$a->network->value][] = [
                        'id' => $a->uuid, 'name' => $a->name, 'username' => $a->username, 'status' => $a->status,
                    ];
                });
        }

        return [
            'brands' => $brands->map(fn ($b) => ['id' => $b->uuid, 'name' => $b->name, 'avatar_url' => $avatars[$b->id] ?? null])->values()->all(),
            'currentBrand' => $current ? ['id' => $current->uuid, 'name' => $current->name, 'timezone' => $current->timezone, 'avatar_url' => $avatars[$current->id] ?? null] : null,
            'accounts' => (object) $accounts,
            'networks' => collect(Network::offered())->map(fn (Network $n) => $n->toArray() + ['stands_alone' => $n->standsAlone(), 'metrics_notice' => $n->metricsNotice()])->values()->all(),
        ];
    }
}
