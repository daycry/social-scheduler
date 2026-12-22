# Tests de Node y limpieza de `storage/framework/testing`

Además de Pest (`composer test`) y Playwright (`npm run test:e2e`), el repo tiene tests de Node en `tests/frontend/`.

| Script | Qué ejecuta |
|---|---|
| `npm run test:unit` | los `tests/frontend/*.test.mjs` que **no** lanzan un navegador y los `tests/e2e/isolated/*.test.cjs` (comprobaciones del arnés E2E, del paralelismo y del servidor HTTP local), con `node --test --expose-gc` |
| `npm run test:browser` | los que lanzan Chromium: los `*.browser.test.mjs` y cualquier test que **importe `playwright`, directa o transitivamente** (p. ej. todos los que importan `scripts/studio/av-video.mjs`); 13 ficheros hoy. Necesita Chromium (`npx playwright install chromium`), `ffmpeg` y Vite |
| `npm run test:purge` | purga de `storage/framework/testing` (ver abajo) |

El selector es `scripts/test/run-node-tests.mjs` (`<unit|browser> [--list]`). La clasificación es **automática** (análisis estático del grafo de imports relativos; `@playwright/test` no cuenta, es el runner), no por nombre de fichero; `tests/frontend/test-tooling.test.mjs` falla si un test de `test:unit` importa un navegador. `studio-captions-render-entry.mjs` no es un test (no acaba en `.test.mjs`): lo importa un test de navegador y nunca se ejecuta solo.

## E2E en paralelo: workers, shard y `@responsive`

La batería general (`npm run test:e2e`) iba en serie (un worker, un `php -S`, tres proyectos que repetían los 258 casos: 774 ejecuciones, ~1,5 h). Ahora:

- **Un servidor, una SQLite y un `runRoot` por worker.** `tests/e2e/isolated/runtime.ts` reparte *slots*: el slot es el `parallelIndex` del worker de Playwright; cada uno tiene su puerto libre (`E2E_PORT` solo fija el del slot 0), su `run-general-<uuid>`, su `db.sqlite`, su sesión de solo lectura y sus usuarios `e2e-sec-*`. `playwright.config.ts` lanza un `serve.cjs` por slot. Los ficheros se reparten entre workers; dentro de un fichero los tests siguen en orden en un único worker, también los 23 specs con `describe.configure({ mode: 'serial' })`.
- **Aislamiento comprobado por worker.** `global-setup` ejecuta `verifyRunIdentity` contra cada slot (el servidor del puerto debe tener como `storage` el `runRoot` de SU slot) y cada worker lo repite, de forma síncrona, al arrancar (`verifyRunIdentitySync` en `runtime.ts`). Si el puerto lo ocupa otro run u otro slot, el worker falla antes de ejecutar nada. La purga protege los `runRoot` de todos los slots de la ejecución en curso.
- **`E2E_WORKERS`** (entero de 1 a 16; por defecto **2**) fija a la vez los servidores y `workers`. `--workers=N` con N mayor que `E2E_WORKERS` falla con un mensaje claro (sube `E2E_WORKERS`); uno menor funciona, pero deja servidores sin uso. Con `E2E_WORKERS=1` el comportamiento es el serie de antes.
- **`--shard=i/n`** (nativo de Playwright) divide los ficheros entre máquinas de CI; cada shard monta sus propios servidores. Combina con `E2E_WORKERS` dentro de cada máquina.
- **RAM.** Cada worker son un `php -S` (~60 MB), un frontend Node (~100 MB), Chromium (~120 MB por contexto y más con Studio, audio o vídeo) y el proceso del worker. Medido con 2 workers sobre una muestra ligera (`pages`, `a11y`, `hashtags`, `saved-texts`, `campaigns`, `instagram-grid`): ≈ 1,9 GB en total (Chromium ≈ 0,9 GB, Node ≈ 0,8 GB, PHP ≈ 0,1 GB). Los specs de Studio y de exportación consumen bastante más: cuenta **~1,5–2 GB por worker** más ~1 GB de margen (2 workers → 4–5 GB libres; 4 workers → 8–9 GB). La pasada completa en serie de la fase 1 murió por falta de memoria: sube `E2E_WORKERS` poco a poco y vigila la RAM.
- **`PHP_CLI_SERVER_WORKERS` no sirve en Windows.** PHP 8.3 imprime `forking is not supported on this platform` y sigue con un único proceso; por eso el paralelismo está en los servidores por worker y no en workers dentro de `php -S`. En Linux/macOS podría usarse además, pero el arnés no lo activa.
- **Evidencias por slot.** `results.json`, los informes y las trazas de fallos viven bajo `storage/framework/testing/t43/run-general-<uuid>/` (el `results.json` es el del slot 0; `artifacts/` de cada slot en su propio `runRoot`).

