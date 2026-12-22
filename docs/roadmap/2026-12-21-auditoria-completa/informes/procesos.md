# Auditoría de procesos: nocturno, paralelo, PR-01..20, despliegue, documentación y tests

Versión auditada: `97a3802f`. Solo lectura: no se ha editado código, relanzado workflows ni tocado el VPS.

Marcas de certeza: **[probado]** = reproducido con un test suelto, un script o un ensayo desechable; **[CI]** = visto en los registros del CI; **[código]** = solo lectura del código. Lo que es hipótesis se dice.

---

## 1. Nocturno en rojo

Las 22 ejecuciones listadas (2026-11-29 a 2026-12-21) acabaron en `failure`. En la 50764465994: `native-av` 8 fallos y 164 pasan; shards E2E 1, 8, 5 y 6 fallos.

**Ningún fallo es de la aplicación.** Hay tres causas de entorno/test y un caso probable.

| Fallo | Tipo | Causa raíz | Certeza |
|---|---|---|---|
| `short-links.spec.ts:103` | Test (carrera) | `settle()` no espera al guardado | [probado] |
| `sites.spec.ts:263` | Test (carrera) | igual | [probado] |
| `calendar-ics-feed.spec.ts:148` | Test (carrera) | igual | [probado] |
| `studio-datasets.spec.ts:137` (aserción :80, solo desktop) | Test | axe no puede medir el contraste de una etiqueta tapada | [CI]; el motivo de la tapadura es hipótesis |
| `studio-imaging.spec.ts:354` (aserción :391) | Entorno | falta el modelo de quitar fondo en el job `e2e` | [CI] + [código] |
| `studio-av-composite.spec.ts:78` | Entorno | runner sin cgroup acotado y delegado | [CI] + [código] |
| `studio-native-export.spec.ts:54` | Entorno | igual | [CI] + [código] |
| `studio-captions.spec.ts:142` (test :116, desktop) | Entorno | igual | [CI] + [código] |
| 8 casos Pest: `StudioAvProcessTest` 1, `StudioAvPublicTest:148` ×3, `StudioAvQueueTest:430` ×2 y `:467` ×2 | Entorno | igual | [CI] + [código] |

### 1.1 Enlaces cortos, sitios y feed ICS: error del test

- `settle()` (`tests/e2e/helpers.ts:102-104`) es `page.waitForLoadState('networkidle')`. Si la página ya llegó a ese estado, vuelve al instante: no espera a la petición que lanza el clic. Medido con un PATCH simulado de 800 ms: `settle` tardó 1 ms y el guardado no había terminado.
- Dónde se cuela la lectura antes del guardado: `short-links.spec.ts:100-102` (Reactivar → `page.request.get`), `sites.spec.ts:260-263` (`access-save` → `pub.goto`), `calendar-ics-feed.spec.ts:145-148` (`uncheck()` → GET del feed).
- La aplicación guarda bien: `ShortLinkController::update`, `SiteAccess::updateAccess` y `MarketingDatesController:14`. Los pasos anteriores de esos mismos tests pasan porque llevan delante una espera real (`toBeVisible` o el aviso).
- Los tres fallan igual en local (Windows, desktop).
- Mismo patrón, aún sin fallar: `sites.spec.ts:226` y `:294`. Hay 261 usos de `settle(page)`.
- Empezaron a fallar entre el 9 y el 12 de diciembre y varían de noche en noche. No determiné qué cambió los tiempos; en ese rango (aed125b9..2576b700) cambiaron los dos lockfiles.

**Arreglo (S):** antes del clic, `const saved = page.waitForResponse(r => r.request().method() === 'PATCH' && r.url().includes(ruta))`; después del clic, `await saved`. En `sites` no sirve esperar el aviso «Acceso actualizado», porque sigue visible del guardado anterior. Mejor aún: un helper `saveAndWait(page, método, ruta, acción)` y usarlo en los cinco sitios.

### 1.2 Tablas de datos (axe): error del test

