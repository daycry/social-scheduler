<?php

use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Auditoria A-10: el despliegue compila ANTES de entrar en mantenimiento, comprueba la CI, hace el volcado
 * previo a migrate y la vuelta atras se puede ensayar en seco. Se lee el script y su `--dry-run` (sin tocar nada).
 */
function dryRunSteps(string ...$args): array
{
    $result = Process::run(['bash', base_path('deploy/hestia/deploy.sh'), '--dry-run', ...$args]);
    test()->assertTrue($result->successful(), $result->errorOutput());

    preg_match_all('/^\s*\d+\. \[(\w+)\]/m', $result->output(), $m);

    return $m[1];
}

function bashAvailable(): bool
{
    return Process::run(['bash', '-c', 'true'])->successful();
}

it('el script tiene sintaxis valida', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }

    foreach (['hestia/deploy.sh', 'backup/backup.sh', 'backup/restore.sh', 'github/protect-main.sh'] as $script) {
        $r = Process::run(['bash', '-n', base_path("deploy/$script")]);
        expect($r->successful())->toBeTrue("$script: ".$r->errorOutput());
    }
});

it('despliega en el orden: fetch, CI, compilar, Chromium, down, volcado, codigo, migrate, up, smoke', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }

    $steps = dryRunSteps();

    $order = ['fetch', 'ci', 'build', 'chromium', 'down', 'dump', 'code', 'swap', 'migrate', 'cache', 'queue', 'up', 'smoke'];
    $positions = array_map(fn ($tag) => array_search($tag, $steps, true), $order);

    expect($positions)->each->not->toBeFalse()
        ->and($positions)->toBe(collect($positions)->sort()->values()->all());
});

it('compilar y comprobar la CI van antes del mantenimiento y el volcado antes de migrate', function () {
    $sh = file_get_contents(base_path('deploy/hestia/deploy.sh'));

    // En la definicion de los pasos de despliegue (no en el rollback).
    $deploy = substr($sh, (int) strpos($sh, 'if [ "$MODE" = "deploy" ]'), (int) strpos($sh, 'print_steps()') - (int) strpos($sh, 'if [ "$MODE" = "deploy" ]'));

    expect(strpos($deploy, '"build|build_stage"'))->toBeLessThan(strpos($deploy, '"down|maintenance_on"'))
        ->and(strpos($deploy, '"ci|check_ci"'))->toBeLessThan(strpos($deploy, '"build|build_stage"'))
        ->and(strpos($deploy, '"down|maintenance_on"'))->toBeLessThan(strpos($deploy, 'backup.sh --db-only'))
        ->and(strpos($deploy, 'backup.sh --db-only'))->toBeLessThan(strpos($deploy, 'artisan migrate'))
        ->and(strpos($deploy, 'artisan migrate'))->toBeLessThan(strpos($deploy, '"up|maintenance_off"'));

    $chromium = strpos($deploy, '"chromium|verify_chromium"');
    expect($chromium)->toBeInt()->toBeGreaterThan(strpos($deploy, '"build|build_stage"'))->toBeLessThan(strpos($deploy, '"down|maintenance_on"'));
    expect($sh)->toContain('timeout 300 npx playwright install chromium', 'executablePath', 'STUDIO_CHROMIUM_PATH', 'node npx timeout');

    expect($sh)->toContain('--force-unverified', 'check-runs', "trap 'on_failure \$?' ERR", 'public/build/manifest.json', 'set -eEuo pipefail')
        ->and($sh)->not->toContain('reset --hard');
});

it('SKIP_BACKUP quita el volcado y --force-unverified no cambia el orden', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }

    $result = Process::env(['SKIP_BACKUP' => '1'])->run(['bash', base_path('deploy/hestia/deploy.sh'), '--dry-run', '--force-unverified']);
    expect($result->successful())->toBeTrue()
        ->and($result->output())->not->toContain('[dump]')
        ->and($result->output())->toContain('[down]', '[migrate]');
});