### Proyectos móviles: solo `@responsive`

`desktop` ejecuta todo (258 casos); `mobile` (375 px) y `mobile-360` solo los tests etiquetados `{ tag: '@responsive' }` (197 casos cada uno): 652 ejecuciones en vez de 774 (-16 %). Manda la cobertura: un fallo real de maquetación (por ejemplo el desbordamiento a 375 px de las pestañas «Editar por red») solo se ve en un ancho estrecho.

**Regla.** Lleva `@responsive` todo test que cumpla al menos una de estas condiciones: llama a `expectNoOverflow` (o `overflowX`/`scrollWidth`), hace una auditoría axe, tiene ramas por proyecto o viewport (`project.name ===`, `startsWith('mobile')`, `isMobile`, `viewportSize`, `.viewport`) o aparece en un ledger como fallo histórico solo en móvil. Se detecta también a través de los helpers locales que contengan esas llamadas. Se etiqueta un test con `test('…', { tag: '@responsive' }, async …)` y un grupo con `test.describe('…', { tag: '@responsive' }, …)`.

**Quedan solo en desktop** (61 casos): los que no tienen ninguna de esas condiciones —lógica de publicación, importación y cancelación de media, seguridad 2FA/passkey en sus casos sin maquetación propia, flujos OAuth/social sin captura de desbordamiento, API del MCP, Studio headless (exportación, presentaciones, temporizadores, automatización, gráficos)—. Una excepción con la detección activada (falso positivo de helper) debe figurar con su motivo en `RESPONSIVE_EXCEPTIONS` de `tests/frontend/test-tooling.test.mjs`, que falla (en `npm run test:unit`) si un test con esas condiciones no lleva la etiqueta. `npx playwright test --list --project=mobile` debe listar solo etiquetados (lo comprueba `tests/e2e/isolated/parallel.test.cjs`).

### Medición

Muestra de 215 ejecuciones (6 specs ligeros × 3 proyectos con `@responsive`), `E2E_PURGE=0`, misma máquina Windows:

| Modo | Tiempo | Resultado |
|---|---|---|
| `E2E_WORKERS=1` (serie) | 6,9 min | 213 verdes, 2 omitidos previstos |
| `E2E_WORKERS=2` | 4,0 min (239 s en total, con el arranque de dos servidores) | 213 verdes, 2 omitidos previstos |

Con 2 workers el reparto es por ficheros, y `a11y.spec.ts` (66 casos) domina; con más specs el reparto mejora. La duración total de la batería completa se mide en la pasada de fin de fase; esta muestra solo demuestra el reparto y el aislamiento.

## Pest: tiempos y `--parallel`

- `php artisan test --compact --parallel --processes=4` es lo normal para la suite entera, en local y en la CI: ~5 min en Windows con 5.588 tests; en serie (`composer test`) tarda bastante más. El límite de memoria (1 GB) está en `phpunit.xml`. Los tests que antes dormían o salían a la red ya no lo hacen: el reloj de `RemoteMediaImporter` y de `BackfillMetrics` se simula (`SteppedClockImporter`, `Carbon::setTestNow`) y los datasets de Bluesky simulan también `getRecord`. Con `Http::preventStrayRequests()` (TestCase) una petición sin simular falla al instante; si un test parece lento, mide con `vendor/bin/pest --profile`.
- **Reglas para que `--parallel` siga siendo fiable.** Los ficheros se reparten entre procesos sin orden fijo, así que un test no puede apoyarse en otro fichero ni ver lo que hace otro proceso:
  - Una función que usan dos ficheros va en `tests/Pest.php` o en un fichero de apoyo que ambos cargan, nunca en uno de ellos.
  - Los temporales van en `sys_get_temp_dir()`: `tests/Pest.php` da a cada proceso su propia carpeta y la borra al terminar. En `storage/` usa nombres únicos.
  - Si un test cambia el entorno (`putenv`, `$_ENV`, `$_SERVER`), lo restaura.
  - `Storage::fake` aísla los discos por proceso **solo con `--parallel`**: no lances dos suites en serie a la vez sobre la misma carpeta.

## Antes de abrir una PR

