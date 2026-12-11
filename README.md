# Voceador

**Voceador – Autopublicación de notas en redes sociales** es un plugin de WordPress que anuncia automáticamente en Páginas de Facebook y cuentas de Instagram cada nota que se publica por primera vez en un sitio de noticias.

> Estado: fase 3 completada (0.3.0): pantalla de Ajustes con reglas y plantillas por canal, panel "Redes" en el editor y actualización del post publicado en Facebook. Antes: conexión con Facebook por OAuth, credenciales cifradas y revisión diaria de la salud de los tokens (fase 2). Falta Instagram, el wizard de instalación y los ajustes de ejecución.

## Documentación

- [Diseño de arquitectura y esquema de datos](docs/superpowers/specs/2026-09-21-voceador-design.md)
- [Prompt original de requisitos](docs/prompt-original.md)

## Requisitos

PHP 8.1+, WordPress 6.5+ (single site o Multisite).

## Configurar la app de Meta

Cada sitio usa su propia app de Meta. En modo desarrollo no hace falta la revisión de Meta mientras quien conecta tenga un rol en la app y administre las Páginas.

1. Crea la app en Meta for Developers con el caso de uso **"Administrar todos los aspectos de tu página"**. Funciona tanto con las apps de tipo Empresa (Inicio de sesión con Facebook para empresas) como con el Login clásico.
2. En ese caso de uso, deja en "Listo para la prueba" `pages_show_list`, `pages_read_engagement`, `pages_manage_posts`, `pages_manage_engagement` y **`pages_read_user_content`**. Voceador no pide este último, pero Meta lo añade como dependencia de `pages_manage_engagement` y, si falta, la ventana de login falla con "Invalid Scopes: pages_read_user_content". Si administras Páginas desde un portafolio comercial, añade también `business_management`.
3. Registra la URI de redirección **exacta** que muestra Voceador → Conexiones en "URI de redireccionamiento de OAuth válidos": en Inicio de sesión con Facebook → Configuración o, en las apps de tipo Empresa, Inicio de sesión con Facebook para empresas → Configurar.
4. Pega el App ID y el App Secret en Voceador → Conexiones. Si alguna Página está en un portafolio comercial, marca "Mis Páginas están en un Business Manager": sin `business_management`, Facebook no la incluye en `me/accounts` y no aparece en la lista.
5. Pulsa "Conectar con Facebook", autoriza las Páginas en la ventana de Meta y marca en Voceador las que quieres conectar.

## Ajustes, reglas y plantillas

Voceador → Ajustes tiene una sección general y, por cada canal, un bloque "Personalizar" con la opción "Heredar" para volver a lo general. Cada canal hereda de la configuración del sitio, la de la red (en Multisite) y los valores por defecto, en ese orden.

- **Reglas:** activar o no la publicación, tipos de contenido y términos a incluir o excluir.
- **Plantillas:** una para el pie de la foto (por defecto `{title}` + línea en blanco + `{social_message}`) y otra para el comentario (por defecto `{permalink}`).
- **Texto social de respaldo:** el orden en que se busca el texto cuando la nota no trae uno propio (por defecto mensaje, extracto, título).
- **UTM, longitud máxima y comentario:** parámetros que se añaden al enlace, tope de caracteres y si se deja o no el comentario.
- **Vista previa:** se calcula sobre una nota publicada reciente con los valores sin guardar de la pantalla.

### Marcadores

`{title}` título del post, `{excerpt}` extracto (o las primeras 40 palabras), `{permalink}` enlace permanente con los UTM del canal, `{shortlink}` enlace corto sin UTM, `{site_name}` nombre del sitio, `{author}` autor, `{category}` primera categoría, `{categories}` categorías separadas por comas, `{tags_hashtags}` etiquetas como hashtags, `{date}` fecha con el formato del sitio, `{social_message}` texto social con respaldo en extracto y título, `{channel_alias}` alias del canal y `{channel_type}` tipo de canal.

## Panel "Redes" en el editor

En el editor de bloques aparece el panel "Redes" y en el clásico una caja con el mismo nombre:

- Texto social de la nota y la casilla "No publicar en redes".
- Selección manual de canales; "Volver a las reglas" restablece la selección automática.
- Vista previa por canal con advertencias (texto largo, sin imagen destacada, enlace provisional).
- Estado por canal, con "Reintentar", "Reintentar comentario" y "Actualizar en Facebook", que edita el texto y el comentario del post ya publicado en Facebook.
- Tras la primera publicación el panel queda bloqueado con la nota "Ya se publicó en redes; los cambios aquí no se vuelven a publicar".

Las reglas se evalúan en `wp_after_insert_post`, así que el texto, los términos y los canales elegidos en el mismo clic de publicar se respetan. La publicación nunca ocurre en la petición que guarda la nota: se encola.

