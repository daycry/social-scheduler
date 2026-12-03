import { Ellipse, Path, Rect, util } from 'fabric';

function polygonPath(width, height, count, innerRadius = 1) {
    const star = innerRadius < 1;
    const vertices = star ? 2 * count : count;
    return [
        ...Array.from({ length: vertices }, (_, index) => {
            const angle = (2 * Math.PI * index) / vertices - Math.PI / 2;
            const radius = star && index % 2 ? innerRadius : 1;
            return [
                index === 0 ? 'M' : 'L',
                (width * (1 + radius * Math.cos(angle))) / 2,
                (height * (1 + radius * Math.sin(angle))) / 2,
            ];
        }),
        ['Z'],
    ];
}

function heartPath(width, height) {
    const commands = [
        ['M', 0.5, 0.94],
        ['C', 0.36, 0.82, 0, 0.57, 0, 0.31],
        ['C', 0, 0.04, 0.32, 0, 0.5, 0.23],
        ['C', 0.68, 0, 1, 0.04, 1, 0.31],
        ['C', 1, 0.57, 0.64, 0.82, 0.5, 0.94],
        ['Z'],
    ];
    return commands.map(([command, ...coords]) => [
        command,
        ...coords.map((value, index) => value * (index % 2 ? height : width)),
    ]);
}

export function createStudioMask(element, object) {
    const { mask, width, height } = element;
    if (!mask) return undefined;
    // Clip paths live in the object's center-based plane. The descriptor uses the local top-left.
    const left = (width - object.width) / 2;
    const top = (height - object.height) / 2;
    const options = { originX: 'center', originY: 'center', left, top, fill: '#000000', strokeWidth: 0 };
    if (mask.type === 'ellipse') return new Ellipse({ ...options, rx: width / 2, ry: height / 2 });
    if (mask.type === 'rounded_rect') {
        const radius = Math.min(mask.radius ?? 0, width / 2, height / 2);
        return new Rect({ ...options, width, height, rx: radius, ry: radius });
    }

    let data;
    switch (mask.type) {
        case 'star':
            data = polygonPath(width, height, mask.points, mask.innerRadius);
            break;
        case 'polygon':
            data = polygonPath(width, height, mask.sides);
            break;
        case 'heart':
            data = heartPath(width, height);
            break;
        case 'path':
            // SVG defines a zero-radius arc as a line. Fabric's arc converter omits it.
            data = util.parsePath(mask.d).map((command) => {
                if ((command[0] === 'A' || command[0] === 'a') && (command[1] === 0 || command[2] === 0)) {
                    return [command[0] === 'A' ? 'L' : 'l', command[6], command[7]];
                }
                return command;
            });
            break;
    }
    const path = new Path(data, options);
    path.set({ left: path.pathOffset.x - object.width / 2, top: path.pathOffset.y - object.height / 2 });
    return path;
}
