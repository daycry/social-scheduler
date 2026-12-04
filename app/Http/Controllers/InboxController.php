<?php

namespace App\Http\Controllers;

use App\Connectors\Network;
use App\Exceptions\PostValidationException;
use App\Jobs\SyncInboxComments;
use App\Models\InboxComment;
use App\Models\InboxCommentLabel;
use App\Models\InboxCommentNote;
use App\Models\InboxSavedReply;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\InboxNoteService;
use App\Services\InboxService;
use App\Support\CurrentBrand;
use App\Support\PublicId;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Inbox de comentarios de Instagram/Facebook (PA-10): leer, marcar leido, responder y ocultar. Sin mensajes directos. */
class InboxController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly InboxService $inbox, private readonly InboxNoteService $notes) {}

    /** @return list<string> Redes que el buzon lee (las que tienen `CommentSource` registrada). */
    private function checkAssignedFilter(mixed $value, \Closure $fail): void
    {
        if (! in_array($value, ['me', 'none'], true) && ! Str::isUuid($value)) {
            $fail('validation.uuid')->translate();
        }
    }

    private function networkValues(): array
    {
        return array_map(fn (Network $n) => $n->value, $this->inbox->networks());
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $filters = $request->validate([
            'network' => ['nullable', Rule::in($this->networkValues())],
            'status' => ['nullable', 'in:open,closed'],
            'assigned' => ['nullable', 'string', 'max:36', fn ($attribute, $value, $fail) => $this->checkAssignedFilter($value, $fail)],
            'label' => ['nullable', 'string', 'max:40'],
            'unread' => ['nullable', 'boolean'],
            'hidden' => ['nullable', 'boolean'],
            'has_notes' => ['nullable', 'boolean'],
        ]);
        $brand = CurrentBrand::resolve($request);
        $hidden = isset($filters['hidden']) ? (bool) $filters['hidden'] : null;
        $assigned = $filters['assigned'] ?? null;
        $assigned = match ($assigned) {
            'me' => $user->id,
            'none', null => $assigned,
            default => User::query()->where('uuid', $assigned)->value('id') ?? -1,
        };
        $query = $this->inbox->query($user, ['status' => $filters['status'] ?? null, 'assigned' => $assigned, 'label' => $filters['label'] ?? null, 'network' => $filters['network'] ?? null, 'unread' => (bool) ($filters['unread'] ?? false), 'brand_id' => $brand?->id, 'has_notes' => (bool) ($filters['has_notes'] ?? false)]
            + ($hidden === null ? [] : ['hidden' => $hidden]));

        $page = $query->with(['notes', 'labels', 'assignee:id,uuid', 'target' => fn ($q) => $q->select('id', 'post_id', 'external_url', 'text')->with(['post' => fn ($p) => $p->withTrashed()->select('id', 'text')]), 'account:id,name,username,network'])
            ->simplePaginate(30)->withQueryString();

        $own = InboxComment::ownedBy($user->id)->where('is_own', true)
            ->whereIn('parent_external_id', $page->pluck('external_id'))->orderBy('commented_at')->get()->groupBy('parent_external_id');

        $accounts = $this->inbox->accountsFor($user)->loadMissing('brand:id,uuid')->when($brand, fn ($c) => $c->where('brand_id', $brand->id));

        return Inertia::render('Inbox/Index', [
            'brand' => ($brand ? ['id' => $brand->uuid] + $brand->only(['name', 'timezone']) : null),
            'filters' => ['status' => $filters['status'] ?? null, 'assigned' => $filters['assigned'] ?? null, 'label' => $filters['label'] ?? null, 'network' => $filters['network'] ?? null, 'unread' => (bool) ($filters['unread'] ?? false), 'hidden' => $hidden, 'has_notes' => (bool) ($filters['has_notes'] ?? false)],
            'note_max' => InboxCommentNote::BODY_MAX,
            'networks' => array_map(fn (Network $n) => ['value' => $n->value, 'label' => $n->label()], $this->inbox->networks()),
            'coverage' => $this->inbox->coverage(),
            'saved_replies' => $this->inbox->savedReplies($user)->map(fn ($r) => ['id' => $r->uuid, 'title' => $r->title, 'body' => $r->body])->values(),
            'assignees' => $brand ? $this->inbox->assignees($user, $brand->id)->map(fn ($u) => ['id' => $u->uuid, 'name' => $u->name])->values() : [],
            'labels' => InboxCommentLabel::ownedBy($user->id)->select('label')->distinct()->orderBy('label')->limit(50)->pluck('label'),
            'unread_count' => $this->inbox->unreadCount($user),
            'comments' => $page->through(fn (InboxComment $c) => [
                'id' => $c->uuid,
                'network' => $c->network->value,
                'author' => $c->author_name,
                'text' => $c->text,
                'commented_at' => $c->commented_at?->toIso8601String(),
                'read' => $c->read_at !== null,
                'hidden' => $c->hidden,
                'closed' => $c->closed_at !== null,
                'can_hide' => $this->inbox->canHide($c->network),
                'assigned_user_id' => $c->assignee?->uuid,
                'labels' => $c->labels->pluck('label')->values(),
                'notes' => $c->notes->map(fn (InboxCommentNote $n) => $this->notes->toArray($n))->values(),
                'is_reply' => $c->parent_external_id !== null,
                'account' => $c->account?->name,
                'post_text' => $c->target?->post ? mb_substr((string) ($c->target->text ?? $c->target->post->text), 0, 120) : null, // texto efectivo del destino
                'post_url' => $c->target?->external_url,
                'my_replies' => ($own[$c->external_id] ?? collect())->map(fn (InboxComment $r) => ['id' => $r->uuid, 'text' => $r->text, 'at' => $r->commented_at?->toIso8601String()])->values(),
            ]),
            // Estado por cuenta: «no disponible» cuando falta el permiso (hay que activarlo en la app de Meta y reconectar).
            'accounts' => $accounts->map(fn (SocialAccount $a) => [
                'id' => $a->uuid, 'brand_id' => $a->brand?->uuid, 'network' => $a->network->value, 'name' => $a->name,
                'can_read' => $this->inbox->hasScopes($a), 'can_moderate' => $this->inbox->hasScopes($a, write: true),
                'can_hide' => $this->inbox->canHide($a->network),
                'missing_scopes' => $this->inbox->missingScopes($a), 'help' => $this->inbox->help($a),
                'needs_reconnect' => ! $a->isActive(),
            ])->values(),
        ]);
    }

    /** «Actualizar»: encola la sincronizacion de las cuentas del usuario (la cola `poll` la procesa). */
    public function sync(Request $request): RedirectResponse
    {
        SyncInboxComments::dispatch($request->user()->id);

        return back()->with('success', 'Sincronización en marcha: los comentarios nuevos aparecerán en unos minutos.');
    }

    public function read(Request $request, InboxComment $comment): RedirectResponse
    {
        $this->authorize('update', $comment);
        $this->inbox->markRead($request->user(), $comment, $request->boolean('read', true));

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        $data = $request->validate(['network' => ['nullable', 'string', Rule::in($this->networkValues())]]);
        $brand = CurrentBrand::resolve($request);
        $n = $this->inbox->markAllRead($request->user(), array_filter(['network' => $data['network'] ?? null, 'brand_id' => $brand?->id]));

        return back()->with('success', "$n comentarios marcados como leídos.");
    }

    public function reply(Request $request, InboxComment $comment): RedirectResponse
    {
        $this->authorize('update', $comment);
        $data = $request->validate(['text' => ['required', 'string', 'max:'.(int) config('social.inbox.reply_max_chars', 2200)]]);

        try {
            $this->inbox->reply($request->user(), $comment, $data['text']);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Respuesta enviada.');
    }

    public function hide(Request $request, InboxComment $comment): RedirectResponse
    {
        $this->authorize('update', $comment);
        $hidden = $request->boolean('hidden', true);

        try {
            $this->inbox->setHidden($request->user(), $comment, $hidden);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', $hidden ? 'Comentario ocultado.' : 'Comentario visible de nuevo.');
    }

    /** Cierra o reabre un comentario (estado interno). */
    public function close(Request $request, InboxComment $comment): RedirectResponse
    {
        $this->authorize('update', $comment);
        $closed = $request->boolean('closed', true);
        $this->inbox->setClosed($request->user(), $comment, $closed);

        return back()->with('success', $closed ? 'Comentario cerrado.' : 'Comentario reabierto.');
    }

    public function label(Request $request, InboxComment $comment): RedirectResponse
    {
        $this->authorize('update', $comment);
        $data = $request->validate(['label' => ['required', 'string', 'max:60'], 'remove' => ['nullable', 'boolean']]);

        try {
            $request->boolean('remove')
                ? $this->inbox->removeLabel($request->user(), $comment, $data['label'])
                : $this->inbox->addLabel($request->user(), $comment, $data['label']);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back();
    }

    public function assign(Request $request, InboxComment $comment): RedirectResponse
    {
        $this->authorize('update', $comment);
        $data = $request->validate(['assigned_user_id' => ['nullable', PublicId::FORMAT]]);

        try {
            $this->inbox->assign($request->user(), $comment, $data['assigned_user_id'] ?? null);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back();
    }

    /** Lote: marcar leido / no leido, cerrar o reabrir varios comentarios. */
    public function batch(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:read,unread,close,reopen'],
            'ids' => ['required', 'array', 'min:1', 'max:'.(int) config('social.inbox.batch_max', 100)],
            'ids.*' => ['required', PublicId::FORMAT],
        ]);
        $keys = InboxComment::ownedBy($request->user()->id)->whereIn('uuid', $data['ids'])->pluck('id', 'uuid');
        $r = $this->inbox->batch($request->user(), $data['action'], array_map(fn ($uuid) => $keys[$uuid] ?? 0, array_unique($data['ids'])));
        $r['skipped'] = count(array_unique($data['ids'])) - $r['done'];

        return back()->with('success', "{$r['done']} comentarios actualizados".($r['skipped'] ? ", {$r['skipped']} omitidos." : '.'));
    }

    public function storeSavedReply(Request $request): RedirectResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:'.InboxSavedReply::TITLE_MAX], 'body' => ['required', 'string', 'max:'.InboxSavedReply::BODY_MAX]]);

        try {
            $this->inbox->saveReply($request->user(), $data['title'], $data['body']);
        } catch (PostValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', 'Respuesta guardada.');
    }

    public function destroySavedReply(Request $request, string $reply): RedirectResponse
    {
        $user = $request->user();
        $id = InboxSavedReply::ownedBy($user->id)->where('uuid', $reply)->value('id');
        if ($id !== null) {
            $this->inbox->deleteReply($user, $id);
        }

        return back()->with('success', 'Respuesta guardada eliminada.');
    }
}