## Estructura del repositorio

La raíz del repositorio es la carpeta del plugin. `readme.txt` sigue el formato de WordPress.org y `.distignore` define qué queda fuera del ZIP distribuible.

## Desarrollo

Requisitos: Docker y Node 22+. No hace falta PHP ni Composer en el host; Composer se ejecuta dentro del contenedor y solo instala herramientas de desarrollo.

El directorio del repositorio debe llamarse `voceador`.

```bash
npm install
npm run env:start              # WordPress en http://localhost:8888 (admin / password)
npm run env:stop               # detiene el entorno
npm run composer -- install    # PHPUnit y PHPCS dentro del contenedor
npm run test                   # tests en single site
npm run test:multisite         # tests en Multisite
npm run lint                   # WordPress Coding Standards
npm run lint:fix               # corrige el formato automáticamente
```

`npm run test` excluye el grupo `ms-required`; esos tests solo corren con `npm run test:multisite`.

### WP-CLI

Con el plugin activo, `wp voceador` expone estos comandos:

```bash
wp voceador channels add-facebook --page-id=<id> [--token=<page-token>] [--token-file=<ruta|->] [--alias=<alias>]
wp voceador channels list [--format=<table|json|csv>]
wp voceador channels delete <id>
wp voceador channels check [<id>] [--all] [--format=<table|json|csv|yaml>]
wp voceador publish <post_id> [--channel=<id>] [--source=<source>] [--force]
wp voceador retry <post_id> [--channel=<id>] [--comment] [--force]
wp voceador status
```

`channels add-facebook` valida el Page Access Token contra `/me` antes de guardar el canal; el token nunca se imprime ni se registra. Pásalo con `--token-file`, no con `--token`: la forma recomendada es leerlo por STDIN con `--token-file=-` para que no quede en el historial de shell ni en el log de sudo:

```bash
printf '%s' "$TOKEN" | wp voceador channels add-facebook --page-id=<id> --token-file=-
```

`--token-file=<ruta>` lee el token de un archivo; `--token` (menos recomendable) lo acepta en la propia línea de comandos.

`channels check [<id>]` revisa la salud del token de un canal o de todos, sin pausar nada: es solo informativo. Con `--all` ejecuta la misma revisión completa que el cron diario (`TokenManager::check_all()`), que sí pausa los canales cuyo token ya no sirve y añade el aviso correspondiente.

`publish` reintenta un post en los canales activos (o en uno concreto con `--channel`) y sale con código 1 si algún canal queda en `failed`; `--force` reintenta también trabajos marcados como no verificados (`unverified`). `retry` reintenta los trabajos ya existentes de un post que estén en `failed`, `skipped` o `rate_limited` (o, con `--comment`, el comentario de un trabajo ya publicado); acepta `--channel` y `--force` igual que `publish`. `status` resume canales por estado, trabajos por estado, si hay Action Scheduler o cron disponible, si la app de Meta está configurada (con su redirect URI) y los últimos eventos del log.

`npm run build:zip` genera el ZIP distribuible en `build-zip/`.

Para probar la desinstalación usa siempre `wp plugin uninstall voceador --skip-delete`: la carpeta del plugin en wp-env es este repositorio y sin ese flag WP-CLI borraría los archivos.

En la suite de tests el `Trigger` global está desenganchado; los tests que lo necesiten registran su propia instancia.

## Cifrado de credenciales

Los tokens de los canales se cifran con una clave derivada de `AUTH_KEY`/`SECURE_AUTH_KEY` (o de la constante `VOCEADOR_ENCRYPTION_KEY`, si se define; es la opción recomendada). Rotar esas salts invalida todos los canales conectados, que habrá que reconectar.

## Publicar en WordPress.org

El repositorio está preparado para enviarlo al directorio oficial: `readme.txt` en el formato requerido, `languages/voceador.pot`, Plugin Check en el CI y despliegue a SVN por etiqueta. Los pasos completos están en [docs/publicar-en-wordpress-org.md](docs/publicar-en-wordpress-org.md).

```bash
npm run check:plugin   # Plugin Check contra el paquete distribuible
npm run i18n           # regenera languages/voceador.pot
```

## Documentos legales

Meta exige que la app que conecta el plugin tenga URL públicas de política de privacidad, condiciones de servicio e instrucciones de eliminación de datos. Los textos están en `docs/legal/` y pueden publicarse tal cual (por ejemplo en GitHub Pages o en una página del sitio):

- [Política de privacidad](docs/legal/politica-de-privacidad.md)
- [Condiciones de servicio](docs/legal/condiciones-de-servicio.md)
- [Eliminación de datos](docs/legal/eliminacion-de-datos.md)

## Licencia

GPL-2.0-or-later. Ver [LICENSE](LICENSE).
