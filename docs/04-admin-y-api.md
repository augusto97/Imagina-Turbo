# 04 — Admin, API, datos y hub

## Pantallas del admin

App React montada en `admin.php?page=imagina-turbo`, con navegación lateral. Estética tipo Linear/Vercel, shadcn/ui con prefijo `itb-`, textos en español. Cada función muestra su **nivel de riesgo** (insignia verde/ámbar/roja) y su **estado de verificación**.

| Pantalla | Contenido |
|---|---|
| **Panel** | Estado general (plugin de caché detectado, Cloudflare conectado, modo seguro). Métricas clave antes/después: TTFB p75, LCP p75 móvil, tasa de aciertos del edge, memoria media por request, requests a PHP por hora, bloqueos del firewall. Alertas pendientes. |
| **Diagnóstico** | Hosting (0.25.0): servidor, panel, CloudLinux, restricciones de PHP, perfil (automático, compartido o VPS), WP-Cron y la prueba del sitio llamándose a sí mismo con qué queda limitado y qué pedir al hosting. Perfilador: ranking de plugins por costo (ms y MB) por tipo de request; fases del request; consultas; endpoints más pesados. Auditoría de `Set-Cookie` en páginas cacheables. Causas de bfcache. |
| **Módulos** | Tarjetas por módulo con interruptor, riesgo, descripción, estado de verificación y enlace a su configuración. |
| **Carga condicional** | Reglas por endpoint con su estado y evidencia (pares, tiempo y memoria con y sin la regla, la diferencia si la hubo). Candidatos del perfilador con su ahorro estimado. Editor de reglas (plugins, todos los métodos, peticiones de prueba) y experimento con progreso. Desde 0.23.0, «Editar» en cada regla: vuelve a prueba. |
| **Caché** | Adaptador activo, TTL, tags, mapa de purga, cola de purgas, recalentado (fuentes, progreso, pausa por carga), purga manual por URL/tag/todo (URL y todo también con el coordinador apagado). Caché del servidor (0.24.0): detectar Varnish o nginx, modo de Varnish (automático con Proxy Cache Purge o Breeze, directo con su dirección y «Probar», o no coordinar) y de nginx (automático con Nginx Helper o no coordinar), con avisos. Exclusiones (0.23.0): rutas y cookies que nunca se cachean y TTL de los estáticos en el edge. |
| **Cloudflare** | Conexión del token (asistente), zona y plan, ajustes de zona, reglas propias y de terceros (solo lectura), **diff** de cambios propuestos, aplicar, historial de snapshots con revertir, deriva detectada. Desde 0.23.0, «Dejar de gestionar» una regla modificada a mano y «Volver a gestionar». |
| **Firewall** | Reglas del edge que se proponen (ataques en la URL, superficie de WordPress, escáneres, combinaciones de filtros, países) y límite de peticiones a login y checkout. Desde 0.23.0, editables: acción de cada regla, países, cantidad, ventana y bloqueo del límite y rutas extra, excepciones de IP y de ruta (con «Agregar mi IP») y la lista de escáneres; sus cambios pendientes en la zona con el mismo ciclo de aplicar y snapshot que Cloudflare; eventos de las últimas 24 h por regla; verificación de origen cerrado e IP real; reglas en `.htaccess` con respaldo y autoprueba. |
| **WooCommerce** | Carrito por Store API (selectores del mini-carrito, prueba en vivo), cookies neutralizadas, páginas excluidas, geolocalización. |
| **Navegación** | Modo y anticipación (prerender con confirmación), prefetch predictivo, respaldo para Safari y Firefox, View Transitions, prioridad LCP, fachadas y muestra del RUM. Resumen de navegación (especuladas, bfcache), Core Web Vitals p75 por plantilla y dispositivo, lo que el RUM decidió (páginas predichas, imagen LCP) y causas de bfcache con las páginas propias que salen con no-store. |
| **Assets** | Gestor por ruta (vista tipo script manager): previsualización solo para el admin, reglas con su estado (editables desde 0.23.0), inventario de una página (origen, tamaño, dependientes, pie) y sugerencias de formularios, sliders y WooCommerce. |
| **Ajustes rápidos** | Escudo del servidor (interruptores, intervalos de Heartbeat, límite de filtros, prueba como visitante), guía de cron del sistema, ajustes con interruptor y riesgo (confirmación para moderados e invasivos) y migración desde Perfmatters. |
| **Base de datos** | Auditoría (autoload, opciones de plugins inactivos, transients, Action Scheduler, revisiones, postmeta huérfano, HPOS, índices, tablas más grandes), acciones con respaldo, lotes restaurables y limpieza programada. Desde 0.27.0: aviso de restos de infecciones con sus URLs, opciones de plugins y temas desinstalados agrupadas por origen (quitar del autoload o borrar los grupos confirmados) y opciones grandes sin dueño con vista previa. |
| **Flota** | Plantilla del hub (nombre, versión, lo ignorado), desviaciones con su riesgo, aplicar con confirmación, autorización para los lotes del hub con su endpoint, snapshots con revertir. |
| **Compatibilidad** | Plugins/tema detectados, reglas de la matriz aplicadas, conflictos y solapamientos, versión de la matriz y firma. |
| **Registro** | Todos los eventos: cambios, aplicaciones, reversiones, modo seguro, errores de API. Filtros y exportación. |
| **Avanzado** | Kill switch, cookie de bypass para el admin actual, exportar/importar ajustes (sin token; desde la 0.21.2 la importación no cambia `ai_write`, `fleet_remote`, `hub_url` ni `turnstile_verified`, y no enciende módulos que no son seguros: responde cuáles quedaron en `skipped`), conexión con el hub, licencia (Imagina Updater), modo depuración, asistentes de IA (habilidades registradas y «Permitir cambios», `ai_write`). |

En todas las pantallas (0.23.0): botón «Purgar caché» arriba a la derecha (purga todo con confirmación) y, en la barra de administración de WordPress, el menú «Turbo» con «Purgar esta página» (en el sitio), «Purgar toda la caché» y «Abrir Imagina Turbo». Los enlaces van a `admin-post.php?action=itb_purge` con nonce, el permiso del admin del plugin y una URL de este sitio (mismo host y puerto); la purga queda en el registro.

Reglas de UX:
- Ningún cambio sensible se aplica sin mostrar antes qué va a cambiar.
- Todo botón destructivo pide confirmación y ofrece la reversión.
- Las métricas siempre muestran la fuente (RUM, origen, Cloudflare) y el periodo.

