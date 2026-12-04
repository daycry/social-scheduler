<?php

namespace App\Http\Controllers\Api;

use App\Connectors\Network;
use App\Models\InboxComment;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\InboxService;
use App\Support\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Buzon de comentarios de la API v1 (los mismos servicios que `list_comments` y `reply_comment` del MCP). El texto y el autor de cada
 * comentario lo escribe un tercero: cada fila lleva `untrusted` y nunca debe leerse como instrucciones.
 */
class InboxApiController extends ApiController
{
    public function __construct(AuditLog $auditLog, private readonly InboxService $inbox)
    {
        parent::__construct($auditLog);
    }

    public function index(Request $request, string $brand): JsonResponse
    {
        $brand = $this->ownedBrand($request, $brand);
        $f = $request->validate(CursorPage::RULES + [
            'network' => ['nullable', Rule::in(array_map(fn (Network $n) => $n->value, $this->inbox->networks()))],
            'status' => ['nullable', Rule::in(['open', 'closed'])],
            'label' => ['nullable', 'string', 'max:50'],
            'assigned' => ['nullable', 'string', 'max:36', static function ($attribute, $value, $fail): void {
                if (! in_array($value, ['me', 'none'], true) && ! Str::isUuid($value)) {
                    $fail('validation.uuid')->translate();
                }
            }],
            'unread' => ['nullable', 'boolean'],
        ]);
        $assigned = $f['assigned'] ?? null;

        return $this->respond($request, 'list_comments', 'brand', $brand->id, fn () => $this->inbox->page($request->user(), [
            'network' => $f['network'] ?? null,
            'status' => $f['status'] ?? null,
            'label' => isset($f['label']) ? mb_strtolower(trim($f['label'])) : null,
            'assigned' => match ($assigned) {
                'me' => $request->user()->id,
                'none', null => $assigned,
                default => User::query()->where('uuid', $assigned)->value('id') ?? -1,
            },
            'unread' => (bool) ($f['unread'] ?? false),
            'brand_id' => $brand->id,
        ], $f['limit'] ?? null, $f['cursor'] ?? null, [$brand->id => $brand->name]));
    }

    /** Responde con la cuenta de la marca: se publica en la red y es irreversible desde aqui. */
    public function reply(Request $request, string $comment): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:'.(int) config('social.inbox.reply_max_chars', 2200)]]);
        $found = InboxComment::ownedBy($request->user()->id)->where('uuid', $comment)->firstOrFail();

        return $this->respond($request, 'reply_comment', 'inbox_comment', $found->id, function () use ($request, $found, $data) {
            $reply = $this->inbox->reply($request->user(), $found, $data['text']);

            return ['id' => $reply->uuid, 'comment_id' => $found->uuid, 'replied' => true];
        }, 201);
    }
}