`composer check` ejecuta en local las comprobaciones estáticas de la CI: Pint, `npm run lint`, `npm run format:check` y `npm run typecheck`. No modifica ningún fichero y se detiene en el primer fallo. Los tests van aparte (`composer test`).

## CI (`.github/workflows/`)

| Workflow / job | Cuándo | Qué ejecuta |
|---|---|---|
| `ci.yml` · `changes` | PR y push a `main` | `scripts/ci/docs-only.sh`: dice si la PR solo toca documentación |
| `ci.yml` · `pint` | ídem | `vendor/bin/pint --test` |
| `ci.yml` · `php` | ídem | Pest completo en paralelo (`composer test -- --parallel --processes=4`); caché de `vendor` |
| `ci.yml` · `node` | ídem | `npm run test:unit` (incluye el arnés E2E) y `npm run build`; instala `ffmpeg` |
| `ci.yml` · `node-browser` | ídem | `npm run test:browser` con Chromium (`scripts/ci/chromium-install.sh`, con caché del navegador por versión de Playwright y de los paquetes de apt) y `ffmpeg` |
| `ci.yml` · `typecheck` | ídem | `npm run typecheck` comprueba Playwright con `tsc`, genera los tipos de rutas con Ziggy y ejecuta `vue-tsc` con `checkJs` sobre el alcance de `tsconfig.frontend.json` |
| `ci.yml` · `studio-runtime` | ídem | `python -m unittest discover -s tests/studio_runtime -p 'test_*.py'` con el Python privado de Studio y el modelo de quitar fondo (`setup-runtime.py --download-model`, SHA-256 fijado, con caché) |
| `ci.yml` · `migrations-mysql` | ídem | `php artisan migrate --force` sobre MySQL 8.0 vacío (Pest usa SQLite) |
| `ci.yml` · `openapi` | ídem | `npx @redocly/cli@2.77.0 lint --extends minimal docs/api/openapi.yaml` |
| `ci.yml` · `audit` | ídem | `composer audit --locked` y `npm audit --omit=dev`. Corre también en las PR de documentación |
| `ci.yml` · `tests` | ídem | agregador: pasa si pasan todos los anteriores; es el **check requerido** de `main` |
| `nightly.yml` · `e2e` | cron diario 02:17 UTC y a mano | `npx playwright test --shard=i/4` en matriz (`E2E_WORKERS=2`), con el modelo de quitar fondo y el worker de audio y vídeo en su cgroup (`E2E_AV_CGROUP=1`); sube `storage/framework/testing/t43/` y `test-results/` como artefacto si falla |
| `nightly.yml` · `native-av` | cron diario 02:17 UTC y a mano | dentro de un cgroup delegado de 3 GiB (`scripts/ci/delegated-cgroup.sh`), `test_av_linux.py` y `STUDIO_AV_NATIVE_TEST=1 php artisan test --filter=StudioAv` con ffmpeg, Chromium (con caché) y el runtime del estudio: los 8 casos nativos MP4/GIF (más el sondeo de 51 MB del dataset MCP); `scripts/ci/max-skipped.sh` falla si el informe JUnit de Pest o el resumen de `unittest` tienen algún omitido o ningún test (la CI usa el mismo guion con el resumen de Pest y un tope de 9); sube logs y `storage/framework/testing/` si falla |

