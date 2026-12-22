<script setup>
defineProps({
    nodes: Array,
    parent: String,
    level: Number,
    expanded: Set,
    selected: String,
    focused: String,
    draggedOver: String,
    movable: Boolean,
});
const emit = defineEmits(['select', 'focusNode', 'toggle', 'dropNode', 'overNode', 'dragNode', 'dragEnd']);
</script>
<template>
    <li
        v-for="node in nodes.filter((item) => item.parent === (parent ?? null))"
        :key="node.id"
        role="treeitem"
        :aria-label="node.name"
        :aria-level="level"
        :aria-selected="selected === node.id"
        :aria-expanded="nodes.some((item) => item.parent === node.id) ? expanded.has(node.id) : undefined"
        :tabindex="focused === node.id ? 0 : -1"
        :data-node="node.id"
        class="min-w-0 rounded-sm focus-visible:outline-accent"
        @focus.self="emit('focusNode', node.id)"
        @dragover.stop="emit('overNode', $event, node.id)"
        @drop.prevent.stop="emit('dropNode', $event, node.id)"
    >
        <div
            class="flex min-h-10 items-center rounded-md px-1 text-sm motion-safe:transition-colors"
            :class="
                selected === node.id || draggedOver === node.id
                    ? 'bg-accent-soft text-accent-strong'
                    : 'hover:bg-surface-hover'
            "
            :draggable="movable && !['root', 'unclassified'].includes(node.id)"
            @dragstart.stop="emit('dragNode', $event, node)"
            @dragend="emit('dragEnd')"
            @click.stop="emit('select', node.id)"
        >
            <span
                v-if="nodes.some((item) => item.parent === node.id)"
                class="grid h-10 w-8 shrink-0 cursor-pointer place-items-center"
                aria-hidden="true"
                @click.stop="emit('toggle', node.id)"
                >{{ expanded.has(node.id) ? '▾' : '▸' }}</span
            >
            <span v-else aria-hidden="true" class="w-4 shrink-0"></span>
            <span class="min-w-0 flex-1 wrap-break-word py-1">{{ node.name }}</span>
            <span v-if="node.files" aria-hidden="true" class="shrink-0 px-1 text-xs text-foreground-muted">{{
                node.files
            }}</span>
        </div>
        <ul
            v-if="expanded.has(node.id) && nodes.some((item) => item.parent === node.id)"
            role="group"
            class="ms-2 border-s border-control-border ps-1"
        >
            <FolderBranch
                :nodes="nodes"
                :parent="node.id"
                :level="level + 1"
                :expanded="expanded"
                :selected="selected"
                :focused="focused"
                :dragged-over="draggedOver"
                :movable="movable"
                @select="(id) => emit('select', id)"
                @focus-node="(id) => emit('focusNode', id)"
                @toggle="(id) => emit('toggle', id)"
                @drop-node="(event, id) => emit('dropNode', event, id)"
                @over-node="(event, id) => emit('overNode', event, id)"
                @drag-node="(event, item) => emit('dragNode', event, item)"
                @drag-end="emit('dragEnd')"
            />
        </ul>
    </li>
</template>
