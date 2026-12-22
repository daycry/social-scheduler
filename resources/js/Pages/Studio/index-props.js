/** @import { PropType } from 'vue' */
/** @import { StudioIndexPageProps, StudioTemplatesPageProps } from '@/types/studio-index' */

/** @satisfies {Required<import('vue').ComponentObjectPropsOptions<StudioIndexPageProps>>} */
export const studioIndexProps = {
    brand: /** @type {PropType<StudioIndexPageProps['brand']>} */ (Object),
    designs: /** @type {PropType<StudioIndexPageProps['designs']>} */ (Object),
    folders: /** @type {PropType<StudioIndexPageProps['folders']>} */ (Array),
    filters: /** @type {PropType<StudioIndexPageProps['filters']>} */ (Object),
    shared: { type: /** @type {PropType<StudioIndexPageProps['shared']>} */ (Array), default: () => [] },
};

/** @satisfies {Required<import('vue').ComponentObjectPropsOptions<StudioTemplatesPageProps>>} */
export const studioTemplatesProps = {
    brand: /** @type {PropType<StudioTemplatesPageProps['brand']>} */ (Object),
    designs: { type: /** @type {PropType<StudioTemplatesPageProps['designs']>} */ (Object), required: true },
    folders: { type: /** @type {PropType<StudioTemplatesPageProps['folders']>} */ (Array), required: true },
    filters: { type: /** @type {PropType<StudioTemplatesPageProps['filters']>} */ ([Object, Array]), required: true },
    templateKit: {
        type: /** @type {PropType<StudioTemplatesPageProps['templateKit']>} */ (Object),
        default: () => ({}),
    },
    fonts: { type: /** @type {PropType<StudioTemplatesPageProps['fonts']>} */ (Array), default: () => [] },
};