it('el rollback se puede ensayar en seco y no hace nada', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }

    $result = Process::run(['bash', base_path('deploy/hestia/deploy.sh'), 'rollback', '--dry-run']);
    preg_match_all('/^\s*\d+\. \[(\w+)\]/m', $result->output(), $m);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('Nada se ha modificado')
        ->and(array_slice($m[1], 0, 3))->toBe(['down', 'drain', 'code'])
        ->and($m[1])->toContain('up');
});

/**
 * Ensayo completo con php8.5, composer, npm y gh falsos y un origin git local: sin VPS, sin servicios reales.
 *
 * @return array{root: string, app: string, env: array<string, string>}
 */
function deploySandbox(string $name = 'deploy-rt-'): array
{
    $root = str_replace('\\', '/', sys_get_temp_dir()).'/'.$name.uniqid();
    $app = "$root/app";
    $git = fn (string $dir, array $args) => Process::path($dir)->run(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', '-c', 'core.autocrlf=false', ...$args])->throw();

    File::makeDirectory($root.'/bin', 0777, true);
    $git($root, ['init', '-q', '-b', 'main', '--bare', 'origin.git']);
    $git($root, ['clone', '-q', 'origin.git', 'app']);
    File::makeDirectory("$app/storage/logs", 0777, true);
    file_put_contents("$app/storage/logs/.gitignore", "*\n");
    file_put_contents("$app/.gitignore", ".env\n/vendor\n/public/build\n/bootstrap/cache/*.php\n/storage/framework/down\n");
    file_put_contents("$app/f.txt", "uno\n");
    file_put_contents("$app/composer.json", '{}');
    file_put_contents("$app/package.json", '{}');
    $git($app, ['add', '-A']);
    $git($app, ['commit', '-q', '-m', 'uno']);
    $git($app, ['push', '-q', 'origin', 'main']);
    file_put_contents("$app/.env", "APP_KEY=x\n");
    File::makeDirectory("$app/vendor");
    File::makeDirectory("$app/public/build", 0777, true);
    File::makeDirectory("$app/bootstrap/cache", 0777, true);
    file_put_contents("$app/vendor/marker", 'v1');
    File::makeDirectory("$app/node_modules");
    file_put_contents("$app/node_modules/marker", 'v1');
    file_put_contents("$app/public/build/manifest.json", '{}');
    file_put_contents("$app/public/build/old.txt", 'old');

    $git($root, ['clone', '-q', 'origin.git', 'other']);
    file_put_contents("$root/other/f.txt", "dos\n");
    $git("$root/other", ['commit', '-q', '-am', 'dos']);
    $git("$root/other", ['push', '-q', 'origin', 'main']);

    // php8.5 falso (el PHP_BIN por defecto de deploy.sh): composer instala un vendor con la marca FAKE_VENDOR; con `broken` o sin vendor ninguna orden artisan arranca;
    // `php -r` es la cuenta de trabajos en curso (BUSY_JOBS);
    // package:discover falla si queda un bootstrap/cache/packages.php obsoleto; migrate falla con FAIL_MIGRATE=1 y config:cache con FAIL_CONFIG=1.
    file_put_contents("$root/bin/php8.5", <<<'SH'
#!/bin/sh
echo "php $*" >> "$LOG"
case "$*" in
  *composer*install*) mkdir -p vendor; printf '%s' "${FAKE_VENDOR:-v2}" > vendor/marker; exit 0 ;;
  *artisan*|"-r "*) [ -f vendor/marker ] && ! grep -q broken vendor/marker || { echo "version rota" >&2; exit 1; } ;;
esac
case "$*" in
  *package:discover*) [ -f bootstrap/cache/packages.php ] && { echo "bootstrap/cache obsoleto" >&2; exit 1; } ;;
  *config:cache*) [ "${FAIL_CONFIG:-0}" = 1 ] && exit 1 ;;
  *migrate*) [ "${KILL_MIGRATE:-0}" = 1 ] && kill -TERM "$PPID"; [ "${FAIL_MIGRATE:-0}" = 1 ] && exit 1 ;;
  "-r "*) printf '%s' "${BUSY_JOBS:-0}" ;;