## Endpoints REST del admin

Namespace `imagina-turbo/v1`. Todos requieren `manage_options` (o la capacidad propia `itb_manage`, asignada a administradores) y nonce `wp_rest`. Validación con esquemas de argumentos de WordPress.

| Método | Ruta | Uso |
|---|---|---|
| GET | `/status` | Estado general, entorno detectado, alertas |
| GET / PUT | `/modules` · `/modules/{id}` | Leer/cambiar estado y ajustes de un módulo |
| GET | `/profiler/summary` · `/profiler/plugins` · `/profiler/routes` | Datos del perfilador (`period`: 1h, 24h, 48h desde muestras; 7d, 30d desde agregados · `type`: tipo de request) |
| GET | `/profiler/workers` | Trabajadores PHP ocupados (48 h de muestreo aleatorio): media, hora pico, procesos del servidor si LiteSpeed los expone (`LSAPI_CHILDREN`) y qué rutas ocupan el tiempo |
| GET | `/diagnostics/platform` | Ajustes de Elementor, WoodMart, WooCommerce (caché de pedidos HPOS, tabla de atributos), caché de objetos e índices, con recomendación. Desde 0.28.0, la primera fila del servidor es la versión de PHP (`php_version`) con su fin de soporte. Solo lectura |
| GET | `/profiler/per-visit` | Peticiones AJAX, REST y Store API de visitantes sin sesión (48 h de muestreo aleatorio): por día, CPU por día y, con datos del RUM, por página vista; regla de carga condicional y qué hacer |
| PUT / POST | `/profiler/settings` · `/profiler/intensive` | Tasa de muestreo · muestreo intensivo de 15 min |
| GET · PUT | `/verifier` | Verificador externo (0.20.0): configuración (URL, id, estado de la clave), páginas que se prueban, bloque para `sites.json` y últimas corridas · guardar `{url, site, new_key}` (la primera vez, o con `new_key`, devuelve la clave nueva una sola vez) |
| GET · POST · GET · POST | `/verifier/health` · `/verifier/runs` · `/verifier/runs/{id}` · `/verifier/baseline` | Prueba de conexión · pedir una corrida con las páginas clave (`lighthouse`) · resultado · tomar sus capturas como referencia visual. Todo firmado hacia el verificador; 502 si no responde |
| GET · POST | `/diagnostics/images` · `/diagnostics/images/scan` | Auditoría de imágenes (0.19.0): último escaneo, estado de EWWW, optimizadores activos y recomendaciones · avanzar el escaneo de la biblioteca (8 s por paso; `restart: true` empieza de cero). Solo lectura sobre los medios y el optimizador |
| GET / POST | `/diagnostics/audit` | Última auditoría de cacheabilidad · ejecutarla ahora (loopback) |
| GET / PUT / DELETE | `/hub` | Estado · URL del hub · olvidar el registro |
| POST | `/hub/register` · `/hub/send` | Registrar el sitio · enviar telemetría ahora |
| GET | `/plugin-filter/status` | Módulo (y si otro plugin lo apaga), plugins activos, reglas con su evidencia, candidatos del perfilador, Imagina Search, fallos pendientes |
| POST | `/plugin-filter/rules` | `{key, plugins, all_methods?, probes?}`: guarda la regla en prueba y recompila. 409 con el módulo apagado; 400 si la clave está excluida o un plugin está protegido o inactivo |
| POST | `/plugin-filter/rules/{id}/step` · `/recheck` | Avanza el experimento (presupuesto de ~12 s; se repite hasta terminar) · revisa una regla activa con 5 pares |
| POST / DELETE | `/plugin-filter/rules/{id}/disable` · `/plugin-filter/rules/{id}` | Desactivar · eliminar (recompila y registra) |
| PUT | `/plugin-filter/rules/{id}` | (0.23.0) `{plugins, all_methods?, probes?}`: edita la regla de ese endpoint (el endpoint no cambia). Mismas validaciones que al crear; vuelve a prueba con la evidencia a cero y conserva `created_at` |
| GET | `/cache/status` | Adaptador detectado, ajustes, cola, última sincronización, recalentado. Desde 0.27.0, `edge.via`: `super-page-cache` cuando el borde se purga a través de Super Page Cache |
| GET / PUT | `/hosting` | (0.25.0) Perfil de hosting: detección (panel, CloudLinux, señales, restricciones), ajuste (`{profile: auto\|shared\|dedicated}`, recompila), perfil efectivo, servidor, último loopback con qué afecta cada fallo y qué hacer, estado de WP-Cron y si el hosting frenó el recalentado |
| GET / POST | `/diagnostics/assets` | (0.26.0) Recursos del sitio: último informe (CSS, JS e imágenes propios que no cargan con su código y páginas, prueba del firewall en las carpetas de caché, 8G en el .htaccess y la línea de excepción) · revisar ahora (una vez cada dos minutos, 429). Desde 0.28.0, `cf_beacon`: si las páginas llevan el beacon de Cloudflare Web Analytics |
| POST | `/hosting/loopback` | (0.25.0) Prueba de peticiones del sitio a sí mismo (portada, REST, admin-ajax con la acción `itb_loopback_test`, wp-cron.php) como visitante; como mucho una por minuto (429); queda en el registro |
| POST | `/cache/server/detect` · `/cache/server/test` | (0.24.0) Detectar qué caché responde delante de PHP (cabeceras de la portada como visitante; guarda el resultado y devuelve el estado de la caché) · probar la dirección de Varnish con un `PURGE` de la portada (`{address}` → `{ok, status, message}`; queda en el registro) |
| PUT | `/cache/settings` | Modo (`sync` / `headers`), TTL, SWR, SIE, refresco de nonces, recalentado, caché de fragmentos (`fragments`, 0.17.0) y variantes por cookie en el edge (`edge_variants`, 0.18.0, purga todo al cambiar) y, desde 0.23.0, `custom: {bypass_paths, bypass_cookies, static_ttl}`. Desde 0.24.0, `server: {varnish: auto\|off\|direct, varnish_address, nginx: auto\|off}` (dirección no válida, o modo directo sin ella → 400; desde 0.30.0 solo IPs de este servidor o de la red privada) (exclusiones manuales y TTL de los estáticos en el edge; una entrada no válida → 400 con la lista; las rutas recién excluidas se purgan). Pasar a `headers` exige `confirm: true` (428 sin ella); activar los fragmentos también, salvo que haya una verificación aprobada en los últimos 7 días |
| POST | `/cache/fragments/verify` | Compara cada página de muestra (más carrito y cuenta) renderizada de cero con la misma servida con los menús de la caché de fragmentos (loopback con cookie firmada `itb_frag`, `?itb_frag=b\|f\|h`). Guarda el resultado en `itb_frag_verify` y lo devuelve en `/cache/status` (`fragments.verify`) |
| POST | `/cache/purge` | Purga manual (`url` / `tag` / `all`; `all` exige `confirm: true`) |
| POST | `/cache/warm` | `seed` (recalentar el sitemap) / `stop` (vaciar la cola de recalentado) |
| POST | `/cache/inspect` | Pide una URL del sitio como anónimo y devuelve sus cabeceras de caché |
| GET | `/cloudflare/status` | Token (estado y últimos 4 caracteres), zona, plan, permisos detectados (lectura y, desde 0.25.3, edición de reglas con `dry_run`), `missing` (qué permiso falta y dónde agregarlo), bloqueo por staging o zona ajena, enlace de creación del token y `token_manual` (permisos que el enlace no puede rellenar) |
| POST | `/cloudflare/permissions` | (0.25.3) Vuelve a comprobar los permisos del token guardado sin cambiar nada en la zona; una vez por minuto (429). Devuelve el estado |
| POST / DELETE | `/cloudflare/connect` | Verificar y guardar el token (busca la zona del host) · desconectar (borra token, estado y analíticas; las reglas aplicadas se quedan) |
| GET | `/cloudflare/zone` | Ajustes actuales vs. lo que se aplicará (con su valor recomendado, opciones y si se gestiona), alertas (SSL Flexible, TTL mínimo del plan), reglas propias y del cliente por fase con el máximo del plan; desde 0.21.0 también Smart Shield (solo lectura) y los enlaces al panel (Crawler Hints, AI Crawl Control); desde 0.29.0 `development` (`{on, remaining, editable}` o `null` si no se pudo leer) |
| POST | `/cloudflare/development-mode` | (0.29.0) `{on: bool, confirm: true}`: enciende (3 horas) o apaga el modo desarrollo de Cloudflare. Permiso *Zone Settings → Edit*; sin él, 400 `itb_cf_write` con el permiso que falta. Queda en el registro |
| PUT | `/cloudflare/zone-prefs` | `{prefs: {ajuste: valor \| "keep"}}` (0.21.0): valor elegido para cada ajuste de la zona; solo se guarda lo que difiere de lo recomendado. 400 con un ajuste de solo lectura o un valor que no es una opción. No toca Cloudflare: el cambio aparece en el plan |
| GET | `/cloudflare/plan` | Cambios propuestos: crear, modificar, eliminar, sin cambios, modificada a mano (deriva) o bloqueado (con el motivo) |
| POST | `/cloudflare/rules/manage` | (0.23.0) `{ref, managed}`: deja de gestionar una regla propia (el plan la marca «gestionada por ti» y no la cambia, no la borra ni la vuelve a crear) o vuelve a gestionarla. No escribe en Cloudflare: solo pide la conexión. 400 si la `ref` no es del plugin. Devuelve el plan |
| POST | `/cloudflare/apply` | `{ids, confirm}`: valida con `dry_run`, guarda snapshot, aplica y restaura solo si algo falla. Exige módulo activo y dominio permitido (409) y `confirm` (428) |
| GET / POST | `/cloudflare/snapshots` · `/cloudflare/snapshots/{id}/restore` | Historial (50 por zona) · restaurar (`confirm`), guardando antes un snapshot del estado actual |
| POST | `/cloudflare/remove-all` | Quitar todo lo del plugin de la zona (`confirm`, 428): reglas propias y ajustes devueltos a su valor original, con snapshot previo. No exige el módulo activo. `DELETE /cloudflare/connect` exige `confirm` si quedan reglas o ajustes (`footprint` en `/cloudflare/status`) |
| GET | `/cloudflare/zaraz` | Zaraz (0.18.0): IDs detectados en los plugins y en el último escaneo, herramientas actuales en Zaraz (propias o a mano), e-commerce, inyección automática, permiso del token y qué reemplaza hoy |
| POST | `/cloudflare/zaraz/scan` | Escanea la portada (petición loopback) en busca de GA4, etiqueta de Google, GTM y píxeles de Meta |
| POST | `/cloudflare/zaraz/apply` | `{ga4, meta, meta_token, confirm}` (428 sin `confirm`): escribe las herramientas en Zaraz, publica si la zona trabaja en vista previa y, si salió bien, apaga las etiquetas del sitio (recompila y purga) |
| POST | `/cloudflare/zaraz/revert` | `{confirm}`: devuelve primero las etiquetas del sitio y después quita las herramientas propias de Zaraz |
| GET | `/cloudflare/analytics` | Peticiones de las últimas 24 h por estado de caché y rutas que más llegan al origen (se renueva cada hora) |
| GET | `/firewall/status` | Reglas elegidas, cambios pendientes del firewall en la zona (fases WAF y rate limit), notas del plan, eventos guardados, origen cerrado (muestras de 7 días), IP real, estado del `.htaccess` y su bloque |
| PUT | `/firewall/settings` | `{rules: {exploits, surface, bots, facets, countries}, ratelimit, custom?}` (recompila; se aplican desde `/cloudflare/apply`). `facets` (0.21.0) y `countries` (0.23.0) vienen apagadas. `custom` (0.23.0): `allow_ips`, `allow_paths`, `actions` (regla → `auto` / `challenge` / `block`), `bots_extra`, `bots_off`, `countries`, `country_mode` (`listed` / `others`), `rl_requests`, `rl_period`, `rl_timeout` (0 = automático), `rl_paths`. Una entrada no válida → 400 con la lista (no se guarda nada). Una regla de países con bloqueo que dejaría fuera a quien guarda (su país según `CF-IPCountry`, solo si el request viene de Cloudflare, y su IP fuera de las excepciones) → 409. `GET /firewall/status` añade `settings.custom` y `options` (escáneres de la lista, periodos y bloqueos del plan, si el límite puede excluir IPs, topes y la IP y el país de quien usa el admin) |
| GET | `/firewall/events` | Eventos del firewall de las últimas 24 h agrupados por regla y acción (`firewallEventsAdaptive`, se renueva cada hora) |
| POST | `/firewall/htaccess` | `{action: apply\|remove, confirm}`: respaldo, escritura del bloque al principio, autoprueba (portada, un producto, `/wp-json/`) y restauración si alguna no responde 200. 428 sin `confirm`, 409 en nginx |
| GET / PUT | `/shield/status` · `/shield/settings` | Escudo: interruptores, intervalos de Heartbeat, límite de filtros, qué requieren los plugins activos (XML-RPC, usuarios), guía de cron. 0.21.0: `facets`, `facets_robots` y `facets_views` (combinaciones de filtros para crawlers); 0.21.1: `facets_scope` (`combos` o `all`) y `facets_empty404` y el estado del robots.txt (si es físico y las reglas para copiarlas); cambiar sus reglas purga `/robots.txt`. 0.30.0: `login` (límite de intentos) y `login_attempts` (3–50); el estado trae `login_by`, el nombre del otro limitador activo si lo hay (el nuestro queda en pausa) |
| GET · PUT · DELETE | `/turnstile` | Turnstile (0.21.0): módulo, claves (la secreta solo con sus últimos 4 caracteres), si pasaron la prueba, formularios, pasarelas exentas y activas, otros plugins de captcha · guardar `{site_key?, secret?, forms?, skip?}` (cambiar una clave apaga los formularios hasta repetir la prueba) · quitar las claves y apagar todo |
| GET · DELETE | `/connector` · `/connector/connections/{id}` · `/connector/connections` | Conector de Claude (0.22.0): si está activo, su URL, lo que falta (HTTPS, enlaces permanentes), los accesos activos (cliente, usuario, nivel, último uso), los últimos lotes de cambios y la actividad · cortar un acceso · cortar todos. Las rutas del conector (`/itb-mcp`, `/itb-oauth/…`, `/.well-known/…`) están en docs/02, sección 18 |
| POST | `/turnstile/test` | `{token}` del widget del admin: `siteverify` con la clave secreta guardada, sin fallar abierto. Si pasa, guarda la firma de las claves y recompila |
| POST | `/shield/test` | Pide como anónimo un asset inexistente, `?author=1`, `xmlrpc.php` y `/wp/v2/users` (y, con la guardia de filtros activa, dos filtros de la tienda como crawler; con el 404 de filtros vacíos, un precio imposible como visitante): estado, cabecera `X-ITB-Shield` y tiempo |
| GET / PUT | `/tweaks/status` · `/tweaks/settings` | Ajustes rápidos con su riesgo · cambiarlos (encender uno no seguro exige `confirm`, 428), revisiones y autoguardado. Desde 0.28.0, `random_content` (contenido aleatorio de WordPress 7.2): al cambiar, se regeneran las reglas de reescritura |
| GET / POST | `/tweaks/perfmatters` · `/tweaks/perfmatters/import` | Equivalencias de `perfmatters_options` (lo que se mapea y lo que no, con dónde vive) · importarlas (`confirm`) |
| GET / PUT | `/woo/status` · `/woo/settings` | Carrito por Store API: tema y selectores en uso (verificados o no), selectores propios, productos vistos, geolocalización · guardar selectores propios y productos vistos (recompila la config) |
| POST | `/woo/inspect` | Pide la portada sin carrito y con carrito: cabecera del edge, script del carrito, cart-fragments original y Set-Cookie |
| GET | `/navigation/status` | Módulos, ajustes (incluye `lazy_render`, `lazy_elements` y `lazy_documents`), si el core trae la API de Speculation Rules, enlaces permanentes, informe del RUM (7 días), insights, páginas propias con no-store (48 h), reglas de renderizado diferido sugeridas para el tema, `prefetch_probe` (`refused` si Cloudflare rechaza las precargas), si Elementor está activo y la última detección de documentos (`lazy_detected`). Desde 0.28.0, `rocket` (`active`, `lcp`, `fonts`, `lazy_render`, `preload_links`: qué hace WP Rocket) y, en el informe del RUM, `engines[]` (motor `c`/`s`/`f`, visitas, porcentaje y p75 de LCP e INP) e `inp_causes[]` (`reason`: `p:<plugin>`, `t:<tema>`, `core`, `site` o `h:<dominio>`, y `n`) |
| PUT | `/navigation/settings` | `spec_mode`, `spec_eagerness`, `spec_predictive`, `spec_fallback`, `view_transitions`, `hints_lcp`, `hints_facades`, `rum_rate`, `lazy_elements`, `lazy_documents` (`[{id, mode: v\|i, height}]`, hasta 30). Pasar a prerender y activar los elementos diferidos exigen `confirm` (428) |
| POST | `/navigation/lazy-documents/scan` | Inventaría las páginas de muestra y lista los documentos de Elementor impresos con tamaño, etiquetas, imágenes, dónde (menú, cabecera, pie, contenido) y la sugerencia |
| GET / POST | `/navigation/report?days=7\|30` · `/navigation/insights` | Informe del RUM (desde 0.19.0 con `site`, el p75 del sitio entero por dispositivo, y el peso de la carga en cada fila) · recalcular ahora las páginas predichas y la imagen LCP |
| PUT · POST | `/navigation/budgets` · `/navigation/budgets/check` | Presupuestos de rendimiento (0.19.0): guardar `{budgets: {lcp, inp, cls, ttfb, req, js, css, kb}}` (claves desconocidas, 400) y comparar · comparar ya. `/navigation/status` trae `budgets: {values, defaults, state}` |
| GET | `/compat/report` | Reglas aplicadas y conflictos |
| GET | `/assets/status` | Módulo, reglas, si la previsualización está activa, última tanda de sugerencias, plantillas y tipos de contenido del sitio |
| POST | `/assets/inspect` · `/assets/suggest` | Inventario de una ruta (loopback firmado como visitante anónimo) · inventariar páginas de muestra y calcular sugerencias |
| POST / DELETE | `/assets/rules` · `/assets/rules/{id}/activate\|disable\|test` · `/assets/rules/{id}` | Crear en prueba · activar (`confirm`, 428; guarda quién y cuándo verificó y purga la caché) · desactivar · volver a prueba · eliminar |
| PUT | `/assets/rules/{id}` | (0.23.0) Mismos campos que al crear. Si solo cambia la nota, la regla conserva su estado; si cambia el asset o los lugares, se reemplaza por una en prueba sin verificar (purga si la anterior estaba activa). 409 si ya hay otra igual |
| POST | `/assets/preview` | `{on}`: cookie firmada `itb_assets_prev` (HttpOnly, 2 h) para ver las reglas en prueba; purga la caché privada de ese admin (LSCache, WP Rocket) |
| POST | `/assets/scripts` | Carga de scripts (0.14.0): `script_defer`, `script_defer_exclude` (handles), `script_delay` (patrones), `script_delay_timeout` (0–30 s). Recompila, purga la caché y queda en el registro. `GET /assets/status` lo devuelve en `scripts` junto con `cache_defers` y `cache_delays` |
| GET / POST | `/db/status` · `/db/audit` | Última auditoría, lotes de respaldo, ajustes · auditar ahora (solo lectura) |
| POST | `/db/actions/{transients\|action_scheduler\|revisions\|autoload\|orphans_autoload\|orphans_delete}` | Con el módulo activo y `confirm` (428). `autoload` recibe `options[]` y acepta opciones de plugins inactivos, de plugins o temas desinstalados y, desde 0.27.0, grandes sin dueño (20 KB o más); nunca del núcleo, de algo instalado ni de prefijos compartidos (400). `orphans_*` (0.27.0) reciben `groups[]` (ids de la auditoría, `plugin:…`, `theme:…` o `infection`): la lista de opciones se recalcula en el servidor; `orphans_delete` rechaza (400) un grupo que solo admite autoload |
| POST / PUT | `/db/restore/{lote}` · `/db/settings` | Restaurar un lote (`confirm`) · `db_keep_revisions`, `db_schedule`, `db_schedule_days`, `db_as_retention` (0, o 3–30 días de historial de Action Scheduler) |
| GET / POST | `/fleet/status` · `/fleet/sync` | Plantilla, desviaciones, última aplicación, autorización del hub y snapshots · consultar el hub ahora |
| POST | `/fleet/apply` · `/fleet/revert/{id}` | Aplicar la plantilla (`confirm`, 428) · volver a los ajustes de un snapshot (`confirm`) |
| PUT | `/fleet/settings` | `fleet_remote`: autorizar que el hub aplique la plantilla (activarlo exige `confirm`) |
| GET | `/events` | Registro |
| POST | `/safety/kill-switch` · `/safety/bypass-cookie` · `/safety/diag-cookie` · `/safety/safe-mode/exit` | Seguridad operativa |
| POST | `/safety/optimizations` | (0.29.0) `{enabled: bool}`: modo solo protección (archivo `optimizations-off`). 409 `itb_constant` si lo fija `ITB_DISABLE_OPTIMIZATIONS`. Programa una purga completa en un minuto. Devuelve la seguridad operativa, con `optimizations_off: {active, reason, constant, file}` |

