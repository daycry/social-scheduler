<?php

namespace App\Services\Studio;

use App\Models\BrandCollaborator;
use App\Models\Studio\Design;
use App\Models\Studio\DesignComment;
use App\Models\Studio\DesignLink;
use App\Models\Studio\DesignShare;
use App\Models\User;
use App\Notifications\StudioDesignActivity;
use App\Services\ServiceThrottle;
use App\Support\Ownership;
use App\Support\PublicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Colaboración sobre un diseño: roles por usuario registrado, enlaces públicos revocables y comentarios.
 * Toda comprobación de acceso pasa por aquí: sin acceso responde 404 (no revela que el diseño existe) y con acceso
 * insuficiente 403.
 */
class StudioCollab
{
    public const ROLES = ['reader', 'commenter', 'editor'];

    public const LINK_ROLES = ['reader', 'commenter'];

    public const LABELS = ['owner' => 'Propietario', 'editor' => 'Editor', 'commenter' => 'Comentarista', 'reader' => 'Lector', BrandCollaborator::ROLE_APPROVER => 'Aprobador'];

    private const RANK = ['reader' => 1, 'commenter' => 2, BrandCollaborator::ROLE_APPROVER => 2, 'editor' => 3, 'owner' => 4];

    private const NEEDS = ['view' => 1, 'comment' => 2, 'edit' => 3, 'manage' => 4];

    public const MAX_LINKS = 20;

    public const MAX_SHARES = 50;

    public const MAX_OPEN_COMMENTS = 500;

    public const MAX_COMMENTS = 2000;

    public const SHARE_MESSAGE = 'Si existe una cuenta con ese correo, tendrá acceso a este diseño.';

    public function role(User $user, Design $design): ?string
    {
        return $this->grant($user, $design)['role'];
    }

    /** @return array{role: ?string, can_approve: bool} */
    private function grant(User $user, Design $design): array
    {
        if (Ownership::matches($design, $user)) {
            return ['role' => 'owner', 'can_approve' => true];
        }
        if ($design->trashed()) {
            return ['role' => null, 'can_approve' => false];
        }

        $sharedRole = DesignShare::query()->inForceFor($user->id)->where('design_id', $design->id)->value('role');
        $approver = BrandCollaborator::query()->approverFor($user->id)
            ->where('brand_id', $design->brand_id)->where('owner_id', $design->user_id)->exists();

        return ['role' => $this->effectiveRole($sharedRole, $approver), 'can_approve' => $approver];
    }

    private function effectiveRole(?string $sharedRole, bool $approver): ?string
    {
        $rank = in_array($sharedRole, self::ROLES, true) ? self::RANK[$sharedRole] : 0;
        if ($approver && $rank <= self::RANK[BrandCollaborator::ROLE_APPROVER]) {
            return BrandCollaborator::ROLE_APPROVER;
        }

        return $rank > 0 ? $sharedRole : null;
    }

    /** Devuelve el propietario del diseño (con el que se opera su marca y sus recursos) o aborta con 404/403. */
    public function authorize(User $user, Design $design, string $ability): User
    {
        $access = $this->grant($user, $design);
        $role = $access['role'];
        abort_if($role === null, 404);
        $allowed = $ability === 'approve' ? $access['can_approve'] : self::RANK[$role] >= self::NEEDS[$ability];
        abort_unless($allowed, 403, 'Tu rol en este diseño no permite esta acción.');

        return $role === 'owner' ? $user : User::query()->findOrFail($design->user_id);
    }

    /** @return array{role: string, role_label: string, is_owner: bool, can_edit: bool, can_comment: bool, can_approve: bool, owner_name: string} */
    public function access(User $user, Design $design): array
    {
        $access = $this->grant($user, $design);

        return $this->summary($access['role'] ?? 'reader', $design) + ['can_approve' => $access['can_approve']];
    }

    public function summary(string $role, Design $design): array
    {
        return ['role' => $role, 'role_label' => self::LABELS[$role], 'is_owner' => $role === 'owner', 'can_edit' => self::RANK[$role] >= 3,
            'can_comment' => self::RANK[$role] >= 2, 'owner_name' => (string) User::query()->whereKey($design->user_id)->value('name')];
    }

    // ---- Usuarios invitados -------------------------------------------------------------------------------------

