# `docs/knowledge/journal/` — bitácora de sesión (memoria episódica)

Una entrada por sesión, **generada** por `agent-kits/shared/journal.py` (hook `SessionEnd`; la
última se reinyecta al arrancar/retomar). Cronológica y **no curada**: lo que cumpla el umbral de
`knowledge-write.md` se propone mediante `knowledge-curation.py propose`; `knowledge-curator`
decide antes de publicar en `approved/`. **Excluida de
Confluence** (`docs/knowledge/journal/**`). Nombre: `AAAA-MM-DD-<iniciativa activa | sesion>.md` (sufijo `-2`
si otra sesión del día ya lo usó). **Las entradas se versionan** (memoria del proyecto, como ADR y lecciones);
quien no quiera versionarlas añade `docs/knowledge/journal/*.md` (no este README) a su `.gitignore`.
Este índice lo regenera `journal.py index`; no lo edites.

**Campos de frontmatter de cada entrada** (`agent-kits/shared/journal.py:render`):

| Campo | Valores | Qué significa |
|---|---|---|
| `cierre` | `materializado` · `recuperado_sin_cierre` | Con qué garantía se cerró la sesión: envelope de `SessionEnd` verificado, o recuperada del log de prompts sin cierre observado |
| `fuente` | `hook` · `recover` · `manual` | Quién generó la entrada: `replay` del envelope del hook, `recover` sobre una sesión huérfana, o `--enrich` a mano |
| `reason` | motivo del envelope (`clear`, `resume`, `logout`, `prompt_input_exit`, `other`) o `orphan_recovery` | Motivo de cierre; `orphan_recovery` = nunca hubo envelope |
| `derivados_en` | `replay` | `ficheros_tocados`/`tareas_cambiadas` se calculan con git al materializar (también para huérfanas), nunca en el teardown de `SessionEnd` (CA-01) |
| `materializado_en` | timestamp ISO UTC | Cuándo se escribió la entrada final; la `fecha` es la del cierre (`captured_at`) |
| `log_hasta` | timestamp ISO UTC (solo `recuperado_sin_cierre`) | mtime del log de prompts con el que se recuperó; si el log cambia después, `recover` rehace la entrada |
| `objetivo` · `punto_actual` · `siguientes_pasos` · `bloqueos` · `descartados` | texto · texto · lista · lista · lista (opcionales) | Continuidad declarada con `--enrich`; clave ausente = nunca declarada, vacía = vaciada a propósito |

