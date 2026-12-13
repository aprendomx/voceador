# Fase 3 — Reglas, plantillas e integración con el editor

Fecha: 2026-12-10. Complementa la sección 7 de [el diseño general](2026-09-21-voceador-design.md); donde este documento y aquel difieran, manda este para la fase 3.

## 1. Intención

Hoy, en microfono.mx, la redacción no tiene un flujo para redes: alguien pega a mano en Facebook el enlace de la nota con su extracto, cuando se acuerda. Voceador ya publica solo (fases 1b y 2), pero con reglas mínimas (solo por tipo de contenido), cuatro marcadores de plantilla y sin ninguna pantalla para configurarlo: todo se cambia por código.

La fase 3 hace que **cada nota salga sola, bien redactada para redes, sin que nadie tenga que intervenir**, y que quien quiera intervenir en una nota concreta pueda hacerlo desde el editor y vea exactamente lo que se va a publicar. También hace que un sitio que replique el plugin pueda configurarlo sin tocar código.

## 2. Objetivos, no objetivos y antiobjetivos

**Objetivos**

1. Pantalla **Ajustes** (junto a Conexiones) con valores generales de reglas y plantillas, y por canal un "Personalizar" que sobrescribe solo lo que se toque.
2. **Reglas** completas: tipos de contenido, inclusión/exclusión por categorías, etiquetas y taxonomías personalizadas, y canal activado o no en las reglas.
3. **Plantillas** completas: todos los marcadores del prompt salvo `{link_in_bio_text}`, cadena de fallback del texto social configurable, UTM por canal, límite de longitud, comentario activado o no.
4. **Panel "Redes"** en el editor de bloques y **meta box** equivalente en el clásico: texto social, contador, "No publicar en redes", canales preseleccionados según las reglas, vista previa del texto final y estado por canal tras publicar.
5. REST interno `voceador/v1` de **vista previa** y **estado** (y acciones de reintento, ver 6.6).
6. Pendientes de la revisión de la fase 2 (sección 8).

**Criterio de cierre (en staging, microfono.mx):** la vista previa del panel coincide carácter por carácter con lo publicado en la Página; una nota con canales elegidos a mano ignora las reglas; "No publicar en redes" marcado al publicar impide la publicación.

**No objetivos (van en fases posteriores)**

- Retrasos, reintentos, backoff, imagen y comportamiento sin imagen en la pantalla de Ajustes (fase 7). Siguen con sus valores por defecto y su ajuste por código.
- Mapa etiqueta→hashtag, máximo de hashtags y lista de exclusión (fase 4, Instagram).
- Texto separado para Instagram y "usar el mismo texto" (fase 4). En esta fase hay un solo texto social.
- Miniatura del recorte de Instagram (fase 5).
- Visibilidad del panel por rol y campos visibles configurables (más adelante).
- Interfaz para los defaults de red en Multisite (`voceador_network_defaults`): siguen existiendo, sin pantalla.
- Reels: fase propia tras Instagram. Esta fase solo garantiza que reglas, ajustes y panel funcionen con cualquier tipo de contenido configurado, no solo `post`, porque los reels probablemente serán un tipo de contenido propio.

**Antiobjetivos (fracaso aunque funcione)**

- Que el panel exija algo para que la nota salga: sin tocarlo, la nota se publica con los valores generales.
- Que la vista previa difiera de lo publicado.
- Que se publique dentro de la petición que guarda el post.
- Que una decisión tomada en el editor al publicar (no publicar, canales a mano, categorías) se ignore porque se evaluó antes de guardarse.
- Que configurar un canal obligue a repetir todos los valores generales.

## 3. Restricciones

- PHP 8.1+, WordPress 6.5+, single site y Multisite. Mismas convenciones que las fases previas: PHPCS (WPCS), Plugin Check limpio, PHPUnit single + multisite, i18n con dominio `voceador`, todo el SQL en repositorios.
- **JS sin paso de compilación** (decisión del usuario, por compatibilidad): solo los globals de WordPress (`wp.plugins`, `wp.editPost` / `wp.editor`, `wp.data`, `wp.element`, `wp.components`, `wp.apiFetch`, `wp.i18n`), declarados como dependencias del script. Sin JSX, sin `node_modules` en el ZIP.
- La lógica (reglas, plantillas, vista previa) vive en PHP y se prueba con PHPUnit; el JS solo pinta y llama al REST.
- **Momento de evaluación de las reglas.** El editor de bloques guarda por REST: `wp_update_post()` dispara `transition_post_status` **antes** de que el controlador guarde metas y términos. Evaluar las reglas ahí (como hace hoy `Trigger`) ve `_voceador_skip`, `_voceador_channels` y las categorías anteriores. Ver 6.4.
- El repositorio es público: nada de datos del staging en archivos del repo.

