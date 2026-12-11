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
