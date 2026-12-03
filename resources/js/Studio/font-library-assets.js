import catalog from './font-library.json' with { type: 'json' };
import { setStudioFontLibraryUrls } from './font-library.js';

// Only the Latin WOFF2 assets in the shared catalog are configured as browser fonts.
const assets = import.meta.glob(
    [
        '../../../node_modules/@fontsource-variable/*/files/*-latin-wght-*.woff2',
        '../../../node_modules/@fontsource/*/files/*-latin-400-*.woff2',
    ],
    { eager: true, import: 'default', query: '?url' },
);

setStudioFontLibraryUrls(
    Object.fromEntries(
        catalog.flatMap((font) =>
            Object.values(font.files).map((file) => [
                file,
                assets[`../../../node_modules/${font.package}/files/${file}`],
            ]),
        ),
    ),
);
