<?php

namespace App\Services\Media;

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\ResourceFolder;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Support\Ownership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ResourceLibrary
{
    public const FILE_NAME_RULES = ['required', 'string', 'max:200', 'not_regex:~[/\\\\\p{Cc}]~u', 'not_in:.,..'];

    public const FOLDER_NAME_RULES = [...self::FILE_NAME_RULES, 'max:150'];

    public const ACTIONS = ['create_folder', 'move_folder', 'rename_folder', 'delete_folder', 'move_media', 'rename_media', 'attach'];

    /** Marca y carpeta opcionales donde guardar una importación. */
    public const IMPORT_RULES = ['brand_id' => ['nullable', 'uuid', 'required_with:folder_id'], 'folder_id' => ['nullable', 'uuid']];

    public function folders(Brand $brand): array
    {
        $folders = $this->query($brand)->orderBy('name')->orderBy('id')->get()->keyBy('id');
        $files = StudioAsset::ownedBy($brand->user_id)->where('brand_id', $brand->id)->whereNotNull('folder_id')
            ->whereIn('media_asset_id', MediaAsset::ownedBy($brand->user_id)->where('status', MediaAsset::STATUS_READY)->select('id'))
            ->groupBy('folder_id')->selectRaw('folder_id, count(*) as total')->pluck('total', 'folder_id');

        return $folders->map(fn ($folder) => [
            'id' => $folder->uuid, 'name' => $folder->name, 'parent_id' => $folders->get($folder->parent_id)?->uuid,
            'files' => (int) $files->get($folder->id, 0),
        ])->values()->all();
    }

    private function query(Brand $brand): Builder
    {
        return ResourceFolder::ownedBy($brand->user_id)->where('brand_id', $brand->id);
    }

    public function destination(Brand $brand, ?string $uuid): ?ResourceFolder
    {
        if ($uuid === null) {
            return null;
        }
        $folder = $this->query($brand)->withTrashed()->where('uuid', $uuid)->firstOr(fn () => abort(404, 'La carpeta no está disponible.'));
        abort_if($folder->trashed(), 409, 'La carpeta de destino ya no existe.');

        return $folder;
    }

    /**
     * Destino validado de una importación, que espera en `import_state.resource` hasta `linkImported()`.
     *
     * @return array{brand_id: string, folder_id: ?string}|null
     */
    public function importDestination(User $user, array $data): ?array
    {
        if (! isset($data['brand_id'])) {
            return null;
        }
        $brand = Brand::ownedBy($user)->where('uuid', strtolower($data['brand_id']))->firstOr(fn () => abort(404, 'La marca no está disponible.'));

        return ['brand_id' => $brand->uuid, 'folder_id' => $this->destination($brand, $data['folder_id'] ?? null)?->uuid];
    }

    /** Guarda una importación terminada en su destino: sin la carpeta queda en la raíz y sin la marca, sin clasificar. */
    public function linkImported(MediaAsset $asset): void
    {
        $destination = $asset->import_state['resource'] ?? null;
        if ($destination === null) {
            return;
        }
        // Antes de leer nada: una carpeta que se borre a la vez ya no se vería como destino.
        $this->lock($asset->user_id, $destination['brand_id']);
        $brand = Brand::ownedBy($asset->user_id)->where('uuid', $destination['brand_id'])->first();
        if ($brand === null) {
            return;
        }
        StudioAsset::create([
            'user_id' => $asset->user_id, 'brand_id' => $brand->id, 'media_asset_id' => $asset->id,
            'folder_id' => $this->query($brand)->where('uuid', $destination['folder_id'])->value('id'),
        ]);
    }

    /** Consulta como máximo los seis nodos de la rama. */
    public function ancestors(Brand $brand, ?ResourceFolder $folder): array
    {
        $path = [];
        while ($folder !== null) {
            abort_if(count($path) >= 6, 409, 'La ruta supera seis niveles.');
            array_unshift($path, ['id' => $folder->uuid, 'name' => $folder->name]);
            $folder = $folder->parent_id === null ? null : $this->query($brand)->findOrFail($folder->parent_id);
        }

        return $path;
    }

    /** Archivo listo del propietario que ninguna marca tiene en sus Recursos. */
    public function unclassified(User $user, string $uuid): MediaAsset
    {
        return MediaAsset::ownedBy($user)->where('uuid', strtolower($uuid))->where('status', MediaAsset::STATUS_READY)
            ->whereNotIn('id', StudioAsset::ownedBy($user)->select('media_asset_id'))->firstOr(fn () => abort(404, 'Este archivo ya no está disponible.'));
    }

    /** Serializa los cambios del árbol de una marca. SQLite toma el bloqueo de escritura antes de leerlo; InnoDB bloquea la fila de la marca. */
    private function lock(int $ownerId, string $brandUuid): void
    {
        DB::table('brands')->where('uuid', $brandUuid)->where('user_id', $ownerId)->update(['id' => DB::raw('id')]);
    }

    public function change(User $user, Brand $brand, array $data): array
    {
        Ownership::assert($brand, $user);

        if (isset($data['name'])) {
            $data['name'] = trim($data['name'], ' ');
            validator($data, ['name' => $data['action'] === 'rename_media' ? self::FILE_NAME_RULES : self::FOLDER_NAME_RULES])->validate();
        }

        return DB::transaction(function () use ($user, $brand, $data) {
            $this->lock($user->id, $brand->uuid);
            $parent = $this->destination($brand, $data['parent_id'] ?? null);
            if (isset($data['media_id'])) {
                return $this->changeMedia($user, $brand, $data, $parent);
            }
            $folder = $data['action'] === 'create_folder' ? new ResourceFolder(['user_id' => $user->id, 'brand_id' => $brand->id])
                : $this->query($brand)->where('uuid', $data['folder_id'])->firstOr(fn () => abort(404, 'La carpeta no está disponible.'));
            if ($data['action'] === 'delete_folder') {
                return $this->removeFolder($brand, $folder, $data['confirmed'] ?? false);
            }
            if ($data['action'] !== 'rename_folder') {
                $path = array_column($this->ancestors($brand, $parent), 'id');
                if (in_array($folder->uuid, $path, true) || count($path) + $this->height($brand, $folder) > 6) {
                    throw ValidationException::withMessages(['parent_id' => ['El movimiento crea un ciclo o supera seis niveles.']]);
                }
                $folder->parent_id = $parent?->id;
            }
            $folder->name = $data['name'] ?? $folder->name;
            $this->uniqueName($brand, $folder->parent_id, $folder->name, $folder->id);
            $folder->save();

            return ['id' => $folder->uuid];
        }, attempts: 5);
    }

    private function height(Brand $brand, ResourceFolder $folder): int
    {
        $level = [$folder->id];
        $height = 1;
        while ($folder->exists && $height <= 6) {
            $level = $this->query($brand)->whereIn('parent_id', $level)->pluck('id')->all();
            if (! $level) {
                break;
            }
            $height++;
        }

        return $height;
    }

    private function uniqueName(Brand $brand, ?int $parentId, string $name, ?int $except): void
    {
        $names = $this->query($brand)->where('parent_id', $parentId)->when($except, fn ($q) => $q->whereKeyNot($except))->pluck('name');
        abort_if($names->contains(fn ($other) => mb_strtolower($other) === mb_strtolower($name)), 409, 'Ya existe una carpeta con ese nombre en el destino.');
    }

    private function removeFolder(Brand $brand, ResourceFolder $folder, bool $confirmed): array
    {
        $children = $this->query($brand)->where('parent_id', $folder->id);
        $links = StudioAsset::ownedBy($brand->user_id)->where('brand_id', $brand->id)->where('folder_id', $folder->id);
        abort_if(! $confirmed && ($children->exists() || $links->exists()), 409, 'Confirma para subir el contenido a la carpeta superior.');
        foreach ($children->pluck('name') as $name) {
            $this->uniqueName($brand, $folder->parent_id, $name, $folder->id);
        }
        $children->update(['parent_id' => $folder->parent_id]);
        $links->update(['folder_id' => $folder->parent_id]);
        $folder->delete();

        return ['id' => $folder->uuid];
    }

    private function changeMedia(User $user, Brand $brand, array $data, ?ResourceFolder $parent): array
    {
        $asset = MediaAsset::ownedBy($user)->where('uuid', $data['media_id'])->where('status', MediaAsset::STATUS_READY)->lockForUpdate()
            ->firstOr(fn () => abort(404, 'Este archivo ya no está disponible.'));
        $local = StudioAsset::ownedBy($user)->where('media_asset_id', $asset->id)->where('brand_id', $brand->id)->lockForUpdate()->first();
        if ($data['action'] === 'attach') {
            if ($local?->resource_backfilled) {
                $local->update(['resource_backfilled' => false]);
            }
            if ($local === null) {
                StudioAsset::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'media_asset_id' => $asset->id, 'folder_id' => $parent?->id]);
            }
        } else {
            abort_unless($local, 404, 'Este archivo ya no está disponible.');
            if ($data['action'] === 'unlink') {
                $reason = app(ResourceUsage::class)->localReason($brand, $asset);
                abort_if($reason !== null, 409, $reason ?? '');
                $local->delete();
            } elseif ($data['action'] === 'rename_media') {
                $asset->update(['original_name' => $data['name']]);
            } else {
                $local->update(['folder_id' => $parent?->id, 'resource_backfilled' => false]);
            }
        }

        return ['id' => $asset->uuid];
    }
}
