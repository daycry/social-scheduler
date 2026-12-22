<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\BrandKit;
use App\Models\Studio\Design;
use App\Models\Studio\DesignFolder;
use App\Models\Studio\DesignRevision;
use App\Models\Studio\DesignShare;
use App\Models\Studio\StudioFont;
use App\Models\User;
use App\Notifications\StudioDesignActivity;
use App\Services\IdempotencyService;
use App\Services\Media\DesignResourceIndex;
use App\Services\MediaListing;
use App\Support\CursorPage;
use App\Support\Ownership;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StudioService
{
    /** Lo que se muestra mientras la marca no elige colores ni fuentes. Nunca se guarda como identidad propia. */
    public const SAMPLE_KIT = ['palette' => ['#7c3aed', '#111827', '#ffffff'], 'fonts' => ['Arial'], 'logos' => [], 'guidelines' => '', 'voice' => ''];

    public function __construct(private readonly StudioDocument $documents, private readonly StudioAssets $assets, private readonly StudioCollab $collab, private readonly StudioFonts $fonts, private readonly StudioWatermark $watermark) {}

    /**
     * Diseños de la marca (resumenes sin documento), los mas recientes primero por id (estable entre paginas aunque un diseno se edite), con el contrato de cursor comun (limit, cursor, has_more, next_cursor).
     *
     * @return array{designs: list<array<string, mixed>>, has_more: bool, next_cursor: ?string, total?: int}
     */
    public function designs(User $user, Brand $brand, array $filters = [], bool $withTotal = false): array
    {
        $this->assets->assertBrand($user, $brand);
        $query = Design::ownedBy($user->id)->where('brand_id', $brand->id)
            ->with('folder:id,uuid')->select(['id', 'uuid', 'user_id', 'brand_id', 'folder_id', 'name', 'revision', 'is_template', 'width', 'height', 'page_count', 'created_at', 'updated_at', 'deleted_at']);
        if (filter_var($filters['archived'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->onlyTrashed();
        }
        if (isset($filters['query']) && trim((string) $filters['query']) !== '') {
            $term = mb_substr(trim((string) $filters['query']), 0, 120);
            $query->whereLikeEscaped('name', $term);
        }
        if (isset($filters['folder_id'])) {
            $this->folderId($user, $brand, $filters['folder_id']);
            $query->where('folder_id', $filters['folder_id']);
        }
        if (array_key_exists('templates', $filters) && $filters['templates'] !== null) {
            $query->where('is_template', filter_var($filters['templates'], FILTER_VALIDATE_BOOLEAN));
        }

        [$rows, $page] = CursorPage::fetch($query->latest('id'), $filters['limit'] ?? null, $filters['cursor'] ?? null, 'designs:u'.$user->id.':b'.$brand->id, 24, $withTotal);

        return ['designs' => $rows->map(fn (Design $design) => ['brand_id' => $brand->uuid, 'folder_id' => $design->folder?->uuid] + $design->makeHidden('folder')->toArray())->values()->all()] + $page;
    }

    public function create(User $user, Brand $brand, array $data, ?array $kitReference = null): Design
    {
        $this->assets->assertBrand($user, $brand);
        $data = $this->input($data);
        $document = $this->documents->validate($user, $brand, $data['document']);
        $folderId = $this->folderId($user, $brand, $data['folder_id'] ?? null);

        $kitReference ??= array_intersect_key($this->kit($user, $brand), array_flip(['palette', 'fonts', 'font_ids', 'logos']));
        $kitReference = self::reference($kitReference);

        return DB::transaction(function () use ($user, $brand, $data, $document, $folderId, $kitReference): Design {
            $design = Design::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'name' => trim($data['name']), 'document' => $document,
                'width' => $document['width'], 'height' => $document['height'], 'page_count' => count($document['pages']),
                'revision' => 1, 'is_template' => $data['is_template'] ?? false, 'folder_id' => $folderId, 'kit_reference' => $kitReference]);
            $this->snapshot($design);

            return $design;
        });
    }

    public function openFromImage(User $user, Brand $brand, array $data): Design
    {
        $mediaId = app(MediaListing::class)->owned($user, $data['media_id'])->id;
        $result = app(IdempotencyService::class)->run(
            $user, 'studio.from-image', $data['request_key'] ?? null, ['brand_id' => $brand->id, 'media_id' => $mediaId],
            fn () => ['design_id' => $this->createFromImage($user, $brand, $mediaId)->id],
            atomic: true,
            canReplay: fn (array $result) => Design::ownedBy($user)->where('brand_id', $brand->id)->whereKey($result['design_id'])->exists(),
        );

        return Design::ownedBy($user)->where('brand_id', $brand->id)->findOrFail($result['result']['design_id']);
    }

    public function resolveFolder(User $user, int $brandId, array $data): array
    {
        return PublicId::resolveFields($data, DesignFolder::ownedBy($user)->where('brand_id', $brandId), ['folder_id']);
    }

    public function createFromImage(User $user, Brand $brand, int $mediaId): Design
    {
        $this->assets->assertBrand($user, $brand);

        return DB::transaction(function () use ($user, $brand, $mediaId): Design {
            $image = MediaAsset::ownedBy($user->id)->lockForUpdate()->findOrFail($mediaId);
            if (! $image->isReady() || $image->kind !== MediaAsset::KIND_IMAGE || $image->width < 1 || $image->height < 1) {
                throw ValidationException::withMessages(['media_id' => ['Elige una imagen validada y lista.']]);
            }
            $this->assets->attach($user, $brand, $image->id);

            $scale = min(1, StudioDocument::MAX_DIMENSION / max($image->width, $image->height));
            $width = max(1, (int) round($scale * $image->width));
            $height = max(1, (int) round($scale * $image->height));
            $document = StudioDocument::blank(max(StudioDocument::MIN_DIMENSION, $width), max(StudioDocument::MIN_DIMENSION, $height));
            $document['pages'][0]['elements'][] = [
                'id' => 'source_image', 'type' => 'image', 'asset_id' => $image->uuid,
                'x' => ($document['width'] - $width) / 2, 'y' => ($document['height'] - $height) / 2,
                'width' => $width, 'height' => $height,
            ];
            $name = trim(StudioDocument::cleanName($image->original_name)) ?: 'Imagen de la biblioteca';

            return $this->create($user, $brand, ['name' => $name, 'document' => $document]);
        });
    }

    /** El diseño que se va a guardar, sin su documento: llega entero en la petición. Quien no tiene acceso recibe un 404. */
    public function forSaving(User $user, string $uuid): Design
    {
        return Design::query()->visibleTo($user->id)->withoutDocument()->where('uuid', $uuid)->firstOrFail();
    }

    public function update(User $user, Design $design, array $data, ?array $kitReference = null): Design
    {
        $actor = $user;
        $user = $this->collab->authorize($actor, $design, 'edit');
        $data = $this->input($data, true);
        // Guardar nunca cambia la carpeta (T-33): se mueve solo con su endpoint (`moveDesign`). Asi un guardado del editor con la carpeta con la
        // que se abrio no deshace un «Mover a carpeta» hecho despues, ni falla (ni bloquea el guardado o la exportacion) con una carpeta ya borrada.
        unset($data['folder_id']);
        if ($actor->id !== $user->id) {
            unset($data['is_template']); // la condición de plantilla es decisión del propietario: un editor invitado no la cambia
        }
        // Autoguardado del editor: llega con `kit_revision` en cada PATCH, asi que ese campo no impide fundirlo (A-07).
        $autosave = ($data['autosave'] ?? false) === true && $kitReference === null;

        return DB::transaction(function () use ($user, $actor, $design, $data, $kitReference, $autosave): Design {
            $locked = Design::ownedBy($user->id)->withoutDocument()->lockForUpdate()->findOrFail($design->id);
            $brand = Brand::ownedBy($user->id)->findOrFail($locked->brand_id);
            if ($locked->revision !== (int) $data['revision']) {
                $authorId = DesignRevision::withoutUserScope()->where('design_id', $locked->id)->where('revision', $locked->revision)->value('author_id');
                $by = $authorId !== null ? User::query()->whereKey($authorId)->value('name') : null;
                throw new StudioDesignConflict($locked->revision, $by);
            }
            $document = $this->documents->validate($user, $brand, $data['document']);
            if ($kitReference !== null) {
                $locked->kit_reference = self::reference($kitReference);
            } elseif (isset($data['kit_revision'])) {
                $snapshot = DesignRevision::ownedBy($user->id)
                    ->where('design_id', $locked->id)->where('revision', $data['kit_revision'])->first(['id', 'kit_reference']);
                if ($snapshot !== null) {
                    $locked->kit_reference = self::reference($snapshot->kit_reference);
                } elseif (! $autosave) {
                    throw ValidationException::withMessages(['kit_revision' => ['Selecciona una revisión existente de este mismo diseño.']]);
                }
                // Un autoguardado con una revisión de kit ya podada conserva el kit actual en lugar de fallar.
            }

            return $this->saveRevision($locked, ['name' => trim($data['name']), 'document' => $document,
                'width' => $document['width'], 'height' => $document['height'], 'page_count' => count($document['pages']),
                'is_template' => $data['is_template'] ?? $locked->is_template], $actor->id, $autosave, isset($data['kit_revision']) ? (int) $data['kit_revision'] : null);
        }, attempts: 3);
    }

    /** Persist an edit or a document migration. The caller must lock the design inside its transaction. */
    public function saveRevision(Design $design, array $changes, ?int $authorId = null, bool $autosave = false, ?int $kitRevision = null): Design
    {
        $design->fill(['revision' => $design->revision + 1] + $changes)->save();
        $this->snapshot($design, $authorId, $autosave, $kitRevision);

        return $design;
    }

    public function duplicate(User $user, Design $design, ?string $name = null): Design
    {
        $source = $this->owned($user, $design);
        $brand = Brand::ownedBy($user->id)->findOrFail($source->brand_id);

        return $this->create($user, $brand, ['name' => $name ?? mb_substr($source->name, 0, 248).' (copia)', 'document' => $source->document,
            'folder_id' => $source->folder_id, 'is_template' => $source->is_template], $source->kit_reference ?? []);
    }

    /**
     * «Guardar como copia» tras un conflicto: el trabajo local de quien edita se conserva en un diseño nuevo de la misma marca.
     * La copia pertenece al propietario del original; si la guarda un editor, este conserva acceso de editor a ella mientras lo tenga
     * al original (lo pierde al retirárselo o al eliminar el original: `StudioCollab::withdraw`) y el propietario recibe un aviso.
     */
    public function saveCopy(User $actor, Design $design, array $data): Design
    {
        return DB::transaction(function () use ($actor, $design, $data): Design {
            // El bloqueo del original ordena la copia con una retirada de acceso simultánea: el permiso se comprueba después.
            Design::withoutUserScope()->whereKey($design->id)->lockForUpdate()->first();
            $owner = $this->collab->authorize($actor, $design, 'edit');
            $source = $this->owned($owner, $design);
            $brand = Brand::ownedBy($owner->id)->findOrFail($source->brand_id);
            $copy = $this->create($owner, $brand, ['name' => trim((string) ($data['name'] ?? '')) !== '' ? $data['name'] : mb_substr($source->name, 0, 240).' (copia)',
                'document' => $data['document'] ?? $source->document, 'folder_id' => $source->folder_id, 'is_template' => false], $source->kit_reference ?? []);
            $isGuest = $actor->id !== $owner->id;
            $copy->update(['copied_from_id' => $source->id, 'copied_by_id' => $isGuest ? $actor->id : null]);
            if ($isGuest) {
                DesignShare::query()->create(['design_id' => $copy->id, 'owner_id' => $owner->id, 'user_id' => $actor->id, 'role' => 'editor']);
                $owner->notify(new StudioDesignActivity('copied', $copy->uuid, $copy->name, $actor->name.' ha creado la copia «'.$copy->name.'» a partir de «'.$source->name.'».'));
            }

            return $copy;
        }, attempts: 3);
    }

    public function archive(User $user, Design $design): void
    {
        DB::transaction(fn () => $this->owned($user, $design)->delete(), attempts: 3);
    }

    public function restore(User $user, Design $design): Design
    {
        return DB::transaction(function () use ($user, $design) {
            $brand = Brand::ownedBy($user)->lockForUpdate()->findOrFail($design->brand_id);
            $current = Design::ownedBy($user)->where('brand_id', $brand->id)->withTrashed()->lockForUpdate()->findOrFail($design->id);
            if ($current->trashed()) {
                $ids = DB::table('studio_design_resources')->where('design_id', $current->id)->pluck('media_asset_id')->all();
                $this->assets->attachEligible($user, $brand, $ids);
                $current->restore();
            }

            return $current;
        }, attempts: 3);
    }

    public function owned(User $user, Design $design, bool $withTrashed = false): Design
    {
        $query = Design::ownedBy($user->id);
        if ($withTrashed) {
            $query->withTrashed();
        }
        $current = $query->findOrFail($design->id);
        Ownership::ensure(Brand::ownedBy($user->id)->whereKey($current->brand_id)->exists());

        return $current;
    }

    public function present(User $user, Design $design, bool $api = false): array
    {
        $role = $this->collab->role($user, $design);
        $user = $this->collab->authorize($user, $design, 'view');
        $current = $this->owned($user, $design, $design->trashed());

        $data = ['id' => $current->uuid, 'user_id' => $user->uuid, 'brand_id' => $current->brand?->uuid, 'folder_id' => $current->folder?->uuid]
            + $current->only(['name', 'document', 'revision', 'is_template', 'kit_reference', 'created_at', 'updated_at', 'deleted_at']);
        if ($data['kit_reference'] !== null) {
            $data['kit_reference'] = self::reference($data['kit_reference']);
        }
        if ($role !== 'owner') {
            $data['folder_id'] = null;
        }

        return $data + ['role' => $role, 'template_fields' => StudioTemplateFields::names($current->document), 'unrecognized_fields' => StudioTemplateFields::unrecognized($current->document), 'fonts' => $this->fonts->neededFor($user, Brand::withoutUserScope()->findOrFail($current->brand_id), $current->document, $api)];
    }

    /** Lo que el editor necesita tras guardar: ya tiene el documento, así que no se vuelve a leer ni a enviar. */
    public function saved(Design $design): array
    {
        $document = $design->document;

        return ['id' => $design->uuid, 'name' => $design->name, 'revision' => $design->revision, 'is_template' => $design->is_template, 'updated_at' => $design->updated_at,
            'template_fields' => StudioTemplateFields::names($document), 'unrecognized_fields' => StudioTemplateFields::unrecognized($document)];
    }

    /** Preserve legacy meaning without recapturing a newer brand kit or serializing an empty list. */
    public static function reference(?array $reference): array
    {
        return ['palette' => $reference['palette'] ?? [], 'fonts' => $reference['fonts'] ?? [], 'logos' => $reference['logos'] ?? []] + (isset($reference['font_ids']) ? ['font_ids' => $reference['font_ids']] : []);
    }

    public function folders(User $user, Brand $brand): Collection
    {
        $this->assets->assertBrand($user, $brand);

        $folders = DesignFolder::ownedBy($user->id)->where('brand_id', $brand->id)->orderBy('name')->get();
        $counts = Design::ownedBy($user->id)->where('brand_id', $brand->id)->whereIn('folder_id', $folders->modelKeys())
            ->selectRaw('folder_id, count(*) as total')->groupBy('folder_id')->pluck('total', 'folder_id');

        return $folders->each(fn (DesignFolder $folder) => $folder->setAttribute('designs_count', (int) ($counts[$folder->id] ?? 0)));
    }

    /** Renombra una carpeta propia. Un id ajeno responde 404 como uno inexistente. */
    public function renameFolder(User $user, DesignFolder $folder, string $name): DesignFolder
    {
        $owned = DesignFolder::ownedBy($user->id)->findOrFail($folder->id);
        $name = trim($name);
        Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:255']])->validate();
        $owned->forceFill(['name' => $name])->save();

        return $owned;
    }

    /**
     * Mueve un diseño propio a otra carpeta de SU marca (o a «Sin carpeta» con null). Es organizacion, no contenido: no crea revision ni
     * pisa un autoguardado. Solo el propietario: un editor invitado recibe 404 igual que con un diseño ajeno.
     */
    public function moveDesign(User $user, Design $design, mixed $folderId): Design
    {
        $current = $this->owned($user, $design);
        $brand = Brand::ownedBy($user->id)->findOrFail($current->brand_id);
        $current->forceFill(['folder_id' => $this->folderId($user, $brand, $folderId)])->save();

        return $current;
    }

    /** Una plantilla propia vuelve a ser un diseño. No cambia su contenido: no crea revisión, y repetirlo no hace nada. */
    public function releaseTemplate(User $user, Design $design): Design
    {
        $current = $this->owned($user, $design);
        $current->forceFill(['is_template' => false])->save();

        return $current;
    }

    public function createFolder(User $user, Brand $brand, string $name): DesignFolder
    {
        $this->assets->assertBrand($user, $brand);
        $name = trim($name);
        Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:255']])->validate();

        return DesignFolder::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'name' => $name]);
    }

    /** Borra una carpeta propia. Sus diseños (activos, archivados y plantillas) NO se borran: pasan a «Sin carpeta». Devuelve cuantos. */
    public function deleteFolder(User $user, DesignFolder $folder): int
    {
        $owned = DesignFolder::ownedBy($user->id)->findOrFail($folder->id);

        return DB::transaction(function () use ($owned): int {
            $moved = Design::ownedBy($owned->user_id)->withTrashed()->where('folder_id', $owned->id)->update(['folder_id' => null]);
            $owned->delete();

            return $moved;
        });
    }

    public function kit(User $user, Brand $brand): array
    {
        $this->assets->assertBrand($user, $brand);
        $kit = BrandKit::ownedBy($user->id)->where('brand_id', $brand->id)->first();

        $data = $kit?->only(['palette', 'fonts', 'font_ids', 'logos', 'guidelines', 'voice']) ?? self::SAMPLE_KIT;
        $data['palette'] ??= self::SAMPLE_KIT['palette'];
        $data['fonts'] ??= self::SAMPLE_KIT['fonts'];

        return $data + ['watermark' => StudioWatermark::resolve($kit?->watermark)];
    }

    /** Solo lo que ha elegido la marca, sin la identidad de muestra. */
    public function chosenKit(User $user, Brand $brand): array
    {
        $this->assets->assertBrand($user, $brand);
        $fields = ['palette', 'fonts', 'font_ids', 'logos'];
        $kit = BrandKit::ownedBy($user->id)->where('brand_id', $brand->id)->first($fields);

        return array_filter($kit?->only($fields) ?? [], fn (?array $values) => $values !== null);
    }

    public function systemTemplateKit(User $user, Brand $brand): array
    {
        return array_intersect_key($this->chosenKit($user, $brand), array_flip(['palette', 'fonts']));
    }

    public function updateKit(User $user, Brand $brand, array $data): array
    {
        $this->assets->assertBrand($user, $brand);
        $data = Validator::make($data, ['palette' => ['sometimes', 'array', 'max:50'], 'palette.*' => ['required', 'string'],
            'fonts' => ['sometimes', 'array', 'max:50'], 'fonts.*' => ['required', 'string', 'max:100'],
            'font_ids' => ['sometimes', 'array', 'max:50'], 'font_ids.*' => ['nullable', PublicId::FORMAT],
            'logos' => ['sometimes', 'array', 'list', 'max:'.BrandKit::MAX_LOGOS], 'logos.*' => ['required', PublicId::FORMAT, 'distinct'],
            'guidelines' => ['sometimes', 'nullable', 'string', 'max:10000'], 'voice' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'watermark' => ['sometimes', 'array']])->validate();
        foreach ($data['palette'] ?? [] as $color) {
            if (! StudioDocument::color($color)) {
                throw ValidationException::withMessages(['palette' => ['Los colores deben ser hexadecimales.']]);
            }
        }
        foreach ($data['fonts'] ?? [] as $font) {
            if (! StudioDocument::validFont($font)) {
                throw ValidationException::withMessages(['fonts' => ['Indica familias tipográficas sin CSS ni URLs.']]);
            }
        }

        return DB::transaction(function () use ($user, $brand, $data) {
            Brand::ownedBy($user->id)->lockForUpdate()->findOrFail($brand->id);

            return $this->persistKit($user, $brand, $data);
        });
    }

    private function persistKit(User $user, Brand $brand, array $data): array
    {
        $current = $this->kit($user, $brand);
        foreach ($data['logos'] ?? [] as $mediaId) {
            try {
                $asset = $this->assets->ownedByUuid($user, $brand, $mediaId);
            } catch (ModelNotFoundException) {
                throw ValidationException::withMessages(['logos' => ['Los logos deben estar registrados en esta marca.']]);
            }
            if ($asset->kind !== MediaAsset::KIND_IMAGE) {
                throw ValidationException::withMessages(['logos' => ['Elige imágenes de Recursos de esta marca.']]);
            }
        }
        if (! array_key_exists('font_ids', $data) && isset($data['fonts']) && $data['fonts'] !== $current['fonts']) {
            $data['font_ids'] = array_fill(0, count($data['fonts']), null);
        }
        $merged = array_replace($current, $data);
        $merged['watermark'] = $this->watermark->normalize($user, $brand, $data['watermark'] ?? [], $current['watermark'], $merged['logos'] ?? []);
        if (isset($merged['font_ids']) && count($merged['font_ids']) !== count($merged['fonts'])) {
            throw ValidationException::withMessages(['font_ids' => ['Los identificadores deben estar alineados con las familias.']]);
        }
        $ids = array_values(array_unique(array_filter($merged['font_ids'] ?? [], fn ($id) => $id !== null)));
        $fonts = StudioFont::ownedBy($user->id)->where('brand_id', $brand->id)->where('status', 'ready')->whereIn('uuid', $ids)->lockForUpdate()->get()->keyBy('uuid');
        if ($fonts->count() !== count($ids)) {
            throw ValidationException::withMessages(['font_ids' => ['Las tipografías deben pertenecer a esta marca.']]);
        }
        foreach ($merged['font_ids'] ?? [] as $index => $id) {
            if ($id !== null && $fonts[$id]->family !== $merged['fonts'][$index]) {
                throw ValidationException::withMessages(['font_ids' => ['La familia debe corresponder a la tipografía seleccionada.']]);
            }
        }
        $changes = array_intersect_key($merged, $data + ['logos' => true, 'watermark' => true]);
        $kit = BrandKit::withoutUserScope()->updateOrCreate(['user_id' => $user->id, 'brand_id' => $brand->id], $changes);
        DB::table('studio_brand_kit_fonts')->where('kit_id', $kit->id)->delete();
        foreach ($fonts as $font) {
            DB::table('studio_brand_kit_fonts')->insert(['kit_id' => $kit->id, 'font_id' => $font->id]);
        }

        return $this->kit($user, $brand);
    }

    private function input(array $data, bool $updating = false): array
    {
        $rules = ['name' => ['required', 'string', 'max:255'], 'document' => ['required', 'array'], 'folder_id' => ['nullable', 'integer', 'min:1'], 'is_template' => ['sometimes', 'boolean']];
        if ($updating) {
            $rules['revision'] = ['required', 'integer', 'min:1'];
            $rules['kit_revision'] = ['sometimes', 'integer', 'min:1'];
            $rules['autosave'] = ['sometimes', 'boolean'];
        }
        $data = Validator::make($data, $rules)->validate();
        $data['name'] = StudioDocument::cleanName($data['name']);
        if (trim($data['name']) === '') {
            throw ValidationException::withMessages(['name' => ['El nombre es obligatorio.']]);
        }

        return $data;
    }

    private function folderId(User $user, Brand $brand, mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! DesignFolder::ownedBy($user->id)->where('brand_id', $brand->id)->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['folder_id' => ['La carpeta no pertenece a esta marca.']]);
        }

        return (int) $id;
    }

    /** Historial de versiones del diseño (más reciente primero), para cualquiera con acceso de lectura. */
    public function versions(User $user, Design $design): array
    {
        $owner = $this->collab->authorize($user, $design, 'view');
        $current = $this->owned($owner, $design, $design->trashed());
        $rows = DesignRevision::withoutUserScope()->where('design_id', $current->id)->whereNull('superseded_at')->orderByDesc('revision')->limit(100)->get(['uuid', 'revision', 'name', 'author_id', 'created_at']);
        $names = User::query()->whereIn('id', $rows->pluck('author_id')->filter()->unique())->pluck('name', 'id');

        return $rows->map(fn (DesignRevision $row) => ['id' => $row->uuid, 'revision' => $row->revision, 'name' => $row->name, 'author' => $row->author_id !== null ? ($names[$row->author_id] ?? null) : null,
            'created_at' => $row->created_at?->toIso8601String(), 'current' => $row->revision === $current->revision])->all();
    }

    /** Restaura una versión como una revisión nueva (el historial no se reescribe) con el mismo control de conflicto que un guardado. */
    public function restoreVersion(User $user, Design $design, string $version, mixed $expectedRevision): Design
    {
        $owner = $this->collab->authorize($user, $design, 'edit');
        $snapshot = DesignRevision::ownedBy($owner->id)->where('design_id', $design->id)->where('uuid', $version)->first();
        if ($snapshot === null) {
            throw ValidationException::withMessages(['version' => ['La versión no existe en este diseño.']]);
        }
        $data = ['name' => $snapshot->name, 'document' => $snapshot->document, 'revision' => $expectedRevision];
        if ($snapshot->kit_reference !== null) {
            $data['kit_revision'] = $snapshot->revision;
        }

        return $this->update($user, $design, $data);
    }

    /**
     * Guarda la revisión del diseño. Un autoguardado ($autosave) nace marcado y, si cabe en el intervalo mínimo
     * (`studio.revisions.min_interval_seconds`), sustituye a la revisión de autoguardado anterior del mismo autor: la nueva
     * fila hereda su fecha (la ventana no se desliza) y la anterior queda `superseded_at`. No se borra en el acto: otro cliente
     * (colaborador o segunda pestaña) puede estar parado sobre ella y exportarla; sigue siendo base válida un paso más, no aparece en el
     * historial y solo se conserva UNA sustituida por diseño y autor (la siguiente sustitución borra la anterior); la poda elimina la que
     * quede pasado `retention.design_revisions.superseded_minutes`. Una revisión fijada por una exportación sin terminar no se sustituye.
     * Nunca se sustituye un punto de control explícito, la revisión 1 ni la que el editor usa de referencia de kit (A-07).
     */
    private function snapshot(Design $design, ?int $authorId = null, bool $autosave = false, ?int $kitRevision = null): void
    {
        $mediaIds = $this->assets->lockReferences($design->user_id, $design->brand_id, StudioCollab::assetIds($design->document), 'document');
        app(DesignResourceIndex::class)->replace($design->id, $mediaIds);
        $ids = array_unique(array_merge(
            $this->fonts->resolvedIdsFromDocument($design->user_id, $design->brand_id, $design->document),
            array_filter($design->kit_reference['font_ids'] ?? [], fn ($id) => $id !== null),
        ));
        $fonts = StudioFont::ownedBy($design->user_id)->where('brand_id', $design->brand_id)->whereIn('uuid', $ids)->lockForUpdate()->get();
        abort_unless($fonts->count() === count($ids), 422, 'Las tipografías deben pertenecer a esta marca.');
        $author = $authorId ?? $design->user_id;
        $replace = null;
        $interval = (int) config('studio.revisions.min_interval_seconds', 300);
        if ($autosave && $interval > 0) {
            $previous = DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('revision', '<', $design->revision)->whereNull('superseded_at')->orderByDesc('revision')
                ->first(['id', 'revision', 'author_id', 'autosave', 'created_at']);
            if ($previous !== null && $previous->autosave && $previous->revision > 1 && (int) $previous->author_id === (int) $author
                && $previous->created_at !== null && $previous->created_at->gt(now()->subSeconds($interval))
                && $previous->revision !== $kitRevision && ! $previous->pinnedByExport()) {
                $replace = $previous;
            }
        }
        $revision = (new DesignRevision)->fill(['user_id' => $design->user_id, 'author_id' => $author, 'design_id' => $design->id, 'revision' => $design->revision,
            'name' => $design->name, 'kit_reference' => $design->kit_reference]
            + ($autosave ? ['autosave' => true] : []) + ($replace !== null ? ['created_at' => $replace->created_at] : []));
        // El documento ya está en la fila del diseño: la base de datos lo copia, sin enviarlo ni analizarlo otra vez.
        $revision->setRawAttributes($revision->getAttributes() + ['document' => DB::raw('(select document from studio_designs where id = '.(int) $design->id.')')]);
        $revision->save();
        app(DesignResourceIndex::class)->addRevision($revision->id, $mediaIds);
        if ($replace !== null) {
            $replace->forceFill(['superseded_at' => now()])->save();
            // Tope: una sola sustituida por diseño y autor. La anterior (si no la fija una exportación) se borra con sus usos de tipografía.
            DesignRevision::withoutUserScope()->where('design_id', $design->id)->where('author_id', $author)->whereNotNull('superseded_at')->where('id', '!=', $replace->id)
                ->unpinned()->delete();
        }
        foreach ($fonts as $font) {
            DB::table('studio_font_usages')->insert(['user_id' => $design->user_id, 'font_id' => $font->id, 'revision_id' => $revision->id]);
        }
    }
}
