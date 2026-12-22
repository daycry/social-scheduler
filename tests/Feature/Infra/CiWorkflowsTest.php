<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

/** Los workflows y los scripts de `scripts/ci` se prueban aqui con git y gh de mentira: en GitHub un fallo suyo solo se ve al fusionar. */
function ciWorkflow(string $name): array
{
    return Yaml::parseFile(base_path(".github/workflows/$name.yml"));
}

/** Script `run` del paso con ese nombre. */
function ciStepScript(array $job, string $step): string
{
    return collect($job['steps'])->firstWhere('name', $step)['run'];
}

beforeEach(function () {
    if (! Process::run(['bash', '-c', 'true'])->successful()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $this->sandbox = str_replace('\\', '/', sys_get_temp_dir()).'/ci-'.uniqid();
    File::ensureDirectoryExists($this->sandbox);
});

afterEach(function () {
    if (isset($this->sandbox)) {
        File::deleteDirectory($this->sandbox);
    }
});

it('la CI y el nocturno usan la version de PHP de produccion', function (string $workflow) {
    preg_match('/PHP_BIN="\$\{PHP_BIN:-php([\d.]+)\}"/', file_get_contents(base_path('deploy/hestia/deploy.sh')), $production);
    $definition = ciWorkflow($workflow);

    expect($definition['env']['PHP_VERSION'])->toBe($production[1]);
    $versions = collect($definition['jobs'])->flatMap(fn (array $job) => $job['steps'])
        ->filter(fn (array $step) => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php'))->pluck('with.php-version');
    expect($versions)->not->toBeEmpty()->each->toBe('${{ env.PHP_VERSION }}');
})->with(['ci', 'nightly']);

it('el check requerido espera a todos los jobs, tambien a la auditoria de dependencias', function () {
    $jobs = ciWorkflow('ci')['jobs'];

    expect($jobs['tests']['needs'])->toEqualCanonicalizing(array_keys(collect($jobs)->except('tests')->all()))
        ->and($jobs['tests']['if'])->toBe('${{ always() }}')
        ->and(collect($jobs['audit']['steps'])->pluck('run')->filter()->values()->all())->toBe(['composer audit --locked', 'npm audit --omit=dev'])
        ->and($jobs['audit'])->not->toHaveKey('continue-on-error');
    foreach (collect($jobs)->except('tests', 'audit', 'changes') as $name => $job) {
        expect($job['needs'])->toBe('changes', $name)->and($job['if'])->toBe("needs.changes.outputs.docs_only != 'true'", $name);
    }
});

it('el check requerido solo admite jobs omitidos en una PR de documentacion', function (string $docsOnly, string $results, bool $passes) {
    $script = ciStepScript(ciWorkflow('ci')['jobs']['tests'], 'Todos los jobs en verde');

    $run = Process::env(['DOCS_ONLY' => $docsOnly, 'RESULTS' => $results])->run(['bash', '-e', '-c', $script]);

    expect($run->successful())->toBe($passes, $run->output().$run->errorOutput());
})->with([
    'todo en verde' => ['false', 'success success success', true],
    'documentacion' => ['true', 'success skipped skipped', true],
    'omitido con codigo' => ['false', 'success skipped success', false],
    'fallo en documentacion' => ['true', 'success failure skipped', false],
    'cancelado' => ['false', 'success cancelled', false],
    'fallo al clasificar' => ['', 'failure skipped skipped', false],
]);

it('clasifica como documentacion solo lo que ningun test lee', function (array $changes, string $expected) {
    $git = fn (string ...$args) => Process::path($this->sandbox)
        ->run(['git', '-c', 'user.name=ci', '-c', 'user.email=ci@example.test', '-c', 'commit.gpgsign=false', '-c', 'core.autocrlf=false', ...$args])->throw();
    $write = function (array $files) use ($git) {
        foreach ($files as $path => $content) {
            File::ensureDirectoryExists(dirname("$this->sandbox/$path"));
            $content === null ? File::delete("$this->sandbox/$path") : File::put("$this->sandbox/$path", $content);
        }
        $git('add', '-A');
        $git('commit', '-q', '--allow-empty', '-m', 'cambio');
    };
    $git('init', '-q');
    $write(['docs/guia.md' => 'a', 'docs/leida.md' => 'a', 'app/A.php' => 'a', 'tests/LeeTest.php' => "read('docs/leida.md')"]);
    $write($changes);

    $run = Process::path($this->sandbox)->run(['bash', str_replace('\\', '/', base_path('scripts/ci/docs-only.sh')), 'HEAD^1', 'HEAD']);

    expect($run->successful())->toBeTrue($run->errorOutput())->and(trim($run->output()))->toBe($expected);
})->with([
    'una guia' => [['docs/guia.md' => 'b'], 'true'],
    'nombre con espacios y acentos' => [['docs/guía rápida.md' => 'b'], 'true'],
    'captura' => [['docs/img/a.png' => 'b'], 'true'],
    'guia y codigo' => [['docs/guia.md' => 'b', 'app/A.php' => 'b'], 'false'],
    'documento que lee un test' => [['docs/leida.md' => 'b'], 'false'],
    'codigo movido a docs' => [['app/A.php' => null, 'docs/A.md' => 'a'], 'false'],
    'script dentro de docs' => [['docs/x.php' => 'b'], 'false'],
    'sin cambios' => [[], 'false'],
]);

it('sin poder comparar los commits falla en vez de saltarse la suite', function () {
    Process::path($this->sandbox)->run(['git', 'init', '-q'])->throw();

    expect(Process::path($this->sandbox)->run(['bash', str_replace('\\', '/', base_path('scripts/ci/docs-only.sh')), 'HEAD^1', 'HEAD'])->successful())->toBeFalse();
});

it('avisa con una issue por workflow cuando fallan la CI de main o el nocturno', function (string $workflow, string $conclusion, string $existing, string $expected) {
    $definition = ciWorkflow('ci-failure-notify');
    $job = $definition['jobs']['notify'];
    File::put("$this->sandbox/gh", "#!/usr/bin/env bash\nif [ \"\$1 \$2\" = 'issue list' ]; then printf '%s' \"\$EXISTING\"; else printf '%s|' \"\$@\"; fi\n");
    chmod("$this->sandbox/gh", 0755);

    $run = Process::env(['WORKFLOW' => $workflow, 'CONCLUSION' => $conclusion, 'EXISTING' => $existing, 'RUN_URL' => 'https://ci.test/1', 'SHA' => 'abc', 'SANDBOX' => $this->sandbox])
        ->run(['bash', '-e', '-c', 'PATH="$(cd "$SANDBOX" && pwd):$PATH"'."\n".ciStepScript($job, 'Open or close the CI-red issue')]);

    expect($run->successful())->toBeTrue($run->errorOutput());
    $expected === '' ? expect($run->output())->toBe('') : expect($run->output())->toStartWith($expected);
    expect($definition['on']['workflow_run']['workflows'])->toContain($workflow)
        ->and($job['if'])->toContain("head_branch == 'main'", '"push"', '"schedule"');
})->with([
    ['CI', 'failure', '', 'issue|create|--title|CI en rojo en main|'],
    ['Nightly E2E', 'timed_out', '', 'issue|create|--title|Nightly E2E en rojo en main|'],
    ['Nightly E2E', 'failure', '7', 'issue|comment|7|'],
    ['CI', 'success', '7', 'issue|close|7|'],
    ['CI', 'success', '', ''],
]);

it('la CI falla si se omiten mas tests de los previstos', function (string $format, string $report, bool $passes, string $limit = '0') {
    File::put("$this->sandbox/informe", $report);

    $run = Process::path($this->sandbox)->run(['bash', str_replace('\\', '/', base_path('scripts/ci/max-skipped.sh')), $format, 'informe', $limit]);

    expect($run->successful())->toBe($passes, $run->output().$run->errorOutput());
})->with([
    'pest: todos' => ['junit', '<testsuites><testsuite tests="2" skipped="0"><testcase name="a"/><testcase name="b"/></testsuite></testsuites>', true],
    'pest: uno omitido' => ['junit', "<testsuites><testsuite tests=\"2\" skipped=\"1\"><testcase name=\"a\"/><testcase name=\"b\">\n<skipped/></testcase></testsuite></testsuites>", false],
    'pest: dentro del tope' => ['junit', "<testsuites><testcase name=\"a\"/><testcase name=\"b\"><skipped/></testcase><testcase name=\"c\">\n<skipped/></testcase></testsuites>", true, '2'],
    'pest: por encima del tope' => ['junit', "<testsuites><testcase name=\"a\"/><testcase name=\"b\"><skipped/></testcase><testcase name=\"c\">\n<skipped/></testcase></testsuites>", false, '1'],
    'pest: ninguno' => ['junit', '<testsuites/>', false],
    'resumen de pest: dentro del tope' => ['pest', "\n  \e[90mTests:\e[39m    \e[33;1m9 skipped\e[39;22m\e[90m,\e[39m \e[32;1m6427 passed\e[39;22m (50638 assertions)\n", true, '9'],
    'resumen de pest: por encima del tope' => ['pest', "  Tests:    10 skipped, 6426 passed (50638 assertions)\n", false, '9'],
    'resumen de pest: ninguno omitido' => ['pest', "  Tests:    6436 passed (50638 assertions)\n", true],
    'resumen de pest: sin resumen' => ['pest', "  Duration: 1s\n", false, '9'],
    'python: todos' => ['unittest', "Ran 8 tests in 4.5s\n\nOK\n", true],
    'python: uno omitido' => ['unittest', "Ran 8 tests in 4.5s\n\nOK (skipped=1)\n", false],
    'python: ninguno' => ['unittest', "Ran 0 tests in 0.0s\n\nNO TESTS RAN\n", false],
    'informe vacio' => ['junit', '', false],
]);

it('el job de Pest vigila los tests omitidos', function () {
    $runs = collect(ciWorkflow('ci')['jobs']['php']['steps'])->pluck('run')->implode("\n");

    expect($runs)->toContain('| tee pest.log', 'max-skipped.sh pest pest.log 9')
        ->and(collect(ciWorkflow('ci')['jobs']['php']['steps'])->firstWhere('name', 'Tests')['shell'])->toBe('bash');
});

it('el nocturno trae el modelo de imagen y ejecuta el audio y video dentro del cgroup limitado', function () {
    $jobs = ciWorkflow('nightly')['jobs'];
    $native = collect($jobs['native-av']['steps']);

    expect(collect($jobs['e2e']['steps'])->pluck('run')->implode("\n"))->toContain('setup-runtime.py --download-model')
        ->and($jobs['e2e']['env']['E2E_AV_CGROUP'])->toBe(1)
        ->and($native->pluck('run')->implode("\n"))->toContain('delegated-cgroup.sh php artisan test --compact --filter=StudioAv', '--log-junit native-av-junit.xml', 'max-skipped.sh junit native-av-junit.xml', 'tests/studio_runtime/test_av_linux.py', 'max-skipped.sh unittest native-av-cgroup.log')
        ->and($native->pluck('continue-on-error')->filter())->toBeEmpty()
        ->and(file_get_contents(base_path('scripts/ci/delegated-cgroup.sh')))->toContain('MemoryMax=3G', 'MemorySwapMax=0', 'Delegate=yes');
});

it('Pint tiene su propio job y composer check pasa las comprobaciones estaticas de la CI', function () {
    $jobs = ciWorkflow('ci')['jobs'];
    $runs = fn (string $job) => collect($jobs[$job]['steps'])->pluck('run')->implode("\n");
    $check = implode("\n", json_decode(File::get(base_path('composer.json')), true)['scripts']['check']);

    expect($runs('pint'))->toContain('vendor/bin/pint --test')
        ->and($runs('php'))->not->toContain('pint')
        ->and($check)->toContain('pint --test', 'npm run lint', 'npm run format:check', 'npm run typecheck');
});