esac
exit 0
SH);
    file_put_contents("$root/bin/composer", "#!/bin/sh\nexit 0\n");
    file_put_contents("$root/bin/npm", <<<'SH'
#!/bin/sh
[ "$1" = ci ] && { mkdir -p node_modules; printf v2 > node_modules/marker; }
[ "$1" = run ] && { mkdir -p public/build; echo '{}' > public/build/manifest.json; echo new > public/build/new.txt; }
exit 0
SH);
    file_put_contents("$root/bin/gh", "#!/bin/sh\necho \"\${GH_STATE:-success}\"\n");
    file_put_contents("$root/bin/npx", <<<'SH'
#!/bin/sh
test "$(cat node_modules/marker)" = v2 && test "$*" = 'playwright install chromium'
SH);
    file_put_contents("$root/bin/node", <<<'SH'
#!/bin/sh
test "$(cat node_modules/marker)" = v2 && test "$1" = '-e' && test "${FAIL_BROWSER:-0}" = 0
SH);
    // mv falso: falla si la orden contiene FAIL_MV; si no, es el de verdad.
    file_put_contents("$root/bin/mv", <<<'SH'
#!/bin/sh
[ -n "${FAIL_MV:-}" ] && case "$*" in *"$FAIL_MV"*) echo "mv: fallo simulado" >&2; exit 1 ;; esac
exec /usr/bin/mv "$@"
SH);
    // flock falso (Git Bash no lo trae): LOCK_TAKEN=1 simula otro despliegue en marcha.
    file_put_contents("$root/bin/flock", "#!/bin/sh\nexit \"\${LOCK_TAKEN:-0}\"\n");
    foreach (['php8.5', 'composer', 'npm', 'npx', 'node', 'gh', 'mv', 'flock'] as $bin) {
        chmod("$root/bin/$bin", 0755);
    }

    return ['root' => $root, 'app' => $app, 'env' => [
        'APP_DIR' => $app, 'LOG' => "$root/log", 'SKIP_BACKUP' => '1',
        'PATH' => "$root/bin".PATH_SEPARATOR.getenv('PATH'),
    ]];
}

function runDeploy(array $sandbox, array $extraEnv = [], string ...$args): ProcessResult
{
    return Process::path($sandbox['app'])->env($extraEnv + $sandbox['env'])->timeout(120)->run(['bash', base_path('deploy/hestia/deploy.sh'), ...$args]);
}

function pushCommit(array $sandbox, string $content): void
{
    file_put_contents("{$sandbox['root']}/other/f.txt", "$content\n");
    foreach ([['commit', '-q', '-am', $content], ['push', '-q', 'origin', 'main']] as $args) {
        Process::path($sandbox['root'].'/other')->run(['git', '-c', 'user.name=t', '-c', 'user.email=t@t', '-c', 'core.autocrlf=false', ...$args])->throw();
    }
}

/** Marcas de vendor, node_modules y public/build que hay en servicio ('-' si falta). */
function inService(array $sandbox): array
{
    $app = $sandbox['app'];
    $read = fn (string $file) => file_exists("$app/$file") ? file_get_contents("$app/$file") : '-';

    return [$read('vendor/marker'), $read('node_modules/marker'), file_exists("$app/public/build/new.txt") ? 'v2' : (file_exists("$app/public/build/old.txt") ? 'v1' : '-')];
}

function appHead(array $sandbox): string
{
    return trim(Process::path($sandbox['app'])->run(['git', 'log', '-1', '--format=%s'])->output());
}

