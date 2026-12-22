<script setup>
import { Link } from '@inertiajs/vue3';
import StatusBadge from '@/Components/StatusBadge.vue';
import { itemName } from '@/lib/postLabel';
import NetworkTag from './NetworkTag.vue';
import PostBadge from './PostBadge.vue';
import PublishNowButton from './PublishNowButton.vue';

/** @import { ScheduledCalendarItem } from '@/types/calendar' */
/** Publicación en la semana y en el mes. `compact` es la del mes: sin estado y con el texto en una línea. */
defineProps({
    item: { type: /** @type {import('vue').PropType<ScheduledCalendarItem>} */ (Object), required: true },
    compact: Boolean,
    sending: Boolean,
});
defineEmits(['publish']);

/** @typedef {'approval' | 'series' | 'manual' | 'notes'} Badge */
/** @type {(Badge | 'networks' | 'status')[]} */
const WEEK_MARKS = ['networks', 'status', 'approval', 'series', 'manual', 'notes'];
/** @type {(Badge | 'networks' | 'status')[]} */
const MONTH_MARKS = ['series', 'approval', 'manual', 'networks', 'notes'];
/** @type {Record<Badge, (item: ScheduledCalendarItem) => unknown>} */
const shows = {
    approval: (item) => item.approval_status,
    series: (item) => item.series_id,
    manual: (item) => item.manual_pending,
    notes: (item) => item.has_notes,
};
</script>

<template>
    <article
        :draggable="item.editable"
        class="rounded-sm border p-1 text-xs shadow-xs"
        :class="item.editable ? 'cursor-move bg-surface' : 'bg-canvas'"
    >
        <Link :href="route('posts.edit', item.id)" class="block">
            <span class="flex flex-wrap items-center gap-1">
                <span :class="compact ? 'text-foreground-subtle' : 'text-foreground-muted'">{{ item.local_time }}</span>
                <template v-for="mark in compact ? MONTH_MARKS : WEEK_MARKS" :key="mark">
                    <template v-if="mark === 'networks'">
                        <NetworkTag
                            v-for="target in item.targets"
                            :key="target.network + target.content_type + target.account_name"
                            :target="target"
                            short
                        />
                    </template>
                    <StatusBadge v-else-if="mark === 'status'" :status="item.status" :label="item.status_label" />
                    <PostBadge
                        v-else-if="shows[mark](item)"
                        :kind="mark"
                        :approval="item.approval_status"
                        :due="!compact"
                    />
                </template>
            </span>
            <span class="text-foreground" :class="compact ? 'line-clamp-1' : 'line-clamp-2'">{{
                item.text || 'Sin texto'
            }}</span>
        </Link>
        <PublishNowButton
            v-if="sending || item.can_publish_now"
            small
            :class="{ 'mt-0.5': !compact }"
            :name="itemName(item)"
            :sending="sending"
            @publish="$emit('publish', $event)"
        />
    </article>
</template>