## 4. Enfoques considerados

| Enfoque | Qué es | Pros | Contras |
| --- | --- | --- | --- |
| **1. PHP + JS sin compilar (elegido)** | Ajustes en PHP como Conexiones; panel en JS directo con los globals de WP | Coherente con el proyecto y con el prompt; sin Node para distribuir; lógica probada con PHPUnit; máxima compatibilidad | JS del panel más verboso (sin JSX); el panel se prueba a mano en staging |
| 2. Todo React compilado (`@wordpress/scripts`) | Ajustes y panel en React con JSX | Código más cómodo, UIs más ricas | Archivos compilados en repo y ZIP; más herramientas |
| 3. Mixto | Ajustes en PHP, panel compilado | JSX solo donde ayuda | El costo de compilar por un solo panel |

El usuario eligió el 1 "para mejor compatibilidad". Si en las fases 5–6 el JS crece mucho, se reevaluará la compilación.

Para el alcance de los ajustes también se consideraron: solo pantalla general (rehacer al llegar Instagram) y sin pantalla hasta el wizard (nadie más podría usar la fase). El usuario eligió **pantalla general + "Personalizar" por canal**.

Dos decisiones sin alternativa razonable: la vista previa la calcula el servidor con la misma clase que publica (dos implementaciones divergirían), y usa los valores sin guardar del editor (si no, mostraría un texto viejo).

## 5. Comportamiento

### 5.1 Ajustes

Página "Ajustes" bajo el menú Voceador (capacidad `voceador_manage`), en PHP con el mismo estilo que Conexiones.

- **Sección general**
  - Reglas: tipos de contenido (lista de los públicos), inclusión y exclusión de términos por taxonomía (categorías, etiquetas y taxonomías públicas de los tipos elegidos).
  - Plantillas: caption, comentario, comentario activado, cadena de fallback del texto social (orden de `message`, `excerpt`, `title`), UTM, longitud máxima (0 = sin límite).
  - Ayuda visible con la lista de marcadores y qué produce cada uno.
- **Por canal** (uno por cada canal conectado): "Personalizar" despliega los mismos campos más "Activo en las reglas". Cada campo tiene un estado "heredar" (por defecto); solo los campos que se cambian se guardan en `channels.settings`. Volver a "heredar" borra la clave. Un canal pausado se puede personalizar igual.
- Vista previa en la pantalla: un selector con las últimas notas publicadas muestra el caption y el comentario resultantes por canal con los valores del formulario (mismo endpoint de vista previa, 6.5). *Decisión de Claude: ayuda a configurar sin publicar; el prompt la pide en el wizard (fase 6) y aquí reutiliza el mismo endpoint.*
- Guardado por `admin-post.php` con nonce; sanitización estricta (tipos de contenido y taxonomías deben existir; términos por id; plantillas como texto plano multilínea; UTM como cadena de pares `clave=valor` con marcadores).

### 5.2 Reglas

Para cada canal activo, un post entra si:

1. El canal está activo en las reglas (`rules.enabled`, default `true`).
2. Su tipo de contenido está en `rules.post_types`.
3. No tiene ningún término de `rules.exclude` (la exclusión gana).
4. Para cada taxonomía con lista en `rules.include`, tiene al menos uno de esos términos (O dentro de una taxonomía, Y entre taxonomías). Sin listas de inclusión, pasa.

Precedencia que ya existe y se conserva: `_voceador_skip` → filtro `voceador_should_publish` → selección manual `_voceador_channels` (si no está vacía, sustituye a las reglas, pero solo entre canales activos) → reglas → filtro `voceador_target_channels`.

*Decisión de Claude:* "activo" aquí significa canal no pausado (`status = active`). "Activo en las reglas" (`rules.enabled = false`) solo saca al canal de la selección automática; la selección manual del editor sí puede elegirlo, y el panel lo muestra sin marcar.

