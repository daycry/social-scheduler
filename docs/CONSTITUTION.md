# Constitución del proyecto — Social Scheduler

> Principios permanentes que todo trabajo en este repositorio debe respetar.
> Los agentes del plugin custom-agents la leen antes de trabajar y la revisión
> adversarial marca como gap cualquier diff que viole un principio explícito.
> Última revisión: 2026-12-08 · Mantenida por: daycry

## 1. Principios de código

- Código limpio, sin restos obsoletos: nada de alias, shims ni deprecaciones; lo viejo se borra y se actualizan sus usos.
- Controladores finos: la lógica de negocio vive en `app/Services`; los controladores no consultan la base de datos directamente.
- Test antes que código: cada cambio de comportamiento empieza con un test que falla (Pest en backend, `node:test` en JS, Playwright para recorridos).
- Los errores no se silencian: se manejan o se registran con contexto y sin secretos; ningún `catch` vacío.
- Frontend en Vue 3 con `<script setup>` en JavaScript; los tipos viven en `.d.ts` y pasan `npm run typecheck`. Textos de interfaz en español con tildes.
- Validación con FormRequest en todo endpoint nuevo y en cada controlador que se modifique; la validación en el controlador existente se migra al tocarlo.

## 2. Arquitectura fijada / vetada

- **Fijado:** monolito Laravel 13 + Inertia/Vue 3 en HestiaCP, con cola `database` y workers por cron (ADR-001). Nada de microservicios ni SPA separada.
- **Fijado:** una sola aplicación: el Estudio y la parte social comparten componentes, navegación y patrones; no se reimplementa en uno lo que existe en el otro.
- **Fijado:** los identificadores públicos (URL, API, MCP, webhooks) son UUID v7; el `id` entero es solo PK/FK interna. Toda ruta nueva con un modelo lleva `whereUuid`.
- **Fijado:** la autorización va por políticas y `authorize`, aislada por marca y propietario.
- **Vetado:** añadir dependencias nuevas (composer o npm) sin aprobación explícita anotada en el plan.

## 3. Convenciones del equipo

- El progreso de un plan se registra en `docs/roadmap/<fecha>-<slug>/tasks.md` (ledger canónico); cada tarea se marca con su evidencia.
- Ramas `tipo/slug-corto` (`feat/`, `fix/`, `docs/`, `chore/`). `main` está protegida: solo por PR, con la CI completa en verde y la rama al día. Commits y PR en castellano.
- Migraciones con fecha igual o anterior a hoy; una migración ya ejecutada no se modifica: se crea otra.
- Despliegue solo con aprobación del usuario, tras el merge, con `deploy/hestia/deploy.sh` (copia de la base de datos antes de migrar) y verificación en producción.
- Codex implementa y Claude (Opus) revisa con la revisión adversarial antes de cerrar.

## 4. Seguridad y datos

- Ningún secreto en el repositorio, en logs ni en respuestas: viven en el `.env` del servidor y las claves externas las pone el usuario.
- Toda consulta y ruta se acota a la marca y al propietario; un recurso ajeno responde 404, nunca 403 con detalles.
- Toda URL aportada por un usuario o proveedor pasa por `UrlGuard`/`SafeRemoteFetcher` (SSRF); nada de `Http::get` directo sobre URLs externas no controladas.
- `composer audit` y `npm audit` forman parte de la CI: una vulnerabilidad conocida bloquea el merge hasta actualizar la dependencia.