- `violations` está vacío. Lo que falla es `incomplete` de `color-contrast`, motivo `bgOverlap`, sobre la etiqueta «Nombre de la tabla» (`StudioDatasetsDialog.vue:547-549`): axe no puede medirla porque algo la tapa.
- **Hipótesis muy probable, no demostrada:** la tapa la cabecera `sticky top-0 z-20` (`StudioDatasetsDialog.vue:376-377`) al quedar el diálogo desplazado tras pulsar «Descargar tabla». En Windows el test pasa. El artefacto del CI (`axe-dialog.json` y captura) lo confirmaría; no lo descargué.

**Arreglo (S):** llevar el contenedor del diálogo a `scrollTop = 0` y esperar a las animaciones antes de `auditDialog` (`studio-datasets.spec.ts:143`).

### 1.3 Quitar fondo: falta el modelo

- `app/Services/Studio/StudioImages.php:38-39` responde 422 si no está el modelo; el test espera 202. `nightly.yml:50` ejecuta `setup-runtime.py` sin `--download-model`; `ci.yml:218-225` sí lo descarga y lo cachea.
- El segundo error del mismo test («Preserve all unexpected HTTP») es consecuencia del primero.

**Arreglo (S):** copiar al job `e2e` el paso de caché de `storage/app/private/studio-models` y `--download-model`.

### 1.4 Audio y vídeo nativos: el runner no da el cgroup que exige la aplicación

- `scripts/studio/av-runtime.py:76-77` y `:95-100` responden `runtime_unavailable` si no hay un `memory.max` de 3 GiB o menos. `scripts/studio/av-linux.py:32-57` exige además un cgroup propio, escribible y con `cgroup.kill`.
- En producción se cumple con `deploy/systemd/scheduler-studio.service` (`MemoryMax=3G`, `Delegate=yes`). El runner hospedado no lo da, así que `native-av` no puede pasar tal como está escrito. `docs/guias/testing.md:65` ya reconoce la limitación para `test_av_linux.py`, pero no para este job.
- La aplicación hace bien en negarse: no hay que relajar el límite.

**Arreglo (M):**
1. En `native-av`, ejecutar Pest dentro de `sudo systemd-run --pipe --wait --collect --property=User=$(id -un) --property=Delegate=yes --property=MemoryMax=3G --property=WorkingDirectory=$PWD --setenv=PATH=$PATH --setenv=STUDIO_AV_NATIVE_TEST=1 …`.
2. En E2E, envolver solo el `queue:work` (helper `artisan()`, `tests/e2e/helpers.ts:165`) o mover esos tres specs a `native-av`.

**Sin verificar:** el workflow tiene un paso experimental parecido, pero no ha llegado a ejecutarse porque los anteriores fallan. Hay que probarlo en una rama.

### 1.5 Nadie se entera

`ci-failure-notify.yml:7` escucha solo `[CI]`. **Arreglo (S):** añadir `Nightly E2E` y aceptar también el evento `schedule` en `:15` (hoy exige `push`), con una issue distinta por workflow.

---

## 2. `php artisan test --parallel`

### 2.1 `wfSig()`

- Definida en `tests/Feature/Workflow/ApprovalTest.php:34`; la usa solo otro fichero, `WorkflowParityTest.php` (no «otros dos», como dice `testing.md:47`). En paralelo, si a un proceso no le toca `ApprovalTest`, la función no existe.
- **[probado]** `WorkflowParityTest.php` a solas: 9 tests, 6 pasan y 3 dan `Call to undefined function wfSig()`. No es un problema de paralelismo: ese fichero tampoco funciona suelto.

**Arreglo (S):** mover la función a `tests/Pest.php` o a `tests/Support/`.

### 2.2 Los `StudioAv*`

`testing.md:47` dice que fallan «cuando el worker ya ejecutó otros ficheros». **No lo he podido reproducir:**