it('un despliegue correcto limpia bootstrap/cache antes de package:discover y se niega con la CI en rojo', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();
    file_put_contents("{$sb['app']}/bootstrap/cache/packages.php", '<?php // obsoleto');

    $red = runDeploy($sb, ['GH_STATE' => 'failure']);
    expect($red->successful())->toBeFalse()
        ->and(appHead($sb))->toBe('uno')
        ->and(file_get_contents("{$sb['app']}/vendor/marker"))->toBe('v1');

    $browser = runDeploy($sb, ['FAIL_BROWSER' => '1']);
    expect($browser->successful())->toBeFalse()
        ->and(appHead($sb))->toBe('uno')
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse();

    $ok = runDeploy($sb);
    expect($ok->successful())->toBeTrue($ok->errorOutput())
        ->and(appHead($sb))->toBe('dos')
        ->and(file_get_contents("{$sb['app']}/vendor/marker"))->toBe('v2')
        // El render del Estudio carga playwright de node_modules en tiempo de ejecucion: debe llegar el del commit desplegado.
        ->and(file_get_contents("{$sb['app']}/node_modules/marker"))->toBe('v2')
        ->and(file_exists("{$sb['app']}/public/build/new.txt"))->toBeTrue()
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse();

    File::deleteDirectory($sb['root']);
});

it('el rollback pone el modo mantenimiento sin arrancar Laravel y funciona con una version rota', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();

    // Version nueva rota: ningun artisan arranca tras el cambio de vendor.
    $bad = runDeploy($sb, ['FAKE_VENDOR' => 'broken']);
    expect($bad->successful())->toBeFalse()->and(appHead($sb))->toBe('dos');

    file_put_contents("{$sb['app']}/bootstrap/cache/packages.php", '<?php // obsoleto');
    file_put_contents($sb['root'].'/log', '');
    $rollback = runDeploy($sb, [], 'rollback');

    expect($rollback->successful())->toBeTrue($rollback->errorOutput())
        ->and(appHead($sb))->toBe('uno')
        ->and(file_get_contents("{$sb['app']}/vendor/marker"))->toBe('v1')
        ->and(file_get_contents("{$sb['app']}/node_modules/marker"))->toBe('v1')
        ->and(file_exists("{$sb['app']}/public/build/old.txt"))->toBeTrue()
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse()
        // La cache de la aplicacion no se vacia: guarda bloqueos y avisos ya enviados (BE-15).
        ->and(file_get_contents($sb['root'].'/log'))->toContain('artisan config:cache')->not->toContain('optimize:clear')->not->toContain('cache:clear')
        // Ni down ni up pasan por php en el rollback: no dependen de que la version rota arranque.
        ->and(file_get_contents($sb['root'].'/log'))->not->toContain('artisan down')->not->toContain('artisan up');

    File::deleteDirectory($sb['root']);
});

it('reejecutar el despliegue tras un fallo conserva el punto de vuelta original', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();

    $first = runDeploy($sb, ['FAIL_MIGRATE' => '1']);
    expect($first->successful())->toBeFalse();
    expect(file_get_contents("{$sb['app']}/storage/logs/.deploy/last-deploy"))->toContain('status=incomplete');

    $second = runDeploy($sb, ['FAIL_MIGRATE' => '1']);
    expect($second->successful())->toBeFalse()
        ->and(file_get_contents("{$sb['app']}/storage/logs/.deploy/last-deploy"))->toContain('prev_rev='.trim(Process::path($sb['app'])->run(['git', 'rev-parse', 'HEAD~1'])->output()));

    $rollback = runDeploy($sb, [], 'rollback');
    expect($rollback->successful())->toBeTrue($rollback->errorOutput())
        ->and(appHead($sb))->toBe('uno')
        ->and(file_get_contents("{$sb['app']}/vendor/marker"))->toBe('v1')
        ->and(file_get_contents("{$sb['app']}/node_modules/marker"))->toBe('v1')
        ->and(file_exists("{$sb['app']}/public/build/old.txt"))->toBeTrue()
        ->and(file_exists("{$sb['app']}/public/build/new.txt"))->toBeFalse();

    File::deleteDirectory($sb['root']);
});

