# Fase 3 — Reglas, plantillas e integración con el editor: plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que cada nota salga sola con reglas y plantillas configurables desde una pantalla de Ajustes, y que el editor permita ajustar, previsualizar, seguir y corregir lo que se publica.

**Architecture:** La lógica vive en PHP: un objeto `PostContext` con los valores sin guardar del editor alimenta a `Rules` y `Templates`, y un servicio `Preview` los combina; el REST `voceador/v1` es una capa delgada sobre `Preview` y `Publisher`. El disparador pasa a evaluar en `wp_after_insert_post`. El panel del editor de bloques, la meta box clásica y la pantalla de Ajustes son PHP + JS sin compilar con los globals de WordPress.

**Tech Stack:** PHP 8.1, WordPress 6.5+ (single y Multisite), PHPUnit en wp-env (`npm run test`, `npm run test:multisite`), PHPCS/WPCS (`npm run lint`), Plugin Check (`npm run check:plugin`), JS ES2017 sin build.

**Spec:** [docs/superpowers/specs/2026-12-10-fase-3-reglas-plantillas-editor-design.md](../specs/2026-12-10-fase-3-reglas-plantillas-editor-design.md). Leer también la sección 2–5 de [el diseño general](../specs/2026-09-21-voceador-design.md).

## Global Constraints