    public function shares(User $actor, Design $design): array
    {
        $this->authorize($actor, $design, 'manage');

        return DesignShare::query()->where('design_id', $design->id)->with('guest:id,uuid,name,email')->orderBy('id')->get()
            ->map(fn (DesignShare $share) => $this->presentShare($share))->all();
    }

    /** Respuesta uniforme: nada distingue un email registrado y verificado de uno que no lo está (devuelve null y no crea nada). */
    public function share(User $actor, Design $design, mixed $email, mixed $role): ?DesignShare
    {
        $this->authorize($actor, $design, 'manage');
        ServiceThrottle::hit($actor, 'studio-shares', (int) config('rate_limits.groups.studio-shares'));
        $data = validator(['email' => $email, 'role' => $role], ['email' => ['required', 'string', 'email', 'max:255'], 'role' => ['required', 'in:'.implode(',', self::ROLES)]],
            ['email.required' => 'Indica el email de la persona.', 'email.email' => 'Indica un email válido.', 'role.in' => 'El rol debe ser lector, comentarista o editor.'])->validate();
        $guest = User::query()->where('email', Str::lower(trim($data['email'])))->whereNotNull('email_verified_at')->first();
        if ($guest === null || $guest->id === $actor->id) {
            return null;
        }

        return DB::transaction(function () use ($actor, $design, $guest, $data): DesignShare {
            // El bloqueo de la fila del diseño serializa invitaciones concurrentes: el tope y el unique se respetan.
            Design::withoutUserScope()->whereKey($design->id)->lockForUpdate()->first();
            $existing = DesignShare::query()->where('design_id', $design->id)->where('user_id', $guest->id)->lockForUpdate()->first();
            if ($existing === null && DesignShare::query()->where('design_id', $design->id)->count() >= self::MAX_SHARES) {
                throw ValidationException::withMessages(['email' => ['Este diseño ya está compartido con el máximo de personas.']]);
            }
            $share = $existing ?? new DesignShare(['design_id' => $design->id, 'owner_id' => $actor->id, 'user_id' => $guest->id]);
            $previous = $existing?->role;
            $share->role = $data['role'];
            $share->save();
            $this->capCopies($design, $share, $previous);
            if ($previous !== $data['role']) {
                $guest->notify(new StudioDesignActivity('shared', $design->uuid, $design->name, $actor->name.' ha compartido contigo «'.$design->name.'» como '.mb_strtolower(self::LABELS[$data['role']]).'.'));
            }

            return $share->load('guest:id,uuid,name,email');
        }, attempts: 3);
    }

    public function updateShare(User $actor, Design $design, string $shareId, mixed $role): DesignShare
    {
        $this->authorize($actor, $design, 'manage');
        $data = validator(['role' => $role], ['role' => ['required', 'in:'.implode(',', self::ROLES)]], ['role.in' => 'El rol debe ser lector, comentarista o editor.'])->validate();
        [$share, $changed] = DB::transaction(function () use ($design, $shareId, $data): array {
            Design::withoutUserScope()->whereKey($design->id)->lockForUpdate()->first();
            $share = DesignShare::query()->where('design_id', $design->id)->where('uuid', $shareId)->firstOrFail();
            $previous = $share->role;
            $share->update(['role' => $data['role']]);
            $this->capCopies($design, $share, $previous);

            return [$share, $share->wasChanged('role')];
        }, attempts: 3);
        if ($changed) {
            User::query()->find($share->user_id)?->notify(new StudioDesignActivity('role', $design->uuid, $design->name, 'Tu rol en «'.$design->name.'» ahora es '.mb_strtolower(self::LABELS[$data['role']]).'.'));
        }

        return $share->load('guest:id,uuid,name,email');
    }

    /** Retira el acceso al diseño y a las copias que esa persona sacó de él (también a las copias de sus copias). */
    public function revokeShare(User $actor, Design $design, string $shareId): void
    {
        $this->authorize($actor, $design, 'manage');
        $share = DB::transaction(function () use ($design, $shareId): DesignShare {
            Design::withoutUserScope()->whereKey($design->id)->lockForUpdate()->first();
            $share = DesignShare::query()->where('design_id', $design->id)->where('uuid', $shareId)->firstOrFail();
            $this->withdraw($design, $share->user_id);

            return $share;
        }, attempts: 3);
        User::query()->find($share->user_id)?->notify(new StudioDesignActivity('revoked', $design->uuid, $design->name, 'Ya no tienes acceso a «'.$design->name.'».'));
    }