Forma en ajustes: `rules.enabled` (bool), `rules.post_types` (lista), `rules.include` y `rules.exclude` (mapa `taxonomía => [term_id, …]`). Las listas reemplazan a las del nivel superior (comportamiento actual de `Settings::merge`); en los mapas de inclusión/exclusión, *decisión de Claude:* el canal que personaliza una taxonomía reemplaza la lista de esa taxonomía, y las taxonomías que no toca heredan.

### 5.3 Plantillas

Marcadores (todos limpios de HTML, shortcodes y entidades, como hoy):

| Marcador | Valor |
| --- | --- |
| `{social_message}` | Primer valor no vacío de la cadena de fallback (texto social del editor → extracto → título por defecto) |
| `{title}`, `{excerpt}` | Como hoy (extracto manual o 40 palabras del contenido) |
| `{permalink}` | Enlace permanente **con los UTM del canal** añadidos |
| `{shortlink}` | `wp_get_shortlink`, sin UTM |
| `{site_name}`, `{author}` | Como hoy |
| `{category}`, `{categories}` | Primera categoría / todas separadas por coma |
| `{tags_hashtags}` | Etiquetas como hashtags separados por espacio: se quitan espacios y signos, se conservan letras (con acentos) y dígitos, `#` delante; vacías se omiten |
| `{date}` | Fecha de publicación con el formato de fecha del sitio (*decisión de Claude: hoy está fijo en d/m/Y*) |

- UTM (`templates.utm`, default vacío): cadena tipo `utm_source=facebook&utm_medium=social&utm_campaign={channel_alias}`; admite los marcadores anteriores más `{channel_alias}` y `{channel_type}`; los valores se codifican para URL y se añaden respetando la query existente del permalink.
- Longitud máxima por canal: se recorta con `Templates::truncate` (último espacio + elipsis) y la vista previa lo avisa.
- Valores por defecto (**decisión del usuario, opción A**): `caption = "{title}\n\n{social_message}"`, `comment = "{permalink}"`, `comment_enabled = true`, fallback `message → excerpt → title`. Sin intervención sale título + extracto y el enlace en el comentario (lo que hoy hace la redacción a mano); si alguien escribe en el panel, sale título + su texto. Cambia el default actual (`{title}\n\n{excerpt}`): los sitios que no lo hayan sobrescrito pasan a usar el nuevo, con el mismo resultado mientras no se escriba texto social.
- Filtros existentes `voceador_caption` / `voceador_comment` se conservan y se aplican también en la vista previa.

### 5.4 Panel "Redes" y meta box

- **Dónde:** en todos los tipos de contenido que aparezcan en `rules.post_types` de cualquier nivel (general o algún canal). Los metas `_voceador_message_fb`, `_voceador_skip`, `_voceador_channels` se registran con `register_post_meta` (`show_in_rest`, `single`, `auth_callback` con `edit_post`) para esos tipos. Exponer metas por REST exige que el tipo soporte `custom-fields`; Voceador lo añade a los tipos configurados (*a confirmar por el builder que no tiene efectos visibles indeseados en el editor*).
- **Contenido del panel:**
  - Texto social (textarea) con contador de caracteres, y aviso si supera la longitud máxima de algún canal.
  - "No publicar en redes".
  - Canales: casillas con los canales activos; vienen marcadas las que las reglas eligen **con los valores actuales del editor** (tipo, categorías, etiquetas sin guardar). Si el usuario cambia alguna, se guarda la selección manual en `_voceador_channels`; un botón "Volver a las reglas" la vacía.
  - Vista previa por canal: caption y comentario finales, con avisos (texto recortado, comentario que se saltará por falta de permiso `pages_manage_engagement`, nota sin imagen destacada con `image.no_image = skip`). Se refresca con un retraso tras dejar de escribir (*decisión de Claude: ~800 ms*).
  - **Vista previa antes de publicar:** para un borrador, el contexto simula lo que tendrá la nota al publicarse: permalink final (`get_sample_permalink` con el slug actual), fecha (la programada o "ahora") y estado `publish`; `{shortlink}` y UTM se calculan sobre eso. Si el slug aún puede cambiar, la vista previa marca el enlace como provisional (aviso `provisional_link`). *Decisión de Claude.* El criterio de cierre se comprueba comparando la vista previa inmediatamente antes de publicar con lo publicado.
  - Estado por canal tras publicar: pendiente / publicado (enlace al post en Facebook) / fallido (mensaje) / comentario publicado o fallido, con botón "Reintentar" donde aplique. Mientras haya trabajos pendientes, se consulta el estado cada pocos segundos durante unos minutos (*decisión de Claude: cada 10 s, hasta 5 min*).
