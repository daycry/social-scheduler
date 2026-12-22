export interface ReportBrand {
    id: string;
    name: string;
    timezone: string | null;
}

export interface ReportDefaults {
    brand_id: string | null;
    from: string;
    to: string;
    compare: string;
}

export interface ReportBlock {
    type: string;
    title: string | null;
    text: string | null;
}

export interface ReportTemplate {
    id: string;
    brand_id: string;
    name: string;
    blocks: ReportBlock[];
    range_days: number;
    compare: string;
}

export interface ReportSchedule {
    id: string;
    brand_id: string;
    brand: string;
    template: string | null;
    frequency: 'weekly' | 'monthly';
    recipients: string[];
    active: boolean;
    next_run_at: string | null;
    last_run_at: string | null;
    last_error: string | null;
}

export interface ReportRow {
    id: string;
    brand: string;
    format: 'pdf' | 'csv';
    status: 'pending' | 'processing' | 'ready' | 'failed';
    from: string;
    to: string;
    compare: string;
    size: number | null;
    error: string | null;
    created_at: string | null;
    download_url: string | null;
    deletable: boolean;
    /** Redes de la marca que no incluye, porque se pidió fuera de la web. */
    excludes?: string;
}

interface Competitor {
    username: string;
    followers_end: number | null;
}

type Ads =
    { available: false; message: string } | { available: true; account: string | null; campaigns: { name: string }[] };

type PreviewBlock =
    | { type: 'text' | 'kpis' | 'evolution' | 'top_posts'; title: string | null; text: string | null }
    | { type: 'competitors'; title: string | null; data: { own: Competitor | null; competitors: Competitor[] } }
    | { type: 'ads'; title: string | null; data: Ads };

interface PreviewTimeline {
    label: string | null;
    granularity: 'week' | 'day';
    points: unknown[];
}

interface PreviewCard {
    key: string;
    label: string;
    total: number | null;
}

export interface ReportPreview {
    brand: { id: string; name: string };
    period: { from: string; to: string };
    blocks: PreviewBlock[];
    /** ¿Lleva totales? No, si la marca solo tiene cuentas que van aparte. */
    combined: boolean;
    cards: PreviewCard[];
    timeline: PreviewTimeline;
    channels: {
        id: string;
        network: string;
        label: string;
        notice: string | null;
        cards: PreviewCard[];
        timeline: PreviewTimeline;
    }[];
    networks: { label: string; notice: string | null; posts: unknown[] }[];
}