    /** Retira a todos los invitados de un diseño que se va a eliminar: sin él ya no habría desde dónde retirarles las copias. */
    public function withdrawAll(Design $design): void
    {
        foreach (DesignShare::query()->where('design_id', $design->id)->pluck('user_id') as $userId) {
            $this->withdraw($design, $userId);
        }
    }

    /** Exige el diseño ya bloqueado. */
    private function withdraw(Design $design, int $userId): void
    {
        DesignShare::query()->whereIn('design_id', [$design->id, ...$this->copiesBy($design, $userId)])->where('user_id', $userId)->delete();
    }

    /** Al bajar de rol, esa persona no conserva uno mayor en las copias que sacó del diseño. Subirlo o repetirlo no las cambia. */
    private function capCopies(Design $design, DesignShare $share, ?string $previous): void
    {
        if ($previous === null || self::RANK[$share->role] >= self::RANK[$previous]) {
            return;
        }
        $higher = array_filter(self::ROLES, fn (string $role) => self::RANK[$role] > self::RANK[$share->role]);
        DesignShare::query()->whereIn('design_id', $this->copiesBy($design, $share->user_id))->where('user_id', $share->user_id)
            ->whereIn('role', $higher)->update(['role' => $share->role]);
    }

    /**
     * Copias del diseño creadas por esa persona, con las copias de sus copias y las archivadas, bloqueadas. Exige el diseño ya bloqueado.
     *
     * @return list<int>
     */
    private function copiesBy(Design $design, int $userId): array
    {
        $copies = [];
        for ($ids = [$design->id]; $ids !== [];) {
            $ids = Design::withoutUserScope()->withTrashed()->whereIn('copied_from_id', $ids)->where('copied_by_id', $userId)->lockForUpdate()->pluck('id')->all();
            array_push($copies, ...$ids);
        }

        return $copies;
    }

    public function presentShare(DesignShare $share): array
    {
        return ['id' => $share->uuid, 'user_id' => $share->guest?->uuid, 'name' => $share->guest?->name, 'email' => $share->guest?->email, 'role' => $share->role, 'role_label' => self::LABELS[$share->role]];
    }

    /** Diseños que otros usuarios han compartido con este usuario (no archivados), del más reciente al más antiguo. */
    public function sharedWith(User $user): array
    {
        if (! $user->hasVerifiedEmail()) {
            return [];
        }
        $brandGrants = BrandCollaborator::query()->approverFor($user->id)->select(['id', 'brand_id', 'owner_id']);

        return Design::withoutUserScope()
            ->where('studio_designs.user_id', '!=', $user->id)
            ->leftJoin('studio_design_shares', fn ($join) => $join
                ->on('studio_design_shares.design_id', '=', 'studio_designs.id')
                ->where('studio_design_shares.user_id', $user->id)
                ->whereIn('studio_design_shares.role', self::ROLES))
            ->leftJoinSub($brandGrants, 'brand_grants', fn ($join) => $join
                ->on('brand_grants.brand_id', '=', 'studio_designs.brand_id')
                ->on('brand_grants.owner_id', '=', 'studio_designs.user_id'))
            ->where(fn ($query) => $query->whereNotNull('studio_design_shares.id')->orWhereNotNull('brand_grants.id'))
            ->join('users', 'users.id', '=', 'studio_designs.user_id')
            ->leftJoin('brands', 'brands.id', '=', 'studio_designs.brand_id')
            ->orderByDesc('studio_designs.updated_at')->orderByDesc('studio_designs.id')->limit(100)
            ->get(['studio_designs.id', 'studio_designs.uuid', 'studio_designs.name', 'studio_designs.page_count', 'studio_designs.updated_at',
                'studio_design_shares.role as shared_role', 'brand_grants.id as membership_id',
                'users.name as owner_name', 'brands.timezone'])
            ->map(function ($row) {
                $role = $this->effectiveRole($row->shared_role, $row->membership_id !== null);

                return ['id' => $row->uuid, 'name' => $row->name, 'page_count' => (int) $row->page_count,
                    'role' => $role, 'role_label' => self::LABELS[$role], 'owner_name' => $row->owner_name,
                    'timezone' => $row->timezone, 'updated_at' => Carbon::parse($row->updated_at)->toIso8601String()];
            })->all();
    }

