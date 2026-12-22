<?php

namespace App\Services\Studio\Bulk;

use App\Enums\Audience;
use App\Jobs\Studio\AdvanceStudioBulkRun;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioBulkItem;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\ExternalAccess;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioDesignConflict;
use App\Services\Studio\StudioDocument;
use App\Services\Studio\StudioEditor;
use App\Services\Studio\StudioFonts;
use App\Services\Studio\StudioService;
use App\Support\CursorPage;
use App\Support\LocalDateTime;
use App\Support\Ownership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Ciclo de vida de los lotes: revisión, creación idempotente, consulta, cancelación y reintento. Las filas las procesa `BulkProcessor`. */
final class BulkRuns
{
    private const PREVIEWS = 3;

    public function __construct(
        private readonly StudioService $studio,
        private readonly StudioDocument $documents,
        private readonly StudioAssets $assets,
        private readonly StudioFonts $fonts,
        private readonly BulkPlanner $planner,
        private readonly BulkTargets $targets,
    ) {}

    /** Lo que necesita la página de creación: la marca con sus tipografías, el diseño y sus huecos. */
    public function start(User $user, Design $design, StudioEditor $editor): array
    {
        [$design, $brand] = $this->source($user, $design, []);
        $props = $editor->brandProps($user, $brand);

        return ['brand' => $props['brand'], 'fonts' => collect($props['fonts'])->merge($this->fonts->neededFor($user, $brand, $design->document))->unique('id')->values()->all(),
            'limits' => ['rows' => BulkTable::maxRows(), 'columns' => BulkTable::MAX_COLUMNS]] + $this->preview($user, $design, [], Audience::Web);
    }

    /**
     * Huecos del diseño y, con una tabla, el mapeo (el pedido o el propuesto), las filas comprobadas y las primeras tres resueltas.
     *
     * @param  array<string, mixed>  $data  validado con `BulkInput::previewRules()`
     * @param  bool  $withAccounts  una credencial de la API o del MCP solo ve las cuentas conectadas con `brands:read`
     */
    public function preview(User $user, Design $design, array $data, Audience $audience, bool $withAccounts = true): array
    {
        [$design, $brand] = $this->source($user, $design, $data);
        $this->ensureReachable($user, $data, $audience);
        $slots = BulkSlots::of($design->document);
        $result = ['design' => ['id' => $design->uuid, 'name' => $design->name, 'revision' => $design->revision, 'pages' => count($design->document['pages'])],
            'slots' => $slots] + ($withAccounts ? ['accounts' => $this->targets->accounts($user, $brand, count($design->document['pages']), $audience)] : []);
        if (! isset($data['source'])) {
            return $result;
        }

        $table = BulkTable::from($user, $brand->id, $data['source']);
        $mapping = isset($data['mapping']) ? BulkInput::mapping($data['mapping']) : BulkSlots::propose($slots, $table->columns);
        $plan = $this->planner->plan($user, $brand, $design->document, $table->columns, $table->rows, $mapping, BulkInput::publication($data['publication'] ?? null), BulkInput::export($data), $this->name($design, $data));
        [$rows, $previews] = $this->rows($user, $brand, $plan, $table);
        $ready = count(array_filter($rows, fn (BulkRow $row) => $row->isValid()));

        return $result + ['columns' => $table->columns, 'mapping' => $mapping, 'issues' => $plan->issues,
            'rows' => array_map(fn (BulkRow $row) => ['position' => $row->position, 'name' => $row->name, 'scheduled_at' => $row->scheduledAt?->toIso8601String(), 'problems' => $row->problems, 'warnings' => $row->warnings], $rows),
            'summary' => ['total' => count($rows), 'ready' => $ready, 'with_problems' => count($rows) - $ready], 'format' => $plan->format,
            'watermark' => ['available' => $this->studio->kit($user, $brand)['watermark']['logo_id'] !== null, 'applied' => $plan->watermark],
            'previews' => $previews, 'assets' => $this->previewAssets($user, $brand, $previews)];
    }

