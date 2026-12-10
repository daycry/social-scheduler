import { artisan, q } from '../helpers';

/** El vínculo y la validación usan un medio real del usuario de prueba durante la simulación del transporte. */
export function seedReadyComposerMedia(brandId: string, kind: 'image' | 'video'): string {
    const out = artisan(
        String.raw`$brand = App\Models\Brand::withoutUserScope()->where('uuid', ${q(brandId)})->firstOrFail(); ` +
            String.raw`$media = App\Models\MediaAsset::factory()${kind === 'video' ? '->video()' : ''}->create(['user_id' => $brand->user_id]); echo 'MEDIA:' . $media->uuid;`,
    );
    return out.match(/MEDIA:([a-f0-9-]{36})/)![1];
}
