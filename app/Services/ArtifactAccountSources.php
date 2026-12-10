<?php

namespace App\Services;

use App\Models\DataExport;
use App\Models\SocialAccount;

final class ArtifactAccountSources
{
    /** La generación permite detectar retiradas entre la lectura de datos y la publicación del fichero. */
    public static function generations(int $userId, ?int $brandId = null, bool $lock = false): array
    {
        return SocialAccount::ownedBy($userId)->when($brandId !== null, fn ($q) => $q->where('brand_id', $brandId))
            ->where(fn ($q) => $q->where('network', '!=', 'youtube')->orWhere('external_id', 'not like', 'revoked:%'))->orderBy('id')
            ->when($lock, fn ($q) => $q->sharedLock())->pluck('consent_generation', 'id')->all();
    }

    /** El ZIP se lee por lotes y puede incluir el nuevo canal. Se registra en la misma transacción del vínculo. */
    public static function includeInProcessingExport(SocialAccount $account): void
    {
        $export = DataExport::ownedBy($account->user_id)->where('status', DataExport::STATUS_PROCESSING)
            ->where('in_progress', true)->whereNotNull('source_account_ids')->lockForUpdate()->first();
        if ($export !== null && ! in_array($account->id, $export->source_account_ids, true)) {
            $export->forceFill(['source_account_ids' => [...$export->source_account_ids, $account->id]])->save();
        }
    }
}
