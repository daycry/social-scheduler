import { reactive } from 'vue';
import { HttpError, requestJson, serverMessage } from '../lib/http.js';

// Datos de la cuenta de TikTok en Direct Post (`creator_info`), consultados al abrir el compositor como piden las Content Sharing
// Guidelines de TikTok: nombre del creador, visibilidades que admite e interacciones que tiene desactivadas. Una consulta por cuenta.
const state = reactive({});
const FAILED = 'No se pudo consultar tu cuenta de TikTok.';

export function tiktokCreator(accountId) {
    return state[accountId] ?? { loading: false, data: null, error: null };
}

export async function loadTiktokCreator(brandId, accountId, retry = false) {
    if (state[accountId]?.loading || state[accountId]?.data || (!retry && state[accountId]?.error != null)) return;
    state[accountId] = { loading: true, data: null, error: null };
    try {
        const body = await requestJson(
            'GET',
            route('brands.connections.tiktok-creator', { brand: brandId, account: accountId }),
            {
                errorMessage: (data) => serverMessage(data) || FAILED,
            },
        );
        const valid = typeof body?.nickname === 'string' && Array.isArray(body.privacy_level_options);
        state[accountId] = { loading: false, data: valid ? body : null, error: valid ? null : FAILED };
    } catch (failure) {
        state[accountId] = {
            loading: false,
            data: null,
            error: failure instanceof HttpError ? failure.message : FAILED,
        };
    }
}

/** Visibilidades de Direct Post con su nombre en el compositor. */
export const PRIVACY_LABELS = {
    PUBLIC_TO_EVERYONE: 'Todo el mundo',
    MUTUAL_FOLLOW_FRIENDS: 'Amigos',
    FOLLOWER_OF_CREATOR: 'Seguidores',
    SELF_ONLY: 'Solo yo',
};

/** Interruptor -> campo de `creator_info` que lo bloquea cuando la cuenta lo tiene desactivado en TikTok. */
export const CREATOR_LOCKS = {
    disable_comment: 'comment_disabled',
    disable_duet: 'duet_disabled',
    disable_stitch: 'stitch_disabled',
};

export const MUSIC_USAGE_URL = 'https://www.tiktok.com/legal/page/global/music-usage-confirmation/en';
export const BRANDED_CONTENT_URL = 'https://www.tiktok.com/legal/page/global/bc-policy/en';