- Una ejecución por commit: `push` solo a `main` (las ramas se prueban por su PR) y `concurrency` cancela las ejecuciones obsoletas de la misma rama/PR (en `main` no cancela). Cada job lleva `timeout-minutes`. Todos usan el PHP de producción (`PHP_VERSION` al principio de cada workflow).
- **PR solo de documentación:** si todos los ficheros son `.md` o imágenes de `docs/` y ningún test los nombra, los jobs se omiten y `tests` pasa. Un push a `main` ejecuta siempre todo, porque `deploy.sh` se fía del check de ese commit.
- **Nocturno en rojo:** `ci-failure-notify.yml` abre la issue «Nightly E2E en rojo en main» si falla la ejecución programada, y la cierra cuando vuelve a verde.
- `tests/Feature/Infra/CiWorkflowsTest.php` prueba los scripts de los workflows con `git` y `gh` de mentira.
- **`tests/studio_runtime`:** `test_av_linux.py` necesita un cgroup v2 delegado y acotado (`STUDIO_AV_CGROUP_TEST=1`): en la CI se omite solo (`skipUnless`) y lo ejecuta el nocturno. Los dos tests de Job Object de `test_av_limits.py` solo corren en Windows. `test_background.py` usa el modelo real (Apache-2.0, ~170 MiB) que la CI descarga y cachea; sin él el test del modelo real se omite con motivo explícito, y el de checksum usa un fichero propio (no depende del modelo).
- **Camino nativo MP4/GIF (`native-av`):** sin `STUDIO_AV_NATIVE_TEST=1` se omiten 8 casos de Pest (`StudioAvProcessTest` 1, `StudioAvPublicTest` 3, `StudioAvQueueTest` 2×2) porque renderizan de verdad con Node, FFmpeg y Chromium. En local (necesitas `ffmpeg`/`ffprobe` en el PATH, `npx playwright install chromium`, `npm run build` y `python scripts/studio/setup-runtime.py`): `STUDIO_AV_NATIVE_TEST=1 php artisan test --compact --filter=StudioAv` (166 pasan, 0 omitidos; ~50 s). El sondeo de 51 MB de `StudioDatasetApiTest` es otro opt-in : `T12_DATASET_MCP_LARGE=1 vendor/bin/pest --filter=test_mcp_large_escaped`. En Linux el render exige además un cgroup v2 propio de 3 GiB como máximo: `bash scripts/ci/delegated-cgroup.sh <orden>` lo crea con `systemd-run` (necesita `sudo`). Está probado en WSL; en un runner hospedado, pendiente de la primera ejecución del nocturno.
- **OpenAPI:** el perfil `minimal` de Redocly falla con errores estructurales (tipos 3.1 en un documento 3.0.3, descripciones mal escapadas…); los `summary` que faltan son avisos (102 hoy). Versión fijada: súbela a propósito, no con `latest`.
- **No están en la CI:** `ledger-lint` (es un script del plugin de agentes, fuera del repo; se ejecuta en local con el kit). El E2E completo tampoco corre por PR: va en el nocturno.
- Local: `actionlint` valida los workflows (`go install github.com/rhysd/actionlint/cmd/actionlint@v1.7.7`).

## Purga de ejecuciones antiguas

Cada ejecución E2E deja un directorio en `storage/framework/testing/t43/` (llegó a ocupar 7,6 GB). `scripts/test/purge-testing.mjs` borra las antiguas, con un alcance deliberadamente estrecho.

**Qué se purga** (lista explícita de nombres, solo hijos directos de `testing/t43/`):

- `run-general-<uuid>`: el `runRoot` de la batería general (`tests/e2e/isolated/runtime.ts`).
- `run-<epoch ms>-<pid>`: el `runRoot` del runner de T-43 (`playwright.roadmap.config.ts`).

De esos se conserva una entrada si es **de las N más recientes o tiene menos de X días** (por defecto N=5, X=2).

**Qué nunca se toca:**

- Todo lo que no encaje exactamente en esos dos patrones: directorios de evidencia de iniciativas anteriores (`t12-…`, `run-qa-…`, `…-peer-…`), ficheros sueltos y cualquier cosa directamente bajo `testing/`.
- Cualquier entrada cuyo nombre aparezca en **cualquier fichero de texto** bajo `docs/` (`.md`, `.json`, `.txt`, `.log`…; incluido `docs/knowledge/journal`): es evidencia citada. Los ficheros se leen en streaming por trozos de 1 MB (memoria acotada, sin cargar ni concatenar `docs/`; un nombre partido entre dos trozos se detecta por un solape) y se decodifica UTF-16 (BOM o bytes nulos alternos, p. ej. logs de PowerShell). Los binarios (imágenes, vídeo, PDF o ficheros con bytes nulos sueltos) no cuentan. `docs/` se resuelve respecto al propio script; si no existe o no se puede leer, la purga **aborta sin borrar nada**.
- La ejecución en curso (`E2E_GENERAL_RUN_ROOT`), enlaces simbólicos y ficheros ocultos.

```bash
node scripts/test/purge-testing.mjs --dry-run            # solo informa qué borraría
node scripts/test/purge-testing.mjs --keep 5 --min-age-days 2
```

Se ejecuta sola en `tests/e2e/global-teardown.ts` al terminar la batería; un fallo solo avisa. Variables: `E2E_PURGE=0` la desactiva, `E2E_PURGE_KEEP`, `E2E_PURGE_MIN_AGE_DAYS`. Los valores (también `--keep`/`--min-age-days`) se validan en el módulo de purga: vacío, no numérico o menor de 1 → valor por defecto (5 y 2) con un aviso. El borrado de usuarios del teardown y la purga son independientes: si falla uno, el otro se ejecuta.