| Prueba | Resultado |
|---|---|
| `StudioAv`+`StudioChart`+`StudioDatasets` en orden inverso, 1.ª vez | 281 tests, 1 fallo y 4 errores |
| Lo mismo, 2.ª vez | 281 tests, ninguno falla |
| Subconjunto con `--parallel --processes=4` | 307 tests, ninguno falla |
| Subconjunto mayor con `--parallel --processes=4` | 574 tests, solo los 3 de `wfSig()` |
| Dos Pest normales a la vez sobre la misma copia | 3 errores en `StudioAvTransferTest`: desaparecen `media/1/studio-*.mp4.part` |

La última fila reproduce el mismo síntoma que la primera. `Storage::fake` solo separa los discos con el token de paratest (`disks/local_test_N`); sin él, dos Pest comparten y borran `storage/framework/testing/disks/local`. Es la explicación probable del «estado compartido sin localizar»: **otra ejecución simultánea en la misma carpeta, no el orden**. No he lanzado la suite completa en paralelo.

### 2.3 Otro estado compartido, por lectura del código

- **Fichero fijo que se crea y se borra:** `tests/Pest.php:27` (`storage/push-fixture-openssl.cnf`), `CanvaTestSupport.php:59` (`canva-test-openssl.cnf` en el temporal).
- **Cuentan ficheros del temporal común** antes y después, y otro proceso puede alterar la cuenta: `SafeRemoteFetcherTest.php:17-21,47`, `StudioAudioImportUrlTest.php:28-32`, `StudioFontImportUrlTest.php:22-26`, `MediaProbeSecurityTest.php:111-115,292-301,326-329,386-389`, `StudioFontsTest.php:253`.
- **Variables de entorno sin restaurar:** `StudioChartsTest.php:36-39`, `StudioChartSpecTest.php:15`, `StudioChartFilesTest.php:25`, `StudioChartRendererTest.php:25`.

**Arreglo (S/M):** sufijo con `getenv('TEST_TOKEN') ?: getmypid()` en los dos `.cnf`; un temporal propio por proceso para los que cuentan ficheros; restaurar el entorno en `afterEach`. Después, probar la suite completa tres veces y pasar el job `php` del CI (hoy ~9 min, el más lento) a `--parallel`.

---

## 3. PR-01 a PR-20

Recuento: **18 VIGENTE, 2 PARCIAL, 0 RESUELTO, 0 NO ERA CIERTO.**

