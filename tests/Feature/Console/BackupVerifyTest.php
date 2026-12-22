<?php

use App\Support\HealthCheck;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Auditoria A-03: `app:backup-verify` y el aviso de `app:health` leen la marca `last-backup` de deploy/backup/backup.sh.
 */
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/backup-verify-'.uniqid();
    File::makeDirectory($this->dir);
    config(['backup.dir' => $this->dir]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function writeBackup(string $dir, string $timestamp, bool $media = true): void
{
    file_put_contents("$dir/db-x.sql.gz.enc", 'datos');
    $marker = "timestamp=$timestamp\ndb=db-x.sql.gz.enc\n";
    if ($media) {
        file_put_contents("$dir/media-x.tar.gz.enc", 'datos');
        $marker .= "media=media-x.tar.gz.enc\n";
    }
    file_put_contents("$dir/last-backup", $marker);
}

function backupStamp(int $hoursAgo): string
{
    return now()->subHours($hoursAgo)->utc()->format('Y-m-d\TH:i:s\Z');
}

it('da exito con un respaldo reciente', function () {
    writeBackup($this->dir, backupStamp(3));

    $this->artisan('app:backup-verify')->expectsOutputToContain('hace 3h')->assertExitCode(0);
});

it('avisa si el ultimo respaldo supera 26 horas', function () {
    writeBackup($this->dir, backupStamp(27));

    $this->artisan('app:backup-verify')->expectsOutputToContain('27h (limite 26h)')->assertExitCode(1);
});

it('respeta --max-hours y --dir', function () {
    $other = $this->dir.'/otro';
    File::makeDirectory($other);
    writeBackup($other, backupStamp(30));

    $this->artisan('app:backup-verify', ['--dir' => $other])->assertExitCode(1);
    $this->artisan('app:backup-verify', ['--dir' => $other, '--max-hours' => 48])->assertExitCode(0);
    $this->artisan('app:backup-verify', ['--max-hours' => 'x'])->assertExitCode(2);
});

it('falla si no hay marca, si falta el fichero o si la fecha no es valida', function () {
    $this->artisan('app:backup-verify')->expectsOutputToContain('no hay respaldos')->assertExitCode(1);

    writeBackup($this->dir, backupStamp(0));
    unlink("$this->dir/media-x.tar.gz.enc");
    $this->artisan('app:backup-verify')->expectsOutputToContain('fichero de media')->assertExitCode(1);

    writeBackup($this->dir, 'ayer');
    $this->artisan('app:backup-verify')->assertExitCode(1);
});

it('rechaza una marca que apunta fuera de la carpeta', function () {
    file_put_contents("$this->dir/last-backup", 'timestamp='.backupStamp(0)."\ndb=../secreto\n");

    $this->artisan('app:backup-verify')->assertExitCode(1);
});

it('app:health solo incluye el check backup si BACKUP_HEALTH esta activo y avisa sin tumbar', function () {
    expect(app(HealthCheck::class)->run(true)['checks'])->not->toHaveKey('backup');

    config(['backup.health' => true]);
    $result = app(HealthCheck::class)->run(true);
    expect($result['checks']['backup'])->toMatchArray(['ok' => true, 'warn' => true])
        ->and($result['status'])->not->toBe('down');

    writeBackup($this->dir, backupStamp(1));
    expect(app(HealthCheck::class)->run(true)['checks']['backup'])->not->toHaveKey('warn');
});

/**
 * Entorno aislado para ejecutar backup.sh y restore.sh con mysqldump, mysql y rclone falsos.
 *
 * @return array{root: string, env: array<string, string>}
 */
function backupSandbox(string $password = 'clave-secreta-xyz'): array
{
    $root = sys_get_temp_dir().'/backup-rt-'.uniqid();
    File::makeDirectory("$root/app/storage/app/public", 0777, true);
    File::makeDirectory("$root/bin");
    File::makeDirectory("$root/remote");
    file_put_contents("$root/app/storage/app/public/a.txt", 'hola');
    file_put_contents("$root/app/.env", "DB_CONNECTION=mysql\nDB_HOST=h\nDB_PORT=3306\nDB_DATABASE=d\nDB_USERNAME=u\nDB_PASSWORD=$password\n");
    file_put_contents("$root/pass", "frase\n");
    // El mysqldump falso guarda una copia del fichero de opciones (para comprobar el escapado) y vuelca SQL.
    file_put_contents("$root/bin/mysqldump", "#!/bin/sh\ncp \"\${1#--defaults-extra-file=}\" \"\$FAKE_CNF\"\necho 'CREATE TABLE t (id int);'\n");
    // mysql falso: cuenta las tablas de FAKE_TABLES (una por linea, `BASE TABLE nombre` o `VIEW nombre`), genera sus DROP y guarda el SQL que recibe.
    file_put_contents("$root/bin/mysql", <<<'SH'
#!/bin/sh
cp "${1#--defaults-extra-file=}" "$FAKE_CNF"
case "$*" in
  *"SELECT COUNT"*) if [ -f "$FAKE_TABLES" ]; then grep -c . "$FAKE_TABLES"; else echo 0; fi ;;
  *"CONCAT('DROP"*) [ "${FAIL_DROP_LIST:-0}" = 0 ] || exit 1; sed -e 's/^BASE TABLE \(.*\)$/DROP TABLE IF EXISTS `\1`;/' -e 's/^VIEW \(.*\)$/DROP VIEW IF EXISTS `\1`;/' "$FAKE_TABLES" ;;
  *) cat >> "$FAKE_OUT" ;;
