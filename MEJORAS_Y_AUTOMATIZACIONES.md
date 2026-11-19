# Teko Social: análisis, mejoras y automatizaciones

Análisis hecho sobre el código (backend Laravel 13 + frontend Next.js), sin ejecutar la app en producción.
Marca: ✅ hecho en esta entrega · 🔜 propuesto.

## 1. Lo que ya existe

| Área | Funciones |
|---|---|
| Planificación | Feed visual con arrastrar y soltar, borradores, campañas con color y perfil, carruseles (ver, unir, separar, disolver), importar carpetas, vista previa estilo Instagram, calendario mes/semana, duplicar y mover posts |
| Publicación | Publicar ahora, programar, programación por rango ("Múltiples"), publicador automático por cron |
| Comunidad | Inbox unificado IG + FB, comentarios (responder, ocultar, borrar), reglas de palabras clave (moderación y prioridad) |
| Analítica | Perfil, estadísticas, audiencia, horas activas, insights por publicación |
| Cuenta | Login, Touch ID / passkeys, perfil, almacenamiento Cloudinary, buscador, notificaciones, manual de ayuda |
| **IA (nuevo)** | ✅ Servidor MCP con 23 herramientas y conexión desde Configuración |

## 2. Seguridad (prioridad máxima)

| Hallazgo | Estado |
|---|---|
| `POST /api/debug/migrate` era público y ejecutaba `migrate:fresh`: **cualquiera podía borrar toda la base de datos** | ✅ eliminado |
| `/api/debug/db` (exponía rutas y tablas) y `/api/debug/register` (creaba usuarios saltándose el Planner) eran públicos | ✅ eliminados |
| Posts programados, campañas y subida de archivos no pedían sesión: cualquiera podía leer, crear o borrar el plan y gastar tu Cloudinary | ✅ ahora exigen sesión |
| Reconectar Meta borraba todos los tokens del usuario | ✅ ahora conserva los tokens MCP |
| Posts y campañas no tienen dueño (`user_id`): todos los usuarios ven y editan el mismo plan | 🔜 decidir: ¿espacio de equipo compartido (actual) o un plan por usuario/cliente? Si hay clientes distintos, es urgente |
| `/instagram/debug-audience` y `/instagram/debug-conversations` siguen activos | 🔜 quitarlos o limitarlos a admin |
| Rutas de Instagram/Facebook aceptan tokens por cabeceras `X-IG-Token` (modo antiguo) | 🔜 retirar el modo antiguo cuando nadie lo use |

## 3. Conexión con IA (MCP) ✅

- Endpoint `POST /api/mcp` (MCP Streamable HTTP, JSON-RPC). Cada herramienta reutiliza la API existente, así la IA pasa por la misma validación que la web.
- Tokens personales revocables desde **Configuración > Conectar con IA**, con la configuración lista para Claude Code, Claude Desktop y Cursor/otros.
- Herramientas: `get_overview`, `list_posts`, `create_post`, `update_post`, `schedule_post`, `unschedule_post`, **`auto_schedule`**, `duplicate_post`, `publish_post_now`, `delete_post`, `reorder_feed`, `list_campaigns`, `create_campaign`, `get_instagram_profile`, `get_instagram_insights`, `get_best_posting_times`, `list_recent_media`, `list_comments`, `reply_to_comment`, `hide_comment`, `list_conversations`, `get_conversation`, `send_message`.
- Ahorro de tokens: respuestas compactas (sin campos vacíos, textos recortados), un resumen inicial (`get_overview`) y automatizaciones que hacen en una llamada lo que costaría decenas.
- Límite conocido: Claude en la web (claude.ai) exige OAuth para conectores personalizados; hoy funciona con Claude Code, Claude Desktop (vía `mcp-remote`), Cursor y clientes con cabecera `Authorization`. 🔜 Añadir OAuth para claude.ai.

## 4. Automatizaciones propuestas (lo que Meta no da)

Ordenadas por impacto para el usuario.

