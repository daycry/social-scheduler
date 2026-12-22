<?php

namespace App\Http\Requests;

use App\Services\InboxService;
use App\Support\CursorPage;

/** Comentarios de una marca en la API v1: los filtros del buzón y el cursor común. */
class InboxCommentsPageRequest extends InboxFiltersRequest
{
    public function rules(InboxService $inbox): array
    {
        return CursorPage::RULES + parent::rules($inbox);
    }
}
