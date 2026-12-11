/** @import { PropType } from 'vue' */
/** @import { StudioIndexPageProps } from '@/types/studio-index' */

/** @satisfies {Required<import('vue').ComponentObjectPropsOptions<StudioIndexPageProps>>} */
export const studioIndexProps = {
    brand: /** @type {PropType<StudioIndexPageProps['brand']>} */ (Object),
    designs: /** @type {PropType<StudioIndexPageProps['designs']>} */ (Object),
    templateKit: { type: /** @type {PropType<StudioIndexPageProps['templateKit']>} */ (Object), default: () => ({}) },
    folders: /** @type {PropType<StudioIndexPageProps['folders']>} */ (Array),
    filters: /** @type {PropType<StudioIndexPageProps['filters']>} */ (Object),
    fonts: { type: /** @type {PropType<StudioIndexPageProps['fonts']>} */ (Array), default: () => [] },
    shared: { type: /** @type {PropType<StudioIndexPageProps['shared']>} */ (Array), default: () => [] },
};
