/** @import { PropType } from 'vue' */
/** @import { BulkCreatePageProps, BulkIndexPageProps, BulkRun } from '@/types/studio-bulk' */

/** @satisfies {Required<import('vue').ComponentObjectPropsOptions<BulkCreatePageProps>>} */
export const bulkCreateProps = {
    brand: { type: /** @type {PropType<BulkCreatePageProps['brand']>} */ (Object), required: true },
    design: { type: /** @type {PropType<BulkCreatePageProps['design']>} */ (Object), required: true },
    slots: { type: /** @type {PropType<BulkCreatePageProps['slots']>} */ (Array), required: true },
    accounts: { type: /** @type {PropType<BulkCreatePageProps['accounts']>} */ (Array), required: true },
    fonts: { type: /** @type {PropType<BulkCreatePageProps['fonts']>} */ (Array), required: true },
    limits: { type: /** @type {PropType<BulkCreatePageProps['limits']>} */ (Object), required: true },
};

/** @satisfies {Required<import('vue').ComponentObjectPropsOptions<{run: BulkRun}>>} */
export const bulkShowProps = { run: { type: /** @type {PropType<BulkRun>} */ (Object), required: true } };

/** @satisfies {Required<import('vue').ComponentObjectPropsOptions<BulkIndexPageProps>>} */
export const bulkIndexProps = {
    brand: { type: /** @type {PropType<BulkIndexPageProps['brand']>} */ (Object), required: true },
    runs: { type: /** @type {PropType<BulkIndexPageProps['runs']>} */ (Array), required: true },
    pagination: { type: /** @type {PropType<BulkIndexPageProps['pagination']>} */ (Object), required: true },
};
