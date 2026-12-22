import { STUDIO_TEMPLATES } from './templates.js';

const FORMAT_ORDER = ['Feed', 'Cuadrado', 'Historia'];
const formatRank = ({ label }) => (FORMAT_ORDER.indexOf(label) + FORMAT_ORDER.length + 1) % (FORMAT_ORDER.length + 1);
const searchText = (value) =>
    value
        .trim()
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();

/** Un diseño del catálogo con todos sus formatos. */
export const TEMPLATE_DESIGNS = [...new Set(STUDIO_TEMPLATES.map(({ family }) => family))].map((name) => {
    const variants = STUDIO_TEMPLATES.filter(({ family }) => family === name).toSorted(
        (first, second) => formatRank(first) - formatRank(second),
    );
    const { category, description } = variants[0];
    return { name, category, description, variants };
});

export const TEMPLATE_CATEGORIES = [...new Set(TEMPLATE_DESIGNS.map(({ category }) => category))];

export function findTemplateDesigns({ term = '', category = '' } = {}) {
    const words = searchText(term);
    return TEMPLATE_DESIGNS.filter(
        (design) =>
            (!category || design.category === category) &&
            searchText(
                [
                    design.name,
                    design.category,
                    design.description,
                    ...design.variants.map(({ name, label }) => `${name} ${label}`),
                ].join(' '),
            ).includes(words),
    );
}
