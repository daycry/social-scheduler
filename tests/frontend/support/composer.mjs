/** Props mínimas de `Posts/Compose` con una cuenta de Facebook, para las pruebas que montan el compositor. */
export const account = (id = 'cuenta-1', extra = {}) => ({
    id, network: 'facebook', network_label: 'Facebook', name: 'Página uno', username: null, status: 'conectada', available: true, direct_post: false,
    publishing_notice: null, can_comment: true, comment_note: null, audio: { embedded_video_types: [], catalog_types: [], recommended_music_types: [], note: '' },
    instagram_presets: null, instagram_audio: null, linkedin: null, pinterest: null, visibilities: null, limits: null, ...extra,
});

export const composerProps = (extra = {}) => ({
    brand: { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }, accounts: [account()],
    contentTypes: { facebook: [{ value: 'facebook_text', label: 'Texto', description: '', limitations: [] }] }, typeLabels: { facebook_text: 'Texto' },
    limits: { facebook_text: { max_chars: 5000, max_hashtags: null } }, firstCommentMax: { facebook_text: 1000 }, mediaMeta: {}, altMax: 1000, presets: {},
    drivePicker: null, giphy: { enabled: true }, savedTexts: [], campaigns: [], post: null, initialScheduledAt: null, bestTimeNotice: null, csrfToken: 'x', ...extra,
});

/** Sustituye `fetch` por respuestas JSON según el nombre de ruta; lo no previsto responde `{}`. */
export function mockApi(t, replies = {}) {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options = {}) => {
        const name = String(url).split('/')[1];
        calls.push({ name, url: String(url), method: options.method, body: options.body ? JSON.parse(options.body) : undefined });
        const reply = replies[name];
        const { status = 200, ...data } = await (typeof reply === 'function' ? reply({ url: String(url), options }) : reply) ?? {};
        return Response.json(data, { status });
    });
    return calls;
}
