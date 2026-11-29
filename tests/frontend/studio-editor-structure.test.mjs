import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { parse } from '@babel/parser';
import { parse as parseVue } from '@vue/compiler-sfc';
import test from 'node:test';

const editorPath = new URL('../../resources/js/Pages/Studio/Editor.vue', import.meta.url);
const js = new URL('../../resources/js/', import.meta.url);

test('the Studio editor page delegates workflows and has fewer than 40 top-level implementation declarations', () => {
    const { descriptor } = parseVue(readFileSync(editorPath, 'utf8'));
    const { program } = parse(descriptor.scriptSetup.content, { sourceType: 'module' });
    // Count each top-level binding declaration once, including destructured composable results.
    const declarations = program.body.reduce((count, node) => {
        if (node.type === 'VariableDeclaration') return count + node.declarations.length;
        if (node.type === 'FunctionDeclaration' || node.type === 'ClassDeclaration') return count + 1;
        return count;
    }, 0);
    assert.ok(declarations < 40, `Editor.vue has ${declarations} implementation declarations`);
});

test('PDF and the nine lazy dialogs stay outside the static editor graph', () => {
    const graph = new Set();
    function readImports(file) {
        if (graph.has(file.href)) return;
        graph.add(file.href);
        const source = readFileSync(file, 'utf8');
        const scripts = file.pathname.endsWith('.vue')
            ? Object.values(parseVue(source).descriptor).filter(block => block?.type === 'script').map(block => block.content)
            : [source];
        for (const script of scripts) {
            const { program } = parse(script, { sourceType: 'module', plugins: ['typescript'] });
            for (const statement of program.body) {
                const name = statement.source?.value;
                if (!name || statement.importKind === 'type' || statement.exportKind === 'type') continue;
                assert.doesNotMatch(name, /^pdf-lib(?:\/|$)/, file.pathname);
                const target = name.startsWith('@/') ? new URL(name.slice(2), js) :
                    name.startsWith('.') ? new URL(name, file) : null;
                if (!target) continue;
                const resolved = ['', '.js', '.ts', '.vue', '/index.js', '/index.ts']
                    .map(suffix => new URL(target.href + suffix))
                    .find(candidate => /\.(?:js|mjs|ts|vue)$/.test(candidate.pathname) && existsSync(candidate));
                if (resolved) readImports(resolved);
            }
        }
    }
    readImports(editorPath);
    for (const name of [
        'ExportDialog', 'BatchExportDialog', 'PresentationDialog', 'StudioDialog', 'StudioCollabPanel',
        'VariantsDialog', 'StudioFontsDialog', 'StudioChartsDialog', 'StudioDatasetsDialog',
    ]) {
        assert.ok(!graph.has(new URL(`Components/Studio/${name}.vue`, js).href), name);
    }
    const provider = readFileSync(new URL('../../app/Providers/AppServiceProvider.php', import.meta.url), 'utf8');
    assert.doesNotMatch(provider, /Vite\s*::\s*prefetch\s*\(/);
});