| Fecha | Iniciativa | Resumen | Fuente |
|---|---|---|---|
| [2026-12-11](2026-12-04-metricool-composer-parity.md) | metricool-composer-parity | Sesión sobre metricool-composer-parity: 314 turno(s), 1 decisión(es), 8 pendiente(s) — ✗ El problem… | hook |
| [2026-12-04](2026-12-04-metricool-composer-parity-2.md) | metricool-composer-parity | puedes hacer una auditoría de código por si se puede refactorizar, mejorar procesos y sobretodo mej… | recover |
| [2026-12-03](2026-12-03-metricool-composer-parity.md) | metricool-composer-parity | puedes conectarte a mi servidor vps que he mapeado el puerto en localhost:2222 y subir el código al… | recover |
| [2026-12-03](2026-10-23-social-scheduler.md) | metricool-composer-parity | <agent-message from="a325c27dbb03c37f0"> [Subagent hand-back] The text below is the final report of… | hook |
| [2026-11-28](2026-11-28-metricool-composer-parity.md) | metricool-composer-parity | puedes continuar con lo que se ha quedado a media claude code? | recover |
| [2026-11-28](2026-11-28-social-scheduler-6.md) | social-scheduler | Eres el implementador de tres tareas ya integradas del plan `docs/roadmap/2026-11-11-audit-hardenin… | hook |
| [2026-11-28](2026-11-28-social-scheduler-5.md) | social-scheduler | Eres el implementador de dos tareas del plan `docs/roadmap/2026-11-11-audit-hardening/` (ledger can… | hook |
| [2026-11-28](2026-11-28-social-scheduler-4.md) | social-scheduler | Eres el implementador de T-98 «Modo oscuro (2/2): páginas y estudio» (plan `docs/roadmap/2026-11-11… | hook |
| [2026-11-28](2026-11-28-social-scheduler-3.md) | social-scheduler | Eres el implementador de T-98 «Modo oscuro (2/2): páginas y estudio» (plan `docs/roadmap/2026-11-11… | hook |
| [2026-11-28](2026-11-28-social-scheduler-2.md) | social-scheduler | Eres el implementador de la tarea T-98 «Modo oscuro (2/2): páginas y estudio» del plan `docs/roadma… | hook |
| [2026-11-28](2026-11-28-social-scheduler.md) | social-scheduler | Eres el implementador de T-97 «Modo oscuro (1/2): tokens de color y layout» (plan `docs/roadmap/202… | hook |
| [2026-11-27](2026-11-27-social-scheduler-8.md) | social-scheduler | Eres el implementador de la tarea T-97 «Modo oscuro (1/2): tokens de color y layout» del plan `docs… | hook |
| [2026-11-27](2026-11-27-social-scheduler-7.md) | social-scheduler | Eres el implementador de T-96 «Atajos globales, preferencias de notificación y onboarding» (plan `d… | hook |
| [2026-11-27](2026-11-27-social-scheduler-6.md) | social-scheduler | Eres el implementador de la tarea T-96 «Atajos globales, preferencias de notificación y onboarding»… | hook |
| [2026-11-27](2026-11-27-audit-hardening.md) | audit-hardening | Eres el implementador de T-95 «Estudio: más plantillas» (plan `docs/roadmap/2026-11-11-audit-harden… | hook |
| [2026-11-27](2026-11-27-social-scheduler-5.md) | social-scheduler | Eres el implementador de T-95 «Estudio: más plantillas» del plan `docs/roadmap/2026-11-11-audit-har… | hook |
| [2026-11-27](2026-11-27-social-scheduler-4.md) | social-scheduler | Eres el implementador de la tarea T-95 «Estudio: más plantillas (continuación de F-23)» del plan `d… | hook |
| [2026-11-27](2026-11-27-social-scheduler-3.md) | social-scheduler | Eres el implementador de la tarea T-94 «Estudio: animaciones por objeto» del plan `docs/roadmap/202… | hook |
| [2026-11-27](2026-11-27-social-scheduler-2.md) | social-scheduler | No modifiques ningún fichero del repositorio. Ejecuta solo 'php -d memory_limit=1G vendor/bin/pest… | hook |
| [2026-11-27](2026-11-27-social-scheduler.md) | social-scheduler | Solo lectura, no modifiques nada. Ejecuta 'php -v' y 'php -d memory_limit=1G vendor/bin/pest --comp… | hook |
| [2026-11-26](2026-10-21-social-scheduler.md) | social-scheduler | <system-reminder> This conversation is now continuing in the Claude desktop app (Code tab). The gui… | hook |
| [2026-11-18](2026-11-18-social-scheduler-2.md) | social-scheduler | continua | recover |
| [2026-11-18](2026-11-18-social-scheduler.md) | social-scheduler | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-audit-hardening-3.md) | audit-hardening | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-audit-hardening-2.md) | audit-hardening | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-audit-hardening.md) | audit-hardening | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-social-scheduler-5.md) | social-scheduler | Sesión sobre social-scheduler | hook |
| [2026-11-16](2026-11-16-social-scheduler-4.md) | social-scheduler | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-social-scheduler-3.md) | social-scheduler | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-social-scheduler-2.md) | social-scheduler | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-16](2026-11-16-social-scheduler.md) | social-scheduler | This is an app-generated request for a suggested next user message. The user did not write this mes… | hook |
| [2026-11-07](2026-10-31-social-scheduler.md) | social-scheduler | continua | hook |
| [2026-10-19](2026-10-19-sesion.md) | n/a | al ser una herramienta local, van a haber problemas con la api de las redes sociales? | hook |