esac
SH);
    // rclone falso: solo admite `copyto origen destino` (2 posicionales tras el subcomando), como el real; registra cada llamada.
    file_put_contents("$root/bin/rclone", <<<'SH'
#!/bin/sh
echo "$*" >> "$FAKE_RCLONE_LOG"
[ "${RCLONE_FAIL:-0}" = 1 ] && exit 1
n=0
for a in "$@"; do case "$a" in -*) ;; *) n=$((n+1));; esac; done
[ "$n" -eq 3 ] || { echo "rclone: argumentos incorrectos: $*" >&2; exit 2; }
[ "$1" = copyto ] || exit 3
cp "$2" "$FAKE_RCLONE_DEST/$(basename "$3")"
SH);
    // openssl y php anotan sus argumentos (los ve cualquiera en la lista de procesos) y ejecutan el de verdad.
    file_put_contents("$root/bin/openssl", "#!/bin/sh\necho \"openssl \$*\" >> \"\$FAKE_ARGS\"\nPATH=\"\$REAL_PATH\" exec openssl \"\$@\"\n");
    file_put_contents("$root/bin/php8.5", "#!/bin/sh\necho \"php \$*\" >> \"\$FAKE_ARGS\"\ncase \"\$*\" in *artisan*) exit 0 ;; esac\nexec \"\$REAL_PHP\" \"\$@\"\n");
    foreach (['mysqldump', 'mysql', 'rclone', 'openssl', 'php8.5'] as $bin) {
        chmod("$root/bin/$bin", 0755);
    }

    return ['root' => $root, 'env' => [
        'APP_DIR' => "$root/app", 'BACKUP_PASSFILE' => "$root/pass", 'MYSQLDUMP_BIN' => "$root/bin/mysqldump", 'MYSQL_BIN' => "$root/bin/mysql",
        'FAKE_OUT' => "$root/restored.sql", 'FAKE_CNF' => "$root/cnf.copy", 'FAKE_TABLES' => "$root/tables", 'FAKE_RCLONE_LOG' => "$root/rclone.log", 'FAKE_RCLONE_DEST' => "$root/remote",
        'FAKE_ARGS' => "$root/args.log", 'REAL_PHP' => str_replace('\\', '/', PHP_BINARY),
        'PATH' => "$root/bin".PATH_SEPARATOR.getenv('PATH'), 'REAL_PATH' => trim(Process::run(['bash', '-c', 'printf %s "$PATH"'])->output()),
    ]];
}

function needsBash(): void
{
    if (! Process::run(['bash', '-c', 'command -v openssl && command -v gzip && command -v tar'])->successful()) {
        test()->markTestSkipped('Necesita bash, openssl, gzip y tar.');
    }
}