| ID | Estado | Dónde está hoy |
|---|---|---|
| PR-01 | VIGENTE | 22 de 22 nocturnos en rojo; `ci-failure-notify.yml:7` solo escucha `CI`. Las dos regresiones UUID de `pages.spec.ts:404/430` ya no aparecen entre los fallos |
| PR-02 | VIGENTE | `composer.json:62-65` y `ci.yml:79` en serie; causas en §2 |
| PR-03 | PARCIAL | `deploy.sh:67,175-186` ya instala y lanza Chromium. Falta comprobar Python y el modelo; `app/Support/HealthCheck.php:292-303` acepta cualquier carpeta `chromium-*` |
| PR-04 | VIGENTE | CI y nocturno con PHP 8.4 (`nightly.yml:34,90`); producción 8.5 (`deploy.sh:42`) |
| PR-05 | VIGENTE | `audit` bloquea el check `tests`; sin Dependabot. De los 19 CI fallidos entre los últimos 100, 13 incluyen `audit`, y en 12 fue la única causa. `composer.json:99-102` ignora 2 avisos sin fecha de caducidad |
| PR-06 | VIGENTE | `deploy.sh:84-87` solo escribe en consola; `routes/console.php` no programa `app:health` ni `app:backup-verify` |
| PR-07 | VIGENTE | `ci.yml` sin `paths-ignore`, en push y en PR |
| PR-08 | PARCIAL | `ci.yml` cachea los paquetes de ffmpeg; `playwright install --with-deps` y todo `nightly.yml` siguen sin caché de apt |
| PR-09 | VIGENTE | `ci.yml` levanta MySQL, pero `phpunit.xml` usa SQLite en memoria |
| PR-10 | VIGENTE | `tsconfig.frontend.json`: lista blanca con unos 34 de 192 `.vue` |
| PR-11 | VIGENTE | Sin hooks; la memoria necesaria solo está en `CONTINUE-HERE.md:53`; `composer test` no fija `memory_limit` |
| PR-12 | VIGENTE | `package.json`: lint y formato solo de `resources/js/**/*.vue` |
| PR-13 | VIGENTE | Sin PHPStan ni Larastan en `composer.lock` |
| PR-14 | VIGENTE | 25 diarios de `docs/knowledge/journal` y una carpeta de revisiones sin seguimiento en el repositorio principal |
| PR-15 | VIGENTE | 84 ficheros versionados pese a `.gitignore` (72 de `creative-social-suite`). `docs/roadmap`: 5.106 ficheros y 238 MB de los 256 MB versionados |
| PR-16 | VIGENTE | `deploy/hestia/README.md:8,64,93-94` y `despliegue.md:138-139` con 8.4; `despliegue.md:3,214,575-576` da por pendiente lo que el README marca verificado el 2026-12-03 |
| PR-17 | VIGENTE | `deploy/hestia/README.md:369`: rollback real pendiente. Copias en el mismo disco que los datos |
| PR-18 | VIGENTE | Sin etiquetas; CHANGELOG solo con `[Unreleased]` |
| PR-19 | VIGENTE | README: 344 PHP, 113 Vue, 48 migraciones, 57 herramientas; hoy 779, 192, 125 y 72 ficheros. `testing.md:47` impreciso sobre `wfSig` |
| PR-20 | VIGENTE | Repositorio público, 55 ramas remotas; `CONTINUE-HERE.md` no pertenece al repositorio |

---

## 4. Hallazgos nuevos

### Despliegue y respaldo

**N-PR-01 · ALTA · Un fallo al apartar `vendor` levanta la aplicación con código nuevo y dependencias viejas** · `deploy/hestia/deploy.sh:74,208-228,296-298` · esfuerzo M · [probado]
- `CODE_CHANGED=1` y el fichero de estado se escriben al final de `record_deploy`, después del `git merge` y de los `mv`.
- Ensayo con repositorio y binarios falsos:
  - Falla el primer `mv`: el código queda en el commit nuevo, `vendor` es el viejo, no se ha migrado, y el script dice «El codigo no llego a cambiar» y **abre la web**.
  - Falla el `mv` de `node_modules`: `vendor` ya no está. El script dice que levanta la aplicación, pero sigue en mantenimiento.
  - En ambos, `rollback` se niega: «no hay despliegue previo que deshacer».
- Por lectura: reejecutar el despliegue registra como punto de vuelta el commit nuevo, y el rollback deja de servir. Si había un despliegue anterior, `last-deploy` apunta a una revisión más vieja.
- **Arreglo:** escribir el estado (`prev_rev`, `status=incomplete`) y `CODE_CHANGED=1` antes del `merge`, y añadir a `DeployScriptTest` los dos ensayos.

**N-PR-02 · ALTA · `restore.sh` no escapa la barra invertida de la contraseña** · `deploy/backup/restore.sh:51` · S · [probado]
- Usa `"${1//\/\\}"`; `backup.sh:79` usa la forma correcta `"${1//\\/\\\\}"`. Con `a\b"c`, el respaldo escribe `a\\b\"c` y la restauración `a\b\"c`.
- Solo afecta si la contraseña de la BD contiene `\` (no lo he comprobado). En ese caso el respaldo funciona y la restauración falla al autenticar, justo en la emergencia.
- **Arreglo:** copiar la línea de `backup.sh` y probar ida y vuelta con `\` y `"`.

