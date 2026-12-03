export function textOverlaps(texts, allowedPairs = []) {
    const overlaps = [];
    for (const [index, first] of texts.entries()) {
        for (const second of texts.slice(index + 1)) {
            const allowed = allowedPairs.some(
                ([a, b]) => (a === first.key && b === second.key) || (a === second.key && b === first.key),
            );
            if (allowed) continue;
            if (first.boxes.some((a) => second.boxes.some((b) => intersects(a, b)))) overlaps.push([first, second]);
        }
    }
    return overlaps;
}

const intersects = (a, b) => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;

export function textBoxBounds(left, top, width, height, [a, b, c, d, x, y]) {
    const corners = [
        [left, top],
        [left + width, top],
        [left + width, top + height],
        [left, top + height],
    ];
    const xs = corners.map(([u, v]) => a * u + c * v + x);
    const ys = corners.map(([u, v]) => b * u + d * v + y);
    return { left: Math.min(...xs), right: Math.max(...xs), top: Math.min(...ys), bottom: Math.max(...ys) };
}
