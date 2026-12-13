# Spike de la fase 3: edición de publicaciones ya hechas (Task 1)

Fecha: 2026-12-10. Graph API v26.0, Página de prueba conectada por OAuth (token de Página con `pages_manage_posts` y `pages_manage_engagement`). Publicación de foto creada por Voceador con `POST /{page-id}/photos`.

| Operación | Llamada | Resultado |
| --- | --- | --- |
| Editar el texto de una publicación de foto | `POST /{page-post-id}` con `message` (el `remote_id` `{page}_{post}` que guarda Voceador) | `{"success":true}`; `GET /{page-post-id}?fields=message` devuelve el texto nuevo |
| Editar un comentario de la Página | `POST /{comment-id}` con `message` (el `remote_comment_id`) | `{"success":true}`; el texto cambia |
| Leer `object_id` de la publicación | `GET /{page-post-id}?fields=object_id` | Error #12: campo obsoleto desde v3.3. No usarlo |

Ambas ediciones se revirtieron al texto original tras comprobarlas.

Conclusión: la Task 7 se implementa completa. `FacebookPageAdapter::update_text()` usa `POST /{remote_id}` con `message` y `update_comment()` usa `POST /{remote_comment_id}` con `message`. Ambas respuestas son `{"success":true}`, sin `id`: el `RemoteResult` debe construirse con el id de entrada.