**N-PR-03 · MEDIA · Los trabajos en curso pierden `vendor` a mitad** · `deploy.sh:74-80,230-243` · M · [código]
- `artisan down` no detiene el trabajo que ya se está ejecutando, y `queue:restart` va después de `migrate`. Una publicación en vuelo puede fallar al cargar una clase.
- **Arreglo:** `queue:restart` justo después de `down` y esperar, con límite, a que no queden trabajos reservados.

**N-PR-04 · MEDIA · Restaurar con `--force` no borra las tablas que creó el despliegue fallido** · `deploy.sh:257-258`, `restore.sh` · M · [código]
- El volcado solo recrea las tablas que contiene. Al volver a desplegar, `migrate` puede fallar con «table already exists».
- **Arreglo:** vaciar la base antes de importar cuando se usa `--force`, tras verificar el HMAC.

**N-PR-05 · MEDIA · Un fichero que cambia durante la copia tira el respaldo completo** · `deploy/backup/backup.sh:114` · M · [código]
- `tar` sale con 1 si un fichero cambia mientras lo lee; con `pipefail` se aborta antes de la copia externa y de la marca de frescura. Además se copian el modelo (~170 MB), temporales de exportación y espacios de trabajo.
- **Arreglo:** excluir esas carpetas y aceptar el código 1 (no el 2) avisando.

**N-PR-06 · BAJA · Dos respaldos simultáneos se estorban** · `backup.sh:89` · S · [código]
- Al salir borra todos los `*.part`, también los de otro respaldo en marcha (el diario y el previo al despliegue). **Arreglo:** borrar solo los propios, con `$STAMP`.

**N-PR-07 · BAJA · `BACKUP_KEEP_DAYS=1` puede borrar la copia recién hecha** · `backup.sh:148-149` · S · [código]
- El umbral queda en `-mmin +0`: si crear la copia de media tarda más de un minuto, el volcado de la BD ya cumple. **Arreglo:** exigir 2 o más, o excluir `$STAMP`.

**N-PR-08 · BAJA · El despliegue no tiene bloqueo, registro ni captura de cortes** · `deploy.sh:312` · S · [código]
- Solo captura `ERR`. Un corte de SSH deja la web en mantenimiento sin aviso, y dos despliegues a la vez comparten carpeta. **Arreglo:** `flock`, `trap` de INT/TERM/HUP y `tee` a `storage/logs`.

### Documentación que contradice al código

**N-PR-09 · MEDIA · `deploy/hestia/README.md:309-313`** · S. Dice que solo se cambian `vendor` y `public/build`, y omite el paso de Chromium. El script cambia también `node_modules` (`deploy.sh:218,239-240,255`).

**N-PR-10 · BAJA · `docs/guias/testing.md`** · S
- `:68` dice que `test:browser` no corre por PR; `:55` y `ci.yml` (`node-browser`) dicen que sí.
- `:65` da el modelo como MIT y ~214 MiB; `setup-runtime.py` y `ci.yml` dicen Apache-2.0 y ~170 MiB.
- `nightly.yml:77-78` habla de 9 tests nativos con líneas viejas; son 8.

**N-PR-11 · BAJA · `README.md`** · S. Describe media en R2 y workers systemd; producción usa disco local y cron, con systemd solo para el Estudio.

### Ficheros que sobran

| Ruta | Qué es | ¿Versionado? | ¿Se usa? | Recomendación |
|---|---|---|---|---|
| `debug.log` | Una línea de error de Chromium (115 bytes) | No | No | Borrar en local |
| `screenshoots/` | Una captura del 2026-10-23 (45 KB) | No | No | Borrar en local |
| `spike/` | 3 sondas PHP de la Fase 0 (Meta, TikTok, YouTube), README y ejemplo de entorno; 651 líneas | Sí | Solo lo citan documentos del roadmap 2026-10-19 | Borrar (**N-PR-12**, BAJA, S) |
| `CONTINUE-HERE.md` | Traspaso entre sesiones | Sí | Lo citan ledgers y auditorías | Sacarlo del repositorio y mover lo útil a `docs/` (**N-PR-13**, MEDIA, S) |
| 84 ficheros de `docs/roadmap` | Evidencias ya cubiertas por `.gitignore` | Sí | No comprobado uno a uno | Ver PR-15 |