    // ---- Enlaces ------------------------------------------------------------------------------------------------

    public function links(User $actor, Design $design): array
    {
        $this->authorize($actor, $design, 'manage');

        return DesignLink::query()->where('design_id', $design->id)->orderByDesc('id')->limit(50)->get()->map(fn (DesignLink $link) => $this->presentLink($link))->all();
    }

    /** @return array{0: DesignLink, 1: string} el enlace y su token en claro, que no se vuelve a poder consultar */
    public function createLink(User $actor, Design $design, mixed $role, mixed $expiresAt = null): array
    {
        $this->authorize($actor, $design, 'manage');
        ServiceThrottle::hit($actor, 'studio-links', (int) config('rate_limits.groups.studio-links'));
        $data = validator(['role' => $role, 'expires_at' => $expiresAt], ['role' => ['required', 'in:'.implode(',', self::LINK_ROLES)], 'expires_at' => ['nullable', 'date', 'after:now', 'before:'.now()->addYear()->toDateTimeString()]],
            ['role.in' => 'Un enlace solo puede ser de lectura o de comentario.', 'expires_at.after' => 'La caducidad debe ser futura.', 'expires_at.before' => 'La caducidad no puede superar un año.', 'expires_at.date' => 'Indica una fecha de caducidad válida.'])->validate();

        return DB::transaction(function () use ($actor, $design, $data): array {
            Design::withoutUserScope()->whereKey($design->id)->lockForUpdate()->first();
            $active = DesignLink::query()->where('design_id', $design->id)->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->lockForUpdate()->count();
            if ($active >= self::MAX_LINKS) {
                throw ValidationException::withMessages(['role' => ['Revoca algún enlace activo antes de crear otro.']]);
            }
            $token = Str::random(48);
            $link = DesignLink::query()->create(['design_id' => $design->id, 'user_id' => $actor->id, 'token_hash' => self::hash($token), 'role' => $data['role'],
                'expires_at' => isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null]);

            return [$link, $token];
        }, attempts: 3);
    }

    public function revokeLink(User $actor, Design $design, string $linkId): DesignLink
    {
        $this->authorize($actor, $design, 'manage');
        $link = DesignLink::query()->where('design_id', $design->id)->where('uuid', $linkId)->firstOrFail();
        if ($link->revoked_at === null) {
            $link->update(['revoked_at' => now()]);
        }

        return $link;
    }

    public function presentLink(DesignLink $link, ?string $token = null): array
    {
        return ['id' => $link->uuid, 'role' => $link->role, 'role_label' => self::LABELS[$link->role], 'expires_at' => $link->expires_at?->toIso8601String(),
            'revoked_at' => $link->revoked_at?->toIso8601String(), 'last_used_at' => $link->last_used_at?->toIso8601String(), 'created_at' => $link->created_at?->toIso8601String(),
            'status' => $link->revoked_at !== null ? 'revoked' : (($link->expires_at !== null && $link->expires_at->isPast()) ? 'expired' : 'active')]
            + ($token === null ? [] : ['token' => $token, 'url' => route('studio.link.show', ['token' => $token], absolute: true)]);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{0: DesignLink, 1: Design, 2: User} 404 uniforme si el token no existe, caducó o se revocó */
    public function resolveLink(string $token): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{48}$/D', $token) === 1, 404);
        $link = DesignLink::query()->where('token_hash', self::hash($token))->first();
        abort_if($link === null || ! $link->active(), 404);
        $design = Design::withoutUserScope()->find($link->design_id);
        abort_if($design === null, 404);
        $owner = User::query()->findOrFail($design->user_id);

        return [$link, $design, $owner];
    }

    // ---- Comentarios --------------------------------------------------------------------------------------------

