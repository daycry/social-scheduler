// Representación que MediaAsset::toPublicArray entrega a las vistas y las APIs web.
export interface PublicMediaAsset {
    id: string;
    name: string;
    kind: string;
    mime: string;
    size: number;
    width: number | null;
    height: number | null;
    duration: number | null;
    fps: number | null;
    status: string;
    error: string | null;
    source: string;
    origin: {
        provider: 'canva';
        label: 'Canva';
        design_id: string | null;
        url: string | null;
        title: string | null;
    } | null;
    bytes: number | null;
    total: number | null;
    runs: number | null;
    preview_url: string | null;
    /** Derivado del adjunto, accesible al propietario aunque no esté en Recursos. */
    thumbnail_url: string | null;
    /** Derivado del selector de Recursos, autorizado por marca y vínculo. */
    resource_thumbnail_url?: string | null;
    /** La vista previa todavía se está generando. */
    thumbnail_pending: boolean;
    download_url: string | null;
    created_at: string | null;
}
