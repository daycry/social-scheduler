<?php

namespace App\Http\Controllers;

use App\Mcp\Abilities;
use App\Models\PersonalAccessToken;
use App\Services\AuditLog;
use App\Support\EncryptedHistory;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** API keys personales (Sanctum) con las que un agente se conecta al MCP. El secreto se muestra UNA vez. */
class ApiKeyController extends Controller
{
    public function index(Request $request): Response
    {
        $newKey = $this->newKey($request);
        if ($newKey !== null) {
            EncryptedHistory::enable($request);
        }

        return Inertia::render('ApiKeys/Index', [
            'keys' => $request->user()->tokens()->with('oauthClient')->latest('id')->get()->map(fn (PersonalAccessToken $t) => [
                'id' => $t->uuid,
                'name' => $t->name,
                'abilities' => $t->abilities,
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'expires_at' => $t->expires_at?->toIso8601String(),
                'created_at' => $t->created_at?->toIso8601String(),
                // Origen: manual (creada aqui) u OAuth (emitida por el servidor de autorizacion a un cliente MCP).
                'origin' => $t->origin === 'oauth' ? 'oauth' : 'manual',
                'oauth_client' => $t->oauthClient?->name,
            ])->values(),
            'abilities' => Abilities::all(),
            'presets' => Abilities::presets(),
            'endpoint' => url('/mcp'),
            'newKey' => $newKey,
            // UUID de la key recien creada: la vista retira el aviso si se revoca esa misma key.
            'newKeyId' => $newKey !== null ? $request->session()->get('new_key_id') : null,
        ]);
    }

    public function store(Request $request, AuditLog $audit): RedirectResponse
    {
        // La fecha elegida manda, con un tope configurable; sin fecha, el default (nunca 0 ni sin caducidad).
        $maxDays = max(1, (int) config('services.mcp.key_max_days', 730));
        $defaultDays = min($maxDays, max(1, (int) config('services.mcp.key_default_days', 365)));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(Abilities::keys())],
            'expires_at' => ['nullable', 'date', 'after:now', 'before_or_equal:'.now()->addDays($maxDays)->toDateString()],
        ]);

        $token = $request->user()->createToken($data['name'], array_values(array_unique($data['abilities'])), isset($data['expires_at']) ? Carbon::parse($data['expires_at'])->endOfDay() : now()->addDays($defaultDays));
        $audit->record($request->user(), 'api_key.created', AuditLog::OK, 'api_key', $token->accessToken->id, null, 'web');
        $secret = str($token->plainTextToken)->after('|')->toString();

        // La tabla de tokens conserva solo el hash; el flash tambien se cifra aunque SESSION_ENCRYPT=false.
        return redirect()->route('api-keys.index')
            ->with('new_key', Crypt::encryptString($secret))
            ->with('new_key_id', $token->accessToken->uuid)
            ->with('success', 'API key creada.');
    }

    public function destroy(Request $request, string $key, AuditLog $audit): RedirectResponse
    {
        // Solo entre las keys del propio usuario: la de otro responde 404.
        $token = $request->user()->tokens()->where('uuid', $key)->firstOrFail();
        $token->delete();
        $audit->record($request->user(), 'api_key.revoked', AuditLog::OK, 'api_key', $token->id, null, 'web');

        return redirect()->route('api-keys.index')->with('success', 'API key revocada.');
    }

    private function newKey(Request $request): ?string
    {
        $encrypted = $request->session()->get('new_key');
        if (! is_string($encrypted)) {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            // Descarta un flash anterior al cifrado o manipulado, sin exponerlo ni provocar un error de pagina.
            $request->session()->forget('new_key');

            return null;
        }
    }
}