    public function comments(Design $design): array
    {
        // Los 1000 más recientes, en orden cronológico: los comentarios nuevos nunca desaparecen de la lista.
        $rows = DesignComment::query()->where('design_id', $design->id)->orderByDesc('id')->limit(1000)->get()->sortBy('id')->values();
        $users = User::query()->whereIn('id', $rows->pluck('resolved_by')->merge($rows->pluck('author_id'))->filter()->unique())->get(['id', 'uuid', 'name'])->keyBy('id');
        $parents = DesignComment::query()->where('design_id', $design->id)->whereIn('id', $rows->pluck('parent_id')->filter()->unique())->pluck('uuid', 'id');

        return $rows->map(fn (DesignComment $c) => ['id' => $c->uuid, 'parent_id' => $parents[$c->parent_id] ?? null, 'author_id' => $users->get($c->author_id)?->uuid, 'author_name' => $c->author_name,
            'is_guest' => $c->author_id === null, 'page_id' => $c->page_id, 'element_id' => $c->element_id, 'revision' => $c->revision, 'body' => $c->body,
            'resolved' => $c->resolved_at !== null, 'resolved_by' => $c->resolved_by !== null ? ($users->get($c->resolved_by)?->name) : null,
            'created_at' => $c->created_at?->toIso8601String()])->all();
    }