**Multisitio (0.21.2)**: lo que afecta a toda la red (el kill switch, el modo solo protección desde la 0.29.0, salir del modo seguro, que usan un archivo común, y escribir el `.htaccess` del firewall) exige `manage_network_options`: el administrador de un sitio responde 403 (`itb_network`).

Endpoint del hub (sin sesión): `POST /imagina-turbo/v1/fleet/remote` con `{action: "status"|"apply", policy_version}`, firmado como las peticiones del sitio al hub (cadena canónica con la ruta que pide el hub, ventana de 5 minutos, nonce no repetido, 60 peticiones por hora). Desde la 0.21.2 la firma se comprueba antes de contar, y solo cuentan los intentos fallidos por IP: antes, cualquiera podía gastar las 60 peticiones de la hora con firmas falsas y dejar al hub sin acceso. Antes de responder, el sitio descarga la plantilla del propio hub: el cuerpo nunca trae configuración. `apply` exige que la versión coincida (409) y que el sitio lo haya autorizado (403). Desde la 0.30.0, un sitio sin registro en el hub responde 404 sin escribir nada, los fallos se cuentan sin transients (`Support\Throttle`; IPv6 por /64) y lo que llega desde el hub **solo puede endurecer la protección**: no apaga el escudo, el firewall ni Turnstile, ni sus interruptores (`shield_static`, `shield_author`, `shield_xmlrpc`, `shield_rest_users`, `shield_login`, `firewall_ratelimit`), no sube `shield_login_attempts` ni `shield_filter_limit` (ni los pone en 0), no apaga reglas de `firewall_rules`, no toca nada de la base de datos (`db_*`) y sube los muestreos como mucho hasta 0,1 (perfilador) y 0,2 (RUM). Lo que no cumple queda en `skipped` con el motivo; el dueño lo aplica desde el admin.