it('la rotacion de respaldos garantiza un maximo de BACKUP_KEEP_DAYS dias desde la creacion', function () {
    $backup = file_get_contents(base_path('deploy/backup/backup.sh'));

    // `-mtime +N` redondea a dias enteros y deja vivir un fichero hasta N+2 dias con la rotacion diaria;
    // borrar lo que supera (N-1) dias en minutos asegura que ninguna copia pase de N dias.
    expect($backup)->not->toMatch('/^\s*(\*\) )?find .*-mtime/m')
        ->and($backup)->toContain('-mmin "+$ROTATE_MINUTES"', 'rotate "$BACKUP_DIR"', 'rotate "$BACKUP_DEST"')
        ->and($backup)->toContain('ROTATE_MINUTES=$(( (BACKUP_KEEP_DAYS - 1) * 1440 ))');
});

it('si falla el cambio de vendor, build o node_modules la app sigue en mantenimiento y el rollback vuelve atras (N-PR-01)', function (string $failingMove) {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();
    $down = "{$sb['app']}/storage/framework/down";

    $failed = runDeploy($sb, ['FAIL_MV' => $failingMove]);
    expect($failed->successful())->toBeFalse()
        ->and(appHead($sb))->toBe('dos')
        ->and(file_exists($down))->toBeTrue()
        ->and($failed->output().$failed->errorOutput())->toContain('queda en MANTENIMIENTO')->not->toContain('no llego a cambiar');

    $rollback = runDeploy($sb, [], 'rollback');
    expect($rollback->successful())->toBeTrue($rollback->output().$rollback->errorOutput())
        ->and(appHead($sb))->toBe('uno')
        ->and(inService($sb))->toBe(['v1', 'v1', 'v1'])
        ->and(file_exists($down))->toBeFalse();

    File::deleteDirectory($sb['root']);
})->with([
    'apartar vendor' => '.deploy/previous/vendor',
    'apartar build' => '.deploy/previous/build',
    'apartar node_modules' => '.deploy/previous/node_modules',
    'poner vendor' => 'stage/tree/vendor',
    'poner node_modules' => 'stage/tree/node_modules',
]);

it('tras un fallo a medias se puede reejecutar el despliegue y el punto de vuelta sigue siendo el original (N-PR-01)', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();

    // vendor ya esta apartado y el nuevo no llego: ninguna orden artisan puede arrancar hasta que un reintento lo ponga.
    expect(runDeploy($sb, ['FAIL_MV' => 'stage/tree/vendor'])->successful())->toBeFalse()
        ->and(inService($sb)[0])->toBe('-');

    // Un reintento que falla antes de llegar al codigo tampoco puede levantar la app: sigue a medias desde el intento anterior.
    file_put_contents($sb['root'].'/pass', 'frase');
    expect(runDeploy($sb, ['SKIP_BACKUP' => '0', 'BACKUP_PASSFILE' => $sb['root'].'/pass'])->successful())->toBeFalse()
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeTrue();

    // El segundo intento falla mas adelante: node_modules sigue siendo el original y no debe perderse.
    expect(runDeploy($sb, ['FAIL_MV' => '.deploy/previous/node_modules'])->successful())->toBeFalse()
        ->and(inService($sb))->toBe(['v2', 'v1', 'v2']);

    $retry = runDeploy($sb);
    expect($retry->successful())->toBeTrue($retry->output().$retry->errorOutput())
        ->and(inService($sb))->toBe(['v2', 'v2', 'v2'])
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse();

    $rollback = runDeploy($sb, [], 'rollback');
    expect($rollback->successful())->toBeTrue($rollback->output().$rollback->errorOutput())
        ->and(appHead($sb))->toBe('uno')
        ->and(inService($sb))->toBe(['v1', 'v1', 'v1']);

    File::deleteDirectory($sb['root']);
});

