# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Changed — up-to-date libraries

- Laravel 13.49, Vue 3.5.48, Vite 8.4.5, Playwright 1.66, the Studio Python runtime and the CI actions move to their latest compatible version. `composer audit` no longer needs exceptions.
- `laravel/passkeys` 0.3: new passkeys work on iOS without the user handle error, existing ones remain valid and the audit log keeps the cause of each rejection.
- Inertia 3 on the server and in the browser: axios is no longer part of the application, and server and network failures are handled in a single place.
- Tailwind 4, configured in the stylesheet itself. Checkboxes across the application share a single style with the accent color. The minimum browsers are now Safari 16.4, Chrome 111 and Firefox 128.
- The minimum is now PHP 8.4, required by Pest 5 and Symfony 8. TypeScript stays on 6 until `vue-tsc` supports 7.
- When deploying, run `setup-runtime.py --download-model` to update the Studio Python runtime.

### Changed — YouTube figures on their own

- The dashboard, «Todas las marcas», reports, CSV exports, weekly digest, campaigns, post recycling, hashtag suggestions, and brand-wide goals no longer add YouTube to other networks. Each channel has its own section, so web totals now match MCP and the API. No data is deleted.
- The YouTube page covers one channel, with a selector when the brand has several. Its report entries and top posts are also per channel.
- Figures calculated by the app from YouTube data carry a notice on the web, in reports, CSV files, and email. YouTube competitors can be sorted but have no positions.
- The analytics and post CSV files add a final `nota` column. The YouTube competitor CSV replaces `Posición` with `Nota`.
- Migration `2026_12_22_190000` clears the last reading of brand-wide goals so it is recalculated without YouTube.

### Changed — YouTube on the web only

- MCP, the API, and webhooks no longer read or change YouTube accounts, posts, comments, competitors, or statistics. Anything that includes it returns 403, and `web_only_networks` says what is missing. The web app is unchanged and scheduled posts still publish.
- Totals, comparisons, and reports requested through MCP or the API are computed without YouTube. The web report list labels those reports «Sin YouTube».
- The calendar subscription feed (.ics) keeps posts scheduled for YouTube but no longer shows the status YouTube returns.
- The AI paragraph in the weekly digest receives no YouTube figures. The email still shows them and says so.
- Pending webhook deliveries with YouTube events are cancelled without being sent.
- Migration `2026_12_22_180000`: `reports.audience`.

### Added — Studio bulk design creation

- A pasted table, a CSV file, or a table saved in the brand becomes one design per row and, optionally, one draft post per design with its account, text, and date. The wizard shows previews before creating anything and never publishes. Also available in the API and MCP (`batch_designs`).
- Optional settings: `STUDIO_BULK_MAX_ROWS`, `STUDIO_BULK_MAX_ACTIVE_RUNS`, and `RETENTION_STUDIO_BULK_RUNS_DAYS`.

### Added — Studio template gallery

- `/studio/templates` lists templates with search, categories, formats, and previews in the brand colors. The API adds `GET /api/v1/design-templates` and a `template` parameter when creating a design.
- A custom template can be turned back into a regular design from the web, the API, and MCP.

### Changed — Resources

- The composer, SmartLinks, Sites, brand image, Studio, and Canva share one resource picker. Searching with no folder selected covers the whole brand.
- The manager supports multiple selection, drag and drop, downloading, moving, renaming, importing from a URL, Google Drive, or GIF into the open folder, and adding a file to another brand.
- Files in use cannot be deleted, and the manager shows where they are used. Published posts no longer prevent deleting a file.
- Studio downloads expire after 30 days (`STUDIO_EXPORT_FILES_DAYS`; 0 = never). They can be generated again.

### Changed — Publishing, queues, and connectors

- `config/queue.php` holds a single queue map. `SOCIAL_REFRESH_QUEUE`, `SOCIAL_AUTOLISTS_QUEUE`, `GOALS_QUEUE`, `GOALS_MAIL_QUEUE`, `WEBHOOK_QUEUE`, `PUSH_QUEUE`, and `PUBLISH_COMMENT_QUEUE` are no longer read.
- Connectors share the HTTP client, OAuth, and file reading. LinkedIn videos upload in parts and resume where they stopped.
- New `reports:read` permission, granted to keys that already had `reports:write`.
- Webhook deliveries and metric snapshots have a configurable retention period.

### Changed — Deployment, backups, and CI

- An interrupted deployment or rollback no longer opens the site with mismatched code and dependencies. The script waits for running jobs and prevents two deployments at once.
- `backup.sh` and `restore.sh` require PHP CLI (`PHP_BIN`, `php8.5` by default). Restoring supports passwords with any character.
- CI runs PHP 8.5, also tests migrations on MySQL, and fails if more tests are skipped than expected. The nightly run reports failures.

### Changed — A lighter Studio

- A design in the trash can be deleted permanently from the web, the API, and MCP. Its Resources files and posts are left untouched.
- Saving, opening, and exporting a design run fewer database queries and use less memory. Browsers cache Studio files, and access is checked on every use.

### Changed — Shared interface

- Dialogs, inline forms, calendar cards, and requests use the same building blocks across the application.
- The interface font is served by the application instead of Google. Pages only publish the routes that the interface uses.

### Fixed — Duplicate or stalled posts

- Retrying no longer publishes twice: the application first looks for the published post and, if the network does not allow checking, leaves the decision to the user.
- Autolists and series report when they stop publishing, and keep the local time across daylight saving changes.
- The same reply to the same comment is not sent twice.

### Fixed — Studio brand identity and templates

- Applying the brand identity keeps text readable and preserves manual choices. Template text also fits when other fonts are used.
- Fields support accents, ñ, spaces, and tables, and malformed fields are reported.
- Thumbnails of transparent images no longer show a black background and are rebuilt when missing.

### Fixed — Interface

- Sites, SmartLinks, the composer, and the inbox keep what is typed while the server responds, and leaving with changes asks first.
- Server errors, network failures, and new versions are explained in the application's own notice.
- A pending search in the gallery no longer prevents opening a newly created design.

### Security — Accounts, guests, and limits

- Changing the password closes all other sessions. Changing the email address, creating an API key, or authorizing an MCP client requires confirming identity.
- Designs can only be shared with accounts that have a verified email address, and revoking access also covers the copies that person made.
- The web, the API, and MCP apply the same usage limits, and the maximum request size is small by default.
- `phpseclib` 4.0.5, `league/commonmark` 2.11.1, and `parse5` 8.1.1 fix known vulnerabilities.

### Fixed — Google AI images

- Google image generation requests JPEG, the only output format the Interactions API supports. Every request previously failed with "The provider rejected the request".

### Changed — Public resource identifiers

- **Breaking change.** Web routes, the API, MCP, webhook payloads, and Studio document references use UUID v7 strings for public resource identifiers. Integer identifiers are no longer accepted. Old email links and bookmarks that contain an integer identifier stop working.
- The remaining web and API routes that expect a UUID return 404 for malformed identifiers before checking authentication. This includes the route for marking a notification as read.

### Added — Studio masks and perspective

- Images, videos, and shapes support SVG path, star, polygon, and heart masks. Images, text, and rectangles support X and Y perspective through **Properties** and MCP.

### Fixed — Studio group positioning

- Child coordinates start at the top-left of their immediate group. A migration preserves the visual positions in saved designs and revisions.

### Changed — Studio system templates

- Studio has 40 system templates across 12 editorial families, with layouts composed for each format, editable fields, and staggered entrances in stories. `create_design` can start from a catalog key and use the brand kit.

### Added — Social formats in Studio

- The editor and `create_design` share 16 formats with canvas sizes and recommended safe-area margins. `tools/list` shows the supported `preset` keys and dimensions.

### Fixed — Object entrance directions

- A `slide_*` key names the movement direction in the editor, previews, and exports. With `slide_up`, the object enters from below and exits upwards. The editor labels show where each entrance starts.

### Added — Studio font weights

- The inspector supports weights from 100 to 900. The editor, previews, and exports choose brand font files by family and weight. Use `font_id` to pin a specific file.
- Studio documents use numeric `fontWeight` values. A migration converts saved `normal` and `bold` values to 400 and 700, respectively.

### Added — Studio audio and fonts from URLs

- `manage_studio_audio` and `manage_studio_font` support `import_url` to download and validate public files without passing the binary through MCP. Downloads reuse the protections of media imports.

### Added — Studio previews over MCP

- `preview_design` returns an image of a saved page, a ready image export, or an MP4/GIF frame, with a configurable size limit.

### Fixed — Studio MP4, GIF and template previews

- MP4 and GIF exports work on Linux: the worker rejected the cgroup v2 memory proof the supervisor emits (`cgroup-v2`), so every audiovisual phase ended with "audiovisual runtime unavailable".
- System template previews load again when the brand kit uses the brand's own fonts.

### Added — radial gradients and stacked shadows in Studio