Endpoints públicos (frontend), con límite de tasa y sin datos sensibles:
- `POST /?itb-rum=1` — beacon del RUM (fase 6), atendido en el loader MU sin cargar plugins. Valida el origen; 2 KB como máximo; 30 por minuto e IP con APCu. Responde 204, 400, 403 o 429. Desde la 0.21.2: `CF-Connecting-IP` solo se cree si la conexión viene de un rango de Cloudflare (si no, cualquiera inventaba una IP por envío y se saltaba el límite); un tope global de 120 envíos por minuto (APCu, caché de objetos o un contador en archivo) y de 50.000 eventos por día; y solo plantillas conocidas (las de WordPress más `single:`/`archivo:`/`tax:` de los tipos públicos), para que no se puedan llenar las tablas con filas inventadas.
- `GET /imagina-turbo/v1/nonce?a[]=...&t=...&s=...` — refresco de nonces para formularios en páginas cacheadas (implementado en la fase 2a). Solo las acciones que la página imprimió firmadas con HMAC (`a` = acciones, `t` = momento de la página, `s` = firma; máximo 20 acciones y 8 días). 30 peticiones por minuto e IP (con APCu o caché de objetos persistente). Respuesta `Cache-Control: private, no-store` y `Cloudflare-CDN-Cache-Control: no-store`; LSCache recibe `no-cache`. Con sesión de WooCommerce, el nonce del visitante anónimo depende del id de sesión de Woo (`nonce_user_logged_out`), así que el endpoint inicializa la sesión de Woo para las acciones `woocommerce*`. Solo se registra con el módulo de caché activo y el refresco encendido.

