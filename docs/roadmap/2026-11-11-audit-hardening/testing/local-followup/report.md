# Verificación local y pendientes de puesta en servicio

Fecha 2026-11-28 · Base revisada `868cf93aedad05ce752acece2a6308c09f44925f`.

El alcance aprobado de `audit-hardening` quedó implementado con 108 de 108 tareas en el ledger. La PR #20 sigue abierta como borrador. F-21 Inbox IA, F-26 ASR y WhatsApp Flows, y F-27 X, Google Business Profile y Twitch quedaron aplazados por decisión de alcance. La exportación PPTX de F-26 sí está incluida. [Ledger](../../tasks.md) · [Decisiones de alcance](../../DECISIONES.md) · [PR #20](https://github.com/daycry/social-scheduler/pull/20).

## Resultados locales

| Prueba | Evidencia del 2026-11-28 |
|---|---|
| M-05 · Restauración | MySQL 8.4.3 aislado. `backup.sh` generó copias cifradas de datos y medios con HMAC y replicó cinco artefactos a un segundo directorio local. `restore.sh` restauró 95 tablas en una base vacía, recuperó un archivo con el mismo SHA-256 y rechazó una segunda restauración sobre la base ocupada. Laravel leyó el usuario, el registro de cuota y el archivo recuperados. `/up` y `/login` devolvieron 200. `/health?strict=1` devolvió `ok` con el token del ensayo y `/health` devolvió 404 sin el token. El latido del scheduler fue sintético. |
| M-06 · Preparación del despliegue | Cuatro scripts pasaron `bash -n`. El `--dry-run` de Hestia mostró CI y compilación antes de mantenimiento, copia previa al cambio, migraciones, reinicio de workers y comprobaciones de salida. La migración de cuota `2026_11_28_180000` pasó al crear el esquema, al revertirla y al volver a aplicarla. El caso E2E-23 consumió el trabajo en la conexión y cola `exports` y descargó el ZIP en los tres tamaños. |
| M-07 · Push | La prueba en dispositivo ya consta el 2026-11-20 con HTTPS/ngrok y VAPID de desarrollo. [Plan de pruebas](../../test-plan.md#m-07--push-en-dispositivos-f-07). |
| M-08 · Modo oscuro | E2E-35 pasó en Chromium a 1440×900, 375×812 y 360×740. Se revisaron 63 capturas de 21 rutas y estados, incluidos Planificación, Analítica, Conexiones, Inbox, Informes, Estudio, compositor y el diálogo de exportación. En ambos tamaños móviles un gesto de desplazamiento emulado dejó «Descargar» visible y alcanzable. La prueba de descarga de PNG pasó por separado en los tres tamaños. |
| M-09 · Protección de `main` | Se activó con `protect-main.sh --yes` tras la autorización del usuario. La API confirmó una PR obligatoria y actualizada, el check `tests` de GitHub Actions (app `15368`), la aplicación a administradores y el bloqueo de force push y borrado de la rama. La PR #20 apunta a `feature/creative-social-suite`. |
| M-11 · Exportación PPTX | El worker `studio-render` produjo un PPTX descargable con dos diapositivas. PowerPoint 16.0.20625 abrió la presentación en solo lectura y exportó ambas diapositivas. LibreOffice Impress 26.8.0.3 abrió el original y lo convirtió en un PDF de dos páginas. Los dos renderizados conservaron el orden, las dimensiones de página de 240×135 pt y los fondos rojo y verde de la muestra. |
| M-12 · Accesibilidad | Playwright comprobó la asociación del error de acceso y la apertura, ciclo y devolución del foco en el diálogo UTM en tres tamaños. En el editor verificó flechas, Inicio, Fin, selección y panel visible en los dos grupos de pestañas. Una reproducción con el perfil sintético mostró que abrir con Enter disparaba un `DELETE /profile` con contraseña vacía. El servidor rechazó el envío. La corrección local separa el disparador y el formulario de confirmación, que descarta las repeticiones de Enter. La regresión final pasó en los tres tamaños. |

Tres revisores independientes de Codex comprobaron aceptación, robustez y seguridad del ajuste de perfil. El primer intento detectó el envío por repetición de Enter y dos carencias de cobertura en la apertura por clic y el cuerpo de la solicitud. El segundo intento verificó ambas correcciones sin hallazgos pendientes. La corrección y su evidencia se incorporan a la PR #20.

## Pendientes de operación y aceptación

| Entorno | Prueba y resultado esperado |
|---|---|
| Pinterest · M-01 | Publicar una imagen y un vídeo en un tablero sandbox, verificar el perfil y el aviso de analítica indisponible. Con acceso estándar de producción, leer métricas de una cuenta y un pin autorizados con datos. |
| LinkedIn · M-02 | Confirmar la versión de API y los permisos del perfil o página objetivo. Verificar el primer comentario, su escape y la portada del vídeo en una publicación de prueba autorizada. |
| TikTok · M-03 | Reconectar una cuenta con datos usando los scopes de analítica aprobados y comprobar que vuelve una respuesta con métricas. |
| Meta · M-04 | Reconectar con los scopes aprobados. Leer comentarios y métricas de Ads. Probar publicaciones de varias fotos, stories y lugares con activos autorizados. |
| Canva, Mastodon y Telegram · M-10 | Verificar el retorno firmado de Canva con JWKS, la importación PDF y Autofill si el plan y los permisos los habilitan. Probar Canva Free y Pro si están disponibles. Completar los recorridos de Mastodon y Telegram en sus cuentas de prueba autorizadas. |
| VPS · M-05 | Tomar la copia del destino externo configurado y restaurar base y archivos en una instancia vacía. Arrancar con la `APP_KEY` recuperada por el canal previsto y comprobar que los datos protegidos se pueden leer. Medir el tiempo de restauración. |
| VPS · M-06 | Medir la ventana de mantenimiento y comprobar migraciones y recuperación. Validar docroot `public`, HTTPS, configuración de CSP/HSTS, binarios nativos, `/health` en modo estricto, cron con latido real y consumo de las colas, incluidas `studio-render` y la conexión y cola `exports`. Revisar la ejecución y legibilidad de la copia programada. [Guía de despliegue](../../../../modulos/despliegue.md). |
| VPS y dispositivo · M-07 | Repetir instalación de la PWA, permiso, recepción y revocación con HTTPS y las claves VAPID de producción. |
| GitHub · M-09 | Observar el bloqueo efectivo de una PR contra `main` con `CI / tests` en rojo. La configuración obligatoria ya se verificó por API. |
| Interfaz · M-08 | Completar el recorrido visual de las vistas y estados que quedan fuera de las 63 capturas, incluidos los dependientes de roles o datos. Confirmar en un móvil físico el toque en «Descargar» después de desplazar el diálogo. La primera emulación conjunta del gesto y la descarga quedó esperando el evento de descarga. |
| Accesibilidad · M-12 | Escuchar los anuncios reales de diálogos, consecuencias, errores y pestañas con un lector de pantalla de escritorio. Registrar navegador, lector y versiones, y ejecutar los cuatro pasos del plan. [Protocolo M-12](../../test-plan.md#m-12--accesibilidad-con-lector-de-pantalla-d-05-d-10-d-17). |

## Evidencia conservada en el equipo

Los archivos están en `C:\laragon\www\metricool-audit-5b\storage\logs` y en las carpetas desechables a las que apuntan los archivos `*-root.txt`.

- `post-close-local-e2e.log` y `post-close-local-e2e-root.txt` contienen el resultado de 24 pruebas, 63 capturas, tres exports PPTX y la carpeta `native-pptx` con los renderizados de escritorio.
- `post-close-local-mysql-http-verified.log` y `post-close-local-mysql-root.txt` contienen la salida del ensayo MySQL, el `health.json` y la respuesta HTTP.
- `post-close-local-shell.log` contiene la sintaxis y las simulaciones de despliegue y protección. `post-close-local-m08-m12.log` conserva las pruebas del ZIP y la reproducción inicial del envío de perfil por teclado.
- `post-close-local-browser-final.log` conserva 18 comprobaciones aprobadas y una omisión esperada del gesto táctil en escritorio. `post-close-local-pest-verified.log` conserva 79 pruebas aprobadas y 2.408 aserciones para perfil, copia, despliegue y exportación ZIP.
- `post-close-regression-red.log` y `post-close-regression-repeat-red.log` registran los fallos observados antes de corregir la apertura y la repetición de Enter. `post-close-regression-repeat-green.log` registra las tres comprobaciones aprobadas con la corrección final.
