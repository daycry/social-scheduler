import { newId, validateDocument } from './document.js';
import presets from './format-presets.json' with { type: 'json' };
import { campaignFamilies } from './template-catalog/campaigns.js';
import { composition } from './template-catalog/composition.js';
import { editorialFamilies } from './template-catalog/editorial.js';
import { productCollection } from './template-catalog/product-collection.js';
import { monthlyResults } from './template-catalog/monthly-results.js';
import { socialFamilies } from './template-catalog/social.js';
import { deckVariants, swissFamily } from './template-catalog/swiss.js';
import { applyTheme } from './template-catalog/theme.js';

const variants = [
    { layout: 'square', format: 'instagram_square', suffix: 'cuadrado', label: 'Cuadrado' },
    { layout: 'feed', format: 'instagram_feed', suffix: 'feed', label: 'Feed' },
    { layout: 'story', format: 'instagram_story', suffix: 'historia', label: 'Historia' },
];

const families = [...editorialFamilies, ...socialFamilies, ...campaignFamilies, swissFamily];
const entries = families.flatMap((family) =>
    variants.map(({ layout, format, suffix, label }) => ({
        key: `${family.key}-${suffix}`,
        name: `${family.family} · ${label}`,
        label,
        format,
        layout,
        family,
        pages: family.key === 'educativo' && layout === 'story' ? 3 : 1,
    })),
);

const education = campaignFamilies.find(({ key }) => key === 'educativo');
const neon = editorialFamilies.find(({ key }) => key === 'neon');
entries.push(
    {
        key: 'educativo-carrusel',
        name: 'Guía educativa · Carrusel',
        label: 'Carrusel',
        format: 'instagram_carousel',
        layout: 'carousel',
        family: education,
        pages: 3,
    },
    {
        key: monthlyResults.key,
        name: monthlyResults.family,
        label: 'Carrusel',
        format: 'instagram_carousel',
        layout: 'carousel',
        family: monthlyResults,
        pages: 4,
    },
    {
        key: productCollection.key,
        name: productCollection.family,
        label: 'Carrusel',
        format: 'instagram_carousel',
        layout: 'carousel',
        family: productCollection,
        pages: 3,
    },
    ...deckVariants.map((entry) => ({ ...entry, format: 'landscape', layout: 'landscape', family: swissFamily })),
    {
        key: 'neon-titulo',
        name: 'Título de vídeo neón',
        label: 'Título de vídeo',
        format: 'landscape',
        layout: 'landscape',
        family: neon,
        pages: 1,
    },
);

function metadata({
    key,
    name,
    label,
    format,
    family,
    pages,
    layout,
    allowedTextOverlaps = family.allowedTextOverlaps?.[layout],
}) {
    const { w: width, h: height, safeZone } = presets.find((preset) => preset.key === format);
    return {
        key,
        name,
        label,
        format,
        family: family.family,
        category: family.category,
        description: family.description,
        width,
        height,
        safeZone,
        pages,
        motion: format === 'instagram_story',
        // Page and layer paths are one-based, e.g. { 1: [['3', '5.2']] }.
        ...(allowedTextOverlaps && { allowedTextOverlaps }),
    };
}

export const STUDIO_TEMPLATES = Object.freeze(entries.map(metadata));
const catalog = new Map(entries.map((entry, index) => [entry.key, { ...entry, metadata: STUDIO_TEMPLATES[index] }]));

function instantiate(key, kit, privateFonts, nextId) {
    const entry = catalog.get(key);
    if (!entry) throw new Error('La plantilla seleccionada no está disponible.');
    const { width, height, motion } = entry.metadata;
    const { palette, darkPaper } = entry.family;
    const document = {
        schema_version: 1,
        width,
        height,
        pages: [],
        theme: { palette, ...(darkPaper && { darkPaper }) },
    };
    if (motion) {
        document.schema_version = 2;
        document.timeline = { fps: 30, audio_tracks: [] };
    }
    const compose = entry.compose ?? entry.family.compose;
    compose(composition(document, entry.family, motion, nextId), entry.layout);
    return validateDocument(applyTheme(document, kit, privateFonts).document);
}

export function createFromTemplate(key, kit = {}, privateFonts = []) {
    return instantiate(key, kit, privateFonts, newId);
}

export function compileStudioTemplate(key) {
    let sequence = 0;
    const document = instantiate(key, {}, [], (type) => `tpl_${key}_${type}_${++sequence}`);
    return { ...catalog.get(key).metadata, document };
}