    /**
     * Crea el lote con todas sus filas y lo encola. Las filas con problemas quedan como fallidas con su motivo, listas para corregirlas.
     *
     * @param  array<string, mixed>  $data  validado con `BulkInput::createRules()`
     * @return array{run: StudioBulkRun, created: bool}
     */
    public function create(User $user, Design $design, array $data, Audience $audience): array
    {
        $hash = hash('sha256', json_encode([$design->id, self::canonical($data)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        // La repetición se resuelve antes de comprobar nada: el diseño, la tabla o las fechas pueden haber cambiado desde la primera vez.
        $existing = $this->repeated($user, $data['request_key'], $hash);
        if ($existing !== null) {
            return ['run' => $existing, 'created' => false];
        }

        [$design, $brand] = $this->source($user, $design, $data);
        $this->ensureReachable($user, $data, $audience);
        $table = BulkTable::from($user, $brand->id, $data['source']);
        $mapping = BulkInput::mapping($data['mapping']);
        $publication = BulkInput::publication($data['publication'] ?? null);
        $export = BulkInput::export($data);
        $name = $this->name($design, $data);
        $plan = $this->planner->plan($user, $brand, $design->document, $table->columns, $table->rows, $mapping, $publication, $export, $name);
        if ($plan->issues !== []) {
            throw ValidationException::withMessages(collect($plan->issues)->groupBy('field')->map(fn ($group) => $group->pluck('message')->all())->all());
        }
        [$rows] = $this->rows($user, $brand, $plan, $table);
        if (! array_any($rows, fn (BulkRow $row) => $row->isValid())) {
            throw ValidationException::withMessages(['source' => ['Ninguna fila se puede crear. La fila 1 dice: '.$rows[0]->reason()]]);
        }

        return DB::transaction(function () use ($user, $brand, $design, $data, $hash, $table, $mapping, $publication, $export, $plan, $name, $rows): array {
            // Serializa los lotes del usuario: dos envíos simultáneos con la misma clave crean uno solo.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $this->repeated($user, $data['request_key'], $hash);
            if ($existing !== null) {
                return ['run' => $existing, 'created' => false];
            }
            $this->ensureCapacity($user);
            $run = StudioBulkRun::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'design_id' => $design->id, 'design_revision' => $design->revision,
                'folder_id' => $this->studio->createFolder($user, $brand, $name)->id, 'name' => $name, 'request_key' => $data['request_key'], 'request_hash' => $hash,
                'status' => 'pending', 'document' => $design->document, 'kit_reference' => $design->kit_reference, 'columns' => $table->columns,
                'mapping' => $mapping, 'publication' => $publication, 'export' => $export === null ? null : ['format' => $plan->format, 'watermark' => $plan->watermark] + $export]);
            $now = now();
            StudioBulkItem::query()->insert(array_map(fn (BulkRow $row, array $values) => ['uuid' => (string) Str::uuid7(), 'run_id' => $run->id, 'position' => $row->position,
                'values' => json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'status' => $row->isValid() ? 'pending' : 'failed',
                'error' => $row->isValid() ? null : Str::limit($row->reason(), 990), 'scheduled_at' => $row->scheduledAt, 'created_at' => $now, 'updated_at' => $now], $rows, $table->rows));
            AdvanceStudioBulkRun::dispatch($run->id)->afterCommit();

            return ['run' => $run, 'created' => true];
        });
    }

    public function owned(User $user, StudioBulkRun $run): StudioBulkRun
    {
        $current = StudioBulkRun::ownedBy($user->id)->findOrFail($run->id);
        Ownership::ensure(Brand::ownedBy($user->id)->whereKey($current->brand_id)->exists());

        return $current;
    }

    /**
     * Lotes de la marca, los más recientes primero, con el contrato de cursor común.
     *
     * @param  array{limit?: mixed, cursor?: mixed}  $filters
     * @return array{runs: list<array<string, mixed>>, has_more: bool, next_cursor: ?string, total: int}
     */
    public function list(User $user, Brand $brand, array $filters): array
    {
        Ownership::assert($brand, $user);
        $query = StudioBulkRun::ownedBy($user->id)->where('brand_id', $brand->id)->select(['id', 'uuid', 'user_id', 'brand_id', 'design_id', 'design_revision', 'folder_id', 'name', 'status', 'publication', 'finished_at', 'created_at'])
            ->with(['design:id,uuid,name', 'folder:id,uuid'])->latest('id');
        [$runs, $page] = CursorPage::fetch($query, $filters['limit'] ?? null, $filters['cursor'] ?? null, 'studio-bulk:u'.$user->id.':b'.$brand->id, 20, true);
        $counts = $this->counts($runs->modelKeys());

        return ['runs' => $runs->map(fn (StudioBulkRun $run) => $this->summary($run, $brand, $counts[$run->id] ?? []))->values()->all()] + $page;
    }

    public function present(User $user, StudioBulkRun $run): array
    {
        $run = $this->owned($user, $run)->load(['design:id,uuid,name', 'folder:id,uuid', 'items.design:id,uuid,deleted_at', 'items.export:id,uuid', 'items.post:id,uuid,deleted_at']);
        $brand = Brand::ownedBy($user->id)->findOrFail($run->brand_id);
        $nameColumn = $run->mapping['name_column'];
        $nameIndex = $nameColumn === null ? false : array_search($nameColumn, $run->columns, true);

        return $this->summary($run, $brand, $run->items->countBy('status')->all()) + [
            'columns' => $run->columns, 'mapping' => $run->mapping, 'timezone' => $brand->timezone, 'format' => $run->export['format'] ?? null, 'publication' => $run->publication,
            'image_columns' => $this->imageColumns($run),
            'items' => $run->items->map(fn (StudioBulkItem $item) => ['id' => $item->uuid, 'position' => $item->position,
                'name' => ($nameIndex === false ? '' : Str::limit(Str::squish($item->values[$nameIndex]), 250, '')) ?: $run->name.' · '.$item->position,
                'status' => $item->status, 'error' => $item->error, 'values' => $item->values, 'scheduled_at' => $item->scheduled_at?->toIso8601String(),
                'design_id' => $item->design?->uuid, 'export_id' => $item->export?->uuid, 'post_id' => $item->post?->uuid])->all(),
        ];
    }

    /** Detiene lo que falta. Lo ya creado se conserva y las filas a medias se quedan con su diseño, sin borrador. */
    public function cancel(User $user, StudioBulkRun $run): StudioBulkRun
    {
        $this->owned($user, $run);

        return DB::transaction(function () use ($user, $run): StudioBulkRun {
            $current = StudioBulkRun::ownedBy($user->id)->lockForUpdate()->findOrFail($run->id);
            if (! $current->isActive()) {
                return $current;
            }
            $exports = $current->items()->where('status', 'exporting')->pluck('export_id');
            DesignExport::ownedBy($user->id)->whereIn('id', $exports)->where('status', 'pending')->update(['status' => 'cancelled']);
            $current->items()->whereIn('status', ['pending', 'exporting'])->reorder()->update(['status' => 'cancelled']);
            $current->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();

            return $current;
        });
    }

    /**
     * Reintenta las filas indicadas o, sin indicarlas, todas las que no terminaron. Lo que una fila ya tenía creado se reutiliza.
     *
     * @param  array{items?: list<array{id: string, values?: list<array{column: string, value: ?string}>, scheduled_at?: string}>}  $data
     */
    public function retry(User $user, StudioBulkRun $run, array $data): StudioBulkRun
    {
        $this->owned($user, $run);

        return DB::transaction(function () use ($user, $run, $data): StudioBulkRun {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $current = StudioBulkRun::ownedBy($user->id)->lockForUpdate()->findOrFail($run->id);
            $brand = Brand::ownedBy($user->id)->findOrFail($current->brand_id);
            $changes = array_column($data['items'] ?? [], null, 'id');
            $items = $current->items()->whereIn('status', ['failed', 'cancelled'])->when($changes !== [], fn ($query) => $query->whereIn('uuid', array_keys($changes)))->lockForUpdate()->get();
            if ($changes !== [] && $items->count() !== count($changes)) {
                Ownership::ensure($current->items()->whereIn('uuid', array_keys($changes))->count() === count($changes));
                abort(409, 'Alguna de esas filas ya se está creando o ya está lista. Recarga el lote.');
            }
            if ($items->isEmpty()) {
                return $current;
            }
            if (! $current->isActive()) {
                $this->ensureCapacity($user);
            }

            $values = $items->map(fn (StudioBulkItem $item) => BulkTable::correct($current->columns, $item->values, $changes[$item->uuid]['values'] ?? []))->all();
            $plan = $this->planFor($user, $brand, $current, $values);
            $retried = false;
            foreach ($items as $index => $item) {
                $row = $plan->row($item->position, $values[$index], $this->fixedDate($brand, $plan, $item, $changes[$item->uuid]['scheduled_at'] ?? null));
                if ($row->isValid() && $item->design_id !== null && $plan->changesDesign($item->values, $values[$index])) {
                    $this->rewrite($user, $brand, $plan, $row, $item);
                }
                $item->fill(['values' => $values[$index], 'scheduled_at' => $row->scheduledAt ?? $item->scheduled_at,
                    'status' => $row->isValid() ? 'pending' : 'failed', 'error' => $row->isValid() ? null : Str::limit($row->reason(), 990)])->save();
                $retried = $retried || $row->isValid();
            }
            if ($retried) {
                $current->forceFill(['status' => 'processing', 'finished_at' => null])->save();
                AdvanceStudioBulkRun::dispatch($current->id)->afterCommit();
            }

            return $current;
        });
    }

    /** El plan de un lote ya creado, con las reglas y los recursos de ahora. */
    public function planFor(User $user, Brand $brand, StudioBulkRun $run, array $rows): BulkPlan
    {
        return $this->planner->plan($user, $brand, $run->document, $run->columns, $rows, $run->mapping, $run->publication, $run->export, $run->name);
    }

    /** Una fecha con cadencia queda fijada al crear el lote y se puede mover al reintentar; la de una columna se corrige en su celda. */
    private function fixedDate(Brand $brand, BulkPlan $plan, StudioBulkItem $item, ?string $wall): ?CarbonImmutable
    {
        if ($wall === null) {
            return $item->scheduled_at;
        }
        if ($plan->dateColumn() !== null) {
            throw ValidationException::withMessages(['items' => ['La fecha de este lote sale de la columna «'.$plan->dateColumn().'»: corrígela ahí.']]);
        }

        return LocalDateTime::parseUnique($wall, $brand->timezone ?: 'UTC')?->utc()
            ?? throw ValidationException::withMessages(['items' => ['Esa hora no existe o es ambigua en la zona horaria de la marca (cambio de hora).']]);
    }

    /** El diseño de un intento anterior recibe el contenido corregido como una revisión más: ni se duplica ni se pierde lo editado. */
    private function rewrite(User $user, Brand $brand, BulkPlan $plan, BulkRow $row, StudioBulkItem $item): void
    {
        $design = Design::ownedBy($user->id)->where('brand_id', $brand->id)->find($item->design_id);
        if ($design !== null) {
            $this->studio->update($user, $design, ['revision' => $design->revision, 'name' => $row->name, 'document' => $plan->document($row)]);
        }
        $item->export_id = null;
    }

    /** @return array{Design, Brand} */
    private function source(User $user, Design $design, array $data): array
    {
        $design = $this->studio->owned($user, $design);
        if (isset($data['revision']) && (int) $data['revision'] !== $design->revision) {
            throw new StudioDesignConflict($design->revision, null, 'El diseño ha cambiado desde que lo abriste');
        }
        BulkPlanner::ensureSupported($design->document);

        return [$design, Brand::ownedBy($user->id)->findOrFail($design->brand_id)];
    }

    /** Un cliente externo no crea borradores en cuentas que solo se gestionan desde la web. */
    private function ensureReachable(User $user, array $data, Audience $audience): void
    {
        ExternalAccess::assertAccounts($user, array_column($data['publication']['targets'] ?? [], 'account_id'), $audience);
    }

    private function repeated(User $user, string $key, string $hash): ?StudioBulkRun
    {
        $run = StudioBulkRun::ownedBy($user->id)->where('request_key', $key)->first();
        abort_if($run !== null && ! hash_equals($run->request_hash, $hash), 409, 'Esta clave ya se usó para crear otro lote. Usa una clave nueva.');

        return $run;
    }

    private function ensureCapacity(User $user): void
    {
        $max = (int) config('studio.bulk.max_active_runs', 3);
        if (StudioBulkRun::ownedBy($user->id)->whereIn('status', StudioBulkRun::ACTIVE)->count() >= $max) {
            throw ValidationException::withMessages(['run' => ["Ya tienes {$max} lotes en curso. Espera a que termine uno o cancélalo."]]);
        }
    }

    private function name(Design $design, array $data): string
    {
        $name = trim(StudioDocument::cleanName((string) ($data['name'] ?? '')));

        return $name !== '' ? $name : mb_substr($design->name, 0, 248).' (lote)';
    }

    /**
     * Todas las filas comprobadas y los primeros diseños resueltos. Un diseño que no se puede guardar es un problema de su fila.
     *
     * @return array{list<BulkRow>, list<array{position: int, name: string, document: array}>}
     */
    private function rows(User $user, Brand $brand, BulkPlan $plan, BulkTable $table): array
    {
        $rows = $previews = [];
        $resolved = 0;
        // Las llaves de un campo sin columna no se pueden rellenar: hasta elegirla no hay nada real que enseñar.
        $drawable = ! in_array('mapping.slots', array_column($plan->issues, 'field'), true);
        foreach ($table->rows as $index => $values) {
            $row = $plan->row($index + 1, $values);
            if ($drawable && $row->isValid() && $resolved < self::PREVIEWS) {
                $resolved++;
                try {
                    $previews[] = ['position' => $row->position, 'name' => $row->name, 'document' => $this->documents->validate($user, $brand, $plan->document($row))];
                } catch (ValidationException $e) {
                    $row = $row->with(['code' => 'design_invalid', 'column' => null, 'message' => 'El diseño de esta fila no se puede guardar: '.$e->getMessage()]);
                }
            }
            $rows[] = $row;
        }

        return [$rows, $previews];
    }

    private function previewAssets(User $user, Brand $brand, array $previews): array
    {
        return $this->assets->available($user, $brand, StudioCollab::assetIds(array_column($previews, 'document')))->map(fn ($asset) => $this->assets->present($brand, $asset))->values()->all();
    }

    /** @return list<string> */
    private function imageColumns(StudioBulkRun $run): array
    {
        return array_values(array_unique(array_column(array_filter($run->mapping['slots'], fn (array $entry) => str_starts_with($entry['slot'], 'image:')), 'column')));
    }

    /** @return array<int, array<string, int>> */
    private function counts(array $runIds): array
    {
        $counts = [];
        foreach (StudioBulkItem::query()->toBase()->whereIn('run_id', $runIds)->groupBy('run_id', 'status')->selectRaw('run_id, status, count(*) as total')->get() as $row) {
            $counts[$row->run_id][$row->status] = (int) $row->total;
        }

        return $counts;
    }

    private function summary(StudioBulkRun $run, Brand $brand, array $counts): array
    {
        $counts += array_fill_keys(StudioBulkItem::STATUSES, 0);

        return ['id' => $run->uuid, 'brand_id' => $brand->uuid, 'name' => $run->name, 'status' => $run->status,
            'design' => $run->design === null ? null : ['id' => $run->design->uuid, 'name' => $run->design->name, 'revision' => $run->design_revision], 'folder_id' => $run->folder?->uuid,
            'with_posts' => $run->publication !== null, 'total' => array_sum($counts), 'counts' => array_replace(array_fill_keys(StudioBulkItem::STATUSES, 0), $counts),
            'created_at' => $run->created_at?->toIso8601String(), 'finished_at' => $run->finished_at?->toIso8601String()];
    }

    private static function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return array_map(fn (mixed $value) => is_array($value) ? self::canonical($value) : $value, $data);
    }
}