- **Nota ya publicada (decisión del usuario: bloquear):** tras la primera publicación (`_voceador_first_published`), el texto social, "No publicar" y los canales quedan de solo lectura con la nota "Ya se publicó en redes; los cambios aquí no se vuelven a publicar". Editar la nota nunca crea trabajos nuevos. Siguen disponibles el estado, "Reintentar" y la acción de 5.6.
- **Editor clásico:** meta box con los mismos campos; la vista previa y el estado usan los mismos endpoints con un JS pequeño sin compilar que lee los campos del formulario. Los valores se guardan en `save_post` con nonce y `edit_post`.

### 5.5 Momento de evaluación (corrige el disparador)

- El disparador deja de evaluar reglas en `transition_post_status`. Ahí solo anota que el post pasó a publicado (respetando `publish_scheduled`, `publish_republished` y `_voceador_first_published` como hoy).
- La evaluación y el encolado ocurren en `wp_after_insert_post`, que WordPress dispara tras guardar metas y términos, también en las peticiones REST del editor de bloques y en el editor clásico. Para publicaciones programadas (`future → publish` por cron) y cambios por código, ese mismo hook también se dispara.
- Salvaguarda en la ejecución: para trabajos de origen `auto`, `Publisher` vuelve a comprobar antes de publicar que el post no tenga `_voceador_skip` y que el canal siga entre los elegidos (reglas o selección manual); si no, marca el trabajo como `skipped` con motivo. Así, un "No publicar" marcado durante el retraso (30 s por defecto) también se respeta. Los trabajos `manual`/`cli` no se revalidan.

### 5.6 Corregir lo ya publicado

El usuario pidió poder corregir una publicación si la red lo permite por su referencia. Verificado al diseñar (Graph API, documentación de Pages): una publicación de Página se edita con `POST /{page-post-id}` y el campo `message`; un comentario de Página, con `POST /{comment-id}` y `message` (`pages_manage_engagement`). Instagram no documenta editar el caption de un medio publicado (solo `comment_enabled`).

- En el panel, por cada canal con trabajo publicado: botón **"Actualizar en Facebook"**, que vuelve a generar caption y comentario con los valores actuales de la nota (la vista previa muestra antes qué quedará) y los envía como edición usando `remote_id` y `remote_comment_id`. Nunca automático: solo al pulsarlo, con confirmación.
- Contrato del adaptador: nuevo método opcional para editar texto publicado (y su comentario); los adaptadores que no lo soporten (Instagram, fase 4) lo declaran y el panel no muestra el botón.
- Se registra en el log (`post_updated` / `comment_updated`) y en el trabajo (fecha de la última edición).
- **Riesgo a resolver al empezar el plan:** la documentación no confirma qué campo se edita en una publicación de **foto** (el `remote_id` guardado es el id de publicación `{page}_{post}` que devuelve `/photos`). La primera tarea del plan prueba la edición en staging con la publicación de prueba de Micrófono; si Meta la rechaza, esta sección se reduce a bloquear y se avisa al usuario.

## 6. Piezas técnicas

### 6.1 `Rules`

`channels_for()` acepta, además del `WP_Post`, un contexto opcional con valores sin guardar (tipo, términos por taxonomía, skip, selección manual) para que el panel preseleccione con lo que hay en pantalla. Sin contexto, lee lo guardado. Una sola implementación sirve al disparador, a la salvaguarda y a la vista previa.

### 6.2 `Templates`

Igual: `caption()` / `comment()` aceptan el mismo contexto opcional (título, extracto, contenido, texto social, términos) que sustituye a lo guardado. Nuevos marcadores y UTM según 5.3. *El diseño del objeto de contexto (clase propia, array con forma fija) queda al builder; debe ser el mismo para `Rules` y `Templates`.*

### 6.3 `Settings`

Sin cambios de resolución (canal → sitio → red → código). Se añaden defaults: `rules.enabled = true`, `rules.include = []`, `rules.exclude = []`, `templates.utm = ''`, y se usa `execution.comment_enabled` también por canal desde la pantalla. Un método para borrar una clave de los overrides del canal ("heredar").

### 6.4 `Trigger`

Según 5.5. Conserva la idempotencia de `create_if_absent` (clave única post+canal), porque `wp_after_insert_post` puede dispararse más de una vez en una misma publicación.

### 6.5 REST `voceador/v1`