it('backup.sh y restore.sh hacen un viaje de ida y vuelta cifrado con HMAC y mysqldump/mysql falsos', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();

    $backup = Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh')]);
    expect($backup->successful())->toBeTrue($backup->errorOutput())
        ->and($backup->output().$backup->errorOutput())->not->toContain('clave-secreta-xyz');

    $this->artisan('app:backup-verify', ['--dir' => "$root/app/storage/backups"])->assertExitCode(0);

    $marker = parse_ini_file("$root/app/storage/backups/last-backup");
    $db = "$root/app/storage/backups/".$marker['db'];
    expect(file_get_contents($db))->not->toContain('CREATE TABLE')
        ->and(file_exists("$db.hmac"))->toBeTrue();

    $restore = Process::env($env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $db,
        '--media', "$root/app/storage/backups/".$marker['media'], '--media-target', "$root/out", '--yes']);
    expect($restore->successful())->toBeTrue($restore->errorOutput())
        ->and(file_get_contents("$root/restored.sql"))->toContain('CREATE TABLE t')
        ->and(file_get_contents("$root/out/public/a.txt"))->toBe('hola');

    File::deleteDirectory($root);
});

it('restore.sh rechaza un fichero alterado (HMAC) y uno sin .hmac, y no toca la BD', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only'])->throw();
    $marker = parse_ini_file("$root/app/storage/backups/last-db-backup");
    $db = "$root/app/storage/backups/".$marker['db'];

    file_put_contents($db, 'x', FILE_APPEND);
    $bad = Process::env($env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $db, '--yes']);
    expect($bad->successful())->toBeFalse()
        ->and($bad->errorOutput())->toContain('HMAC')
        ->and(file_exists("$root/restored.sql"))->toBeFalse();

    // Sin .hmac no hay forma de comprobar la integridad: no se restaura.
    $unsigned = "$root/unsigned.sql.gz.enc";
    file_put_contents($unsigned, 'cualquier contenido');
    $missing = Process::env($env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $unsigned, '--yes']);
    expect($missing->successful())->toBeFalse()
        ->and($missing->errorOutput())->toContain('no tiene .hmac')
        ->and(file_exists("$root/restored.sql"))->toBeFalse();

    File::deleteDirectory($root);
});

it('copia al destino rclone fichero a fichero (copyto) y escribe la marca solo si la copia externa va bien', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    $env['BACKUP_DEST'] = 'rclone:remoto:bucket';

    $ok = Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh')]);
    expect($ok->successful())->toBeTrue($ok->errorOutput())
        ->and(file_exists("$root/app/storage/backups/last-backup"))->toBeTrue()
        ->and(file_exists("$root/remote/last-backup"))->toBeTrue()
        ->and(count(glob("$root/remote/*.enc*")))->toBe(4);
    foreach (file("$root/rclone.log", FILE_IGNORE_NEW_LINES) as $call) {
        expect($call)->toStartWith('copyto ')->and($call)->toContain('remoto:bucket/');
    }

    // Copia externa rota: el script sale != 0 y no deja marca de frescura.
    File::deleteDirectory("$root/app/storage/backups");
    $fail = Process::env($env + ['RCLONE_FAIL' => '1'])->run(['bash', base_path('deploy/backup/backup.sh')]);
    expect($fail->successful())->toBeFalse()
        ->and(file_exists("$root/app/storage/backups/last-backup"))->toBeFalse();
    $this->artisan('app:backup-verify', ['--dir' => "$root/app/storage/backups"])->assertExitCode(1);

    File::deleteDirectory($root);
});

it('--db-only usa una marca aparte y no pisa la del respaldo completo', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();

    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh')])->throw();
    $before = file_get_contents("$root/app/storage/backups/last-backup");
    sleep(1);
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only'])->throw();

    expect(file_get_contents("$root/app/storage/backups/last-backup"))->toBe($before)
        ->and(file_get_contents("$root/app/storage/backups/last-db-backup"))->not->toContain('media=');

    File::deleteDirectory($root);
});