Todas las rutas del admin envían `litespeed_control_set_nocache` (LSCache, con sus valores por defecto, guardaría en caché privada sus GET) y aseguran el esquema de la base antes de responder.

## Datos

### Opciones (todas autoload = no, salvo indicación)

| Opción | Contenido |
|---|---|
| `itb_settings` | Ajustes de todos los módulos (JSON validado por esquema). Fase 3: `woo_count_selectors`, `woo_total_selectors` (hasta 20 selectores CSS validados) y `woo_recently_viewed`. Fase 4: `shield_*`, `tweaks` (id → bool), `tweak_revisions`, `tweak_autosave`, `firewall_rules`, `firewall_ratelimit`. Fase 6: `rum_rate`, `spec_*`, `view_transitions`, `hints_lcp`, `hints_facades`. 0.14.3–0.15.0: `delay_js_scope`, `lsdelay_timeout`, `hints_fonts`, `ai_write`. 0.16.0–0.17.0: `late_styles`, `fonts_manual`, `lazy_elements`, `lazy_documents`, `cache_fragments`. 0.18.0: `cache_edge_variants`, `zaraz_takeover` (`{ga4, meta}`, lo escribe solo el flujo de Zaraz). 0.19.0: `budgets` (también desde la flota). 0.25.0: `hosting_profile` (`auto`, `shared`, `dedicated`). 0.24.0: `server_cache` (`{varnish, varnish_address, nginx}`, `ServerCaches::settings`). 0.30.0: `shield_login` (true por defecto) y `shield_login_attempts` (10 por defecto, 3–50; también desde la flota, que solo puede bajarlo). 0.23.0: `firewall_custom` y `cache_custom` (ajustes manuales de las reglas, normalizados por `Cloudflare\EdgeOptions`; una importación nunca cambia `firewall_custom.allow_ips` ni `allow_paths`, y la flota no los toca) |
| `itb_cf_token` | Token cifrado (`sodium_crypto_secretbox`, clave derivada de `AUTH_KEY` + `SECURE_AUTH_SALT`), id corto de la clave para detectar rotación, últimos 4 caracteres |
| `itb_cf_state` | Zona, cuenta, plan, permisos de lectura detectados y, por regla propia, el hash de cómo quedó en Cloudflare tras aplicarla (deriva). Desde 0.23.0, `unmanaged` (ref → desde cuándo): reglas que el usuario gestiona a mano; «Quitar todo lo de Imagina Turbo» las quita y vacía la lista |
| `itb_site_key` | Clave del sitio para el hub |
| `itb_hub` | Estado del hub: site_id, última hora enviada, fallos, próximo intento, último error |
| `itb_profiler_rollup` | Última hora agregada en `metrics_hourly` |
| `itb_audit_last` | Último resultado de la auditoría de cacheabilidad |
| `itb_purge_state` | Última sincronización de purgas (hora, qué, resultado; desde 0.24.0 también el de Varnish y nginx en `server`) |
| `itb_cron_seen` · `itb_cron_watch` | (0.25.0) Última ejecución del cron (como mucho cada 5 minutos): `wp-cron.php`, `wp cron event run` de WP-CLI o la cola de Action Scheduler desde la consola; y desde cuándo se vigila: avisan si la tarea del sistema no corre |
| `itb_asset_check` | (0.26.0) Último informe de Recursos del sitio (no autoload) |
| `itb_loopback_check` | (0.25.0) Última prueba de peticiones del sitio a sí mismo: hora, si todo respondió, IP del servidor y cada prueba. Desde 0.27.0 (`version: 3`) cada prueba lleva `url`, `location`, `followed` e `impact` (`visitors`, `internal` o `none`), y los estados `timeout`, `redirect_host`, `access` y `unexpected` |
| `itb_server_cache_detect` | (0.24.0) Última detección de cachés del servidor: hora, si se vio Varnish o nginx, las cabeceras y el error |
| `itb_warm_state` | Estado del recalentado (contadores, última pausa por carga). `/cache/status` agrega `warmer.mobile` (0.28.0): si también se recalienta la copia móvil |
| `itb_cf_analytics` | Últimas analíticas del edge (24 h) |
| `itb_cf_drift` | Reglas propias detectadas como modificadas a mano (para avisar una sola vez) |
| `itb_zaraz_state` | Zaraz (0.18.0): IDs que Turbo pasó a Zaraz, herramientas propias escritas, estado previo del e-commerce, si se publicó y cuándo |
| `itb_zaraz_scan` | Último escaneo de la portada (IDs de GA4, etiqueta de Google, GTM y Meta encontrados en el HTML) |
| `itb_budgets_state` | Presupuestos (0.19.0): última comparación, presupuestos usados, p75 del sitio por dispositivo y excesos por plantilla |
| `itb_image_audit` | Auditoría de imágenes (0.19.0): escaneo en curso o terminado (cursor, contadores, listas de las más pesadas y las más grandes) |
| `itb_verifier` | Verificador (0.20.0): URL, id del sitio y la última corrida nocturna ya avisada |
| `itb_verifier_key` | Clave compartida con el verificador, cifrada como el token de Cloudflare (solo sus últimos 4 caracteres se muestran) |
| `itb_turnstile_secret` | Clave secreta de Turnstile (0.21.0), cifrada como el token de Cloudflare. Los demás ajustes de Turnstile (`turnstile_site_key`, `turnstile_forms`, `turnstile_skip`, `turnstile_verified`) van en `itb_settings`, igual que `cf_zone_prefs` y `shield_facets*` |
| `itb_cf_firewall` | Últimos eventos del firewall (24 h) |
| `itb_cf_challenge` | Desde cuándo cada regla propia del firewall está en desafío (a los 7 días se propone bloqueo) |
| `itb_origin_state` | Desde cuándo las muestras distinguen tráfico directo de local (`via_cf` 0 directo, 1 Cloudflare, 2 local, 3 Cloudflare sin IP real) |
| `itb_htaccess_backup` | Copia completa del `.htaccess` antes del último cambio |
| `itb_rum_insights` | Lo que decidió la tarea diaria del RUM: páginas predichas por plantilla, imagen LCP por plantilla (con su id de adjunto o `featured`) y fuentes del primer render por plantilla (0.15.0) |
| `itb_filter_rules` | Reglas de carga condicional: clave, plugins, métodos, peticiones de prueba, estado (`testing`, `active`, `failed`, `disabled`), motivo y evidencia |
| `itb_asset_rules` | Reglas del gestor de assets: handle, tipo, modo (`never`/`only`), plantillas, ids, tipos de contenido, estado (`testing`, `active`, `disabled`), quién y cuándo la verificó |
| `itb_db_audit` | Última auditoría de la base de datos. Desde 0.27.0 con `orphan_options` (totales y `groups[]`: id, nombre, tipo, cantidad, peso, peso con autoload, si se puede borrar y ejemplos), `big_unknown[]` (nombre, peso, vista previa) y `security` (`spam[]` con la opción, slugs, palabras, redirecciones y el código de sus URLs; `scanners[]` activos). Se repite cada semana en la tarea diaria |
| `itb_frag_verify` | Última verificación de la caché de fragmentos (hora, si pasó y el resultado por página). Sin autoload. Las copias viven en la caché de objetos, grupo `itb_frag` (`gen`, `m…` menús, `a…` AJAX) |
| `itb_db_schedule_state` | Última ejecución de la limpieza programada y sus resultados |
| `itb_fleet` | Plantilla de flota recibida (tal como llegó), desviaciones, error de la última consulta, última aplicación y resumen para la telemetría |
| `itb_fleet_snapshots` | Los últimos 10 snapshots de lo que la plantilla puede tocar, antes de cada aplicación |
| `itb_hub_nonces` | Nonces de las peticiones del hub ya vistas (10 minutos) |
| `itb_connector_changes` | Conector de Claude (0.22.0): los últimos 20 lotes de cambios con su resultado y la copia de los ajustes de antes, para deshacerlos |
| `itb_db_version` | Versión del esquema de tablas (autoload = sí, es pequeña) |

