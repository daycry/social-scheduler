<?php

namespace App\Models\Studio;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use App\Scopes\UserScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Events\ModelsPruned;
use Illuminate\Support\Facades\DB;

class DesignRevision extends Model
{
    use BelongsToUser;
    use HasPublicUuid;
    use MassPrunable;

    protected $table = 'studio_design_revisions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['document' => 'array', 'kit_reference' => 'array', 'revision' => 'integer', 'autosave' => 'boolean'];
    }

    /**
     * Retención (A-07): de cada diseño se conservan las `keep_last` revisiones más recientes y la última de cada día hasta
     * `daily_days`; el resto, y todo lo anterior a ese plazo salvo las recientes, se poda. Las filas de `studio_font_usages`
     * de lo podado caen por `ON DELETE CASCADE`, de modo que una tipografía solo usada por ese historial vuelve a poder borrarse.
     */
    public function prunable(): Builder
    {
        $keepLast = max(1, (int) config('retention.design_revisions.keep_last'));
        $dailyDays = (int) config('retention.design_revisions.daily_days');
        $table = $this->getTable();

        // Las sustituidas no ocupan plaza en el historial visible: ni entre las ultimas N ni entre las diarias.
        $recent = DB::table(DB::raw("(select id, row_number() over (partition by design_id order by revision desc) as rn from {$table} where superseded_at is null) as ranked"))
            ->where('rn', '<=', $keepLast)->select('id');
        $dailyLast = DB::table(DB::raw("(select max(id) as id from {$table} where superseded_at is null and created_at >= ? group by design_id, date(created_at)) as daily"))
            ->setBindings([now()->subDays($dailyDays)->toDateTimeString()])->select('id');

        $grace = max(0, (int) config('retention.design_revisions.superseded_minutes', 15));

        return static::withoutGlobalScopes()
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('superseded_at')->whereNotIn('id', $recent)->whereNotIn('id', $dailyLast))
                ->orWhere('superseded_at', '<', now()->subMinutes($grace)))
            ->unpinned();
    }

    /**
     * Revisiones que ninguna exportación necesita. Las fija una sin terminar (o fallida, que se puede reintentar), porque lee su documento, y una
     * cuya descarga ya se borró sin copia completa en la biblioteca, porque volver a exportarla es la única forma de recuperar el archivo.
     */
    public function scopeUnpinned(Builder $query): Builder
    {
        return $query->whereNotExists(DesignExport::withoutUserScope()->selectRaw('1')
            ->whereColumn('studio_design_exports.design_id', 'studio_design_revisions.design_id')
            ->whereColumn('studio_design_exports.revision', 'studio_design_revisions.revision')
            ->where(fn ($q) => $q->where('studio_design_exports.status', '!=', 'ready')
                ->orWhere(fn ($q) => $q->whereNotNull('studio_design_exports.file_expired_at')->whereNot(fn ($q) => $q->inLibrary()))));
    }

    public function pinnedByExport(): bool
    {
        return static::withoutUserScope()->whereKey($this->id)->unpinned()->doesntExist();
    }

    /**
     * Calcula una sola vez qué revisiones se podan (la ventana por diseño no se recalcula en cada lote) y las borra por lotes.
     * La fijación por exportaciones se vuelve a comprobar en el propio DELETE: una exportación creada después de elegir los ids no pierde su revisión.
     */
    public function pruneAll(int $chunkSize = 1000): int
    {
        $total = 0;
        foreach ($this->prunable()->pluck('id')->chunk($chunkSize) as $ids) {
            $total += static::withoutGlobalScopes()->whereIn('id', $ids)
                ->unpinned()->delete();
            event(new ModelsPruned(static::class, $total));
        }

        return $total;
    }

    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class)->withoutGlobalScope(UserScope::class)->withTrashed();
    }
}
