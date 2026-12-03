import { writeFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { STUDIO_TEMPLATES, compileStudioTemplate } from '../../resources/js/Studio/templates.js';

export function serializeStudioTemplates() {
    // One entry per line keeps the generated file diffable without expanding every element field.
    return (
        '[\n' +
        STUDIO_TEMPLATES.map(({ key }) => '    ' + JSON.stringify(compileStudioTemplate(key))).join(',\n') +
        '\n]\n'
    );
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    writeFileSync(
        new URL('../../resources/js/Studio/templates.generated.json', import.meta.url),
        serializeStudioTemplates(),
    );
}
