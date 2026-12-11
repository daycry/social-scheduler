/** @typedef {import('../types/resources').TreeNode} TreeNode */
/** @param {TreeNode[]} nodes @param {Set<string>} expanded @param {string} id @param {string} key */
export function treeKey(nodes, expanded, id, key) {
    /** @param {string|null} parent @returns {TreeNode[]} */
    const children = (parent) => nodes.filter((node) => node.parent === parent);
    /** @param {string|null} parent @returns {TreeNode[]} */
    const visible = (parent) =>
        children(parent).flatMap((node) => [node, ...(expanded.has(node.id) ? visible(node.id) : [])]);
    const ordered = visible(null);
    const index = ordered.findIndex((node) => node.id === id);
    const child = children(id)[0];
    switch (key) {
        case 'ArrowDown':
            return ordered[index + 1]?.id ?? id;
        case 'ArrowUp':
            return ordered[index - 1]?.id ?? id;
        case 'Home':
            return ordered[0]?.id ?? id;
        case 'End':
            return ordered.at(-1)?.id ?? id;
        case 'ArrowRight':
            if (child && expanded.has(id)) return child.id;
            if (child) expanded.add(id);
            return id;
        case 'ArrowLeft':
            if (expanded.delete(id) && child) return id;
            return ordered[index]?.parent ?? id;
        default: {
            const search = key.toLocaleLowerCase();
            const start = index + (search.length > 1 ? 0 : 1);
            return (
                [...ordered.slice(start), ...ordered.slice(0, start)].find((node) =>
                    node.name.toLocaleLowerCase().startsWith(search),
                )?.id ?? id
            );
        }
    }
}

/** El orden del conjunto es también el orden del borrador.
 * @param {import('../types/resources').ResourceSelection} selection
 * @param {string[]} visible
 * @param {string} id
 * @param {{ctrlKey?:boolean,metaKey?:boolean,shiftKey?:boolean}} modifiers
 */
export function selectResources(selection, visible, id, { ctrlKey, metaKey, shiftKey }) {
    const toggle = ctrlKey || metaKey;
    if (shiftKey && selection.anchor !== null && visible.includes(selection.anchor)) {
        const start = visible.indexOf(selection.anchor),
            end = visible.indexOf(id);
        const range = visible.slice(Math.min(start, end), Math.max(start, end) + 1);
        if (end < start) range.reverse();
        return { anchor: selection.anchor, ids: [...new Set([...(toggle ? selection.ids : []), ...range])] };
    }
    const ids = toggle ? selection.ids.filter((value) => value !== id) : [];
    if (!toggle || !selection.ids.includes(id)) ids.push(id);
    return { anchor: id, ids };
}