it('backup.sh y restore.sh escapan igual comillas y barras invertidas de la contrasena en el fichero de opciones de MySQL (N-PR-02)', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox('pa"ss\\w');

    $r = Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only']);
    expect($r->successful())->toBeTrue($r->errorOutput());
    $written = file_get_contents("$root/cnf.copy");
    expect($written)->toContain('password="pa\\"ss\\\\w"');

    unlink("$root/cnf.copy");
    $db = "$root/app/storage/backups/".parse_ini_file("$root/app/storage/backups/last-db-backup")['db'];
    $restore = Process::env($env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $db, '--yes']);
    expect($restore->successful())->toBeTrue($restore->errorOutput())
        ->and(file_get_contents("$root/cnf.copy"))->toBe($written);

    File::deleteDirectory($root);
});

it('restore.sh --force vacia la BD antes de importar, y solo tras verificar el HMAC (N-PR-04)', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only'])->throw();
    $db = "$root/app/storage/backups/".parse_ini_file("$root/app/storage/backups/last-db-backup")['db'];
    file_put_contents("$root/tables", "BASE TABLE t\nBASE TABLE creada_por_el_despliegue\nVIEW resumen\n");
    $restore = fn (array $extra, string ...$args) => Process::env($extra + $env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $db, '--yes', ...$args]);

    // Sin --force, una BD con tablas no se toca.
    expect($restore([])->successful())->toBeFalse()->and(file_exists("$root/restored.sql"))->toBeFalse();

    // Si no se puede saber que borrar, no se importa encima.
    expect($restore(['FAIL_DROP_LIST' => '1'], '--force')->successful())->toBeFalse()->and(file_exists("$root/restored.sql"))->toBeFalse();

    $ok = $restore([], '--force');
    expect($ok->successful())->toBeTrue($ok->errorOutput());
    $sql = file_get_contents("$root/restored.sql");
    expect($sql)->toContain('SET FOREIGN_KEY_CHECKS=0', 'DROP TABLE IF EXISTS `t`', 'DROP TABLE IF EXISTS `creada_por_el_despliegue`', 'DROP VIEW IF EXISTS `resumen`')
        ->and(strpos($sql, 'DROP VIEW'))->toBeLessThan(strpos($sql, 'CREATE TABLE t'));

    // Un respaldo alterado no llega a vaciar nada.
    unlink("$root/restored.sql");
    file_put_contents($db, 'x', FILE_APPEND);
    expect($restore([], '--force')->successful())->toBeFalse()->and(file_exists("$root/restored.sql"))->toBeFalse();

    File::deleteDirectory($root);
});

it('un fichero que cambia durante la copia avisa sin tirar el respaldo; un error real de tar si lo tira (N-PR-05)', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    // tar falso: hace la copia de verdad y termina con el codigo pedido (1 = algun fichero cambio mientras se leia; 2 = error).
    file_put_contents("$root/bin/tar", "#!/bin/sh\n/usr/bin/tar \"\$@\" || exit \$?\nexit \"\${TAR_EXIT:-0}\"\n");
    chmod("$root/bin/tar", 0755);

    $changed = Process::env($env + ['TAR_EXIT' => '1'])->run(['bash', base_path('deploy/backup/backup.sh')]);
    expect($changed->successful())->toBeTrue($changed->errorOutput())
        ->and($changed->errorOutput())->toContain('cambio mientras se copiaba')
        ->and(file_exists("$root/app/storage/backups/last-backup"))->toBeTrue();

    File::deleteDirectory("$root/app/storage/backups");
    $broken = Process::env($env + ['TAR_EXIT' => '2'])->run(['bash', base_path('deploy/backup/backup.sh')]);
    expect($broken->successful())->toBeFalse()
        ->and(file_exists("$root/app/storage/backups/last-backup"))->toBeFalse();

    File::deleteDirectory($root);
});