### Tablas (`{prefix}itb_`)

```sql
connector_tokens (                    -- 0.22.0, esquema v10: un acceso de Claude por fila
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,   -- quien dio el consentimiento (se revisa su permiso en cada uso)
  client_id VARCHAR(255) NOT NULL,    -- URL del documento CIMD (claude.ai)
  client_name VARCHAR(100) NOT NULL,
  scope VARCHAR(60) NOT NULL,         -- itb.read [itb.adjust]
  resource VARCHAR(255) NOT NULL,     -- URL del conector (RFC 8707)
  access_hash CHAR(64) NOT NULL, access_expires INT UNSIGNED NOT NULL,     -- SHA-256, 1 hora
  refresh_hash CHAR(64) NOT NULL, prev_refresh_hash CHAR(64) NOT NULL DEFAULT '',
  refresh_expires INT UNSIGNED NOT NULL,                                     -- 30 días desde la última renovación
  created_at INT UNSIGNED NOT NULL, last_used_at INT UNSIGNED NOT NULL DEFAULT 0,
  last_ip VARCHAR(45) NOT NULL DEFAULT '', revoked TINYINT(1) NOT NULL DEFAULT 0,
  KEY access_hash, KEY refresh_hash, KEY prev_refresh_hash
)

events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  module VARCHAR(40) NOT NULL,
  type VARCHAR(40) NOT NULL,          -- apply, revert, safe_mode, error, purge, experiment...
  severity TINYINT NOT NULL,          -- 0 info, 1 warning, 2 error
  message VARCHAR(255) NOT NULL,
  context LONGTEXT NULL,              -- JSON
  KEY created_at (created_at), KEY module_type (module, type)
)

route_samples (                       -- crudo, retención 48 h (implementada en la fase 1, esquema v2)
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  request_type VARCHAR(20) NOT NULL,
  route_key VARCHAR(150) NOT NULL,    -- plantilla/endpoint normalizado; 150 para que el índice compuesto
                                      -- quepa en 767 bytes con utf8mb4 (MySQL 5.6 / COMPACT)
  path_hash CHAR(16) NOT NULL,
  status SMALLINT UNSIGNED,
  ms MEDIUMINT UNSIGNED, mem_kb INT UNSIGNED, queries SMALLINT UNSIGNED,
                                      -- ms MEDIUMINT: SMALLINT se queda corto en requests de admin o cron lentos
  cacheable TINYINT, via_cf TINYINT,
  source TINYINT UNSIGNED,            -- 0 aleatoria, 1 intensiva, 2 cookie de diagnóstico (fuera de informes)
  overhead_us INT UNSIGNED,           -- costo propio de la medición
  set_cookies VARCHAR(255) NULL,      -- nombres de las cookies enviadas (auditoría pasiva)
  cache_control VARCHAR(100) NULL,
  phases TEXT NULL,                   -- JSON fase → ms
  plugins_cost TEXT NULL,             -- JSON top 15: [{c: componente, l: carga ms, h: hooks ms, k: KB}]
  KEY created_at (created_at), KEY route (request_type, route_key)
)

metrics_hourly (                      -- retención 30 días
  hour DATETIME NOT NULL, request_type VARCHAR(20) NOT NULL, route_key VARCHAR(150) NOT NULL,
  n INT UNSIGNED, ms_p50 MEDIUMINT, ms_p95 MEDIUMINT, mem_p50 INT, mem_p95 INT, queries_avg SMALLINT,
  PRIMARY KEY (hour, request_type, route_key)
)

rum_hist (                            -- fase 6, esquema v7; retención 30 días
  hour DATETIME NOT NULL, template VARCHAR(40) NOT NULL, device CHAR(1) NOT NULL,
  metric VARCHAR(8) NOT NULL,         -- lcp, inp, cls, ttfb, nav
  bucket SMALLINT UNSIGNED NOT NULL,  -- intervalo (25 ms LCP/TTFB, 10 ms INP, 0,01 CLS) o tipo de navegación
  n INT UNSIGNED NOT NULL,
  PRIMARY KEY (hour, template, device, metric, bucket)
)

rum_events (                          -- fase 6, esquema v7; retención 30 días
  day DATE NOT NULL, kind VARCHAR(8) NOT NULL,   -- lcp, next, nrr
  template VARCHAR(40) NOT NULL, device CHAR(1) NOT NULL,
  value VARCHAR(120) NOT NULL,        -- ruta de la imagen, ruta siguiente o causa de bfcache
  n INT UNSIGNED NOT NULL,
  ip_bits BIGINT UNSIGNED NOT NULL,   -- un bit por hash de IP (sal diaria): visitantes distintos estimados
  PRIMARY KEY (day, kind, template, device, value)
)

purge_queue (                         -- fase 2a, esquema v3
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind CHAR(1) NOT NULL,              -- t tag, u URL, a todo, w recalentar
  item_hash CHAR(32) NOT NULL,        -- md5(kind|item): repetidos se ignoran (INSERT IGNORE)
  item TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY item_hash (item_hash), KEY kind (kind, id)
)

cf_snapshots (                        -- fase 2b, esquema v4; se conservan 50 por zona
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  zone_id VARCHAR(64) NOT NULL,
  reason VARCHAR(100) NOT NULL,
  payload LONGTEXT NOT NULL,          -- JSON: reglas propias por fase (con su posición) + ajustes editables
  KEY zone (zone_id, id)
)

db_backups (                          -- fase 7, esquema v8; se conservan 30 días
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  batch CHAR(12) NOT NULL,            -- un lote por acción: se restaura entero
  created_at DATETIME NOT NULL,
  action VARCHAR(40) NOT NULL,        -- transients, action_scheduler, revisions, autoload
  tbl VARCHAR(64) NOT NULL,           -- tabla sin prefijo: options, posts, postmeta, actionscheduler_*
  op VARCHAR(10) NOT NULL,            -- insert (volver a insertar la fila) o update (volver a poner los valores)
  row_data LONGTEXT NOT NULL,         -- JSON de la fila tal como estaba
  restored_at DATETIME NULL,
  KEY batch (batch)
)
```