Sin defectos encontrados: `config/retention.php` y su uso (`PrunesByAge`, `Retention`, `DesignRevision`, `StudioAvStep`; todas las claves están documentadas), `scripts/ci/apt-install.sh`, `protect-main.sh`, `run-node-tests.mjs`, `zip_check.py` y los `nginx-*.conf`. `purge-testing.mjs` y `archive-ledger.mjs` solo los he leído en parte.

---

## 5. Tests

### No comprueban nada

**N-PR-14 · BAJA · `tests/Unit/ExampleTest.php:4`** · S. Es `expect(true)->toBeTrue()`; borrar. Un barrido automático de Pest no encontró más: los otros 7 bloques sin aserción visible usan Mockery o espías del registro.

**N-PR-15 · BAJA · `tests/e2e/composer.spec.ts:743-747`** · S. Las tres aserciones del test van dentro de `if (hoy y mañana son del mismo mes)`. El último día de mes solo comprueba la zona y que no haya errores. Arreglo: fecha fija a mitad de mes.

### Dependen del reloj o del orden

**N-PR-16 · MEDIA · `tests/e2e/composer.spec.ts:734` fallará de abril a septiembre de 2027** · S · [código]
- Fija las 10:58 UTC suponiendo Auckland en UTC+13 (23:58). Del 2027-04-04 al 2027-09-26 está en UTC+12: serán las 22:58, quedarán franjas ese día y `toBeDisabled` fallará. Arreglo: usar una fecha fija de enero.

- Los tests de Pest con fechas escritas y sin reloj fijado (20 ficheros) no usan fechas futuras que vayan a caducar, según un barrido de literales. No los he revisado uno a uno.
- El orden importa en `WorkflowParityTest` (§2.1).

### Se omiten sin avisar

**N-PR-17 · BAJA** · S. Unos 20 ficheros llaman a `markTestSkipped` si falta ffmpeg, bash, Python o Node. El job `php` no falla si aumentan las omisiones; solo `native-av` lo comprueba (`nightly.yml:134`). Arreglo: en CI, fallar si se omite algo fuera de una lista conocida.

### Huecos en caminos críticos

**N-PR-18 · MEDIA** · M
1. **Despliegue:** `DeployScriptTest` cubre fallo en `migrate`, versión rota y reintento, pero no un fallo dentro de `record_deploy` (N-PR-01).
2. **Restauración:** ningún caso con `\` en la contraseña (N-PR-02).
3. **MySQL:** la suite corre en SQLite; bloqueos, colaciones y DDL de producción quedan sin probar (PR-09).
4. **Audio y vídeo en Linux:** los tests nativos nunca han pasado en el CI (§1.4), así que la exportación MP4/GIF solo está probada en Windows y a mano en producción.
5. **Rutas:** 92 de 530 no aparecen en ningún test por nombre ni por URL. Es una búsqueda de texto: algunas se cubren desde la interfaz o llamando al servicio. Por riesgo, empezar por `sites.access`, `sites.tokens.destroy`, `studio.exports.retry`, `studio.exports.download`, `profile.export.download`, `studio.shares.update/destroy`, `studio.links.store/destroy` y `api.collaborators.destroy`: comprobar que otro usuario recibe 404.

---

## 6. Orden recomendado

1. N-PR-01 y N-PR-02 (despliegue y restauración).
2. Nocturno: esperas reales en los tres specs, modelo en el job `e2e`, scroll en `studio-datasets` y aviso de fallo. Todo S.
3. Cgroup en `native-av` (M, hay que probarlo en una rama).
4. `wfSig()` y ficheros temporales por proceso; después `--parallel` en el CI.
5. Sacar `audit` del check obligatorio (PR-05): es la causa de la mayoría de los CI fallidos recientes.