- Fills and backgrounds accept a radial gradient (`{type: "radial", cx, cy, r, stops}`) and each element accepts up to 4 stacked shadows for neon glows, in the editor, the MCP and every export. The inspector lets you pick the gradient type and add or remove shadows.

### Fixed — Studio exports in production

- Deployment now swaps `node_modules` too: the Studio renderer kept the previous Playwright and every image export and thumbnail failed. The server log now records the renderer failure detail (`studio.render_failed`).

### Changed — Studio and planning integration (`2026-11-11-audit-hardening`)

- Studio follows Planning in navigation, includes Canva and marks the active view. Opening a design you own selects its brand (T-103).
- Manage colors, fonts, logos, watermark, voice and style guidance under the brand’s Identity tab. The composer and Studio use the brand’s guidance and share a daily AI allowance for text and images (T-104).
- Studio and Planning use the same accent, controls and empty states. Closing a dropdown with Escape returns focus to its trigger (T-102, T-107).

### Changed — dark mode across pages and Studio (audit-hardening, T-98)

- The selected theme now reaches the social pages, analytics charts and Studio controls. Designs retain their colors on the canvas, in previews and in exports.

### Added — light, dark, and system themes (audit-hardening, T-97)

- Choose a theme under Profile → Appearance. Your account remembers the choice, and navigation, dialogs, notices, and shared form controls use the selected palette.

### Added — keyboard shortcuts, notification preferences, and onboarding (audit-hardening, T-96)

- Navigate from the keyboard, choose where each notification reaches you, and start, skip, or replay the getting-started guide.

### Added — Studio template catalog (audit-hardening, T-95)

- The Studio adds 50 editable templates across five formats, including carousels and 25 designs with entrance and exit animations. Search by name or category, filter by format, and start a design using your brand colors and font.

### Added — animations per object in the Studio (audit-hardening, T-94)

- In the Studio timeline, select a clip and give it an entrance and/or exit animation: fade, slide from or towards any side, or zoom, with a duration (0.1–10 s), a delay and an easing curve (linear, accelerate, decelerate, smooth). The animation shows in the timeline clip, in the preview when you move the playhead, in the MP4/GIF video and in the image exported at the chosen instant, so the exported frame matches the preview. The entrance and exit must fit within the object's visible time; shortening a clip drops the phases that no longer fit. Designs without animations render exactly as before.

### Added — content plan in natural language (audit-hardening, T-93)

- The new Content plan page (Planning → Content plan) turns a plain-language brief such as "next week, 3 posts about the launch of X, in the morning" into a batch of text posts with dates, written by the AI assistant. Nothing is created while you review: each proposed post shows its date, accounts and text, and you can edit it, untick it or change its accounts before confirming. A text that does not fit a network's limit is flagged for you to edit, never cut. When you confirm, the server checks everything again and creates only what you chose, as drafts with their date or scheduled, all or nothing; double-clicking "Confirm" never creates the batch twice. Only accounts of the current brand that publish text without images (Bluesky, Mastodon, Threads, LinkedIn, Facebook, Telegram) are used; the others are listed with the reason. It uses the same daily AI allowance as the rest of the assistant and shows a clear message when the AI is not configured.

### Added — smart recycling of best posts (audit-hardening, T-92)

- New Planning → Recycle posts page suggests, for each brand, your published posts that performed best so you can publish them again. Posts are ranked by engagement (interactions over views, the same measure as the dashboard, so networks can be compared) and only appear when their account is still connected, they were published at least 14 days ago and they have at least 100 views. The same content is never suggested again within 60 days of its last publication or recycling, including recycled copies that are still drafts or scheduled. "Recycle" creates a draft with the same text, files and accounts for you to review (nothing is published automatically); "Dismiss" hides a suggestion until that interval has passed. The page shows the numbers behind each suggestion and why other posts were left out.

### Added — automatic watermark and batch export (audit-hardening, T-91)

- Set a watermark for each brand in Brand identity: choose one of the brand's logos, its position (corners or centre), opacity, size and margin, and switch it on or off. Image exports generated by the server (PNG, JPG and WebP, through the API or the new batch export) get the logo overlaid automatically, and any export can opt out. The new "Export in batch" action in the editor turns one design into one image per format you pick (square, 4:5, story, landscape…) in a single step; every file is saved to the brand library at the right size, with the watermark if it is on, and repeating the batch never duplicates files. The Export dialog tells you whether the image carries the watermark and lets you switch it off for that export.

### Added — marketing dates and .ics calendar feed (audit-hardening, T-90)

- The calendar now shows a starter set of marketing dates (New Year, Valentine's Day, Women's Day, Father's and Mother's Day in Spain, World Book Day, Halloween, Black Friday, Cyber Monday, Christmas…), clearly set apart from your posts in the week, month and list views; you can hide them from the calendar panel and the choice is remembered for your account. The same panel creates a secret subscription link (.ics) so you can see your scheduled and published posts, and the marketing dates if they are visible, in Google Calendar, Outlook or Apple Calendar. The link is shown only once, only ever contains your own posts (a short summary: brand, networks, status and the start of the text), can be regenerated (the previous one stops working) or revoked at any time, is revoked automatically when you change or reset your password, and is never indexed or cached. The final list of dates is still to be confirmed.

### Added — own link shortener with click counts (audit-hardening, T-89)

- Shorten any web address into a link of your own (`/s/CODE`) from SmartLinks → Short links, or tick "Shorten the link and count its clicks" in the composer's UTM builder. Each link shows its clicks today, in the last 7 days, in total and day by day (UTC days). You can turn a link off (visitors see a clear "this link is off" page and nothing is counted) and back on, or delete it. Only the number of clicks per day is stored: no IP, browser or any personal data; HEAD requests and browser prefetches (which announce themselves) do not count. Only http and https destinations are accepted; up to 500 links per account.

### Added — autolists from RSS (audit-hardening, T-88)

- An autolist can now take an RSS or Atom feed as its source (set it when creating the list or with "Save feed" on it). Each time the list is generated, the newest entries of the feed join the queue as posts made of the title and the link, without duplicates, even if you delete them from the queue or the feed is edited; the first time only the 3 most recent entries are queued. The text is shortened by words to fit each network's limit (the link is never cut). A private, huge or slow feed is rejected, and the last check and any error show on the list.

### Added — Mastodon and Telegram (audit-hardening, T-87)