it('la copia de storage/app deja fuera el modelo descargable y los temporales, y conserva lo demas (N-PR-05)', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    $files = [
        'private/studio-models/isnet.onnx' => false,
        'private/studio-audio-probe/a.bin' => false,
        'exports-tmp/1-2.zip.part' => false,
        'private/studio-previews/1/vista.jpg' => false,
        'private/studio-exports/1/2/uuid/work/lease.json' => false,
        'private/studio-exports/1/2/uuid/resources/asset-1' => false,
        'private/studio-exports/1/2/uuid/datasets/tabla.json' => false,
        'private/studio-exports/1/2/uuid/salida.mp4' => true,
        'private/media/1/foto.jpg' => true,
        'private/media/1/work/nota.txt' => true,
    ];
    foreach (array_keys($files) as $file) {
        File::ensureDirectoryExists(dirname("$root/app/storage/app/$file"));
        file_put_contents("$root/app/storage/app/$file", 'x');
    }

    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh')])->throw();
    $media = "$root/app/storage/backups/".parse_ini_file("$root/app/storage/backups/last-backup")['media'];
    Process::env($env)->run(['bash', base_path('deploy/backup/restore.sh'), '--media', $media, '--media-target', "$root/out", '--yes'])->throw();

    foreach ($files as $file => $kept) {
        expect(file_exists("$root/out/$file"))->toBe($kept, $file);
    }

    File::deleteDirectory($root);
});

it('un respaldo no borra los parciales de otro en marcha ni, con BACKUP_KEEP_DAYS=1, su propia copia (N-PR-06, N-PR-07)', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    $dir = "$root/app/storage/backups";
    File::makeDirectory($dir);
    file_put_contents("$dir/db-20200101T000000Z.sql.gz.enc.part", 'otro respaldo en marcha');
    file_put_contents("$dir/db-20200101T000000Z.sql.gz.enc", 'viejo');
    touch("$dir/db-20200101T000000Z.sql.gz.enc", time() - 7200);
    // La copia de media tarda: el volcado de la BD de este mismo respaldo ya tiene mas de un minuto cuando toca rotar.
    file_put_contents("$root/bin/tar", "#!/bin/sh\n/usr/bin/tar \"\$@\"\ntouch -d '5 minutes ago' \"\$APP_DIR\"/storage/backups/db-*.enc\n");
    chmod("$root/bin/tar", 0755);

    $r = Process::env($env + ['BACKUP_KEEP_DAYS' => '1'])->run(['bash', base_path('deploy/backup/backup.sh')]);
    expect($r->successful())->toBeTrue($r->errorOutput())
        ->and(file_exists("$dir/db-20200101T000000Z.sql.gz.enc.part"))->toBeTrue()
        ->and(file_exists("$dir/db-20200101T000000Z.sql.gz.enc"))->toBeFalse();
    $marker = parse_ini_file("$dir/last-backup");
    expect(file_exists("$dir/".$marker['db']))->toBeTrue()
        ->and(file_exists("$dir/".$marker['media']))->toBeTrue();

    File::deleteDirectory($root);
});

it('el volcado previo al despliegue no borra la media, y nunca se borra lo que cita last-backup', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    $dir = "$root/app/storage/backups";
    $env['BACKUP_KEEP_DAYS'] = '1';
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh')])->throw();
    $marker = parse_ini_file("$dir/last-backup");
    $full = [$marker['db'], $marker['db'].'.hmac', $marker['media'], $marker['media'].'.hmac'];
    file_put_contents("$dir/media-20200101T000000Z.tar.gz.enc", 'otra copia de media');
    file_put_contents("$dir/db-20200101T000000Z.sql.gz.enc", 'viejo');
    foreach ([...$full, 'media-20200101T000000Z.tar.gz.enc', 'db-20200101T000000Z.sql.gz.enc'] as $file) {
        touch("$dir/$file", time() - 7200);
    }

    sleep(1);
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only'])->throw();

    foreach ([...$full, 'media-20200101T000000Z.tar.gz.enc'] as $file) {
        expect(file_exists("$dir/$file"))->toBeTrue($file);
    }
    expect(file_exists("$dir/db-20200101T000000Z.sql.gz.enc"))->toBeFalse();

    // El siguiente respaldo completo si rota la media.
    sleep(1);
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh')])->throw();
    expect(glob("$dir/media-*.enc"))->toHaveCount(1)
        ->and(file_exists("$dir/".parse_ini_file("$dir/last-backup")['media']))->toBeTrue();

    File::deleteDirectory($root);
});

