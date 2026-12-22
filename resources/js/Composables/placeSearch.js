import { HttpError, requestJson, serverMessage } from '../lib/http.js';

// Búsqueda de lugares de Meta para `location_id` (Instagram) y `place` (Facebook). Sin permiso de Meta el servidor responde 422 con el
// motivo y el compositor deja pegar el id a mano: nunca se envía nada a Meta desde el navegador.
export const PLACE_ID_PATTERN = /^\d{1,20}$/;
const FAILED = 'No se pudo buscar lugares. Pega el id del lugar a mano.';

/** @returns {Promise<{places: Array<{id: string, name: string, detail: ?string}>, error: ?string}>} */
export async function searchPlaces(brandId, accountId, query) {
    const q = String(query ?? '').trim();
    if (q.length < 2) return { places: [], error: 'Escribe al menos 2 caracteres para buscar.' };
    try {
        const body = await requestJson(
            'GET',
            `${route('brands.connections.places', { brand: brandId, account: accountId })}?${new URLSearchParams({ q })}`,
            {
                errorMessage: (data) => serverMessage(data) || FAILED,
            },
        );
        return Array.isArray(body?.places) ? { places: body.places, error: null } : { places: [], error: FAILED };
    } catch (failure) {
        return { places: [], error: failure instanceof HttpError ? failure.message : FAILED };
    }
}