| Ruta | Capacidad | Entrada | Salida |
| --- | --- | --- | --- |
| `POST posts/{id}/preview` | `edit_post` | Valores sin guardar opcionales: `title`, `excerpt`, `content`, `message`, `skip`, `channels`, `terms` (`taxonomía => [ids]`), `post_type`; y opcionalmente `settings` (overrides de formulario, solo con `voceador_manage`, para la vista previa de Ajustes) | Por canal activo: `selected` (según reglas o manual), `caption`, `comment` (o `null` si desactivado), `warnings[]` (códigos + texto), `max_length` |
| `GET posts/{id}/status` | `edit_post` | — | Por trabajo: canal, `status`, `comment_status`, `remote_url`, mensaje de error, fechas |
| `POST posts/{id}/channels/{cid}/retry` · `retry-comment` | `edit_post` | — | Resultado y estado actualizado |
| `POST posts/{id}/channels/{cid}/update` | `edit_post` | — | Edita en la red el texto y el comentario ya publicados (5.6) |

- *Decisión de Claude:* los reintentos desde el editor cuentan como origen `manual` (no pasan por la salvaguarda de 5.5, porque el usuario los pidió explícitamente) y **no** publican en la petición REST: liberan el trabajo para que lo tome la cola enseguida y responden con el estado; el panel lo sigue con su consulta periódica.
- Las rutas de canales (`GET channels`, `check`, `pause`, `resume`) del diseño general **no** entran en esta fase (las cubre la pantalla de Conexiones).
- Los avisos usan códigos estables (`truncated`, `comment_missing_permission`, `no_image_skip`, `comment_disabled`) para que el JS los muestre traducidos.

### 6.6 Acciones manuales desde el editor

*Decisión de Claude:* incluir "Reintentar" y "Reintentar comentario" en el panel porque la lógica ya existe (`CLI::retry`) y sin ellas el estado "fallido" no tiene salida desde el editor. "Publicar ahora" manual queda fuera.

### 6.7 Assets

`assets/js/editor-panel.js` (bloques), `assets/js/classic-box.js` (clásico), `assets/js/settings.js` (vista previa y "heredar" en Ajustes) y un CSS mínimo. Cargados solo en sus pantallas, con `wp_set_script_translations`. *Nombres y reparto exacto quedan al builder.*

## 7. Pruebas y verificación

- PHPUnit (single + multisite): reglas (cada combinación de 5.2, precedencias, contexto sin guardar), plantillas (cada marcador, UTM con y sin query, fallback, longitud, limpieza), ajustes (sanitización, heredar/borrar clave), disparador (`wp_after_insert_post` con metas y términos guardados en la misma petición REST, idempotencia, salvaguarda de ejecución), REST (permisos, forma de la salida, que preview y publicación produzcan el mismo texto para el mismo post).
- Prueba de equivalencia: para un post y canal dados, el caption de `preview` es idéntico al que recibe el adaptador al publicar.
- JS: verificación manual en staging (editor de bloques y, activando el editor clásico temporalmente, la meta box), con capturas.
- Staging: verificar el criterio de cierre con la Página Micrófono (canal 7). Antes, confirmar que Blog2Social no publica en esa Página para no duplicar.

## 8. Pendientes de la fase 2 que entran

1. Cablear `Channel::has_scope()` en la publicación: si falta `pages_manage_engagement`, saltar el comentario con motivo claro (y avisarlo en la vista previa).
2. Sustituir `voceador_msg` / `voceador_error` reflejados en la URL por ids de mensaje (Conexiones y la nueva pantalla de Ajustes).
3. Un mapper compartido de `HealthReport` a array (hoy duplicado en `TokenManager::health_from()` y `ConnectionsPage::run_channel_action()`).
4. `--format` en `wp voceador channels check`.

## 9. Lo que queda al builder

- Forma exacta del objeto de contexto compartido por `Rules` y `Templates`.
- Organización de clases nuevas (p. ej. `Admin\SettingsPage`, `EditorIntegration`, `Rest\…`) y del JS, siempre respetando las capas del diseño general.
- Detalles de maquetación de la pantalla de Ajustes y del panel, dentro de los componentes estándar de WordPress.
- Orden de las tareas del plan, con la corrección del disparador (5.5) temprano porque las demás piezas dependen de ella.
- Verificar en la documentación de WordPress el orden de hooks del controlador REST de posts y de `wp_after_insert_post` antes de implementar 5.5.