    public function addComment(Design $design, ?User $author, ?DesignLink $link, array $input): DesignComment
    {
        $rules = ['body' => ['required', 'string', 'max:2000'], 'page_id' => ['nullable', 'string', 'max:64'], 'element_id' => ['nullable', 'string', 'max:64'],
            'parent_id' => ['nullable', PublicId::FORMAT], 'guest_name' => [$author === null ? 'required' : 'nullable', 'string', 'max:80']];
        $data = validator($input, $rules, ['body.required' => 'Escribe el comentario.', 'body.max' => 'El comentario no puede superar 2000 caracteres.', 'guest_name.required' => 'Indica tu nombre para comentar.'])->validate();
        $body = trim($data['body']);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => ['Escribe el comentario.']]);
        }
        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = DesignComment::query()->where('design_id', $design->id)->where('uuid', $data['parent_id'])->first();
            if ($parent === null) {
                throw ValidationException::withMessages(['parent_id' => ['El comentario al que respondes no existe en este diseño.']]);
            }
            if ($parent->parent_id !== null) {
                $parent = DesignComment::query()->where('design_id', $design->id)->find($parent->parent_id) ?? $parent;
            }
        }
        $pageId = $parent?->page_id ?? ($data['page_id'] ?? null);
        $elementId = $parent?->element_id ?? ($data['element_id'] ?? null);
        if ($parent === null) {
            $this->assertAnchor($design, $pageId, $elementId);
        }
        $this->assertRoom($design, $parent);
        $name = $author?->name ?? trim((string) ($data['guest_name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['guest_name' => ['Indica tu nombre para comentar.']]);
        }
        $comment = DesignComment::query()->create(['design_id' => $design->id, 'author_id' => $author?->id, 'link_id' => $link?->id, 'author_name' => mb_substr($name, 0, 80),
            'parent_id' => $parent?->id, 'page_id' => $pageId ?: null, 'element_id' => $elementId ?: null, 'revision' => $design->revision, 'body' => $body]);
        $this->notifyComment($design, $comment, $author, $parent);

        return $comment;
    }

    // Los editores pueden cerrar hilos de otros. Solo el propietario puede iniciar el borrado de un comentario ajeno.
    public function mayResolveThread(string $role, int|string $actorId, int|string|null $authorId): bool
    {
        $rank = self::RANK[$role] ?? 0;

        return $rank >= 3 || ($rank >= 2 && $actorId === $authorId);
    }

    public function mayDeleteComment(string $role, int|string $actorId, int|string|null $authorId): bool
    {
        return $role === 'owner' || ((self::RANK[$role] ?? 0) >= 2 && $actorId === $authorId);
    }

    public function setResolved(User $actor, Design $design, string $commentId, bool $resolved): DesignComment
    {
        $role = $this->role($actor, $design);
        abort_if($role === null, 404);
        $comment = DesignComment::query()->where('design_id', $design->id)->where('uuid', $commentId)->firstOrFail();
        $root = $comment->parent_id === null ? $comment : DesignComment::query()->where('design_id', $design->id)->findOrFail($comment->parent_id);
        abort_unless($this->mayResolveThread($role, (int) $actor->id, (int) $root->author_id), 403, 'Tu rol en este diseño no permite resolver este hilo.');
        $root->update(['resolved_at' => $resolved ? now() : null, 'resolved_by' => $resolved ? $actor->id : null]);

        return $root;
    }

    public function deleteComment(User $actor, Design $design, string $commentId): void
    {
        $role = $this->role($actor, $design);
        abort_if($role === null, 404);
        $comment = DesignComment::query()->where('design_id', $design->id)->where('uuid', $commentId)->firstOrFail();
        abort_unless($this->mayDeleteComment($role, (int) $actor->id, (int) $comment->author_id), 403, 'Solo puedes borrar tus propios comentarios.');
        DB::transaction(function () use ($comment): void {
            DesignComment::query()->where('parent_id', $comment->id)->delete();
            $comment->delete();
        });
    }

    // ---- Recursos del documento ----------------------------------------------------------------------------------

    /** @return list<string> UUID de recursos que referencia el documento */
    public static function assetIds(array $document): array
    {
        $ids = [];
        $walk = function (mixed $node) use (&$walk, &$ids): void {
            if (! is_array($node)) {
                return;
            }
            if (isset($node['asset_id']) && Str::isUuid($node['asset_id'])) {
                $ids[$node['asset_id']] = true;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($document);

        return array_keys($ids);
    }

    /** Tope de comentarios abiertos (y total) por diseño: un enlace público no puede llenar la tabla. */
    private function assertRoom(Design $design, ?DesignComment $parent): void
    {
        $query = DesignComment::query()->where('design_id', $design->id);
        $open = (clone $query)->whereNull('parent_id')->whereNull('resolved_at')->count();
        $replies = (clone $query)->whereNotNull('parent_id')->whereIn('parent_id', (clone $query)->whereNull('parent_id')->whereNull('resolved_at')->select('id'))->count();
        if ($open + $replies >= self::MAX_OPEN_COMMENTS || (clone $query)->count() >= self::MAX_COMMENTS) {
            throw ValidationException::withMessages(['body' => ['Este diseño ya tiene el máximo de comentarios abiertos ('.self::MAX_OPEN_COMMENTS.'). Resuelve o elimina hilos antiguos antes de añadir más.']]);
        }
    }

    private function assertAnchor(Design $design, ?string $pageId, ?string $elementId): void
    {
        if ($pageId === null || $pageId === '') {
            if ($elementId !== null && $elementId !== '') {
                throw ValidationException::withMessages(['element_id' => ['Indica la página del elemento.']]);
            }

            return;
        }
        $page = collect($design->document['pages'] ?? [])->firstWhere('id', $pageId);
        if ($page === null) {
            throw ValidationException::withMessages(['page_id' => ['La página no existe en este diseño.']]);
        }
        if ($elementId !== null && $elementId !== '' && ! $this->hasElement($page['elements'] ?? [], $elementId)) {
            throw ValidationException::withMessages(['element_id' => ['El elemento no existe en esa página.']]);
        }
    }

    private function hasElement(array $elements, string $id): bool
    {
        foreach ($elements as $element) {
            if (($element['id'] ?? null) === $id || (is_array($element['elements'] ?? null) && $this->hasElement($element['elements'], $id))) {
                return true;
            }
        }

        return false;
    }

    private function notifyComment(Design $design, DesignComment $comment, ?User $author, ?DesignComment $parent): void
    {
        $ids = [(int) $design->user_id];
        if ($parent !== null) {
            $ids[] = (int) $parent->author_id;
            $ids = array_merge($ids, DesignComment::query()->where('parent_id', $parent->id)->whereNotNull('author_id')->pluck('author_id')->map(fn ($id) => (int) $id)->all());
        }
        $ids = array_filter(array_unique($ids), fn (int $id) => $id > 0 && $id !== (int) $author?->id);
        foreach (User::query()->whereIn('id', $ids)->get() as $user) {
            // Un aviso por destinatario, diseño y ventana de 10 minutos, no uno por comentario.
            if ($this->role($user, $design) !== null && Cache::add('studio-comment-notice:'.$design->id.':'.$user->id, 1, now()->addMinutes(10))) {
                $user->notify(new StudioDesignActivity('comment', $design->uuid, $design->name, $comment->author_name.' ha comentado en «'.$design->name.'»: '.Str::limit($comment->body, 80)));
            }
        }
    }
}
