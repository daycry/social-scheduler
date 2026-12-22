export interface TreeNode {
    id: string;
    parent: string | null;
    name: string;
    files?: number;
}
export interface ResourceSelection {
    ids: string[];
    anchor: string | null;
}
export interface QueueRow {
    file: File;
    destination: string | null;
    state: 'pendiente' | 'subiendo' | 'vinculando' | 'listo' | 'error' | 'cancelado';
    progress: number;
    error: string;
    reserved: string | null;
    resume: ((signal: AbortSignal) => Promise<{id:string}>) | null;
    asset: { id: string } | null;
    controller: AbortController | null;
    /** Veces que ha esperado por el límite de altas por minuto. */
    waits: number;
}
export type UploadFile = (
    file: File,
    options: {
        signal: AbortSignal;
        onInitiated: (id: string) => void;
        onProgress: (bytes: number, total: number) => void;
    },
    destination: string | null,
) => Promise<{ id: string }>;