it('si git se niega a cambiar el codigo la app se levanta y se conserva el punto de vuelta del despliegue anterior', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();
    runDeploy($sb)->throw();
    pushCommit($sb, 'tres');
    file_put_contents("{$sb['app']}/f.txt", "cambio local\n");

    $refused = runDeploy($sb);
    expect($refused->successful())->toBeFalse()
        ->and($refused->output().$refused->errorOutput())->toContain('no llego a cambiar')
        ->and(appHead($sb))->toBe('dos')
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse()
        ->and(inService($sb))->toBe(['v2', 'v2', 'v2']);

    Process::path($sb['app'])->run(['git', 'checkout', '-q', '--', 'f.txt'])->throw();
    $rollback = runDeploy($sb, [], 'rollback');
    expect($rollback->successful())->toBeTrue($rollback->output().$rollback->errorOutput())
        ->and(appHead($sb))->toBe('uno')
        ->and(inService($sb))->toBe(['v1', 'v1', 'v1']);

    File::deleteDirectory($sb['root']);
});

it('si la app ya estaba en mantenimiento, un despliegue que no cambia el codigo la deja como estaba', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();
    $down = "{$sb['app']}/storage/framework/down";
    File::ensureDirectoryExists(dirname($down));
    // Como la deja `restore.sh`: parada a proposito, con su propio contenido.
    file_put_contents($down, '{"secret":"de-antes"}');
    file_put_contents("{$sb['app']}/f.txt", "cambio local\n");

    $failed = runDeploy($sb);
    expect($failed->successful())->toBeFalse()
        ->and(appHead($sb))->toBe('uno')
        ->and(file_get_contents($down))->toBe('{"secret":"de-antes"}')
        ->and($failed->output().$failed->errorOutput())->toContain('ya estaba en MANTENIMIENTO')->not->toContain('se vuelve a levantar');

    Process::path($sb['app'])->run(['git', 'checkout', '--', 'f.txt'])->throw();
    expect(runDeploy($sb)->successful())->toBeTrue()->and(appHead($sb))->toBe('dos')->and(file_exists($down))->toBeFalse();

    File::deleteDirectory($sb['root']);
});

it('el rollback sin despliegue previo se niega sin parar la app', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();

    $rollback = runDeploy($sb, [], 'rollback');
    expect($rollback->successful())->toBeFalse()
        ->and($rollback->output().$rollback->errorOutput())->toContain('no hay despliegue previo que deshacer')
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse()
        ->and(inService($sb))->toBe(['v1', 'v1', 'v1']);

    File::deleteDirectory($sb['root']);
});

it('avisa a los workers al entrar en mantenimiento y espera, con limite, a los trabajos en curso (N-PR-03)', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $steps = dryRunSteps();
    expect(array_slice($steps, array_search('down', $steps, true), 3))->toBe(['down', 'drain', 'dump']);

    $sb = deploySandbox();
    $busy = runDeploy($sb, ['BUSY_JOBS' => '2', 'DRAIN_TIMEOUT' => '1']);
    expect($busy->successful())->toBeTrue($busy->output().$busy->errorOutput())
        ->and($busy->output().$busy->errorOutput())->toContain('siguen en curso 2 trabajos');
    $log = file_get_contents($sb['root'].'/log');
    expect(strpos($log, 'artisan queue:restart'))->toBeLessThan(strpos($log, 'artisan migrate'))
        // Y otra vez al final: los workers deben arrancar con el codigo nuevo.
        ->and(strrpos($log, 'artisan queue:restart'))->toBeGreaterThan(strpos($log, 'artisan migrate'));

    File::deleteDirectory($sb['root']);
});

it('no permite dos despliegues a la vez, deja registro y avisa si lo interrumpen (N-PR-08)', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();

    $locked = runDeploy($sb, ['LOCK_TAKEN' => '1']);
    expect($locked->successful())->toBeFalse()
        ->and($locked->output().$locked->errorOutput())->toContain('otro despliegue en marcha')
        ->and(appHead($sb))->toBe('uno');

    $killed = runDeploy($sb, ['KILL_MIGRATE' => '1']);
    expect($killed->exitCode())->toBe(143)
        ->and($killed->output().$killed->errorOutput())->toContain('queda en MANTENIMIENTO')
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeTrue()
        ->and(file_get_contents("{$sb['app']}/storage/logs/deploy.log"))->toContain('-> [migrate]', 'queda en MANTENIMIENTO');

    File::deleteDirectory($sb['root']);
});