- PHP 8.1+, WordPress 6.5+; todo debe funcionar en single site y Multisite (las dos suites en verde).
- JS **sin paso de compilación**: solo globals de WP declarados como dependencias (`wp-plugins`, `wp-edit-post`, `wp-editor`, `wp-data`, `wp-element`, `wp-components`, `wp-api-fetch`, `wp-i18n`, `wp-compose`). Sin JSX ni `node_modules` en el ZIP. `PluginDocumentSettingPanel` se toma de `wp.editor` y, si no existe (WP 6.5), de `wp.editPost`.
- Dominio i18n `voceador`; textos de interfaz en español; `wp_set_script_translations` para cada script.
- Todo el SQL en `ChannelRepository` / `JobRepository`. Nada de datos del staging (usuario, IP, rutas) en archivos del repo.
- REST bajo `voceador/v1`; editor: capacidad `edit_post` sobre el post; Ajustes: `voceador_manage`.
- Defaults nuevos (verbatim del spec): `templates.caption = "{title}\n\n{social_message}"`, `templates.comment = "{permalink}"`, `templates.social_fallback = [message, excerpt, title]`, `templates.utm = ''`, `rules.enabled = true`, `rules.include = []`, `rules.exclude = []`.
- La publicación nunca ocurre en la petición que guarda el post ni en una petición REST del editor (los reintentos y ediciones encolan).
- Cada tarea termina con `npm run test`, `npm run test:multisite` y `npm run lint` en verde antes del commit. Commits en español, estilo convencional (`feat:`, `fix:`, `docs:`, `test:`), con la línea `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **Nota publicada de un clic desde el editor de bloques con "No publicar" o canales a mano marcados en esa misma acción**: debe respetarse (metas y términos llegan en la misma petición REST que cambia el estado). Prueba en Task 4.
2. **`wp_after_insert_post` disparado varias veces en una publicación** (REST + meta boxes heredadas): un solo trabajo por canal. Prueba en Task 4.
3. **Canal con permisos vacíos (token manual de la fase 1b)**: no debe saltarse el comentario por "falta `pages_manage_engagement`"; solo se salta si hay lista de permisos y falta. Prueba en Task 4.
4. **Permalink con query previa (`?p=123`, enlaces simples) + UTM**: se añaden con `&`, codificados, sin romper el enlace. Prueba en Task 3.
5. **Vista previa de un borrador sin slug ni fecha**: no rompe; marca `provisional_link` y usa la fecha "ahora". Prueba en Task 6.

---

### Task 1: Verificar en staging la edición de una publicación de foto

Spike sin código de producto: decide el alcance de la Task 7.

**Files:**
- Create: `docs/superpowers/plans/notas-fase-3-spike-edicion.md` (resultado, sin datos del staging)

- [ ] **Step 1:** En staging, con el token del canal de la Página de prueba, ejecutar con `wp eval` una llamada `GraphClient::post( '{remote_id}', array( 'message' => '<texto actual> (editado)' ), $token )` sobre la publicación de prueba ya existente (trabajo de la nota 15321), usando las clases del plugin (`Plugin::boot()->get( ChannelRepository::class )` para el token; nunca imprimirlo).
- [ ] **Step 2:** Comprobar con `GET /{remote_id}?fields=message` que el texto cambió. Repetir con el comentario: `POST /{remote_comment_id}` con `message`.
- [ ] **Step 3:** Si `POST /{remote_id}` falla en la foto, probar `POST /{photo_id}` con `name` (el `photo_id` es la segunda parte del `remote_id` `{page}_{post}` o el campo `object_id` de `GET /{remote_id}?fields=object_id`). Anotar cuál funciona.
- [ ] **Step 4:** Restaurar el texto original de publicación y comentario.
- [ ] **Step 5:** Escribir el resultado en el archivo de notas (endpoint y campo que funcionan, o "no soportado" con el error) y commit `docs: resultado del spike de edición de publicaciones`. **Si nada funciona, la Task 7 se reduce a sus pasos de bloqueo (ver allí) y se avisa al usuario antes de seguir.**

---

### Task 2: `PostContext` y reglas completas

**Files:**
- Create: `src/PostContext.php`
- Modify: `src/Rules.php`, `src/Settings.php` (defaults `rules.*`)
- Test: `tests/phpunit/PostContextTest.php`, `tests/phpunit/RulesTest.php`

**Interfaces:**
- Produces:
  - `final class Voceador\PostContext` con propiedades `public readonly ?string $title, $excerpt, $content, $message, $post_type, $permalink, $date; public readonly ?bool $skip; public readonly ?array $channels /* int[] */; public readonly ?array $terms /* array<string,int[]> */`. `null` = "usar lo guardado".
  - `PostContext::from_array( array $data ): self` — sanea: textos con `sanitize_textarea_field` (el `content` con `wp_kses_post`), `channels` a `int[]` únicos, `terms` solo taxonomías registradas con ids `int`, `post_type` solo si existe, `date` solo formato `Y-m-d H:i:s`.
  - `PostContext::none(): self`.
  - `PostContext::with( array $data ): self` — copia con campos sustituidos (lo usa `Preview` para el permalink/fecha simulados).
  - `Rules::matches( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): bool` — 5.2 pasos 1–4.
  - `Rules::automatic_for( \WP_Post $post, ?PostContext $ctx = null ): Channel[]` — canales activos que pasan `matches()`, sin mirar skip ni selección manual.
  - `Rules::channels_for( \WP_Post $post, ?PostContext $ctx = null ): Channel[]` — firma ampliada, misma precedencia que hoy; skip y selección manual salen de `$ctx` si no son `null`.
  - `Rules::terms_of( \WP_Post $post, ?PostContext $ctx = null ): array<string,int[]>` — términos por taxonomía (contexto o guardados) para las taxonomías que mencionan las reglas.

- [ ] **Step 1: Tests de `PostContext`**: `test_from_array_sanitizes_and_drops_unknown_taxonomies` (taxonomía `inexistente` desaparece, `channels => ['3','3','x']` queda `[3]`), `test_none_has_all_nulls`, `test_with_replaces_only_given_fields`.
- [ ] **Step 2: Tests de reglas** en `RulesTest`:
  - `test_channel_disabled_in_rules_is_not_automatic_but_can_be_chosen_manually` (`rules.enabled=false` en el canal → no en `automatic_for`, sí en `channels_for` con `_voceador_channels=[id]`).
  - `test_exclude_wins_over_include` (post en categoría 5 incluida y etiqueta 9 excluida → fuera).
  - `test_include_is_or_within_taxonomy_and_and_across` (include `category=[5,6]`, `post_tag=[9]`: post con 6+9 entra; con solo 6 no).
  - `test_channel_override_replaces_only_its_taxonomy` (general `include.category=[5]`, canal `include.post_tag=[9]` → el canal exige 5 **y** 9).
  - `test_context_terms_and_skip_override_saved_values` (guardado sin categoría, contexto con `terms.category=[5]` → entra; contexto `skip=true` → `channels_for` vacío).
  - `test_paused_channel_is_never_selected_even_manually`.
- [ ] **Step 3:** Ejecutar `npm run test -- --filter 'RulesTest|PostContextTest'` → FALLA (clase/métodos inexistentes).
- [ ] **Step 4:** Implementar `PostContext` y los métodos de `Rules`; defaults `rules.enabled`, `rules.include`, `rules.exclude` en `Settings::defaults()`. Resolver include/exclude por taxonomía así: mapa general (`Settings::get('rules.include')` sin canal) fusionado con el del canal clave a clave (`$channel->settings['rules']['include'] ?? []` reemplaza por taxonomía). `get_object_term_ids` vía `wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'ids' ) )`.
- [ ] **Step 5:** Ejecutar los tests de la tarea → PASA; suites completas y lint en verde.
- [ ] **Step 6:** Commit `feat: reglas por taxonomía, activación por canal y contexto sin guardar`.

---

### Task 3: Plantillas completas

**Files:**
- Modify: `src/Templates.php`, `src/Settings.php` (defaults `templates.*`)
- Test: `tests/phpunit/TemplatesTest.php`

**Interfaces:**
- Consumes: `PostContext` (Task 2).
- Produces:
  - `Templates::render( string $template, \WP_Post $post, array $extra = array(), ?PostContext $ctx = null, ?Channel $channel = null ): string`
  - `Templates::caption( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string`
  - `Templates::comment( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string`
  - `Templates::was_truncated( Channel $channel, string $untruncated ): bool` — para el aviso `truncated`.
  - `Templates::raw_caption( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string` y `raw_comment(...)` — texto tras filtros y antes de `limit()` (para medir el recorte).
  - `Templates::placeholders(): array` — marcador => descripción traducible corta con `__()` (la usa la ayuda de Ajustes).

- [ ] **Step 1: Tests** en `TemplatesTest`:
  - `test_default_caption_is_title_and_social_message_falling_back_to_excerpt` (sin meta: `"Título\n\nExtracto"`; con `_voceador_message_fb="Hola"`: `"Título\n\nHola"`).
  - `test_tags_hashtags_keep_accents_and_drop_symbols` (etiquetas `Ciudad de México`, `C++`, `''` → `"#CiudaddeMéxico #C"`).
  - `test_date_uses_site_date_format` (`update_option('date_format','j F Y')`).
  - `test_permalink_gets_channel_utm_with_placeholders` (`templates.utm = 'utm_source=facebook&utm_campaign={channel_alias}'`, alias `Micrófono` → `?utm_source=facebook&utm_campaign=Micr%C3%B3fono`).
  - `test_utm_appends_with_ampersand_when_permalink_has_query` (estructura de enlaces simple `?p=ID` → `?p=ID&utm_source=…`).
  - `test_shortlink_has_no_utm`.
  - `test_context_values_replace_saved_ones` (contexto con `title`, `excerpt`, `message`, `terms`, `permalink`, `date` → aparecen en lugar de los guardados).
  - `test_filters_apply_and_truncation_is_detectable` (`max_length=20`: `was_truncated()` true y el caption termina en `…`).
- [ ] **Step 2:** Ejecutar `npm run test -- --filter TemplatesTest` → FALLA.
- [ ] **Step 3:** Implementar. Marcadores nuevos `{tags_hashtags}`, `{channel_alias}`, `{channel_type}` (estos dos solo con canal); `{date}` con `get_option( 'date_format' )` sobre `$ctx->date` o la fecha del post; UTM: renderizar `templates.utm` del canal con `render()` (sin UTM recursivo), `wp_parse_str`, `rawurlencode` de valores y `add_query_arg` sobre el permalink. Hashtag: `'#' . preg_replace( '/[^\p{L}\p{N}]+/u', '', $name )`, descartando los que quedan en `#`. Default `templates.caption = "{title}\n\n{social_message}"` y `templates.utm = ''`.
- [ ] **Step 4:** Ejecutar → PASA; suites y lint en verde (ajustar en `PublisherTest` cualquier expectativa del caption viejo).
- [ ] **Step 5:** Commit `feat: marcadores completos, UTM por canal y texto social por defecto`.

---

### Task 4: Disparador en `wp_after_insert_post`, salvaguarda y comentario sin permiso

**Files:**
- Modify: `src/Trigger.php`, `src/Publisher.php`, `src/Plugin.php` (factory de `Publisher` recibe `Rules`)
- Test: `tests/phpunit/TriggerTest.php`, `tests/phpunit/PublisherTest.php`

**Interfaces:**
- Consumes: `Rules::channels_for()` (Task 2).
- Produces:
  - `Trigger::on_transition( string $new, string $old, \WP_Post $post ): int` — ya no encola: si aplica, anota `$post->ID` como pendiente y devuelve `0`.
  - `Trigger::on_after_insert( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $post_before ): int` — enganchado a `wp_after_insert_post` (prioridad 20); si el post está pendiente, llama a `enqueue()` y lo quita.
  - `Trigger::flush_pending(): int` — en `shutdown`, encola los pendientes que no recibieron `wp_after_insert_post`.
  - `Publisher::__construct( …existentes…, Rules $rules )` — `Rules` como último parámetro.
  - Nuevo motivo de trabajo saltado: `__( 'Ya no corresponde publicar en este canal (No publicar o cambio de reglas).', 'voceador' )`.
  - Evento de log `comment_skipped` con contexto `reason = 'missing_permission'`.

- [ ] **Step 1: Tests de disparador**:
  - `test_rest_publish_respects_skip_and_manual_channels_sent_in_same_request`: registrar los metas (`register_post_meta( 'post', Rules::META_SKIP, … show_in_rest )` en el test), crear borrador, `rest_do_request` `POST /wp/v2/posts/{id}` con `status=publish` y `meta[_voceador_skip]=true` → 0 trabajos. Igual con `meta[_voceador_channels]=[otro_canal]` → solo ese canal.
  - `test_rest_publish_sees_categories_sent_in_same_request` (regla `include.category=[X]`, `categories=[X]` en la misma petición → trabajo creado).
  - `test_after_insert_fired_twice_creates_one_job_per_channel` (llamar `on_after_insert` dos veces tras marcar pendiente).
  - `test_pending_post_is_flushed_on_shutdown_when_after_insert_never_fires`.
  - Los tests existentes con `wp_publish_post` siguen pasando sin cambios.
- [ ] **Step 2: Tests de `Publisher`**:
  - `test_auto_job_is_skipped_if_post_marked_skip_after_enqueue` (crear trabajo `auto`, luego meta skip, `run()` → `skipped`, motivo nuevo, sin petición a Graph).
  - `test_manual_job_is_not_revalidated` (mismo caso con `source=manual` → publica).
  - `test_comment_skipped_when_scopes_known_and_engagement_missing` (canal con `scopes=['pages_manage_posts']` → `mark_published` con `comment_pending=false`, evento `comment_skipped`).
  - `test_comment_kept_when_scopes_empty` (canal sin scopes → comentario encolado).
- [ ] **Step 3:** Ejecutar `npm run test -- --filter 'TriggerTest|PublisherTest'` → FALLA.
- [ ] **Step 4:** Implementar. Pendientes en una propiedad `array<int,true>` de `Trigger` (no en meta). Salvaguarda en `Publisher::execute()` justo tras comprobar que el post está publicado: si `'auto' === $job->source` y el canal no está en `$this->rules->channels_for( $post )` → `mark_skipped`. Comentario: `$comment = ''` si `comment_enabled` es falso **o** (`$channel->scopes !== []` y `! $channel->has_scope( 'pages_manage_engagement' )`), registrando `comment_skipped` en el segundo caso. Hooks nuevos en `Trigger::register_hooks()`.
- [ ] **Step 5:** Ejecutar → PASA; suites y lint.
- [ ] **Step 6:** Commit `fix: evaluar reglas tras guardar metas y términos, y saltar el comentario sin permiso`.

---

### Task 5: Metas del editor y soporte de campos personalizados

**Files:**
- Create: `src/EditorIntegration.php`
- Modify: `src/Plugin.php` (factory + `REGISTRABLES`)
- Test: `tests/phpunit/EditorIntegrationTest.php`

**Interfaces:**
- Consumes: `Settings`, `ChannelRepository`.
- Produces:
  - `final class Voceador\EditorIntegration implements Registrable` con `__construct( Settings $settings, ChannelRepository $channels, Rules $rules, JobRepository $jobs )`.
  - `EditorIntegration::post_types(): string[]` — unión de `rules.post_types` general y de cada canal, filtrada a tipos existentes.
  - `EditorIntegration::register_meta(): void` (en `init`, prioridad 20): `_voceador_message_fb` (string), `_voceador_skip` (boolean), `_voceador_channels` (array de integer, `show_in_rest.schema.items.type = integer`) para cada tipo de `post_types()`, `single`, `auth_callback` = `current_user_can( 'edit_post', $post_id )`; añade `custom-fields` con `add_post_type_support` si falta.
  - `EditorIntegration::is_locked( int $post_id ): bool` — `'' !== get_post_meta( $post_id, Trigger::META_FIRST_PUBLISHED, true )`.

- [ ] **Step 1: Tests**: `test_meta_registered_for_configured_post_types_only` (`rules.post_types=['post','page']` general + canal con `['reel']` registrado en el test → los tres; `attachment` no), `test_meta_auth_requires_edit_post` (suscriptor no puede actualizar por REST), `test_custom_fields_support_added`, `test_is_locked_after_first_publication`.
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar (los métodos de assets y meta box llegan en Tasks 9 y 10).
- [ ] **Step 4:** Ejecutar → PASA; suites y lint.
- [ ] **Step 5:** Commit `feat: metas del editor para los tipos de contenido configurados`.

---

### Task 6: Servicio de vista previa

**Files:**
- Create: `src/Preview.php`
- Modify: `src/Settings.php` (`with_site_overrides`), `src/Channels/Channel.php` (`with_settings`), `src/Plugin.php`
- Test: `tests/phpunit/PreviewTest.php`

**Interfaces:**
- Consumes: Tasks 2–3; `ChannelRepository::active()`.
- Produces:
  - `Settings::with_site_overrides( array $site ): Settings` — copia cuya capa de sitio es la guardada fusionada con `$site` (mismo `merge`).
  - `Channel::with_settings( array $settings ): Channel` — copia con otros overrides.
  - `final class Voceador\Preview` con `__construct( Settings $settings, ChannelRepository $channels )` y
    `for_post( \WP_Post $post, PostContext $ctx, array $form = array() ): array` donde `$form = array( 'general' => array, 'channels' => array<int, array> )` (solo lo usa Ajustes). Devuelve `list<array{channel_id:int, alias:string, selected:bool, automatic:bool, caption:string, comment:?string, max_length:int, warnings:list<array{code:string, message:string}>}>`.
  - Códigos de aviso (verbatim): `truncated`, `comment_missing_permission`, `no_image_skip`, `comment_disabled`, `provisional_link`.

- [ ] **Step 1: Tests**:
  - `test_preview_equals_published_caption_and_comment`: con un canal y post reales, el `caption`/`comment` de `for_post( $post, PostContext::none() )` es idéntico al `Payload` que recibe el adaptador en `Publisher::run()` (capturar el cuerpo con `pre_http_request` como en `PublisherTest`).
  - `test_draft_preview_simulates_final_permalink_and_date` (borrador con `post_name` vacío → permalink de `get_sample_permalink`, aviso `provisional_link`; fecha = ahora en formato del sitio).
  - `test_form_overrides_apply_without_saving` (`$form['general']['templates']['caption']='X {title}'` → caption empieza por `X `; la opción guardada no cambia).
  - `test_warnings` (canal con scopes sin engagement → `comment_missing_permission`; post sin imagen y `image.no_image=skip` → `no_image_skip`; `comment_enabled=false` → `comment=null` + `comment_disabled`; `max_length` corto → `truncated`).
  - `test_selected_reflects_manual_choice_and_automatic_reflects_rules`.
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar. Para borradores: `$ctx->with( array( 'permalink' => <get_sample_permalink resuelto con el slug del contexto o sanitize_title( title )>, 'date' => <post_date si es futura/explícita, si no current_time('mysql')> ) )`; `provisional_link` si el post no está publicado. `Rules` y `Templates` se instancian dentro de `for_post` con `with_site_overrides( $form['general'] )` cuando hay formulario.
- [ ] **Step 4:** Ejecutar → PASA; suites y lint.
- [ ] **Step 5:** Commit `feat: vista previa del texto final por canal`.

---

### Task 7: Corregir lo ya publicado

Alcance según el resultado de la Task 1. **Si la Task 1 concluyó "no soportado"**, solo se hacen los pasos marcados *(bloqueo)* y el resto se omite.

**Files:**
- Create: `src/Channels/EditableChannel.php`
- Modify: `src/Channels/FacebookPageAdapter.php`, `src/Schema.php` (`DB_VERSION = '3'`, columna `remote_edited_at datetime NULL` en jobs), `src/Job.php`, `src/JobRepository.php`, `src/Publisher.php`, `src/Queue.php`
- Test: `tests/phpunit/FacebookPageAdapterTest.php`, `tests/phpunit/PublisherTest.php`, `tests/phpunit/SchemaTest.php`, `tests/phpunit/JobRepositoryTest.php`

**Interfaces:**
- Produces:
  - `interface Voceador\Channels\EditableChannel { public function update_text( Channel $c, string $remote_id, string $text ): RemoteResult|\WP_Error; public function update_comment( Channel $c, string $remote_comment_id, string $text ): RemoteResult|\WP_Error; }` — `FacebookPageAdapter` la implementa con el endpoint/campo que validó la Task 1.
  - `Job::$remote_edited_at` (`?string`); `JobRepository::mark_remote_edited( int $id ): bool`.
  - `Queue::HOOK_UPDATE = 'voceador_update_job'`; `Queue::schedule_update( int $job_id, int $delay = 0 ): void` (mismo mecanismo que `schedule_comment`).
  - `Publisher::run_update( int $job_id ): string` — `'updated'|'unsupported'|'not_published'|'failed'`; regenera caption y comentario con `Templates` (sin contexto: valores guardados), edita publicación y, si hay `remote_comment_id`, comentario; log `post_updated` / `comment_updated`; errores con `handle_error` sin cambiar `status=published`.
  - `Publisher::supports_update( Channel $c ): bool`.

- [ ] **Step 1: Tests**: `test_update_text_posts_message_to_remote_id` y `test_update_comment_posts_message_to_comment_id` (adaptador, cuerpo y ruta de la petición); `test_run_update_edits_post_and_comment_and_marks_job`; `test_run_update_unsupported_for_non_editable_adapter` (adaptador de `Fixtures`); `test_run_update_failure_keeps_published_status`; `test_schema_v3_adds_remote_edited_at` (upgrade desde v2).
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar; registrar `HOOK_UPDATE` en `Publisher::register_hooks()`.
- [ ] **Step 4:** Ejecutar → PASA; suites y lint.
- [ ] **Step 5:** Commit `feat: editar en Facebook el texto y el comentario ya publicados`.
- [ ] **Step 6 *(bloqueo)*:** Si se omitió lo anterior, `Publisher::supports_update()` devuelve `false` siempre y no se crea la ruta `update` en la Task 8. Commit solo si hubo cambios.

---

### Task 8: REST `voceador/v1` para el editor

**Files:**
- Create: `src/Rest/PostsController.php`
- Modify: `src/Plugin.php` (factory + `REGISTRABLES`), `src/CLI.php` (extraer la lógica de reintento a `Publisher` si hace falta para no duplicar)
- Test: `tests/phpunit/RestPostsControllerTest.php`

**Interfaces:**
- Consumes: `Preview::for_post()`, `PostContext::from_array()`, `JobRepository::find_for_post()`, `JobRepository::release()`, `JobRepository::retry_comment()`, `Queue::schedule_job()`, `Queue::schedule_comment()`, `Queue::schedule_update()`, `Publisher::supports_update()`, `EditorIntegration::is_locked()`.
- Produces (rutas y formas que consume el JS de Tasks 9–11):
  - `POST /voceador/v1/posts/(?P<id>\d+)/preview` — body: campos de `PostContext` + opcional `form` (requiere `voceador_manage`; si no, 403). Respuesta: `{ channels: <salida de Preview::for_post> }`.
  - `GET /voceador/v1/posts/(?P<id>\d+)/status` — `{ locked: bool, jobs: list<{channel_id, alias, status, comment_status, remote_url, error_message, published_at, remote_edited_at, can_retry: bool, can_retry_comment: bool, can_update: bool}> , pending: bool }`.
  - `POST …/channels/(?P<cid>\d+)/retry` · `…/retry-comment` · `…/update` — encolan (`release` + `schedule_job`; `retry_comment` + `schedule_comment`; `schedule_update`) y responden con el `status` actualizado. Los reintentos cambian el `source` del trabajo a `manual` antes de liberarlo (método nuevo `JobRepository::set_source( int $id, string $source ): bool`).
  - Permisos: `current_user_can( 'edit_post', $id )`; 404 si el post no existe; 404 si no hay trabajo para ese canal.

- [ ] **Step 1: Tests** con `rest_do_request`: permisos (suscriptor 403, autor de otro post 403, editor 200); `test_preview_returns_channels_and_uses_unsaved_values`; `test_preview_form_requires_manage_capability`; `test_status_shape_and_locked_flag`; `test_retry_requeues_as_manual_without_publishing_in_request` (sin petición a Graph durante el request; trabajo `pending`, `source=manual`, evento programado); `test_retry_comment_requeues`; `test_update_requeues_only_when_supported`.
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar el controlador (`register_rest_route` en `rest_api_init`), con `args` y `validate_callback` por campo.
- [ ] **Step 4:** Ejecutar → PASA; suites y lint.
- [ ] **Step 5:** Commit `feat: REST de vista previa, estado y acciones del editor`.

---

### Task 9: Panel "Redes" en el editor de bloques

**Files:**
- Create: `assets/js/editor-panel.js`, `assets/css/editor.css`
- Modify: `src/EditorIntegration.php` (`enqueue_block_editor_assets`)

**Interfaces:**
- Consumes: rutas de Task 8; metas de Task 5.
- Produces: `EditorIntegration::enqueue_block_assets(): void` — encola solo si el tipo del post está en `post_types()`; datos en `wp_add_inline_script( 'voceador-editor-panel', 'window.voceadorEditor = ' . wp_json_encode( … ), 'before' )` con `{ postId, taxonomies: list<{slug, restBase}>, pollInterval: 10000, pollMax: 300000, debounce: 800 }`.

Comportamiento (spec 5.4): texto social con contador y aviso si supera el `max_length` de algún canal; "No publicar en redes"; casillas de canales marcadas según `selected`, que al cambiar guardan `_voceador_channels` y un botón "Volver a las reglas" que lo vacía; vista previa por canal con avisos traducidos por código; estado por canal con "Reintentar", "Reintentar comentario" y "Actualizar en Facebook" (con `window.confirm` mostrando la vista previa) según `can_*`; consulta periódica mientras `pending`; con `locked` todo el formulario de solo lectura y la nota "Ya se publicó en redes; los cambios aquí no se vuelven a publicar".

- [ ] **Step 1:** Implementar el script con `wp.element.createElement`, `wp.data.useSelect( 'core/editor' )` para título, extracto, contenido, metas, estado y términos (`getEditedPostAttribute( restBase )`), `wp.data.useDispatch( 'core/editor' ).editPost( { meta } )`, `wp.apiFetch` y `wp.compose.useDebounce` (o `setTimeout`) para la vista previa.
- [ ] **Step 2:** Test PHP en `EditorIntegrationTest`: `test_block_assets_enqueued_only_for_configured_post_types` (con `set_current_screen` y `do_action( 'enqueue_block_editor_assets' )`, el handle está en cola y el inline script contiene `voceadorEditor`).
- [ ] **Step 3:** `npm run test`, `npm run test:multisite`, `npm run lint` en verde.
- [ ] **Step 4:** Verificación manual local (wp-env, `http://localhost:8888`): el panel aparece en Entradas, la vista previa cambia al escribir, "No publicar" y las casillas se guardan al actualizar. Capturas en el PR.
- [ ] **Step 5:** Commit `feat: panel Redes en el editor de bloques`.

---

### Task 10: Meta box del editor clásico

**Files:**
- Create: `assets/js/classic-box.js`
- Modify: `src/EditorIntegration.php`
- Test: `tests/phpunit/EditorIntegrationTest.php`

**Interfaces:**
- Produces: `EditorIntegration::add_meta_box(): void` (solo si `! use_block_editor_for_post_type( $type )`), `render_meta_box( \WP_Post $post ): void`, `save_meta_box( int $post_id ): void` en `save_post` con nonce `voceador_meta_box` y `edit_post`, que ignora la entrada si `is_locked()`.

- [ ] **Step 1: Tests**: `test_save_meta_box_requires_nonce_and_capability`, `test_save_meta_box_ignored_when_locked`, `test_save_meta_box_stores_message_skip_and_channels`.
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar PHP y el JS (lee `#title`, `#excerpt`, el textarea, las casillas de categorías `#categorychecklist` y etiquetas `#tax-input-post_tag`, llama a preview/status con `wp.apiFetch`).
- [ ] **Step 4:** Ejecutar → PASA; suites y lint.
- [ ] **Step 5:** Verificación manual local con el editor clásico activado (`add_filter( 'use_block_editor_for_post', '__return_false' )` en un mu-plugin temporal de wp-env, que no se commitea).
- [ ] **Step 6:** Commit `feat: meta box Redes para el editor clásico`.

---

### Task 11: Pantalla de Ajustes

**Files:**
- Create: `src/Admin/SettingsPage.php`, `assets/js/settings.js`
- Modify: `src/Plugin.php`, `src/Settings.php` (`without_path`)
- Test: `tests/phpunit/SettingsPageTest.php`

**Interfaces:**
- Consumes: `Settings`, `ChannelRepository::update( $id, array( 'settings' => … ) )`, `Templates::placeholders()`, ruta `preview` con `form`.
- Produces:
  - `Admin\SettingsPage implements Registrable`, submenú `voceador-settings` bajo `Admin\ConnectionsPage::SLUG`, capacidad `voceador_manage`, guardado por `admin-post.php?action=voceador_save_settings` con nonce.
  - `SettingsPage::sanitize_general( array $input ): array` → árbol parcial `{ rules: {post_types, include, exclude}, templates: {caption, comment, social_fallback, utm, max_length}, execution: {comment_enabled} }`.
  - `SettingsPage::sanitize_channel( array $input ): array` → solo las claves cuyo `inherit[<ruta>]` no está marcado; incluye `rules.enabled`.
  - `Settings::without_path( array $tree, string $path ): array` — quita una ruta y poda ramas vacías.

Comportamiento (spec 5.1): sección general, sección por canal con "Personalizar" (cada campo con casilla "Heredar", marcada por defecto), ayuda de marcadores, selector de las últimas 10 notas publicadas y vista previa con los valores del formulario sin guardar.

- [ ] **Step 1: Tests**: `test_sanitize_general_rejects_unknown_post_types_taxonomies_and_terms`, `test_sanitize_general_keeps_multiline_templates_as_plain_text`, `test_social_fallback_accepts_only_known_sources_in_order`, `test_channel_inherit_removes_key_and_custom_sets_it` (guardar personalizado y luego heredar → `channels.settings` sin esa ruta), `test_save_requires_manage_capability_and_nonce`, `test_render_lists_placeholders_and_channels`.
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar PHP y el JS (recoge el formulario, llama a `preview` con `form` y la nota elegida, pinta caption/comentario/avisos por canal; habilita/deshabilita campos según "Heredar").
- [ ] **Step 4:** Ejecutar → PASA; suites y lint.
- [ ] **Step 5:** Verificación manual local de guardar, heredar y vista previa.
- [ ] **Step 6:** Commit `feat: pantalla de Ajustes con reglas y plantillas por canal`.

---

### Task 12: Pendientes de la fase 2

**Files:**
- Create: `src/Admin/Messages.php`
- Modify: `src/Admin/ConnectionsPage.php`, `src/Admin/SettingsPage.php`, `src/TokenManager.php`, `src/Channels/HealthReport.php`, `src/CLI.php`
- Test: `tests/phpunit/ConnectionsPageTest.php`, `tests/phpunit/AdminPostHandlersTest.php`, `tests/phpunit/TokenManagerTest.php`, `tests/phpunit/CLITest.php`

**Interfaces:**
- Produces:
  - `Admin\Messages::text( string $id ): ?string` — mapa id → texto traducible; `Admin\Messages::url( string $base, string $id, string $type = 'success' ): string` añade `voceador_msg=<id>` o `voceador_error=<id>`. Las páginas solo muestran textos de ids conocidos.
  - `HealthReport::to_array(): array` — misma forma que hoy (`valid`, `message`, `scopes`, `missing_scopes`, `expires_at`, `type`), usada por `TokenManager` y `ConnectionsPage`.
  - `wp voceador channels check [<id>] [--all] [--format=<table|json|csv|yaml>]`.

- [ ] **Step 1: Tests**: `test_unknown_message_id_is_not_rendered` (un `voceador_msg=<script>` no aparece), redirecciones de los handlers con ids, `test_health_report_to_array_shape`, `test_channels_check_accepts_format_json`.
- [ ] **Step 2:** Ejecutar → FALLA.
- [ ] **Step 3:** Implementar y sustituir todos los usos de mensajes reflejados y del array duplicado.
- [ ] **Step 4:** Ejecutar → PASA; suites, lint y `npm run check:plugin` limpios.
- [ ] **Step 5:** Commit `refactor: ids de mensaje, HealthReport::to_array y --format en channels check`.

---

### Task 13: Documentación, empaquetado y validación en staging

**Files:**
- Modify: `README.md` (estado de la fase 3, Ajustes, panel, marcadores), `readme.txt`, `languages/voceador.pot`, `.distignore` (si hace falta para `assets/`)

- [ ] **Step 1:** Actualizar README y `readme.txt`; `npm run i18n`; `npm run build:zip` y comprobar con `unzip -l build-zip/voceador.zip` que incluye `assets/js/*.js` y no `tests/` ni `node_modules/`.
- [ ] **Step 2:** `npm run test`, `npm run test:multisite`, `npm run lint`, `npm run check:plugin` en verde. Commit `docs: fase 3 en el README y traducciones`.
- [ ] **Step 3 (con el usuario):** Confirmar que Blog2Social no publica en la Página de prueba. Desplegar el ZIP en staging.
- [ ] **Step 4:** Criterio de cierre en staging, con capturas: (a) nota nueva sin tocar el panel → la vista previa justo antes de publicar coincide carácter por carácter con lo publicado y con el comentario; (b) nota con un canal elegido a mano fuera de las reglas → publica solo ahí; (c) "No publicar en redes" marcado en el mismo clic de publicar → no publica; (d) nota publicada → panel bloqueado; "Actualizar en Facebook" cambia el texto (si la Task 1 lo validó).
- [ ] **Step 5:** Abrir el PR de `fase-3/reglas-plantillas-editor` a `main` con el resumen y las capturas; no fusionar sin el visto bueno del usuario.