it('la clave del HMAC no sale en los argumentos y los .hmac de la version anterior siguen valiendo', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    $key = hash('sha256', "backup-hmac-v1:frase\n");
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only'])->throw();
    $db = "$root/app/storage/backups/".parse_ini_file("$root/app/storage/backups/last-db-backup")['db'];

    // Asi se calculaba antes, con la clave en la linea de comandos.
    $old = trim(Process::env(['KEY' => $key, 'FILE' => $db])->run(['bash', '-c', 'openssl dgst -sha256 -mac HMAC -macopt "hexkey:$KEY" -r < "$FILE" | cut -d" " -f1'])->throw()->output());
    expect($old)->toHaveLength(64)->and(trim(file_get_contents("$db.hmac")))->toBe($old);
    file_put_contents("$db.hmac", "$old\r\n");
    $restore = Process::env($env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $db, '--yes']);
    expect($restore->successful())->toBeTrue($restore->errorOutput());

    expect(file_get_contents("$root/args.log"))->toContain('openssl enc')->not->toContain($key)->not->toContain('frase');

    File::deleteDirectory($root);
});

it('restaurar sobre la BD de la app la deja en mantenimiento y avisa a los workers; sobre otra BD no la toca', function () {
    needsBash();
    ['root' => $root, 'env' => $env] = backupSandbox();
    Process::env($env)->run(['bash', base_path('deploy/backup/backup.sh'), '--db-only'])->throw();
    $db = "$root/app/storage/backups/".parse_ini_file("$root/app/storage/backups/last-db-backup")['db'];
    $down = "$root/app/storage/framework/down";
    file_put_contents("$root/tables", "BASE TABLE t\n");
    // El mysql falso anota si la app estaba parada cuando recibe SQL.
    file_put_contents("$root/bin/mysql", str_replace('*) cat >>', '*) [ -f "$APP_DIR/storage/framework/down" ] && echo "-- parada" >> "$FAKE_OUT"; cat >>', file_get_contents("$root/bin/mysql")));
    $restore = fn (array $extra, string ...$args) => Process::env($extra + $env)->run(['bash', base_path('deploy/backup/restore.sh'), '--db', $db, '--yes', ...$args]);

    // Si se niega porque la BD tiene tablas, la app sigue en marcha.
    expect($restore([])->successful())->toBeFalse()->and(file_exists($down))->toBeFalse();

    // Ensayo en otra BD: no afecta a la app.
    file_put_contents("$root/pruebas.env", str_replace('DB_DATABASE=d', 'DB_DATABASE=pruebas', file_get_contents("$root/app/.env")));
    expect($restore(['ENV_FILE' => "$root/pruebas.env"], '--force')->successful())->toBeTrue()
        ->and(file_exists($down))->toBeFalse()
        ->and(file_get_contents("$root/args.log"))->not->toContain('queue:restart');

    // Con otro fichero de entorno que apunta a la misma BD, tambien se para.
    unlink("$root/restored.sql");
    copy("$root/app/.env", "$root/copia.env");
    $ok = $restore(['ENV_FILE' => "$root/copia.env"], '--force');
    expect($ok->successful())->toBeTrue($ok->errorOutput())
        ->and(json_decode(file_get_contents($down), true)['status'])->toBe(503)
        ->and(file_get_contents("$root/restored.sql"))->toStartWith('-- parada')
        ->and(file_get_contents("$root/args.log"))->toContain('artisan queue:restart')
        ->and($ok->output())->toContain('MANTENIMIENTO', 'artisan up', 'deploy.sh rollback');

    File::deleteDirectory($root);
});

it('BACKUP_DIR y BACKUP_MAX_AGE_HOURS vacios en el .env caen en sus valores por defecto', function () {
    foreach (['BACKUP_DIR', 'BACKUP_MAX_AGE_HOURS'] as $key) {
        putenv("$key=");
        $_ENV[$key] = $_SERVER[$key] = '';
    }

    $config = require config_path('backup.php');

    foreach (['BACKUP_DIR', 'BACKUP_MAX_AGE_HOURS'] as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }

    expect($config['dir'])->toBe(storage_path('backups'))->and($config['max_age_hours'])->toBe(26);
});

it('storage/backups esta en .gitignore y el aviso de CI cubre cancelaciones y timeouts', function () {
    expect(file_get_contents(base_path('.gitignore')))->toContain('/storage/backups')
        ->and(file_get_contents(base_path('.github/workflows/ci-failure-notify.yml')))
        ->toContain('failure', 'cancelled', 'timed_out', 'startup_failure');
});
