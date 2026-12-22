import type { StudioFont } from './studio-index';
import type { BrandWithTimezone } from './shell';
import type { CursorPage } from './pagination';

export interface BulkTable {
    columns: string[];
    rows: string[][];
    skipped: number;
}

export interface BulkSlot {
    key: string;
    kind: 'field' | 'text' | 'image';
    label: string;
    page: number;
    sample: string | null;
}

export interface BulkMapping {
    slots: { slot: string; column: string }[];
    name_column: string | null;
}

export interface BulkAccount {
    id: string;
    name: string;
    network: string;
    network_label: string;
    active: boolean;
    content_types: { value: string; label: string }[];
    boards: { id: string; name: string }[];
}

export interface BulkSchedule {
    mode: 'column' | 'cadence' | 'weekdays';
    column?: string;
    start_date?: string;
    time?: string;
    every_days?: number;
    weekdays?: number[];
}

// Estado del paso «Publicaciones»: conserva lo elegido en cada modo aunque se cambie de uno a otro.
export interface BulkPublicationState {
    enabled: boolean;
    targets: Record<string, { content_type: string; board: string }>;
    text_column: string;
    schedule: { mode: 'none' | BulkSchedule['mode']; column: string; start_date: string; time: string; every_days: number | string; weekdays: number[] };
}

export interface BulkProblem {
    code: string;
    column: string | null;
    message: string;
}

export interface BulkPreviewRow {
    position: number;
    name: string;
    scheduled_at: string | null;
    problems: BulkProblem[];
    warnings: BulkProblem[];
}

// Correcciones escritas y sin guardar: texto por columna de cada fila, por su número.
export type BulkEdits = Record<number, Record<string, string>>;

export interface BulkIssue {
    field: string;
    message: string;
}

export interface BulkPreview {
    design: { id: string; name: string; revision: number; pages: number };
    slots: BulkSlot[];
    accounts: BulkAccount[];
    columns: string[];
    mapping: BulkMapping;
    issues: BulkIssue[];
    rows: BulkPreviewRow[];
    summary: { total: number; ready: number; with_problems: number };
    format: 'png' | 'jpeg' | 'webp';
    watermark: { available: boolean; applied: boolean };
    previews: { position: number; name: string; document: Record<string, unknown> }[];
    assets: Record<string, unknown>[];
}

// Lo que se conserva en la pestaña para que una recarga no pierda el trabajo ni repita un lote ya pedido.
export interface BulkDraft {
    step: number;
    text: string;
    mapping: { slots: Record<string, string>; name_column: string } | null;
    publication: BulkPublicationState;
    name: string;
    images: Record<string, string>;
    edits: BulkEdits;
    watermark: boolean | null; // null: lo que diga el kit de la marca
    request: { key: string; body: string } | null;
}

export interface BulkCreatePageProps extends Pick<BulkPreview, 'design' | 'slots' | 'accounts'> {
    brand: BrandWithTimezone;
    fonts: StudioFont[];
    limits: { rows: number; columns: number };
}

export type BulkItemStatus = 'pending' | 'exporting' | 'ready' | 'failed' | 'cancelled';

export interface BulkRunSummary {
    id: string;
    brand_id: string;
    name: string;
    status: 'pending' | 'processing' | 'completed' | 'cancelled';
    design: { id: string; name: string; revision: number } | null;
    folder_id: string | null;
    with_posts: boolean;
    total: number;
    counts: Record<BulkItemStatus, number>;
    created_at: string;
    finished_at: string | null;
}

export interface BulkRunItem {
    id: string;
    position: number;
    name: string;
    status: BulkItemStatus;
    error: string | null;
    values: string[];
    scheduled_at: string | null;
    design_id: string | null;
    export_id: string | null;
    post_id: string | null;
}

export interface BulkRun extends BulkRunSummary {
    columns: string[];
    mapping: BulkMapping;
    timezone: string | null;
    format: string | null;
    publication: { targets: { account_id: string }[]; text_column: string | null; schedule: BulkSchedule | null } | null;
    image_columns: string[];
    items: BulkRunItem[];
}

export interface BulkCorrection {
    id: string;
    values?: { column: string; value: string }[];
    scheduled_at?: string;
}

export interface BulkIndexPageProps {
    brand: BrandWithTimezone;
    runs: BulkRunSummary[];
    pagination: CursorPage;
}
