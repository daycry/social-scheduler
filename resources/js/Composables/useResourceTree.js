import { computed, nextTick, reactive, ref } from 'vue';
import { treeKey } from '../lib/resourceTree.js';

export function useResourceTree(folders, selected, select, includeUnclassified = false) {
    const focused = ref(selected.value);
    const nodes = computed(() => [
        { id: 'root', name: 'Raíz de la marca', parent: null },
        ...folders.value.map((f) => ({ id: f.id, name: f.name, parent: f.parent_id ?? 'root', files: f.files })),
        ...(includeUnclassified ? [{ id: 'unclassified', name: 'Sin clasificar', parent: null }] : []),
    ]);
    const folderName = (id) => nodes.value.find((n) => n.id === (id ?? 'root'))?.name ?? 'Carpeta';
    const ancestors = (id) => {
        const names = [];
        let node = nodes.value.find((n) => n.id === id);
        while (node && names.length < 7) {
            names.unshift(node);
            node = nodes.value.find((n) => n.id === node.parent);
        }
        return names;
    };
    const path = (id) =>
        ancestors(id)
            .map((node) => node.name)
            .join(' / ');
    const expanded = reactive(new Set(['root']));
    /** Despliega las carpetas que contienen la indicada. */
    function reveal(id) {
        for (const node of ancestors(id).slice(0, -1)) expanded.add(node.id);
    }
    reveal(selected.value);
    const tree = ref(null);
    function focusNode(id) {
        focused.value = id;
        nextTick(() => tree.value?.querySelector('[data-node="' + id + '"]')?.focus());
    }
    function toggle(id) {
        if (expanded.has(id)) expanded.delete(id);
        else expanded.add(id);
        focusNode(id);
    }
    let buffer = '',
        lastKey = 0;
    function keydown(event) {
        if (event.ctrlKey || event.altKey || event.metaKey) return;
        let key = event.key;
        if (key === 'Enter' || key === ' ') {
            event.preventDefault();
            select(focused.value);
            return;
        }
        if (key.length === 1) {
            buffer = Date.now() - lastKey < 600 ? buffer + key : key;
            lastKey = Date.now();
            key = buffer;
        } else if (!['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(key)) return;
        event.preventDefault();
        focusNode(treeKey(nodes.value, expanded, focused.value, key));
    }

    return { nodes, folderName, ancestors, path, reveal, expanded, tree, focused, focusNode, toggle, keydown };
}
