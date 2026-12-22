import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import test from 'node:test';

// Se comprueba en otro proceso: lo que falla es que no termine.
test('simular los relojes con un fotograma pendiente no deja el proceso vivo', () => {
    const script = `import { window } from './tests/frontend/support/dom.mjs';
        import { mock } from 'node:test';
        window.requestAnimationFrame(() => console.log('fotograma'));
        mock.timers.enable({ apis: ['setTimeout', 'setInterval'] });
        const cancelled = window.requestAnimationFrame(() => console.log('cancelado'));
        window.cancelAnimationFrame(cancelled);`;
    const run = spawnSync(process.execPath, ['--input-type=module', '-e', script], { encoding: 'utf8', timeout: 10_000 });
    assert.equal(run.signal, null);
    assert.equal(run.stdout.trim(), 'fotograma');
});