| # | Automatización | Qué hace | Esfuerzo |
|---|---|---|---|
| 1 | **Autoprogramar en la web** | Botón "Programar automáticamente": elige días y horas (o "mejores horas" según tu audiencia) y reparte todos los borradores de una campaña. Ya existe la lógica (`auto_schedule`) | Bajo |
| 2 | **Mejores horas automáticas** | Sugerir y usar las horas de mayor actividad de tus seguidores al programar | Bajo |
| 3 | **Respuestas automáticas por palabra clave** | En DM y comentarios: si escriben "precio", "info", "link", responder con una plantilla (dentro de la ventana de 24 h) | Medio (requiere webhooks de Meta) |
| 4 | **Bandeja con IA** | Resumir conversaciones, clasificar (venta, soporte, spam) y proponer respuesta con un clic | Medio |
| 5 | **Generar textos con IA** | Botón en el editor: caption, hashtags y llamado a la acción a partir de la imagen y la campaña, en el tono de la marca | Medio |
| 6 | **Reciclar contenido** | Volver a programar los posts con mejor rendimiento cada X semanas, con texto variado | Medio |
| 7 | **Alertas inteligentes** | Avisar si un post falló, si un comentario tiene palabras de alerta, si un post rinde muy por encima o por debajo de la media, o si se acerca una fecha de campaña sin posts | Bajo-medio |
| 8 | **Reintento automático** | Si una publicación falla por un error temporal de Meta, reintentar con espera progresiva y avisar solo si falla de nuevo | Bajo |
| 9 | **Plantillas de campaña** | Crear una campaña con su calendario tipo (ej. "Lanzamiento 7 días": teaser, revelación, testimonios, cierre) | Bajo |
| 10 | **Primer comentario automático** | Publicar hashtags o un enlace como primer comentario al publicar | Bajo |
| 11 | **Informe semanal** | Resumen por correo: crecimiento, mejores posts, mensajes pendientes, lo programado para la semana | Medio |
| 12 | **Competencia** | Seguimiento de cuentas profesionales de la competencia (seguidores, ritmo, mejores posts) con Business Discovery | Medio |
| 13 | **Aprobaciones** | Flujo borrador → revisión → aprobado para equipos o clientes | Medio |
| 14 | **Biblioteca de medios** | Todas las imágenes subidas en un solo lugar, con búsqueda y reutilización | Medio |

## 5. Mejoras de facilidad de uso

- **Acciones masivas** en el feed y el calendario: seleccionar varios y mover a campaña, programar, duplicar o eliminar.
- **Atajos de teclado** (N nuevo borrador, P programar, ⌘K buscar, ← → mover).
- **Deshacer** en lugar de solo confirmar (toast "Post eliminado · Deshacer" durante 7 s).
- **Arrastrar del feed al calendario** para programar.
- **Estados vacíos con siguiente paso** claro en cada pantalla ("No hay borradores → Importar carpeta").
- **Onboarding guiado** la primera vez: conectar cuentas → crear campaña → importar → programar.
- **Comprobaciones antes de programar**: ratio de imagen, tamaño, límite de 2.200 caracteres y 30 hashtags, carrusel de 2-10.
- **Vista previa también en Publicar** (hoy solo está en el feed).

## 6. Rendimiento y fiabilidad

- Cachear el perfil, los insights y las conversaciones de Meta unos minutos (cada pantalla vuelve a pedirlos).
- Cola de trabajos (Laravel Queues) para publicar y subir archivos, en vez de hacerlo dentro de la petición.
- Webhooks de Meta para mensajes y comentarios en tiempo real, en lugar de consultar cada 30 s.
- Pruebas automáticas de las rutas críticas (publicar, programar, MCP) en CI antes de desplegar.
- Arreglar el despliegue automático de Vercel desde GitHub (hoy se despliega a mano con el CLI).

## 7. Siguiente paso recomendado

1. Decidir el modelo de datos de la sección 2 (plan compartido o por usuario).
2. Automatizaciones 1, 2, 7 y 8: alto impacto y poco esfuerzo, reutilizan lo que ya existe.
3. Después, 5 y 4 (IA para textos y bandeja), que son las que más diferencian el producto.