Jobs de limpieza diarios por Action Scheduler (grupo `imagina-turbo`).

## Protocolo con el hub

El hub es un servicio aparte (puede extender el servidor de Imagina Updater). El plugin funciona completo sin él.

- **Autenticación**: cabeceras `X-ITB-Site` (id del sitio), `X-ITB-License` (clave de licencia de Imagina Updater; desde la 0.21.2 solo si el hub está en el mismo host que el servidor de licencias o en el de la constante `ITB_HUB_URL`: un administrador engañado para poner otra URL no entrega la licencia a un tercero), `X-ITB-Timestamp`, `X-ITB-Nonce` (16 bytes aleatorios en hex) y `X-ITB-Signature` = HMAC-SHA256 sobre la cadena canónica `MÉTODO\nRUTA\nTIMESTAMP\nNONCE\nsha256_hex(cuerpo)` con `itb_site_key`.
  - Concatenar `cuerpo + timestamp` sin separador es ambiguo y no cubre método ni ruta; la cadena canónica evita que una firma válida sirva para otro endpoint.
  - Rechazar timestamps con más de 5 minutos de diferencia y nonces ya vistos en esa ventana (anti-replay). Comparar firmas con `hash_equals`.
- **Endpoints del hub** (versionados):

| Método | Ruta | Uso |
|---|---|---|
| POST | `/v1/sites/register` | Alta del sitio, entrega `site_key` |
| POST | `/v1/telemetry` | Lote horario: métricas agregadas, inventario de plugins/tema (slug + versión), estado de módulos, eventos de severidad ≥ 1. Gzip. |
| POST | `/v1/rum` | Beacons de RUM directos desde el navegador (sin HMAC; validación por origen permitido y límite de tasa) |
| GET | `/v1/compat/latest` | Matriz de compatibilidad + firma ed25519 |
| GET | `/v1/fleet/policy` | Plantilla de configuración estándar para el sitio |
| POST | `/v1/verify/request` | Pedir una corrida del verificador (pruebas de una regla o módulo) |
| GET | `/v1/verify/{id}` | Resultado del verificador |