it('si se corta la salida (sesion SSH cerrada) el despliegue termina y el registro queda completo', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();

    // `head -n 1` cierra la tuberia tras la primera linea; el codigo de salida que se devuelve es el del despliegue.
    $cut = Process::path($sb['app'])->env($sb['env'] + ['DEPLOY' => base_path('deploy/hestia/deploy.sh')])->timeout(120)
        ->run(['bash', '-c', 'bash "$DEPLOY" 2>&1 | head -n 1; exit "${PIPESTATUS[0]}"']);

    expect($cut->exitCode())->toBe(0)
        ->and(appHead($sb))->toBe('dos')
        ->and(inService($sb))->toBe(['v2', 'v2', 'v2'])
        ->and(file_exists("{$sb['app']}/storage/framework/down"))->toBeFalse()
        ->and(file_get_contents("{$sb['app']}/storage/logs/deploy.log"))->toContain('== deploy completado ==');

    File::deleteDirectory($sb['root']);
});

it('un rollback a medias seguido de un despliegue fallido no abre la web', function (array $failure) {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox();
    $down = "{$sb['app']}/storage/framework/down";
    runDeploy($sb)->throw();

    expect(runDeploy($sb, $failure, 'rollback')->successful())->toBeFalse()
        ->and(file_exists($down))->toBeTrue();

    // El volcado falla (la app de prueba no trae backup.sh) antes de llegar al codigo.
    file_put_contents($sb['root'].'/pass', 'frase');
    $deploy = runDeploy($sb, ['SKIP_BACKUP' => '0', 'BACKUP_PASSFILE' => $sb['root'].'/pass']);
    expect($deploy->successful())->toBeFalse()
        ->and($deploy->output())->toContain('[dump]')->not->toContain('no llego a cambiar')
        ->and(file_exists($down))->toBeTrue();

    // Repetir el rollback lo termina.
    $rollback = runDeploy($sb, [], 'rollback');
    expect($rollback->successful())->toBeTrue($rollback->output())
        ->and(appHead($sb))->toBe('uno')
        ->and(inService($sb))->toBe(['v1', 'v1', 'v1'])
        ->and(file_exists($down))->toBeFalse()
        ->and(file_get_contents("{$sb['app']}/storage/logs/.deploy/last-deploy"))->toContain('status=rolledback');

    File::deleteDirectory($sb['root']);
})->with([
    'al recuperar el build' => [['FAIL_MV' => '.deploy/previous/build']],
    'al cachear la configuracion' => [['FAIL_CONFIG' => '1']],
]);

it('tras un fallo indica restaurar el volcado y despues hacer rollback, y admite rutas con espacios', function () {
    if (! bashAvailable()) {
        $this->markTestSkipped('Necesita bash.');
    }
    $sb = deploySandbox('con espacio ');
    File::makeDirectory("{$sb['app']}/deploy/backup", 0777, true);
    file_put_contents("{$sb['app']}/deploy/backup/backup.sh", "mkdir -p storage/backups && echo db=db-previo.enc > storage/backups/last-db-backup\n");
    file_put_contents($sb['root'].'/pass', 'frase');

    $failed = runDeploy($sb, ['SKIP_BACKUP' => '0', 'BACKUP_PASSFILE' => $sb['root'].'/pass', 'FAIL_MIGRATE' => '1']);
    $restore = strpos($failed->output(), 'restore.sh --db');
    expect($failed->successful())->toBeFalse()
        ->and($restore)->toBeInt($failed->output())
        ->and($failed->output())->toContain('db-previo.enc')
        ->and(strrpos($failed->output(), 'deploy.sh rollback'))->toBeGreaterThan($restore);

    // Sin volcado de este despliegue no se ofrece el de otro anterior.
    runDeploy($sb, [], 'rollback')->throw();
    expect(runDeploy($sb, ['FAIL_MIGRATE' => '1'])->output())->not->toContain('db-previo.enc')->toContain('No hay volcado previo');

    File::deleteDirectory($sb['root']);
});