- Connect a Mastodon account (your instance address plus a personal access token) and a Telegram channel (a bot token from BotFather plus the channel, with the bot as an administrator that can post) from Connections, with the same credentials form as Bluesky. Publish text and images to Mastodon (alt text, visibility per post, and your instance's own limits for characters, images and file size, refreshed daily) and text or a single photo with a caption to Telegram, with the right limit for each; they show up in the composer with their own counters. Tokens are stored encrypted and never logged. Real-account acceptance remains pending.

### Added — weekly digest and notice preferences (audit-hardening, T-86)

- Get a weekly digest every Monday morning (in your main brand's timezone) with last week's followers, views, reach, interactions, published posts and best post for each brand compared with the week before, as an in-app notice (also by push if enabled) and by email if you enabled email notices, with a one-click unsubscribe link. Brands without data show «no data». It is off by default; an optional AI-written paragraph (only if the assistant is configured) sends just your brand names and aggregate figures. New notice preferences under Browser notifications let you turn the digest and the manual-publishing reminder (on by default) on or off; the "it's time" notice is always sent.

### Added — global search and command palette (audit-hardening, T-85)

- Press Ctrl+K (Cmd+K on macOS) or the Search button in the header to open a keyboard-friendly palette that finds app pages and actions instantly and, from two letters, your posts, brands, library files, Studio designs, campaigns, post templates, sites and smart links, with brand, date in the brand's timezone and status. It only returns what you can already see elsewhere in the app (as a brand approver, that means the posts waiting for your approval and the designs of that brand), at most 5 results per type and 20 in total.

### Added — full data export (audit-hardening, T-84)

- Download a ZIP with all your own data from Profile → Export my data: brands, posts with targets and texts, campaigns, reports and their PDFs, the media library files, Studio designs and exports, sites, smart links, templates and goals, as readable JSON plus a manifest with SHA-256 hashes. Choose whether to include the media files (a data-only ZIP is much smaller; up to 20 GB, with ZIP64). It is built in the background, you get an in-app notice (and an email if the export fails and you enabled email notices), and the download link is signed, expires in 10 minutes and only works for your own session. Credentials, other people's data and third-party inbox comments are never included; the ZIP is deleted after 72 hours.

### Added — bulk post import from CSV (audit-hardening, T-83)

- Import many posts into a brand from a CSV: review every row with its errors first (nothing is created), then confirm to create only the valid ones with the same validation as the composer. Download a sample CSV from the page; limits are 200 rows and 1 MB. A confirmation can only be used once, so a double click never duplicates posts.

### Added — adapt text to each network with AI (audit-hardening, T-82)

- Adapt the common text to every selected network in a single AI request and review one version per network before applying it; versions that exceed a network's text or hashtag rules are rejected, not truncated. Generate editable image alt text from the composer. Both buttons stay disabled, with the reason, when the AI assistant is not configured.

### Added — browser notifications (audit-hardening, T-81)

- Install the app from supported browsers and opt into generic push notices per device. Encrypted subscriptions can be revoked; delivery supports VAPID with bounded retries and expires invalid devices. Real HTTPS/device acceptance remains pending.
- Fixed: real push and webhook deliveries never left the server (the HTTP client was switched to a handler that rejects the pinned IP). Responses are now discarded without being read.

### Added — signed outbound webhooks (audit-hardening, T-80)

- Manage brand-owned HTTPS receivers for publication and inbox events. Deliver timestamped HMAC signatures with bounded retries, safe URL checks, durable queue recovery and visible delivery status; signing secrets remain encrypted and private.

### Added — goals and alerts (audit-hardening, T-79)

- Create, edit and pause goals for owned brands or accounts. Daily local evaluations notify milestones, threshold drops and known credential deadlines once per rule or period; missing metrics stay unknown, with optional email subject to user preferences.

### Added — administrator system status (audit-hardening, T-78)

- Verified server-configured operators can inspect application health, dated worker probes, aggregate token expiries and quota observations. Unknown or failed observations remain explicit; credentials and social API calls are excluded from the report.

### Added — duplicate posts (audit-hardening, T-77)

- Duplicate saved or published posts into independent drafts in the same or another owned brand. Keep compatible content and media, explain omitted targets, and reset publication history and account-bound and per-publication choices.

### Added — best-time scheduling (audit-hardening, T-76)

- Use brand metrics to fill a future publishing time in the composer or open an unsaved composer from the calendar. Insufficient history is explained without replacing the current date.

### Added — activity history (audit-hardening, T-75)

- The account menu opens a paginated activity history with brand, user, action and date filters. It shows personal activity and activity attributed to owned brands, with the configured retention period.

### Fixed — inbox filters (`audit-hardening`, T-68)

- The «Only hidden» checkbox reflects the active filter when opening or reloading an inbox URL. Unchecking it shows all comments again.

### Changed — media and Studio AI permissions (`audit-hardening`, T-108)

- REST and MCP use `media:read` and `media:write` for library files and `designs:ai` for Studio AI. The upgrade migrates permissions on existing keys and pending OAuth authorizations.

### Fixed — report previews and calendar search (`audit-hardening`, T-65)

- Switching brands cancels a pending report preview so the previous report cannot reappear. The calendar search field has an accessible name.

### Changed — Brand approvers and Studio designs (audit-hardening, T-105)

- Invited brand approvers can review designs for that brand and decide in the shared Approvals inbox. The HTTP and MCP invitation field now uses `approver`. Update clients that send the previous role value.

### Fixed — Studio uploads and editor context (`audit-hardening`, T-63)

- Studio queues files selected during a canvas operation and keeps each recoverable audio upload available for retry. When the design or brand changes, the previous editor stops accepting changes and no longer sends saves. Presentation and chart dialogs use the shared controls.

### Added — application key rotation (`audit-hardening`, T-70)

- Operators can dry-run `app:reencrypt` and migrate stored social, Canva and two-factor secrets after changing the application key.

### Fixed — Studio editor layout and autosave (`audit-hardening`, T-62)

- The Studio editor uses the full available width. Leaving the editor cancels pending autosaves.

### Fixed — Studio timeline and dataset routes (`audit-hardening`, T-61)

- The Studio reuses its compiled timeline. Dataset actions work when the application is installed in a subdirectory.

### Added — shared media in Studio and the composer (`audit-hardening`, T-106)

- Upload a file once and use it in the composer and in the brand’s Studio resources. Open an image in Studio in a new tab to keep the current draft open.

### Added — Studio and publication links (`audit-hardening`, T-101)

- Re-export a linked Studio design to update its editable post while retaining independent attachments. Imported Canva images and videos appear in the brand’s Studio resources and reuse an existing resource when their content matches.

### Fixed — form and tab accessibility (`audit-hardening`, T-60)

- Validation errors are associated with their field or group. Calendar, MCP, Studio and composer tabs support arrow keys, Home and End.

### Fixed — paginated lists (`audit-hardening`, T-59)

- Trash, publication templates, notifications, reports and designs show their totals and let users browse the full list.

### Fixed — application notices (`audit-hardening`, T-58)

- The application uses a shared banner for confirmations and errors, including design creation and API key management.

### Changed — accessible confirmations (`audit-hardening`, T-57)

- Destructive actions and the first-comment duplicate warning use a shared dialog. Buttons name the action, focus starts on Cancel, and Escape cancels the action.

### Changed — status refresh and composer AI (`audit-hardening`, T-55)

- Reports and Canva pause updates while the tab is hidden and offer a manual restart at the limit. Composer AI tools share their status and quota.

### Fixed — dialog focus (`audit-hardening`, T-56)

- Dialogs in Studio, profile, composer and calendar use the same focus handling and Escape behavior. Closing a dialog returns focus to its opening control when that control is still available.

### Changed — brand time zones and labels (`audit-hardening`, T-54)

- The interface displays dates and times in the brand's time zone. Saved post templates and the file library have distinct labels.

### Changed — Studio editor loading (`audit-hardening`, T-52)

- The Studio editor loads dialogs on first use and loads its PDF library when generating a PDF. Loading failures show a readable message and keep the editor available.

### Changed — queue workers (`audit-hardening`, T-49)

- Start a `studio-render` worker before upgrading for Studio AI, image processing and static exports. Redis now reserves jobs for at least 180 seconds before redelivery.

### Changed — analytics (`audit-hardening`, T-47)

- The dashboard, exports, reports and MCP identify invalid dates and ranges consistently. Brand dashboards reuse daily snapshots and refresh them after collection for that brand.

### Fixed — resumable uploads (`audit-hardening`, T-37)

- TikTok and YouTube defer the next chunk once the current upload pass runs out of time, including when the configured minimum margin is zero.

### Changed — Instagram publishing (`audit-hardening`, T-36)

- An Instagram container that ends in error or expires now fails the post with a code that states the cause (`contenedor_error`, `contenedor_caducado`) instead of the generic `rechazada`, the same as Threads.

### Changed — API v1 and MCP, breaking changes (`audit-hardening`, T-28/T-29)

- `POST /api/v1/posts` becomes `POST /api/v1/brands/{brand}/posts` and `POST /api/v1/series` becomes `POST /api/v1/brands/{brand}/series`: the brand is always in the path.
- Pagination of posts, media, comments and designs (API and MCP) is cursor-based (`limit`, `cursor`, `has_more`, `next_cursor`); `page`, `before_id` and `total` are gone.
- A state that does not allow the operation (e.g. deleting an already published post) answers 409; 422 is only for input errors.
- Per-route rate limits now have their own counter and are configured in `config/rate_limits.php`.
- A SmartLink `PUT` without `published` no longer publishes it.
- A single OpenAPI file (`docs/api/openapi.yaml`) describes the whole API.

### Added — publishing options and Studio (`audit-hardening`, T-34/T-35)

- **T-34 — Publishing options: LinkedIn cover, Instagram places, Facebook `place`, `user_tags` editor.** The composer lets you pick a place for Instagram and Facebook (searching for it or pasting its id), tag users on an Instagram image by clicking on it, and set a cover on LinkedIn videos.
- **T-35 — Studio: PPTX, per-design thumbnails and caption translation.** Studio exports a design to PowerPoint (one slide per page), shows a thumbnail of each design in the list and translates captions with the AI assistant when it is enabled.

### Added — `creative-social-suite` initiative (2026-11-03)

- **T-01 — Inventario y evidencia de referencia** El inventario de funciones de referencia queda actualizado con el estado real de la aplicación: para cada función, si está cubierta, parcial o fuera, la tarea que la cubre y su prueba.
- **T-02 — Contratos y arquitectura UI/API/MCP** Define los contratos versionados del documento y API con propiedad, revisiones y estados de exportación compartidos.
- **T-03 — Auditoría y corrección de métricas** Las métricas de redes sin lector de analítica (LinkedIn y Pinterest) se muestran como no disponibles en lugar de «sin datos» permanente, y un contrato por red garantiza que lo desconocido es nulo, nunca cero.
- **T-04 — Diseños, recursos, kits, carpetas y revisiones** Añade diseños, carpetas, kits, recursos y revisiones por marca con validación tipada y conflicto optimista.
- **T-05 — Motor de edición y documento propio** Añade el motor gráfico, grupos, capas, historial, páginas y catorce plantillas originales con serialización propia.
- **T-06 — Experiencia del estudio y navegación** Incorpora catálogo y editor responsive por marca con guardado automático, recuperación de conflictos y herramientas accesibles.
- **T-07 — Exportación real y uso en publicaciones** Exporta PNG, JPEG, WebP, SVG y PDF reales y reutiliza imágenes validadas en borradores de su marca.
- **T-08 — API pública y herramientas MCP del estudio y analítica** Expone API v1 y nueve herramientas MCP del estudio con permisos, gestión de carpetas, render servidor e historiales paginados.
- **T-09 — Plantillas y automatización de kits por marca** Añade plantillas propias con campos literales, aplicación trazable del kit, redimensionado proporcional y variantes independientes por web, API y MCP.
- **T-10 — Tipografías, archivos, búsqueda y edición avanzada de imágenes** Permite subir tipografías propias por marca y usarlas en textos y kits, y editar imágenes con recorte, máscara, filtros y quitar fondo con un modelo local, con el resultado conservado al exportar.
- **T-11 — Vídeo, audio, timeline y render MP4/GIF** Añade timeline audiovisual, mezcla, subtítulos manuales y exportaciones MP4/GIF con revisiones, trabajos reanudables y uso en borradores de su marca.
- **T-12 — Presentaciones, documentos, pizarras y gráficos** Añade tablas editables, conectores que siguen a las formas y el formato Pizarra al Estudio, con documentos A4, gráficos y presentaciones que se guardan, reabren y exportan a PNG, SVG y PDF.
- **T-13 — Colaboración, comentarios, roles y enlaces** Permite compartir un diseño por email como lector, comentarista o editor, o con un enlace revocable, con comentarios en hilo, historial de versiones y aviso de conflicto con opción de guardar como copia.
- **T-14 — IA creativa y automatizaciones** Nueva pestaña «IA» en el estudio: genera imágenes desde una descripción, rellena una zona, amplía el lienzo y crea variaciones con OpenAI o Google (si el servidor tiene su clave), con estados en cola, en curso, listo y error; los resultados quedan en los recursos de la marca. Con Claude propone titulares y copies, rellena una plantilla desde una lista y sugiere texto alternativo.
- **T-15 — Publicación de sitios y contenido interactivo** Nuevos «Sitios»: cada marca puede construir una web de varias páginas con menú, texto, imágenes, galería, video de YouTube, diseños del estudio, formulario de contacto, preguntas frecuentes y encuestas, con el tema de su kit de marca. Se previsualiza en móvil, tablet y escritorio, se publica en /s/{enlace} sin tocar lo publicado al editar, y se protege con contraseña o enlaces con token revocables.
- **T-16 — Integración externa oficial de Canva** Nueva integración con Canva por marca: conectas tu cuenta de Canva, ves qué permite tu plan, listas y buscas tus diseños, creas uno con el tamaño de un formato social, lo abres en Canva y, al volver, la app te lleva a ese diseño; puedes exportarlo (PNG, JPG, MP4 o PDF) a la biblioteca, que lo guarda con «Origen: Canva» y un enlace al diseño, y enviar recursos de la biblioteca a Canva. No compra ni publica nada.
- **T-17 — Media/metadatos por destino y preview por red** Cada red de una publicación puede llevar su propia media, en su orden y con su texto alternativo y portada, desde el compositor, la API y el MCP, con una previsualización por red de lo que se publicará.
- **T-18 — Opciones avanzadas y redes adicionales** Se pueden conectar y publicar en LinkedIn (perfil y páginas) y Pinterest (pines en un tablero), con visibilidad de LinkedIn, tablero, título y enlace de Pinterest, ubicación y etiquetas de usuario en Instagram y primer comentario en LinkedIn, desde la web, la API y el MCP.
- **T-19 — Aprobaciones, publicación manual, recurrencia y lotes** Las publicaciones pueden pedir aprobación (aprobar o rechazar con comentario, por el propietario o por aprobadores invitados), tener destinos de publicación manual con aviso y marcado, repetirse en series diaria, semanal o mensual, gestionarse en lote con resultado por elemento y reintentarse sin duplicar, desde la web, la API y el MCP.
- **T-20 — Inbox, competidores y SmartLinks ampliados** El inbox lee y responde comentarios de Threads, Bluesky y YouTube además de Instagram y Facebook, con filtros, etiquetas, asignación, cierre, lotes y respuestas guardadas; los competidores se comparan por rango con ranking, publicaciones destacadas y CSV; y los SmartLinks admiten imagen, video de YouTube, separador, iconos sociales, formulario de email, posts recientes, visibilidad programada y clics por bloque.
- **T-21 — Ads e informes coherentes con la marca** Ads usa siempre la cuenta, la caché y los filtros de la marca elegida; los informes tienen un constructor con bloques ordenables (KPIs por red, evolución, publicaciones destacadas, competidores, Ads y notas), plantillas por marca, vista previa, PDF descargable y envío programado semanal o mensual por email.
- **T-22 — Full QA and independent review** Pest, frontend tests and E2E on desktop and two mobile sizes with accessibility checks, plus a global independent audit of code and documentation with its findings fixed (report unsubscribe, series failures, approvals N+1, collaborator permission).
- **T-23 — Documentation, deployment and git delivery** Docs match the code: new studio, AI, Canva, per-network media, workflow and sites modules; MCP with 57 tools and 15 abilities; OpenAPI for all of `/api/v1`; deployment with six queues and the new variables.

### Added — `metricool-parity-3` initiative (2026-10-26)

- **T-01 — Migración, modelo y factoría de `InboxCommentNote`** Los comentarios del inbox admiten notas internas que se conservan al resincronizar.
- **T-02 — `InboxNoteService`, request, controlador y rutas de notas** Se pueden añadir y borrar notas internas en los comentarios del inbox (hasta 2.000 caracteres).
- **T-03 — UI del inbox: hilo de notas, alta, borrado, insignia «con nota» y filtro** El inbox muestra un hilo de notas internas bajo cada comentario, con insignia «con nota» y filtro «Solo con nota».
- **T-04 — MCP: notas en `list_comments` y herramienta `add_comment_note`** Los asistentes MCP ven las notas internas en list_comments y pueden añadir una con add_comment_note.
- **T-05 — Pest de integración CA-17: la nota sobrevive al resync del inbox** La nota interna de un comentario del inbox no se pierde ni se duplica al resincronizar.
- **T-06 — E2E del inbox con notas y axe** Cobertura E2E del flujo de notas del inbox (alta, insignia, filtro y borrado) con accesibilidad y móvil.
- **T-07 — Documentación y revisión de robustez de C-04d** Documentadas las notas internas del inbox para usuarios y para asistentes MCP.
- **T-08 — Migración, modelo y factoría de `CalendarView`** Base de datos de las vistas guardadas del calendario: nombre, filtros y vista por defecto.
- **T-09 — `CalendarViewService`, request, controlador y rutas CRUD** Se pueden guardar, renombrar, borrar y fijar por defecto vistas del calendario con marca, red, estado y vista.
- **T-10 — UI del calendario: selector de vistas, guardar, renombrar, borrar y vista por defecto** El calendario tiene un menú «Vistas»: guarda los filtros actuales, aplica una vista, la renombra, la borra o la fija por defecto.
- **T-11 — MCP: `list_calendar_views` y parámetro `view` en `get_calendar`** Los asistentes MCP pueden listar las vistas guardadas del calendario y pedir get_calendar con view=<id>.
- **T-12 — Pest de integración CA-11 (vistas guardadas)** Cobertura de extremo a extremo de las vistas guardadas del calendario en web y MCP.
- **T-13 — E2E de vistas guardadas con axe** Cobertura E2E del flujo de vistas guardadas del calendario (guardar, aplicar, renombrar, borrar y por defecto) con accesibilidad y móvil.
- **T-14 — Documentación y revisión de robustez de C-03a** Documentadas las vistas guardadas del calendario para usuarios y para asistentes MCP.
- **T-15 — Contrato segregado: `OAuthConnector`, `CredentialConnector` y `credential_secret`** Preparado el contrato de conexión para redes con contraseña de aplicación: el secreto se guarda cifrado y nunca se muestra.
- **T-16 — Catálogo de redes en `Network` y `shell.networks`** Las redes tienen un catálogo único (nombre, color, proveedor y forma de conexión) que alimenta rutas, IA, MCP y la interfaz.
- **T-17 — Listas del frontend leen el catálogo y el icono de Bluesky** Calendario, panel, portada y pestañas de red leen las redes del catálogo y ya hay icono de Bluesky.
- **T-18 — Test de superficies de red y conteo de reglas de media** Una red nueva ya no puede salir a medias: un test de integridad exige tipos, métricas, zona, icono, color y etiqueta.
- **T-19 — `BlueskyClient` y `BlueskySession` (sesión, refresco y bloqueo)** Las cuentas de Bluesky mantienen la sesión viva: se renueva sola y, si caduca, se recrea con la app password guardada cifrada.
- **T-20 — Ruta, controlador y formulario de credenciales en Conexiones** En Conexiones se puede conectar Bluesky con el handle y una app password, con errores claros y sin guardar la contraseña a la vista.
- **T-21 — Tipos, reglas de media y conteo de grafemas de Bluesky** Bluesky admite publicaciones de hasta 300 caracteres (grafemas, con 4 imágenes) y vídeos MP4; un vídeo por encima del tope se rechaza al guardar.
- **T-22 — Recompresión de imágenes (> tope) con GD** Las imágenes de más de 2 MB se recomprimen en una copia para Bluesky (la original no se toca) y, si no se pueden reducir, se avisa al guardar.
- **T-23 — `BlueskyPublisher`: texto, `Facets` e imágenes** Se puede publicar en Bluesky texto con enlaces, hashtags y menciones, y hasta 4 imágenes (las grandes se recomprimen).
- **T-24 — Vídeo de Bluesky: `uploadVideo`, `getJobStatus` y límites** Bluesky publica vídeos: comprueba el email verificado y el cupo diario, sube el MP4 y espera a que Bluesky lo procese.
- **T-25 — Idempotencia por `rkey` TID, `findPublished` y errores traducidos** Un reintento tras un corte de red ya no duplica la publicación en Bluesky: se comprueba si el registro existe antes de volver a crearlo.
- **T-26 — `BlueskyInsights` y métricas (`POST_COUNT`)** Las cuentas de Bluesky muestran seguidores y publicaciones, y cada post sus me gusta, comentarios y compartidos; las visualizaciones figuran como no disponibles.
- **T-27 — Pest de integración de Bluesky (CA-01..CA-06) y regresión de las otras redes** Pruebas de extremo a extremo de Bluesky (conexión, texto, imágenes, vídeo, reintentos y métricas) sin romper Meta, Google ni TikTok.
- **T-28 — E2E de Bluesky: conexión y superficies con axe** Comprobado en el navegador que Bluesky se puede conectar, y que aparece en calendario, panel y compositor de forma accesible y sin desbordes.
- **T-29 — Documentación y revisión de robustez de Bluesky** Documentado cómo funciona Bluesky: conexión y sesión, tipos y límites (300 grafemas, 2 MB, 50 MB), idempotencia y métricas.
- **T-31 — `AggregateAnalytics`: suma por métrica con `null`, tabla por marca y por red** «Todas las marcas» suma la analítica de las marcas del usuario por métrica, con «no disponible» si ninguna tiene dato.
- **T-32 — Página «Todas las marcas» y selector en el dashboard** Nueva página «Todas las marcas» con totales, gráfica por red y tabla por marca, accesible desde el resumen cuando hay más de una marca.
- **T-33 — MCP: `get_stats` sin marca** La herramienta MCP get_stats, sin indicar marca, devuelve los totales de todas tus marcas con una fila por marca, igual que la web.
- **T-34 — Pest de integración CA-12** Cubierta de extremo a extremo la analítica «Todas las marcas»: misma suma en la web y en el MCP.
- **T-35 — E2E de «Todas las marcas» con axe** Probada en el navegador la página «Todas las marcas» (totales, tabla, gráfica, periodo y accesibilidad) en escritorio y móvil.
- **T-36 — Documentación y revisión de robustez de C-03b** Documentada la analítica «Todas las marcas» (web y MCP): días UTC, acumulado, «no disponible» y caché.
- **T-37 — Extraer `CsvWriter` de `ReportService::csv()` sin cambiar su salida** Sin cambios visibles: el CSV de los informes sale igual, ahora con un escritor compartido que neutraliza fórmulas (=, +, -, @).
- **T-38 — CSV de la analítica (marca y todas)** Se puede descargar en CSV la analítica de una marca o de todas (UTF-8 con BOM, separador «;», sin dato = celda vacía).
- **T-39 — CSV de publicaciones desde la vista Lista (filtros, vista guardada, métricas y tope)** La vista Lista tiene «Exportar CSV»: descarga las publicaciones del filtro (o de la vista guardada) con las métricas del último dato y avisa si pasan de 5.000 filas.
- **T-40 — Pest de integración CA-13** Cubierto de extremo a extremo que el CSV de la lista tiene las mismas publicaciones que se ven con el filtro y que los textos con = salen neutralizados.
- **T-41 — E2E de la descarga de CSV** Probada en el navegador la descarga del CSV de la lista: BOM, separador «;», solo las publicaciones del filtro y fórmulas neutralizadas.
- **T-42 — Documentación y revisión de robustez de C-03c** Documentada la exportación a CSV (columnas, tope de 5.000 filas, fórmulas neutralizadas y Excel) en los módulos y la guía de usuario.
- **T-43 — `HashtagStats`: extracción, cruce con *snapshots*, ranking y caché** Nuevo servicio que sugiere hashtags a partir de tu propio historial: solo los usados al menos 2 veces, ordenados por cuánto mejoran las interacciones sobre tu media, sin usar IA.
- **T-44 — Endpoint y chips de hashtags en el compositor** El compositor tiene un botón «Hashtags» con tus mejores etiquetas históricas: un clic las inserta en el cursor y avisa si superas el máximo de la red.
- **T-45 — MCP: `suggest_hashtags`** Nueva herramienta MCP suggest_hashtags: devuelve los hashtags de tu histórico con más rendimiento para una marca (y red opcional), sin usar IA.
- **T-46 — Pest de integración CA-14** Cubierto con pruebas de integración que las sugerencias de hashtags salen igual en la web, el compositor y el MCP, ordenadas por rendimiento.
- **T-47 — E2E de hashtags con axe** Al insertar un hashtag sugerido se coloca con un espacio a cada lado, y el menú de hashtags se ve completo en el móvil.
- **T-48 — Documentación y revisión de robustez de C-04a** Documentadas las sugerencias de hashtags: salen de tu propio historial (mínimo 2 usos, máximo por red), sin IA, en el compositor y por MCP.
- **T-49 — `AiAssistant::proposeSchedule()`: prompt, salida JSON, redacción y validación** El asistente de IA puede traducir una frase como «el viernes a las 18 en Instagram y Bluesky» a una fecha y unas redes, que tú confirmas antes de aplicarlas.
- **T-50 — Endpoint y UI de «Escribe cuándo» en `ScheduleSection`** En el compositor, «Escribe cuándo» entiende frases como «el viernes a las 18 en Instagram y Bluesky», muestra la propuesta y solo la aplica cuando pulsas Aplicar.
- **T-51 — Pest con respuestas simuladas (CA-16): tabla de frases y zonas** Probado con 11 frases y 3 zonas horarias (Madrid, México y Tokio) que la fecha propuesta se interpreta en la zona de la marca y no en UTC.
- **T-52 — E2E de programar en lenguaje natural con axe** Comprobado de extremo a extremo, en escritorio y móvil, que «Escribe cuándo» muestra la propuesta y no cambia nada hasta que pulsas Aplicar.
- **T-53 — Documentación y revisión de robustez de C-04c** Documentado «Escribe cuándo»: qué se envía a Anthropic, que solo propone una fecha, el límite diario compartido y la defensa frente a instrucciones escondidas en la frase.
- **T-54 — Verificar los ⚠️ de la Threads API y fijar los límites** Verificados con la documentación oficial de Meta los límites de Threads: 500 caracteres (emojis por bytes), carrusel de 2 a 20, 250 publicaciones al día y las métricas disponibles.
- **T-55 — `ThreadsConnector`, `ThreadsClient` y `GraphErrors`** Se puede conectar una cuenta de Threads por OAuth: el token dura 60 días y se renueva solo antes de caducar. Si falta THREADS_APP_ID o THREADS_ENABLED=false, la red no aparece.
- **T-56 — Tipos, reglas de media y conteo de Threads** Threads tiene sus cuatro tipos (texto, imagen, vídeo y carrusel) con sus límites: 500 caracteres contando los emojis por bytes, imagen de 8 MB, vídeo de 5 minutos y carrusel de 2 a 20.
- **T-57 — `ThreadsPublisher`: contenedores, carrusel, sondeo y publicación** Las publicaciones de Threads (texto, imagen, vídeo y carrusel de hasta 20) se crean, se esperan hasta que Threads las procesa y se publican; si falla, el motivo sale en español.
- **T-58 — Idempotencia y cuota de publicación de Threads** Threads respeta su límite de 250 publicaciones al día (la publicación espera en vez de fallar) y un reintento tras un corte de red no duplica el post.
- **T-59 — `ThreadsInsights`: post, cuenta y rango** Las estadísticas de Threads llegan al panel: visitas al perfil, me gusta, respuestas, compartidos, clics en enlaces y seguidores, y por publicación vistas e interacciones.
- **T-60 — Superficies de Threads: icono, pestañas, MCP, IA e informe** Threads aparece en el compositor, el calendario, el panel, los informes y el asistente MCP con su icono; si se apaga o no está configurada, desaparece de todos esos sitios.
- **T-61 — Pest de integración de Threads (CA-07..CA-09)** Probado de punta a punta el flujo de Threads (conectar, programar, publicar texto, imagen, vídeo y carrusel, cuota y métricas) sin tocar la red real.
- **T-62 — E2E de Threads: superficies con axe (CA-10)** Comprobado en el navegador (escritorio y móvil) que Threads se ve bien junto a Bluesky: Conexiones, calendario con su filtro, panel con visitas al perfil y compositor con el límite de 500.
- **T-63 — Documentación y revisión de robustez de Threads** Documentado cómo funciona Threads: conexión y renovación del token de 60 días, tipos y límites verificados, cuota de 250 al día, idempotencia, métricas y el interruptor para apagarlo.
- **T-65 — `GiphyClient` y *proxy* (búsqueda, tendencias, caché, límite y errores)** La búsqueda de GIFs de Giphy pasa por el servidor (la clave no se expone), con caché, tope de llamadas por hora y mensajes claros.
- **T-66 — `GifPicker.vue`: búsqueda, cuadrícula, teclado, atribución y estados** El compositor tiene un botón GIF (solo con la clave de Giphy) que abre un buscador accesible con «Powered by GIPHY» y añade el GIF elegido como vídeo.
- **T-67 — Importar el MP4 elegido con `ImportRemoteMedia` y lista permitida de hosts** El GIF elegido se descarga en segundo plano como MP4 solo desde los servidores de Giphy, pasando por las mismas protecciones que las importaciones por URL.
- **T-68 — Compatibilidad por red de los GIF (duración mínima y avisos)** Los GIF de menos de 3 segundos se rechazan en Reels de Instagram y Facebook y en TikTok con el mínimo exigido; Bluesky y Threads los aceptan como vídeo.
- **T-69 — Pest de integración CA-15** Probado de punta a punta que buscar «gato» en el buscador de GIFs y elegir uno importa su MP4 como media de la publicación.
- **T-70 — E2E del buscador de GIFs con axe** El buscador de GIFs queda probado en escritorio y móvil, con accesibilidad (axe) y Giphy simulado.
- **T-71 — Documentación y revisión de robustez de C-04b** La guía y la documentación explican el buscador de GIFs, los GIF cortos en Reels y TikTok y la atribución a Giphy.
- **T-72 — Paridad MCP: Bluesky y Threads en `list_accounts` y `create_post`** El servidor MCP describe las seis redes (Instagram, Facebook, YouTube, TikTok, Bluesky y Threads) y valida Bluesky y Threads con las mismas reglas que el compositor; sigue en 25 herramientas.
- **T-73 — Guía para el usuario: app password de Bluesky** Nueva guía para crear la app password de Bluesky, conectarla, publicar vídeo (email verificado y cupo diario) y revocarla.
- **T-74 — Guía para el usuario: app de Meta para Threads (ID, secreto y tester)** Nueva guía para crear la app de Meta de Threads: caso de uso, ID y secreto propios de Threads, URI de redirección, tester y qué hacer si Meta pidiera revisión.
- **T-75 — Guía para el usuario: clave de Giphy y atribución** Nueva guía para activar el buscador de GIFs: crear la clave de Giphy, límites, atribución «Powered by GIPHY» obligatoria y advertencias sobre los términos de uso.
- **T-76 — Documentación y despliegue: variables de `.env`, colas y recuento de herramientas** Documentadas las variables nuevas de despliegue (Bluesky, Threads, Giphy, ffmpeg), las colas y las cifras reales del README (25 herramientas, tests y documentos).
- **T-77 — Regresión final: Pest completo, Playwright en los 3 proyectos y Pint** Regresión completa en verde antes de la PR: Pest, Playwright en escritorio y móvil, y Pint.

### Added — `metricool-parity-2` initiative (2026-10-24)

- **T-01 — Migración, modelo y factoría de `SavedText`** Nueva tabla de textos guardados por usuario, con marca opcional («Todas las marcas»). (`database/migrations/*_create_saved_texts_table.php`, `app/Models/SavedText.php`, `database/factories/SavedTextFactory.php`)
- **T-02 — `SavedTextService`, request, controlador, política y rutas CRUD** Se pueden crear, editar y borrar textos guardados; los de otro usuario devuelven 403. (`app/Services/SavedTextService.php`, `app/Http/Controllers/SavedTextController.php`, `app/Http/Requests/SavedTextRequest.php`)
- **T-03 — Página de ajustes «Textos guardados» con entrada de navegación** Nueva página «Textos guardados» (menú de usuario) para crear, buscar, filtrar por marca, editar y borrar tus textos. (`resources/js/Pages/SavedTexts/Index.vue`, `resources/js/Layouts/AuthenticatedLayout.vue`, `tests/Feature/Ui/SavedTextsPageTest.php`)
- **T-04 — Menú «Textos guardados» en el compositor e inserción en el cursor** El compositor tiene un menú «Textos guardados» que inserta tus fragmentos y hashtags en el cursor.
- **T-05 — E2E de textos guardados con axe y sin desbordamiento** Textos guardados cubiertos con pruebas de navegador en escritorio y móvil, con accesibilidad y sin desbordamiento. (`tests/e2e/saved-texts.spec.ts`, `tests/e2e/helpers.ts`)
- **T-06 — Documentación y revisión de C-01a** La guía de usuario explica cómo crear, filtrar e insertar textos guardados en el compositor. (`docs/usuario/guia-de-usuario.md`, `docs/modulos/publicacion.md`, `docs/README.md`)
- **T-07 — Scope `youtube.force-ssl` y detección de reconexión** YouTube pide el permiso de comentarios al conectar y avisa de que hay que reconectar el canal si se conectó antes. (`config/social.php`, `app/Connectors/Google/YouTubePublisher.php`, `tests/Feature/Connections/YouTubeCommentScopeTest.php`)
- **T-08 — Migración aditiva del estado del comentario en `post_targets` y enum `FirstCommentStatus`** Los destinos guardan el primer comentario y su estado, sin afectar al estado de la publicación. (`database/migrations/*_add_first_comment_to_post_targets.php`, `app/Models/PostTarget.php`, `app/Enums/FirstCommentStatus.php`)
- **T-09 — Contrato `FirstCommenter` y `comment()`/`findOwnComment()` en Instagram y Facebook** Instagram y Facebook pueden dejar un comentario propio y detectar si ya existe, para no duplicarlo.
- **T-10 — `comment()` y `findOwnComment()` en YouTube con cuota** YouTube puede dejar el primer comentario en el vídeo publicado, con control de cuota y aviso de vídeos que no admiten comentarios. (`app/Connectors/Google/YouTubePublisher.php`, `app/Connectors/Google/YouTubeQuota.php`, `tests/Feature/Connectors/FirstCommenterYouTubeTest.php`)
- **T-11 — Job `PostFirstComment`, enganche en `published()` y recuperación** El primer comentario se publica solo tras publicar el post, sin duplicarse, y si falla no afecta a la publicación.
- **T-12 — `PostRequest`, `PostService::plan()`/`fill()` y máximos en `media_specs`** Cada destino de Instagram, Facebook y YouTube admite un primer comentario con el máximo de su red; TikTok y las Stories no. (`app/Http/Requests/PostRequest.php`, `app/Services/PostService.php`, `config/media_specs.php`)
- **T-13 — `FirstCommentService`: editar, reintentar y aviso in-app** Si el primer comentario falla puedes editar su texto y reintentarlo desde la web, y recibes un aviso en la aplicación del fallo.
- **T-14 — UI del primer comentario: campo por destino, contador, estado, editar y Reintentar** El compositor permite escribir un primer comentario por destino (Instagram, Facebook y YouTube), con contador, estado, edición y Reintentar si falla.
- **T-15 — Paridad MCP del primer comentario (`PostPayload`, `create_post`, `update_post`, `get_post`)** El MCP admite el primer comentario por destino al crear y editar publicaciones, y get_post devuelve el comentario y su estado. (`app/Mcp/Tools/PostPayload.php`, `app/Mcp/Tools/GetPost.php`, `app/Mcp/Tools/CreatePost.php`)
- **T-16 — Pest de integración del primer comentario con `Http::fake`** Cobertura de extremo a extremo del primer comentario en Instagram, Facebook y YouTube con redes simuladas. (`tests/Feature/FirstComment/FirstCommentFlowTest.php`)
- **T-17 — E2E y documentación del primer comentario** La guía de usuario y la documentación del módulo explican el primer comentario: estados, edición, reintento y la reconexión de YouTube. (`tests/e2e/first-comment.spec.ts`, `tests/e2e/helpers.ts`, `docs/modulos/publicacion.md`)
- **T-18 — Revisión de robustez del primer comentario** Un primer comentario que se cuelga repetidamente deja de reintentarse y queda fallido con aviso, sin crear comentarios duplicados. (`tests/Feature/FirstComment/FirstCommentFlowTest.php`, `app/Jobs/PostFirstComment.php`, `docs/roadmap/2026-10-24-metricool-parity-2/tasks.md`)
- **T-19 — `InstagramGrid`: lectura paginada de `/{ig}/media`** La cuadrícula de Instagram puede leer lo ya publicado de la cuenta (imagen, vídeo y primera pieza del carrusel) sin permisos nuevos. (`app/Connectors/Meta/Instagram/InstagramGrid.php`, `tests/Feature/Instagram/InstagramGridReaderTest.php`)
- **T-20 — `GridService`: mezcla con lo programado, orden, caché y selector de cuenta** La cuadrícula ordena las publicaciones programadas arriba (la más tardía primero) y las ya publicadas debajo; las Stories no aparecen y las lecturas de Instagram se reutilizan 10 minutos. (`app/Services/GridService.php`, `tests/Feature/Instagram/GridServiceTest.php`)
- **T-21 — Ruta, controlador y `Pages/Instagram/Grid.vue` con navegación y miniatura de vídeo** Nueva página «Cuadrícula» en Planificación: muestra las tres columnas del perfil de Instagram con lo programado arriba y lo publicado debajo, selector de cuenta y avisos de error y de posts fijados. (`routes/web.php`, `app/Http/Controllers/InstagramGridController.php`, `resources/js/Pages/Instagram/Grid.vue`)
- **T-22 — E2E de la cuadrícula con axe y sin desbordamiento** La cuadrícula de Instagram queda cubierta por una prueba de extremo a extremo en escritorio y móvil (375 y 360 px), sin desbordamiento y con accesibilidad comprobada. (`tests/e2e/instagram-grid.spec.ts`, `tests/e2e/helpers.ts`)
- **T-23 — Documentación y revisión de C-02** La guía de usuario y la documentación técnica explican la cuadrícula de Instagram, sus límites (miniaturas que caducan, fijados, recorte, actualización cada 10 minutos) y su consumo de Graph. (`docs/modulos/calendario.md`, `docs/usuario/guia-de-usuario.md`, `docs/README.md`)
- **T-24 — Migración, modelo `Campaign`, `UserScope` y regla «misma marca»** Nueva tabla de campañas por marca y campo de campaña en los posts; un post solo admite campañas de su marca. (`database/migrations/*_create_campaigns_table.php`, `database/migrations/*_add_campaign_id_to_posts.php`, `app/Models/Campaign.php`)
- **T-25 — `CampaignService`, controlador y validación** Se pueden crear, editar, archivar y borrar campañas de una marca; las de otro usuario devuelven 403. (`app/Services/CampaignService.php`, `app/Http/Controllers/CampaignController.php`, `app/Http/Requests/CampaignRequest.php`)
- **T-26 — Página de campañas: lista, alta, edición, archivo y color** Nueva página Campañas, en Planificación, para crear, editar, archivar, restaurar y borrar las campañas de la marca, con su color y fechas. (`resources/js/Pages/Campaigns/Index.vue`, `resources/js/navigation.js`, `app/Http/Controllers/CampaignController.php`)
- **T-27 — Selector de campaña en el compositor, `PostRequest` y `PostService::fill()`** El compositor permite elegir la campaña de la publicación (o crearla al momento); solo se admiten campañas de la marca y las copias desde la biblioteca la conservan.
- **T-28 — Paridad MCP de campañas: `campaign_id` y `list_campaigns`** El MCP admite campaign_id al crear y editar publicaciones, get_post devuelve la campaña y hay una herramienta nueva list_campaigns (20 herramientas, caben en la primera página).
- **T-29 — `CampaignAnalytics`: extraer la consulta del último snapshot y agregar** Se calculan las métricas agregadas de una campaña (suma del último dato de cada publicación, por red y día); lo que no tiene datos se muestra como sin datos, no como 0. (`app/Services/CampaignAnalytics.php`, `app/Services/AnalyticsService.php`, `tests/Feature/Campaigns/CampaignAnalyticsTest.php`)
- **T-30 — Panel `Pages/Campaigns/Show.vue`: KPIs, tabla por red, gráfica y posts** Nuevo panel de campaña con las métricas agregadas, el desglose por red, la evolución diaria y las publicaciones; indica el alcance acumulado y el congelado de métricas a 30 días. (`resources/js/Pages/Campaigns/Show.vue`, `app/Http/Controllers/CampaignController.php`, `app/Services/CampaignService.php`)
- **T-31 — E2E de campañas con axe y sin desbordamiento** Pruebas de extremo a extremo de la gestión de campañas, el selector del compositor y el panel, con accesibilidad y sin desbordamiento a 375 y 360 px. (`tests/e2e/campaigns.spec.ts`, `tests/e2e/helpers.ts`)
- **T-32 — Documentación y revisión de C-03** La guía de usuario y la documentación técnica explican las campañas, el alcance acumulado, el límite de 30 días de las métricas y las herramientas MCP. (`docs/modulos/analitica.md`, `docs/modulos/mcp.md`, `docs/usuario/guia-de-usuario.md`)
- **T-33 — `UrlGuard`: guardia SSRF con DNS, IPs, redirecciones y puertos** Las importaciones por URL rechazan direcciones internas, puertos distintos de 80/443, credenciales y redirecciones hacia la red privada. (`app/Services/Media/UrlGuard.php`, `app/Services/Media/UnsafeUrlException.php`, `app/Services/Media/ValidatedUrl.php`)
- **T-34 — Migración `source`/`source_ref`/`import_state` y configuración de la cola `media`** Las importaciones remotas tendrán su propia cola «media» con presupuesto de 80 s por pasada, y cada archivo registra su origen. (`database/migrations/*_add_source_to_media_assets.php`, `app/Models/MediaAsset.php`, `config/media.php`)
- **T-35 — `RemoteMediaImporter` y job `ImportRemoteMedia` por tramos con `Range`** Se pueden importar imágenes y vídeos desde una URL pública: se descargan en segundo plano por tramos y quedan como media lista, o inválida con el motivo.
- **T-36 — Endpoint de importación por URL con `throttle`, límite por usuario y limpieza de `.part`** Se puede importar media pegando una URL: se rechazan las direcciones internas, hay un máximo de 3 importaciones a la vez y la limpieza horaria borra las descargas abandonadas. (`app/Http/Controllers/MediaController.php`, `routes/web.php`, `app/Console/Commands/PruneMedia.php`)
- **T-37 — UI «Desde URL» en `MediaSection` con sondeo y errores** En el compositor aparece un campo «Desde URL» que importa imágenes y vídeos con barra de progreso y muestra en español el motivo si falla. (`resources/js/Components/Composer/MediaSection.vue`, `tests/Feature/Ui/MediaImportUiTest.php`, `resources/js/Composables/useComposer.js`)
- **T-38 — MCP `import_media_from_url`** Los agentes conectados por MCP pueden importar media desde una URL pública con la herramienta import_media_from_url, con las mismas protecciones que la web.
- **T-39 — E2E de importación por URL con axe** Cubierto por pruebas automáticas: pegar una dirección interna en «Desde URL» muestra el error en español y no importa nada, en escritorio y móvil. (`tests/e2e/media-import.spec.ts`)
- **T-40 — Despliegue Hestia: cola `media` con su worker y cron** La guía de despliegue en Hestia añade un cuarto cron (ss-media) para importar media, con su cola «media» y cómo procesarla a mano.
- **T-41 — Revisión de seguridad SSRF de la importación** Revisión de seguridad de las importaciones por URL: se corrigieron una posible filtración del token de la URL en errores y la reconstrucción de la URL validada. (`tests/Unit/UrlGuardTest.php`, `tests/Feature/Media/ImportUrlEndpointTest.php`, `tests/Feature/Media/ImportRemoteMediaTest.php`)
- **T-42 — `DriveFileSource` y endpoint de importación desde Drive** Se pueden importar ficheros de Google Drive: el servidor descarga con tu acceso, sin guardarlo, y pide volver a elegir el fichero si caduca.
- **T-43 — `useDrivePicker.js` con Google Identity Services y Picker** El compositor sabe pedir el acceso a Google Drive y abrir el selector de ficheros (solo si el administrador lo ha configurado).
- **T-44 — UI «Google Drive» en `MediaSection` (oculta sin configurar)** En el compositor aparece el botón «Google Drive» (solo si está configurado) para importar un fichero de Drive con el mismo progreso que «Desde URL». (`resources/js/Components/Composer/MediaSection.vue`)
- **T-45 — Pest de Drive con `Http::fake`** Cobertura de pruebas del flujo de Drive: descarga por tramos, token caducado, fichero demasiado grande y token cifrado en la cola. (`tests/Feature/Media/ImportDriveFlowTest.php`)
- **T-46 — E2E de Drive: botón oculto sin clave** Pruebas de navegador de «Google Drive»: el botón no existe sin configurar y, configurado, importa el fichero elegido, sin desbordamiento ni fallos de accesibilidad. (`tests/e2e/media-import.spec.ts`)
- **T-47 — Revisión de C-04b y smoke real con el usuario** Revisado el tratamiento del token de Drive y preparada la prueba manual con Google real (a cargo del usuario). (`docs/roadmap/2026-10-24-metricool-parity-2/test-plan.md`)
- **T-48 — Guía de configuración externa para el usuario (Google Cloud y YouTube)** Nueva guía para activar «Google Drive» en el compositor (Picker, Drive y clave de API en Google Cloud) y para reconectar YouTube y poder dejar el primer comentario. (`docs/guias/google-cloud-picker-drive.md`, `docs/README.md`, `docs/referencia/configuracion.md`)
- **T-49 — Documentación consolidada de la iniciativa** Documentación al día: cola `media` y cron `ss-media`, variables nuevas, README con las cifras y funciones nuevas, e índice de pruebas manuales de la iniciativa.
- **T-50 — Regresión completa: Pest, Playwright y Pint** Suite completa de Pest, regresión E2E en escritorio y dos tamaños de móvil, y estilo comprobados antes de cerrar la iniciativa.

### Added — `mcp-install` initiative (2026-10-22)

- **T-01 — Permisos predefinidos al crear la API key** Al crear una API key, atajos «Solo lectura», «Publicar» y «Todo» para marcar los permisos de un clic. (`app/Mcp/Abilities.php`, `app/Http/Controllers/ApiKeyController.php`, `resources/js/Pages/ApiKeys/Index.vue`)
- **T-02 — Configuración lista para copiar por cliente** La página de API keys explica cómo conectar Claude Code, Claude Desktop, Codex y OpenCode, con la configuración ya rellena y un botón para copiarla. (`resources/js/Pages/ApiKeys/Index.vue`, `resources/js/Pages/ApiKeys/mcpClients.js`, `tests/e2e/*`)
- **T-03 — Botón «Probar conexión»** Botón «Probar conexión» que comprueba la API key recién creada contra el servidor MCP y explica el error si falla. (`resources/js/Pages/ApiKeys/Index.vue`, `resources/js/Pages/ApiKeys/mcpClients.js`, `tests/e2e/*`)

### Added — `account-2fa-passkeys` initiative (2026-10-22)

- **T-01 — Dependencias, migración de 2FA y modelo User** Preparada la base de datos y el modelo de usuario para el doble factor; el login actual no cambia. (`composer.json`, `composer.lock`, `database/migrations/2026_11_04_090000_add_two_factor_columns_to_users_table.php`)
- **T-02 — TotpService: secreto, QR SVG, verificación ±1 con antirreplay y códigos con hash** Ya se pueden generar secretos y códigos QR de doble factor, validar los códigos de la app y usar códigos de recuperación de un solo uso. (`app/Services/TwoFactor/TotpService.php`, `tests/Unit/TotpServiceTest.php`, `app/Models/User.php`)
- **T-03 — Login partido y reto 2FA (`/two-factor-challenge`)** Si tienes el doble factor activado, tras escribir tu contraseña se te pide el código de la app (o uno de recuperación) antes de entrar; 5 fallos bloquean un minuto.
- **T-04 — Gestión del 2FA desde el perfil: activar, confirmar, desactivar y regenerar códigos** Desde tu perfil puedes activar el doble factor con tu app de autenticación, desactivarlo y generar códigos de recuperación nuevos. (`app/Http/Controllers/Profile/TwoFactorController.php`, `app/Http/Requests/Profile/TwoFactorConfirmRequest.php`, `routes/auth.php`)
- **T-05 — Comando `user:two-factor-reset`, reset de contraseña con 2FA y MCP intacto** Soporte puede desactivar el doble factor de un usuario que perdió el móvil con un comando; el reset de contraseña y las claves del MCP no se ven afectados. (`app/Console/Commands/UserTwoFactorReset.php`, `tests/Feature/Auth/TwoFactorResetCommandTest.php`, `tests/Feature/Auth/PasswordResetTest.php`)
- **T-06 — UI del 2FA: reto, Login y tarjeta «Seguridad» con TwoFactorForm** Nueva pantalla de verificación en dos pasos al entrar, y en tu perfil una sección de doble factor con QR, clave copiable y códigos de recuperación que puedes copiar o descargar.
- **T-07 — Revisión de seguridad de C-01** El doble factor pasó una revisión de seguridad independiente; se reforzó el límite de intentos del código y la protección del secreto durante la activación. (`docs/roadmap/2026-10-22-account-2fa-passkeys/tasks.md`, `tests/Feature/Auth/TwoFactorAuditLeakTest.php`)
- **T-08 — Dependencias de passkeys, esquema y configuración WebAuthn** Preparada la base técnica de las passkeys: dependencias, tabla en la base de datos y configuración del dominio por entorno; el login actual no cambia.
- **T-09 — PasskeyGateway y auditoría por eventos** Las altas, entradas y bajas de passkeys quedan en el registro de auditoría de la cuenta, sin guardar nada de la credencial. (`app/Services/Passkeys/PasskeyGateway.php`, `app/Providers/AppServiceProvider.php`, `app/Listeners/AuditPasskeyEvents.php`)
- **T-10 — Gestión de passkeys del perfil: opciones, alta, renombrado y borrado** Ya se pueden añadir, renombrar y borrar passkeys desde el perfil (con la contraseña confirmada); no se pueden tocar las de otra cuenta. (`app/Http/Controllers/Profile/PasskeyController.php`, `app/Http/Requests/Profile/PasskeyNameRequest.php`, `routes/auth.php`)
- **T-11 — Login con passkey: opciones y verificación como `guest`** Ya se puede entrar con una passkey desde el inicio de sesión, sin contraseña ni código de doble factor; los intentos están limitados a 10 por minuto. (`app/Http/Controllers/Auth/PasskeyLoginController.php`, `routes/auth.php`, `app/Providers/AppServiceProvider.php`)
- **T-12 — Tests de la ceremonia WebAuthn con vector grabado** Las passkeys se prueban de extremo a extremo con una grabación real de un autenticador, no solo con simulaciones. (`tests/Feature/Auth/PasskeyCeremonyTest.php`, `tests/Fixtures/passkeys/`, `tests/e2e/record-passkey-vector.ts`)
- **T-13 — UI de passkeys: PasskeysForm, botón en Login y avisos de contexto** Desde el perfil se gestionan las passkeys (añadir, renombrar, eliminar) y en la pantalla de acceso aparece «Entrar con passkey»; si el navegador o la conexión no son seguros se avisa y la contraseña sigue funcionando.
- **T-14 — Revisión de seguridad de C-02** Las passkeys pasaron una revisión de seguridad independiente: avisos por correo de passkeys nuevas, errores honestos y sin delatar qué cuentas existen. (`docs/roadmap/2026-10-22-account-2fa-passkeys/tasks.md`, `tests/Feature/Auth/PasskeyAuditLeakTest.php`)
- **T-15 — Infraestructura E2E sobre localhost:8080** Las pruebas automáticas de extremo a extremo corren ahora sobre localhost con usuarios de prueba propios, listas para comprobar el doble factor y las passkeys.
- **T-16 — E2E del 2FA: activar, reto, recuperación, bloqueo y desactivar** Las pruebas automáticas recorren ya activar el doble factor, entrar con el reto, usar un código de recuperación, el bloqueo tras cinco fallos y desactivarlo. (`tests/e2e/security.spec.ts`, `tests/e2e/helpers.ts`)
- **T-17 — E2E de passkeys con el autenticador virtual de Chromium** Las pruebas automáticas comprueban ya el alta, el renombrado y el borrado de passkeys, la entrada sin contraseña ni código y el aviso cuando el navegador no admite passkeys. (`tests/e2e/security.spec.ts`, `tests/e2e/helpers.ts`)
- **T-18 — axe y desbordamiento en Login, reto y Perfil → Seguridad** Las pruebas de accesibilidad cubren ahora el acceso con passkey, el reto del doble factor y todos los estados de Perfil → Seguridad, también en móvil de 375 y 360 px. (`tests/e2e/a11y.spec.ts`, `tests/e2e/helpers.ts`, `tests/e2e/pages.spec.ts`)
- **T-19 — Documentación de usuario y operación, comprobación de sodium y cierre del ADR** Nueva guía para activar el doble factor, guardar los códigos de recuperación y usar passkeys, con qué hacer si pierdes el móvil, y guía de operación para el servidor.
- **T-20 — Revisión final, regresión completa y cierre del plan** Las cuentas pueden activar el doble factor con app de autenticación (y códigos de recuperación) y entrar sin contraseña con passkeys; todo cubierto por la batería E2E en escritorio y móvil. (`docs/roadmap/2026-10-22-account-2fa-passkeys/tasks.md`, `docs/roadmap/2026-10-22-account-2fa-passkeys/improvement-plan.md`, `docs/roadmap/README.md`)