- **Privacidad**: nunca enviar datos de clientes finales, correos, pedidos, IPs ni contenido de formularios. Solo agregados técnicos.

### Implementación de la fase 1 (cliente)

- **Apagado por defecto**: sin URL del hub no hay ninguna petición. `https` obligatorio salvo `localhost`/`127.0.0.1` (pruebas).
- **Registro** (`POST /v1/sites/register`, sin firma): cuerpo `{site_url, plugin_version, wp_version, php_version}` y cabecera `X-ITB-License`. Respuesta esperada `{site_id, site_key}` (`site_id` de 4–64 caracteres `[A-Za-z0-9_-]`, `site_key` de 32–256). El primer lote lleva las últimas 24 h ya agregadas. Cambiar la URL del hub borra el registro anterior.
- **Telemetría** (`POST /v1/telemetry`, firmada, cuerpo gzip): `{schema: 1, site_id, plugin_version, generated_at, window: {from, to}, environment, inventory: {plugins: [{slug, version}], theme}, modules: {id: bool}, metrics: [filas de metrics_hourly], fleet, budgets: {checked_at, budgets, site, breaches} (0.19.0), events: [{created_at, module, type, severity, message}]}`. Los eventos van **sin contexto** (puede llevar rutas o datos del sitio). Solo horas completas que ya pasaron por el agregado horario (si el agregado lleva más de 2 h parado, no frena el resto del lote).
- **Fallos**: tiempo de espera de 8 s; reintento a 1, 2, 4 y 6 h (máximo); lo que queda fuera de la ventana de 24 h se descarta. Un fallo nunca afecta al sitio: todo corre en Action Scheduler o desde el admin.
- **Hub simulado** para pruebas: `tests/e2e/mock-hub.php` (verifica firma, ventana de 5 min y nonces repetidos; guarda cada lote en JSON).

### Flota (fase 8)

- **Plantilla** (`GET /v1/fleet/policy`, firmada; 204 o 404 = sin plantilla). El hub firma la respuesta con la clave del sitio: `X-ITB-Timestamp` y `X-ITB-Signature` = HMAC sobre `RESPONSE\nRUTA\nTIMESTAMP\nNONCE de la petición\nsha256(cuerpo)`. Una respuesta sin firma válida se descarta y se conserva la plantilla anterior.

```json
{
  "schema": 1,
  "id": "estandar-woo",
  "version": 3,
  "name": "Estándar WooCommerce",
  "settings": { "spec_eagerness": "conservative", "rum_rate": 0.1, "cache_edge_ttl": 86400 },
  "modules": { "cloudflare": true, "speculation": true },
  "tweaks": { "embeds": true },
  "cloudflare": { "rules": [ "cache-static", "cache-html" ], "settings": [ "http3", "early_hints" ] }
}
```

- **Qué puede tocar**: ajustes de una lista blanca (`FleetPolicy::SETTINGS`, nunca el hub, el prefijo de tags, los dominios de staging ni estados temporales), módulos y ajustes rápidos seguros o moderados, y reglas de Cloudflare por nombre de plantilla (el sitio las genera con sus datos) o ajustes de zona por id. Lo invasivo y lo desconocido se ignora y se informa.
- **Telemetría**: el lote lleva `fleet: {policy, version, applied_version, drift: ["kind:clave"], remote}`, sin valores.
- **Lotes**: el hub llama a `/fleet/remote` de cada sitio (primero `status`, luego `apply` con la versión). Cada sitio aplica con snapshot y evento; las reglas de Cloudflare cambiadas a mano en el panel y todo lo de Cloudflare con el módulo apagado quedan fuera.
