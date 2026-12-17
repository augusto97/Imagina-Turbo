# 02 — Módulos

Formato de cada módulo: **riesgo**, **por defecto**, **qué hace**, **cómo implementarlo**, **criterios de aceptación**. Los hooks marcados con *(verificar)* deben confirmarse contra la documentación vigente antes de usarse.

---

## 1. Perfilador (`Profiler`)

- **Riesgo:** seguro. **Por defecto:** activo (muestreo 1 %).
- **Qué hace:** mide cuánto cuesta cada plugin y cada fase del request, y lo muestra en el admin y en `Server-Timing`.
- **Cómo:**
  - En el loader, guardar `hrtime(true)` y `memory_get_usage()` iniciales.
  - Engancharse a la acción `plugin_loaded` (se dispara una vez por plugin, desde WP 5.1) para registrar tiempo y memoria incremental de cada plugin.
  - Marcas en `muplugins_loaded`, `plugins_loaded`, `after_setup_theme`, `init`, `wp_loaded`, `template_redirect`, `shutdown`.
  - Consultas: `$wpdb->num_queries` (nunca activar `SAVEQUERIES` en producción).
  - Memoria pico: `memory_get_peak_usage()`.
  - `Server-Timing` solo para admins con la cookie de diagnóstico (`itb_diag`, firmada como la de bypass pero con clave derivada distinta, HttpOnly, hasta 8 h). *(Se descartó `?itb_debug=1` con nonce: un parámetro en la URL rompe la caché de página y el nonce caduca.)* La cabecera solo puede llevar lo ocurrido hasta `send_headers`; el desglose completo queda en la pantalla Diagnóstico. Descripciones en ASCII (las cabeceras son Latin-1).
  - Muestras al 1 %: se guardan en `route_samples` (tipo de request, plantilla, ms, MB, consultas, top 15 componentes por costo, fases, cookies enviadas y `Cache-Control`) y un job horario las agrega en `metrics_hourly`. Las muestras de la cookie de diagnóstico no entran en los informes ni en los agregados (las de un admin sesgan).
  - **Muestreo intensivo:** desde el admin, todos los requests durante 15 minutos (sitios con poco tráfico o antes de comparar). Se apaga solo.
- **Qué es "costo por plugin" (implementado en la fase 1):**
  - **Carga:** tiempo y memoria entre eventos `plugin_loaded` / `mu_plugin_loaded`.
  - **Hooks clave:** tiempo *exclusivo* (sin contar envoltorios anidados) de los callbacks de cada plugin en `plugins_loaded`, `after_setup_theme`, `init`, `wp_loaded`, `rest_api_init`, `admin_init`, `wp`, `template_redirect`, `wp_enqueue_scripts`, `wp_head`, `wp_footer` y, según el request, `wp_ajax_{acción}` / `wc_ajax_{acción}`. Los callbacks se envuelven solo mientras corre su hook (mismas claves en `WP_Hook::callbacks`, así que `remove_action` y `has_action` siguen funcionando) y se restauran al terminar.
  - **Render de bloques dinámicos:** el `render_callback` de los bloques de plugins y temas se envuelve en `register_block_type_args` (los de `block.json` se atribuyen por su `render.php`). En una tienda con bloques es una parte grande del costo de WooCommerce y no pasa por ningún hook.
  - **Núcleo:** sus callbacks no se envuelven (el ranking es por plugin y duplicaban el costo de medir). Las funciones y clases internas de PHP cuentan como núcleo.
  - **Atribución:** por el archivo donde está definida la función o la clase. El resultado se guarda en `profiler-symbols.php` (OPcache), atado al hash de la config y con caducidad de 24 h: sin esa caché, resolver ~400 callbacks repartidos en ~170 archivos era la mayor parte del costo de una muestra.
  - **Fuera del alcance:** callbacks de buffers de salida (corren después de las funciones de `shutdown`, igual que para Query Monitor), filtros de contenido de alta frecuencia (`the_content`, `render_block`) y trabajo que un plugin dispara en hooks no listados. Por eso la cifra es un mínimo; el A/B de la fase 1 mostró que cubre ~90 % del costo real de WooCommerce.
- **Aceptación:** overhead < 0,2 ms sin muestreo y < 1 ms en request muestreado; ranking de plugins por costo visible por tipo de request; datos consistentes con Query Monitor en un sitio de prueba (±15 %). Resultados en `docs/05`, "Estado de la fase 1".

---

## 2. Coordinador de caché (`CacheCoordinator`)

- **Riesgo:** moderado. **Por defecto:** inactivo (regla 3: solo lo seguro viene activo). Al conectar Cloudflare, el asistente propone activarlo; primero en modo "solo sincronizar purgas" y, tras verificación, con emisión de cabeceras para el edge.
- **Requisito previo (fase 2):** hasta que exista el refresco de nonces (`itb-nonce.js`), el edge TTL máximo es 10 h, porque los nonces de WordPress viven 12–24 h y los formularios/AJAX con nonce fallarían en páginas cacheadas más tiempo. Por eso el refresco de nonces se adelanta a la fase 2. *(Hecho en la fase 2a: sin refresco, el TTL se recorta a 10 h automáticamente.)*
- **Cabeceras en caché de origen** *(verificado en la fase 2a)*:
  - **LSCache en OpenLiteSpeed:** guarda y reproduce las cabeceras propias en los aciertos (probado en OLS 1.9.3 + LSCache 7.9.1). Se usan `Cloudflare-CDN-Cache-Control` y `Cache-Tag` tal cual.
  - **WP Rocket:** en Apache sirve el archivo de caché con `mod_rewrite` y PHP no corre; la única vía es su filtro `rocket_htaccess_files_match`, que añade un `Header set Cloudflare-CDN-Cache-Control` fijo a sus archivos `index*.html(_gzip)`. No puede llevar `Cache-Tag` (es por página). En nginx o vía `advanced-cache.php` no hay forma de añadir cabeceras: el HTML **no** se deja en el edge (la config compila `edge_html = false`).
  - **Plan B descartado:** `override_origin` en la regla del edge. Cloudflare, con TTL forzado, **quita el `Set-Cookie` y guarda la respuesta**, lo que viola la regla 9 (nunca cachear respuestas con `Set-Cookie`). La plantilla del HTML siempre respeta el origen.
  - Consecuencia: la purga en el edge es **por tag solo si el adaptador reproduce las cabeceras en los aciertos** (LSCache); con WP Rocket en Apache, por URL.
- **Qué hace:** decide qué es cacheable, etiqueta las páginas, emite cabeceras para el edge y sincroniza purgas entre el plugin de caché y Cloudflare.
- **Cabeceras para páginas cacheables** (anónimo, GET, sin `Set-Cookie`, no excluido):
  - `Cloudflare-CDN-Cache-Control: max-age=<edge_ttl>, stale-while-revalidate=<swr>, stale-if-error=<sie>` — controla solo el edge de Cloudflare, sin interferir con el `Cache-Control` que manda WordPress o LSCache al navegador. *(verificar soporte y precedencia en docs de Cloudflare)*
  - `Cache-Tag: <prefijo>-all,<prefijo>-p-123,<prefijo>-t-45,<prefijo>-home` — Cloudflare la elimina antes de enviarla al visitante. *(verificar disponibilidad de purga por tag en el plan)*
  - Valores por defecto: edge TTL 1 día (blogs/corporativos 7 días), SWR 1 día, SIE 3 días.
- **Páginas no cacheables:** salen con `Cloudflare-CDN-Cache-Control: no-store` (carrito, checkout, cuenta, logueados, respuestas con `Set-Cookie`, previews, búsqueda si Imagina Search la marca dinámica). El `Cache-Control` del sitio no se toca: lo decide WordPress (desde la 6.8 `no-store` para sesiones y 404) y WooCommerce (desde la 10.1 quita `no-store` a los anónimos en carrito, checkout y cuenta para no bloquear el bfcache). Ver la implementación de la fase 2a más abajo.
- **Auditoría de `Set-Cookie`:** en páginas que deberían ser cacheables, registrar qué código envía cookies (por ejemplo, `woocommerce_recently_viewed` de `wc_track_product_view`). Mostrar en el admin y ofrecer neutralizarlo (ver WooCart).
- **Tags (`TagBuilder`):** `all`, `home`, `p-{id}` (post/página/producto), `t-{term_id}`, `a-{author}`, `pt-{post_type}` (archivos), `shop`, `feed`, `search`. Prefijo corto por sitio (de la config) para zonas compartidas.
- **Mapa de purga (`PurgeMap`):**

| Evento | Qué se purga |
|---|---|
| Guardar/publicar/despublicar post | `p-{id}`, sus términos, `pt-{tipo}`, `home`, `feed` |
| Producto: stock, precio, venta programada | `p-{id}`, padre si es variación, términos, `shop` |
| `woocommerce_save_product_variation` | producto padre |
| Comentario aprobado | `p-{id}` |
| Editar término | `t-{id}` |
| Menús, widgets, Customizer, cambio de tema, activar/desactivar plugin | `all` |
| Elementor: `elementor/core/files/clear_cache`, `update_option__elementor_global_css` | `all` |
| Cambios en páginas de Woo (IDs de carrito/checkout/cuenta) | `all` + recompilar config |

- **Cola (`PurgeQueue`):** Action Scheduler, ventana de agrupación de 30 s, deduplicar, lotes según el límite de la API. Purga por tag si el plan lo permite; si no, por URL (resolver URLs de cada tag).
- **Orden de purga:** primero la caché de origen (LSCache/WP Rocket y, desde 0.24.0, Varnish o nginx), después Cloudflare, después el recalentado. Al revés, el edge vuelve a llenarse con la copia vieja del origen.
- **Sin bucles:** las purgas que nosotros enviamos al plugin de caché se marcan (bandera en memoria durante el request) para que el escucha de purgas del adaptador no las vuelva a encolar hacia Cloudflare.
- **Adaptadores:**
  - `LiteSpeedAdapter`: enviar tags propios a LSCache y purgar con sus acciones públicas (`litespeed_tag_add`, `litespeed_purge`, `litespeed_purge_url`, `litespeed_purge_all`; verificado en 7.9.1). Escuchar sus purgas con el filtro `litespeed_purge_tags` (tags con el id de blog delante; `*` = todo) y traducirlas a tags propios para replicarlas en Cloudflare.
  - `WpRocketAdapter`: purgar con `rocket_clean_files` y `rocket_clean_domain`; escuchar `after_rocket_clean_post`, `after_rocket_clean_files`, `after_rocket_clean_home` y `rocket_after_clean_domain` (verificado en el código de la 3.23). Alimentar `rocket_delay_js_exclusions` con la matriz.
  - `SuperPageCacheAdapter` (0.27.0): Super Page Cache (`wp-cloudflare-page-cache`, gratis y Pro), detectado por `SWCFPC_VERSION` o por su archivo principal. Purga con su API pública (`do_action( 'swcfpc_purge_cache' )` vacía todo; con una lista de URLs, solo esas, sin pasar por su cola) y escucha sus purgas (`swcfpc_purge_all`, `swcfpc_purge_urls`). No entiende tags: las purgas por tag se traducen a URLs con el mapa de purga. No guardar una respuesta: filtro `swcfpc_cache_bypass`. Es el dueño del borde (su regla de caché en Cloudflare y su `s-maxage`): con este adaptador no se emiten cabeceras propias para el edge (`edge_html = false`) y el estado de la caché dice que el borde se purga a través de él (`edge.via`). Verificado en el código de la 5.3.11.
    - **Purga por tags de la versión Pro** (0.29.0): la 5.4.0 dispara `do_action( 'spc_purge_post_tags', $post_id, $args )` (`Cache_Invalidation_Hooks::dispatch_post_tag_purge`) y la Pro, con sus Cache Tags encendidos, la escucha y purga en Cloudflare las etiquetas de esa entrada (`spc:post:12`). Si alguien la escucha (`has_action`), cada tag `p-{id}` de la purga se convierte en esa llamada (como mucho 50 por purga), además de la purga por URLs. Las clases de la Pro no son públicas: se usa solo la acción, verificada en el código gratuito.
  - `NullAdapter`: solo edge.
- **Purga al cambiar el HTML (`HtmlSettingsWatch`, 0.27.0):** en imaginalaweb.com Cloudflare siguió sirviendo días una portada de antes de configurar Imagina Turbo, sin los cargadores del RUM ni de la navegación instantánea. Al guardar un ajuste que cambia el HTML (RUM, navegación, pistas, ajustes rápidos, carga de scripts, estilos tardíos, WooCommerce, Zaraz) o encender o apagar uno de esos módulos, se programa una purga completa un minuto después (varios cambios seguidos, una sola purga). Compara el valor guardado antes y después, no la configuración compilada, que se recalcula sola cada día. La revisión de Recursos del sitio compara además la portada en caché con una recién generada (`?itb_nc=`): si a la de caché le faltan `itb-rum-loader` o `itb-prefetch-loader`, alerta `stale_html` con el estado de Cloudflare y la edad de la copia, y un botón para purgar.
- **Cachés del servidor (`ServerCaches`, 0.24.0):** Varnish y la caché de nginx (FastCGI o Redis) delante de WordPress. No son un adaptador más: conviven con el del plugin de caché (por ejemplo WP Rocket o Breeze con Varnish en Cloudways). Ajuste `server_cache` en la pantalla Caché, tarjeta «Caché del servidor»:
  - **Varnish, automático** (por defecto): si está activo **Proxy Cache Purge** (`VarnishPurger::purge_url`; todo = portada con `?vhp-regex`) o **Breeze** (`Breeze_PurgeVarnish::purge_cache`; todo = `?breeze`, convención de Cloudways), se purga a través de él, que ya sabe dónde está Varnish. Proxy Cache Purge tiene prioridad si están los dos.
  - **Varnish, directo:** sin esos plugins, Imagina Turbo envía `PURGE` a la dirección configurada (solo una IP con puerto opcional, nunca un nombre) con la cabecera `Host` del sitio y `X-Purge-Method` (`default` o `regex` con `/.*`), la convención de Proxy Cache Purge. Las peticiones van directo al servidor, sin pasar por Cloudflare, y solo para URLs del propio sitio. «Probar» purga la portada y explica el resultado: un 501, 405 o 403 es un VCL que no acepta `PURGE` desde ese servidor (el `builtin.vcl` responde 501 a métodos que no conoce).
  - **nginx, automático** (por defecto): si está activo **Nginx Helper** con «Enable Purge», se purga con su purgador (`$nginx_purger->purge_url` y `purge_all`), que resuelve el método de cada servidor (borrar archivos, `GET /purge/…` con ngx_cache_purge, Redis). Se llama a `purge_all()` directo y no a la acción `rt_nginx_helper_purge_all`, que también dispararía la purga de Cloudflare de Nginx Helper. Si ese plugin tiene Cloudflare conectado y el módulo Cloudflare de Imagina Turbo está activo, la tarjeta avisa: purgarían la zona los dos.
  - **Cuándo:** en el vaciado de la cola, antes del edge y del recalentado (los tags se resuelven a URLs). Más de 30 URLs en un vaciado → purgar todo. La purga manual (pantalla Caché, cabecera del admin, barra de WordPress) vacía la cola en el acto, así que también es inmediata aquí. Los plugins que gestionan esas cachés siguen purgando por su cuenta al editar contenido.
  - **No guardar:** donde el coordinador le dice al plugin de caché que no guarde una respuesta (carrito, exclusiones manuales, refresco de nonces), también envía `X-Accel-Expires: 0` (nginx: «the zero value disables caching for a response») y `Surrogate-Control: no-store` (Varnish, `builtin.vcl`). No afectan al navegador ni a Cloudflare.
  - **Escucha:** cuando el plugin que gestiona esa caché la vacía entera por su cuenta (`after_purge_url` con `X-Purge-Method: regex`; `rt_nginx_helper_after_fastcgi_purge_all` / `_redis_purge_all`), se vacía también el edge. Lo que purga el propio Imagina Turbo no se escucha (bandera en memoria, sin bucles).
  - **Detectar:** una petición a la portada como visitante muestra qué cabeceras de caché llegan (`X-Varnish`, `Via`, `X-Cache`, `X-FastCGI-Cache`, `X-Nginx-Cache`…). Es informativo: no activa nada.
  - Sin Nginx Helper no hay forma fiable de purgar la caché de nginx desde PHP (depende de la ruta y la llave de cada servidor): la tarjeta indica instalarlo.
- **Recalentado (`Warmer`):** fuentes en orden: URLs más visitadas (RUM/muestras), sitemap del plugin SEO (ver matriz), páginas purgadas. Concurrencia 1–2, pausa si `sys_getloadavg()[0]` > núcleos × 0,7, user agent `ImaginaTurbo-Warmer/1.0`, respetar exclusiones de precarga de la matriz y trampas de crawler.
- **Aceptación:** después de editar un producto, su URL, su categoría y la tienda se sirven actualizadas en < 60 s y vuelven a estar en caché del edge tras el recalentado; ninguna respuesta con `Set-Cookie` se guarda en el edge. Las cookies de `Cacheability::REGEN_COOKIES` (`_fbp` y `_fbc` de Meta) no cuentan como `Set-Cookie` para el veredicto (0.13.1, aprobado por Edison): solo las recibe quien regenera la página y su valor no está en el HTML. Esa respuesta concreta tampoco la guarda Cloudflare, que respeta al origen ante `Set-Cookie`; la que se guarda es la copia del plugin de caché, que sale sin la cookie.

### Implementación (fase 2a)

- **Dos modos.** `sync` (al activar el módulo): purgas sincronizadas con el plugin de caché, tags propios en LSCache, recalentado y refresco de nonces; ninguna cabecera para el edge. `headers`: además emite `Cloudflare-CDN-Cache-Control` y `Cache-Tag`. Pasar a `headers` exige confirmación explícita (REST responde 428 sin ella) y queda en el registro.
- **Lo no cacheable sale con `Cloudflare-CDN-Cache-Control: no-store`**, no con `Cache-Control: private, no-store`. Esa cabecera solo la lee el edge y Cloudflare la quita antes de responder: el `Cache-Control` del sitio no cambia y el navegador conserva el bfcache. Carrito, checkout, cuenta y login siempre llevan `no-store` para el edge (defensa adicional a la regla de Cloudflare).
- **Qué decide la cacheabilidad** (`Cacheability`): tipo (página, feed, sitemap), GET/HEAD, anónimo, sin cookies de bypass ni de carrito, sin vista previa, búsqueda, contraseña ni `DONOTCACHEPAGE`, fuera de las rutas de bypass de las integraciones de la matriz (corregido en la fase 2b), sin `Set-Cookie` (salvo `_fbp`/`_fbc`, ver la aceptación) ni `Cache-Control` privado en las cabeceras ya enviadas, estado 200. Un 404 llevaría 10 min como máximo, pero WordPress ya lo envía con `nocache_headers()`, así que en la práctica no se guarda. Se decide en `template_redirect` y se revisa en `shutdown`: si durante el render algo definió `DONOTCACHEPAGE` o añadió un `Set-Cookie` o un `Cache-Control` privado, y las cabeceras aún no salieron (LSCache retiene la salida en su buffer), la cabecera pasa a `no-store` y el plugin de caché recibe `no-cache`. Si ya salieron, Cloudflare tampoco guarda una respuesta con `Set-Cookie`, porque la regla respeta al origen.
- **Dos veredictos (0.31.0).** El de arriba es el del **servidor**: de él dependen los tags que recibe el plugin de caché, los productos listados (`l-ID`), el refresco de nonces, la revisión en `shutdown` y el `no-cache` al plugin de caché (carrito, exclusiones manuales, causas tardías). El del **edge** es ese mismo y, además, que el visitante no tenga una cookie de variación de la matriz (moneda, tienda, idioma, consentimiento); con las variantes activas, las de nombre exacto van en la llave y no cuentan. Del veredicto del edge dependen solo `Cloudflare-CDN-Cache-Control`, `Cache-Tag` y `Vary: X-Itb-Variant`. Antes, una cookie de variación también dejaba sin tags ni refresco de nonces la copia que el plugin de caché del servidor sí guarda: este la separa por la cookie si el plugin que la pone se lo pide («Vary Cookies» en LiteSpeed Cache), e Imagina Turbo no le dice que no la guarde. Con carrito y variación a la vez gana el carrito (`no-cache`).
- **Respuestas que crean una cookie de variación (0.32.0).** Si la respuesta crea, cambia o borra una cookie de variación de la matriz (todas, también las de nombre exacto con las variantes activas), el plugin de caché del servidor recibe `no-cache` (`vary_cookie_set: <cookie>`; Varnish y nginx, `Surrogate-Control`/`X-Accel-Expires`). Se mira en `template_redirect` y otra vez en `shutdown`, por si aparece durante el render. Antes LiteSpeed guardaba esa respuesta como la copia del valor nuevo (la primera visita de una tienda por sucursal recibe la tienda en el mismo HTML), pero sin tags ni refresco de nonces, porque con `Set-Cookie` el veredicto ya era no cacheable. Esa copia la crea ahora la siguiente visita, que ya trae la cookie. Reenviar el valor que el visitante ya tiene (un plugin que renueva la caducidad) no cuenta: esa copia se guarda como antes. El recalentado empieza sin cookies y, cuando la página crea una de variación, la vuelve a pedir con ella (0.33.0, en el recalentado).
- **Purga por impacto** (0.14.1, `PurgeMap`): en una venta, WooCommerce descuenta el stock por SQL y guarda el producto. Los cambios del guardado se leen en `woocommerce_before_{product,product_variation}_object_save`.
  - Si solo cambia la cantidad (o nada más que `date_modified`), se purga únicamente la página del producto.
  - Si se agota, vuelve a haber stock, cambia el precio u otro dato, o se edita en el admin, se purga todo lo que lo muestra: el producto, sus términos, la tienda, la portada y las páginas con el tag `l-ID`. Ese tag lo agrega `HeaderEmitter` en `shutdown` a cada página cacheable, con los productos que la página preparó con `the_post` (listados, carruseles, relacionados, upsells; `setup_postdata` también dispara la acción), hasta 100 por página.
  - Verificado en una instancia local: la venta purga `p-15`; el cambio de precio, agotado y vuelta a stock purgan `p-ID`, `t-`, `shop`, `home`, `pt-product` y `l-ID`.
  - Diagnóstico avisa si LiteSpeed Cache tiene «Product Update Interval» en 0 o 3. Con ese valor, LSCache purga en cada venta y sus reglas de purga automática también vacían la portada, las páginas y las categorías. Se recomienda la opción 1.
- **Purga en dos tiempos** (`Purger`): el origen se purga en el mismo request; el edge y el recalentado se encolan en `itb_purge_queue` y los vacía `PurgeWorker` a los 30 s (Action Scheduler, WP-Cron si falta). Dentro de un request no se repite lo ya purgado, y el aviso de vuelta del plugin de caché no se vuelve a encolar.
- **LSCache difiere la purga en cron y CLI** (la guarda en `litespeed.purge.queue`) y la envía en el siguiente request PHP. El worker hace un GET a `admin-ajax.php` antes de recalentar para que la purga llegue al servidor.
- **WP Rocket** solo carga `rocket_clean_post` con licencia válida; por eso se purga con `rocket_clean_files` (URLs) y `rocket_clean_domain`.
- **Variaciones de WooCommerce** purgan el producto padre; el cambio de stock y de precio llegan por los hooks de WooCommerce (no pasan por `save_post`). Solo se purgan términos de taxonomías públicas (`is_taxonomy_viewable`: nunca `product_type` ni `product_visibility`).
- **Refresco de nonces** (`NonceRefresh` + `itb-nonce.js`, 1,5 KB): en páginas cacheables se recogen las acciones de los nonces creados (filtro `nonce_life`, que recibe la acción desde WP 6.1) y se imprime en el pie una lista firmada (HMAC con `wp_salt('nonce')`, máximo 20 acciones). Si la página tiene más de 10 h, el script pide `GET /nonce` y reemplaza los valores viejos en atributos, objetos globales y `wp.apiFetch`. El endpoint solo genera nonces para la lista firmada, tiene límite de tasa, no se cachea (incluido LSCache) e inicia la sesión de WooCommerce para acciones `woocommerce*`.
- **Recalentado** (`Warmer`): las URLs purgadas, o el sitemap (matriz o `/wp-sitemap.xml`, hasta 500 URLs) tras purgar todo. Lotes de 10, una URL a la vez, pausa si la carga supera núcleos × 0,7 o si una página tarda más de 5 s en responder (procesos PHP agotados no suben la carga de CPU; lo que quedó del lote vuelve a la cola y se reintenta en un minuto), exclusiones de la matriz y de rutas privadas. Cookies de variación (0.33.0): el recalentado pide sin cookies; si una respuesta 200 crea, cambia o borra una cookie de variación (la tienda automática de una tienda por sucursal), esa respuesta no la guarda el plugin de caché (0.32.0) y la URL se vuelve a pedir una vez, como un navegador, con las cookies que la página creó, menos las de sesión y carrito (`bypass_cookies` y `cart_cookies` de la matriz). Esas cookies se siguen enviando en el resto del lote, por agente (escritorio y móvil), y se olvidan al terminarlo. Así queda la copia de ese valor con tags y refresco de nonces. Cuesta una petición más por lote y agente; sin cookies de variación en la matriz no se leen ni las cabeceras. La pantalla Caché cuenta las repeticiones («repetidas con cookies de variación»).
  - **Copia móvil** (0.28.0): si la caché guarda aparte la versión móvil (`mobile_split`: LiteSpeed Cache «Cache Mobile», WP Rocket «Caché separada para móviles»), cada URL se pide también con el agente de un teléfono Android que termina en `ImaginaTurbo-Warmer/1.0`. Las reglas por defecto de LiteSpeed («Mobile», «Android») y el detector de WP Rocket (teléfono, no tableta) lo reconocen. El lote baja a la mitad de URLs (5; en compartido, 1): el servidor recibe las mismas peticiones que antes. Si el hosting limita o la página tarda antes de la copia móvil, la URL vuelve entera a la cola.
- **Las respuestas con `Server-Timing` (cookie de diagnóstico) y las de la API del admin no se guardan en la caché de página.** LSCache, con sus valores por defecto, guarda en caché privada los GET de la REST API de usuarios logueados e ignora `Cache-Control`: se le indica con `litespeed_control_set_nocache`.
- **Costo propio en el frontend:** 0,075 ms y 27 KB al registrar el módulo en una página (medido en el sitio de pruebas con OPcache).

### Caché de fragmentos (`FragmentCache`, `AjaxFragments`, 0.17.0)

Para lo que el plugin de caché no guarda (carrito, checkout, cuenta, visitantes con sesión, la primera visita tras una purga). Riesgo moderado, apagado por defecto (`cache_fragments`), solo con el coordinador activo y caché de objetos persistente (Redis, Memcached). Medido en La Tienda del Pintor: esas páginas tardan 1–2 s en PHP y el menú «Categorías» de WoodMart imprime 10 bloques HTML de Elementor en todas (287 KB de 680 KB en la portada).

- **Menús** (`pre_wp_nav_menu` / `wp_nav_menu`): la copia se guarda con la llave de los argumentos, la URL pedida sin parámetros de campañas ni del verificador (las clases `current-menu-item` dependen de ella), el usuario, el idioma, si es móvil, las cookies de variación (moneda, idioma) y la generación. El marco de cada render se asocia al objeto de argumentos: `wp_nav_menu` completa algunos entre los dos filtros, así que la llave se calcula solo al principio.
- **Lo que encola el render se repite al servir la copia** (lo mismo que hace la caché de elementos de Elementor, `Document::print_elements` en 4.3.5): CSS y JS encolados, registrados con sus datos (la versión tal cual: `null` no es `false`), CSS y JS en línea agregados a handles ya registrados, y la marca de Elementor «contenido en la página», sin la que no carga su JS en el pie (`Frontend::wp_footer`). Si la copia lleva elementos diferidos, se imprime su script.
- No se guarda un menú con un nonce ni de más de 2 MB; comprimido con `gzcompress`; caduca a las 12 h.
- **Generación** (`registerFlush`, fuera de las páginas): contenido (menos revisiones, pedidos y otros tipos internos), términos, menús, stock, tema, plugins, opciones del tema y de WoodMart, widgets, purga total de LSCache o WP Rocket y la limpieza de Elementor la cambian; todas las copias quedan viejas a la vez.
- **AJAX de solo render** (`AjaxFragments`, desde el loader MU): `woodmart_load_html_dropdowns` (megamenús cargados en la primera interacción, 1,3 s en el sitio), `woodmart_get_products_shortcode` y `woodmart_get_products_tab_shortcode` (verificadas en el JS de WoodMart 8.5.4). La caché de objetos ya está disponible en los MU-plugins (`wp_start_object_cache` en wp-settings.php): un acierto responde sin cargar plugins. Solo visitantes sin sesión, nunca con un parámetro tipo nonce; la respuesta se copia en `shutdown` (antes de que se cierre la caché de objetos) si es JSON, 200, sin `Set-Cookie` y sin nonces. El buffer solo lee una copia de esa respuesta JSON, no el HTML de una página. Probado con una acción lenta de prueba: 505 ms → 4,7 ms.
- **Verificación** (`FragmentVerifier`, Caché → Verificar): por cada página de muestra (portada, una de cada tipo, tienda, carrito y cuenta), cuatro peticiones como visitante anónimo con una cookie firmada: dos sin la caché (calibran qué cambia solo entre renders), una que la llena y una que solo usa copias. Pasa si la última es equivalente a la primera (`ResponseComparer`) y todos los menús salieron de la caché. Activar sin una verificación aprobada en los últimos 7 días pide confirmación.
  - En la instancia de pruebas encontró dos fallos antes de publicar: la versión de la hoja del bloque se registraba distinta (`?ver=` de más) y, servido desde la caché, el menú con un bloque diferido no imprimía el script que lo muestra.
  - Medido con un megamenú de prueba pequeño (8 grupos de widgets): carrito 294 → 219 ms y cuenta 224 → 176 ms de TTFB.

### Variantes por cookie en el edge (`cache_edge_variants`, 0.18.0)

Las visitas con cookies de variación de la matriz (consentimiento, moneda, idioma) se sirven desde el edge de Cloudflare, con una copia por combinación, en vez de pasar siempre al origen. El origen añade `Vary: X-Itb-Variant` a cada respuesta cacheable en el edge (`HeaderEmitter`, modo cabeceras) y deja de tratar esas cookies como bypass. Sin variantes, una cookie de variación solo impide guardar la página en el edge: la copia del servidor sigue con tags y refresco de nonces (0.31.0). La cabecera la escribe una regla de transformación en Cloudflare a partir de las cookies (gratis, todos los planes), y la regla del HTML guarda una copia por valor. Detalle y decisión de no usar un Worker: `docs/03`, sección 4.5. Riesgo moderado, apagado por defecto; activarlo o apagarlo purga todo.

---

## 3. WooCommerce: carrito y sesión (`WooCart`)

- **Riesgo:** moderado. **Por defecto:** inactivo; se activa tras verificación.
- **Qué hace:** que todo el HTML de catálogo sea cacheable aunque el visitante tenga carrito.
- **Cómo:**
  - Desencolar `wc-cart-fragments` en todo el sitio.
  - `itb-cart.js`: lee `GET /wp-json/wc/store/v1/cart`, guarda conteo y total en `localStorage`, actualiza los elementos del mini-carrito (selectores configurables con valores por defecto para los temas comunes: Astra, Flatsome, Woodmart, Kadence, Blocksy, Hello+Elementor). Se actualiza en los eventos `added_to_cart`, `removed_from_cart` (jQuery) y `wc-blocks_added_to_cart`, y al volver a la pestaña (`visibilitychange`).
  - Si el carrito está vacío (no existe `woocommerce_items_in_cart`), no hacer la petición: mostrar 0 directamente.
  - **Prerender**: si `document.prerendering` es verdadero, no llamar a la Store API hasta el evento `prerenderingchange`. Si no, cada página pre-renderizada genera un request sin caché al origen aunque nadie la vea.
  - Alcance: el script actualiza conteo y total. Los mini-carritos que muestran la lista de productos (desplegable) necesitan un renderizador por tema; los no soportados abren el carrito en lugar de mostrar el desplegable.
  - Neutralizar cookies en páginas cacheables: reemplazar `wc_track_product_view` por una versión en `localStorage` (opcional, configurable) para el widget de productos vistos.
  - Geolocalización con caché (`?v=hash`): si `woocommerce_default_customer_address` = `geolocation_ajax`, incluir `v` en la llave de caché.
  - Nunca cachear: carrito, checkout (con cualquier query string), cuenta (con cualquier query string), `?add-to-cart=`, `wc-ajax`, Store API.
- **Aceptación:** con un producto en el carrito, la home, categorías y productos devuelven `cf-cache-status: HIT`; el contador del carrito es correcto en < 300 ms tras cargar; agregar/quitar productos actualiza el contador sin recargar; el checkout funciona con las pasarelas instaladas.

### Implementación (fase 3)

Verificado en el código de WooCommerce 11.2.1 y de los temas Astra, Kadence, Blocksy, Storefront, OceanWP, GeneratePress y Hello Elementor (wordpress.org, 2026-10-13).

- **Reemplazo de `wc-cart-fragments`**: se desregistra y se registra `itb-cart.js` con el mismo handle. WooCommerce solo lo encola con el widget del carrito, pero los temas lo encolan por su cuenta (Storefront, Kadence, Blocksy, OceanWP). Ningún tema lo declara como dependencia de sus scripts. El pedido a `wc-ajax=get_refreshed_fragments` desaparece de todas las páginas.
- **`itb-cart.js` (3,0 KB minificado)**:
  - Sin la cookie `woocommerce_items_in_cart` no hace ninguna petición.
  - Con carrito, pinta lo guardado en `localStorage` y pide `GET /wc/store/v1/cart`, que no necesita nonce.
  - Muestra el **subtotal de artículos** (`total_items` más `total_items_tax` si la tienda muestra precios con impuestos), que es lo que enseñan los encabezados de los temas, no el total con envío.
  - En el contador actualiza el texto y los atributos `data-cart-total` (Astra con iconos), `data-count` (Blocksy) y `data-counter` (Elementor). Si el contador lleva texto («3 items» en Storefront), usa las formas singular y plural traducidas del tema.
  - Se actualiza con `added_to_cart`, `removed_from_cart`, `wc_cart_emptied`, `updated_cart_totals` (jQuery), `wc-blocks_added_to_cart` y `wc-blocks_removed_from_cart`, al volver a la pestaña (como mucho cada 10 s) y al volver del bfcache.
  - En prerender no pide nada hasta `prerenderingchange`.
- **Nonce de la Store API**: WooCommerce Blocks guarda el nonce en `localStorage` (`storeApiNonce`) y se queda con el más reciente por marca de tiempo. La respuesta del carrito trae `Nonce` y `Nonce-Timestamp`: el script los deja ahí (y llama a `wp.apiFetch.setNonce` si existe). El nonce viejo de una página cacheada deja de romper el carrito y el checkout de bloques.
- **Desplegable del mini-carrito**: el HTML de la lista de productos es del tema y no se puede reconstruir sin él. Cuando alguien con carrito pasa el cursor, enfoca o toca el contenedor del mini-carrito (selector por tema), se piden una vez los fragments de WooCommerce (`get_refreshed_fragments`) y se reemplazan. Así se respeta el HTML exacto del tema, solo bajo demanda.
- **Selectores por tema**: verificados en el código para Astra, Kadence (su `.header-cart-total` es la CANTIDAD; no muestra precio en el botón), Blocksy, Storefront y OceanWP (que renombra `.woocommerce-Price-amount` en su estilo normal). Flatsome, Woodmart y el widget de Elementor Pro son de pago: sus selectores están marcados como **no verificados** hasta probarlos en un sitio real. Cada sitio puede añadir los suyos en la pantalla WooCommerce.
- **Cookies de carrito** — la regla es asimétrica:
  - Edge: con el módulo activo, la regla de Cloudflare deja de excluirlas, así que quien tiene carrito recibe páginas cacheadas.
  - Origen: la respuesta generada para alguien con carrito siempre sale con `no-store` y el plugin de caché recibe `no-cache`. Su HTML puede llevar sus productos en el mini-carrito (Kadence lo imprime en el servidor).
  - Comprobado en el sitio de pruebas: LSCache, con sus valores por defecto, guardaba esas páginas como públicas y se las servía a visitantes anónimos.
- **Productos vistos**: con el widget activo, `wc_track_product_view` envía `Set-Cookie` en cada producto y la página deja de ser cacheable. Se quita esa acción y un script en línea, solo en esas páginas, escribe la cookie `woocommerce_recently_viewed` en el navegador con la misma lógica (el último al final, máximo 15). El widget sigue funcionando y la página ya no envía cookies.
- **Geolocalización con caché**: WooCommerce redirige con 307 desde `template_redirect` (prioridad 10) para añadir `?v=`. Cloudflare incluye el query en la llave por defecto y la reescritura de campañas no toca `v`. En modo cabeceras, el coordinador pone un `no-store` provisional al empezar `template_redirect`: cualquier redirección o salida temprana queda fuera del edge, y el emisor lo reemplaza si la página es cacheable.
- **Store API y `wc-ajax` nunca se cachean en el origen**: LSCache, con sus valores por defecto, cachea la REST, y en el sitio de pruebas servía a cualquier visitante el carrito de otra persona (con su dirección). Es una protección de privacidad que corre siempre, incluso con el kill switch: solo emite `litespeed_control_set_nocache` y `DONOTCACHEPAGE`. Al actualizar, se descartan las respuestas REST que LSCache tenía guardadas (tag `REST`).

---

## 4. Carga condicional de plugins (`PluginFilter`)

- **Riesgo:** invasivo. **Por defecto:** inactivo. Se activa por regla, solo después de verificación.
- **Qué hace:** quita del `active_plugins` los plugins que no se necesitan para un tipo de request o endpoint concreto.
- **Reglas de implementación (lecciones de Perfmatters MU — obligatorias):**
  1. Filtro `option_active_plugins` (y `site_option_active_sitewide_plugins` en multisite) con prioridad 1, registrado desde el loader.
  2. No filtrar si `wp_is_mobile` aún no existe (otro MU-plugin leyendo la opción antes de `vars.php`).
  3. **Proteger escrituras**: filtro `pre_update_option_active_plugins` con prioridad `PHP_INT_MAX` que reinserta los plugins ocultos en este request. Sin esto, un plugin que lee y guarda la lista (Freemius lo hace) los desactiva para siempre.
  4. **Proteger `rewrite_rules`**: filtro `pre_update_option_rewrite_rules` que devuelve el valor anterior si hay plugins ocultos. Si `rewrite_rules` está vacía, no filtrar nada en ese request.
  5. Comparar por carpeta exacta (`woocommerce/`), nunca por prefijo (`woocommerce-memberships/` es otro plugin). Plugins de un solo archivo se comparan por nombre de archivo.
  6. El filtro de `rewrite_rules` **se mantiene todo el request**, porque los flush ocurren en `wp_loaded` o después. **Decisión abierta (resolver con pruebas en la fase 5):** si el filtro de `option_active_plugins` y el de protección de escritura se retiran en `plugins_loaded` o se mantienen todo el request. Mantenerlo hace que `is_plugin_active()` sea coherente con lo cargado (algunos addons muestran avisos de "plugin requerido"); retirarlo evita que código posterior vea una lista distinta a la guardada. Perfmatters mantiene la lectura filtrada y retira solo la protección de escritura tras cargar los plugins.
  7. Nunca filtrar: admin, login, cron, CLI, checkout, cuenta, ni requests con `itb_bypass` válido.
  8. Decidir solo con la config compilada (tipo de request + endpoint/ruta). Sin consultas, sin `url_to_postid`.
- **Dónde está la ganancia:** `WcAjax` (excepto `update_order_review` y `checkout`, que por defecto no se filtran), `AdminAjax` por `action`, `Rest` por namespace (incluido el de Imagina Search), `StaticMiss`, y `FrontendHtml` por plantilla/ruta solo en fases posteriores.
- **Cómo se generan reglas (nunca a ciegas):**
  1. **Candidatos**: plugins con costo alto según el perfilador + categorías conocidas en la matriz (page builders, SEO, formularios, sliders, popups, analítica) que no deberían intervenir en ese endpoint.
  2. **Experimento**: el verificador (ver docs/05) llama al endpoint con y sin el plugin (cookie de experimento firmada que activa la regla solo para ese request) y compara código de estado, estructura del JSON/HTML (hash normalizado), cabeceras relevantes y errores PHP registrados.
  3. **Promoción**: si 20 llamadas seguidas coinciden, la regla pasa a activa. Queda registrada con su evidencia.
  4. **Vigilancia**: si después aparecen fatales o diferencias, la regla se desactiva sola.
- **Aceptación:** reducción medible de memoria y tiempo en los endpoints filtrados (objetivo: −40 % de memoria en `wc-ajax` y REST de Imagina Search); cero desactivaciones permanentes de plugins en pruebas de estrés con Freemius instalado; `rewrite_rules` intactas tras flush forzado durante requests filtrados.

### Implementación (fase 5)

- **Decisión del punto 6 (resuelta con pruebas):** los filtros de lectura **y** de escritura se mantienen todo el request. Con la lectura filtrada, `is_plugin_active()` coincide con lo cargado (el addon de prueba ve el plugin oculto como inactivo). Con la protección de escritura todo el request, también se cubren las escrituras tardías: el simulador de Freemius vuelve a guardar la lista en `init` y en `shutdown`. Contraprueba en el sitio: sin la protección, **un solo request** desactivó para siempre los dos plugins ocultos; con ella, 31 requests seguidos no perdieron ninguno y la lista quedó ordenada.
- **`rewrite_rules`**: contraprueba igual. Un plugin que regenera las reglas en `wp_loaded` durante un request filtrado borró la ruta del plugin oculto sin la protección y la dejó intacta con ella.
- **Exclusiones además de las del documento**:
  - **Store API**: su namespace incluye el checkout de bloques y la regla es por namespace.
  - **`wp/v2`, la raíz de la REST y la API propia (`imagina-turbo/v1`)**.
  - **Requests con sesión iniciada**: el editor y el admin usan REST y admin-ajax.
  - **Solo GET por defecto en la REST**: en un POST, los plugins quitados no ejecutarían sus efectos (analítica de servidor, sincronización, CRM) y el experimento no los ve. wc-ajax y admin-ajax aplican a todos los métodos, porque casi siempre llegan por POST; la pantalla lo advierte.
  - **Contra el abuso (0.21.2)**. Las reglas valen para endpoints que cualquiera puede llamar, así que un atacante podría usarlas para quitar plugins de un request que no es el de la regla:
    - `?wc-ajax=` solo se reconoce en la raíz del sitio o de un idioma (`/?wc-ajax=` y `/en/?wc-ajax=`). WooCommerce también lo atiende en `/mi-cuenta/?wc-ajax=x`, y ahí procesaba el login sin los plugins que la regla quita.
    - Nunca se filtra un POST con campos de login, registro, contraseña, pago o comentario (`EarlyLoader::SENSITIVE_POST`): WooCommerce los procesa en `wp_loaded` con cualquier `?wc-ajax=` o admin-ajax, y sin los plugins de seguridad un login pasaría sin su protección.
    - Los plugins de seguridad, antispam, captcha, 2FA, membresías y LMS (`RulePolicy::SECURITY_FOLDERS`) nunca entran en una regla, ni en las ya creadas: la config compilada los quita.
    - En multisitio, el administrador de un sitio no puede crear reglas que quiten plugins activados en toda la red.
    - Solo los fatales de un símbolo que falta cuentan para el modo seguro y para apagar una regla (ver Vigilancia).
- **Config compilada**: `filter` (clave → `{p: plugins, w: todos los métodos}`) solo con reglas activas y plugins que siguen activos. `experiments` (id → clave y plugins) con las reglas en prueba y las activas, para poder revisarlas.
- **Loader**: un `isset` en el camino normal. Si hay regla o cookie de experimento, carga `EarlyFilter` (y `ExperimentProbe`). Benchmark de la etapa temprana: 0,096 ms.
- **Experimentos sin el verificador externo**: el sitio se llama a sí mismo (loopback, anónimo, sin seguir redirecciones, con un parámetro único contra la caché). Una cookie firmada (`itb_exp`, HMAC con clave derivada de `AUTH_KEY` + `AUTH_SALT`, 10 minutos como máximo) decide en el loader si ese request va sin filtrar o filtrado.
  - Cada request de experimento escribe tiempo, memoria pico, avisos y fatal en `wp-content/imagina-turbo/experiments/{id}.php` (`.log` hasta la 0.21.1; ahora con la guarda de `DataFile`, ver docs/01). Es una escritura acotada: solo en requests firmados por el propio sitio.
  - **Calibración**: dos llamadas sin filtrar eligen la comparación exacta (con nonces, hashes y fechas neutralizados) o la estructural (claves y tipos del JSON, etiquetas del HTML).
  - **Diferencia**: estado, tipo de contenido, redirección, nombres de cookies, cuerpo, un fatal o más avisos de PHP que sin filtrar.
  - **Promoción**: 20 pares iguales seguidos. Los experimentos no cuentan para el modo seguro: sus fallos quedan en la evidencia.
  - El verificador externo con Playwright (páginas completas) existe desde la 0.20.0 (`verifier/`, docs/05) y acepta las cookies firmadas `itb_*` de los experimentos, pero los experimentos todavía no lo llaman: siguen siendo loopback. Hoy sirve para la batería tras cada cambio y la nocturna.
- **Vigilancia**: un fatal en un request filtrado queda en `filter-faults.php` (`.log` hasta la 0.21.1; lo escribe el loader en shutdown). Desde la 0.21.2 solo el error de un símbolo que falta (`Call to undefined function/method`, `Class "…" not found`, constante indefinida, callback no válido): otro fatal provocado a propósito en un endpoint con regla no debe apagarla. La regla se desactiva en el siguiente request de admin o en la tarea horaria, con evento de error. Probado con un addon que llama a una función del plugin oculto. Cada regla activa se revisa una vez al día con 5 pares. Desde la 0.30.0 una regla con un fatal pendiente deja de aplicarse en el acto (el loader lo mira en `filter-faults.php`), sin esperar al request que la desactiva, y ninguna regla se aplica a una petición con parámetros que WooCommerce o el core atienden en cualquier ruta (`wc-api`, `add-to-cart`, `remove_item`, `undo_item`, `pay_for_order`, `customer-logout`, `order_again`, por GET o POST): con la regla de otro endpoint se saltaban los plugins que validan (mínimos de compra, antifraude). Los plugins de seguridad que nunca se ocultan suman firewalls, registros de actividad, ocultadores del login y captchas (Defender, NinjaFirewall, SecuPress, BulletProof, MalCare, WP Hide, Hide My WP, Disable REST API, WP Activity Log, Simple History, Stream, CrowdSec, hCaptcha, Password Protected, Wordfence Login Security, Jetpack).
- **La compilación nunca corre en un request con plugins ocultos**: vería una lista de activos recortada.
- **Candidatos**: los endpoints filtrables con muestras del perfilador (48 h) y los plugins con al menos 0,5 ms de costo medio allí, sin los protegidos (el propio plugin; WooCommerce en wc-ajax y `wc/*`; Imagina Search y WooCommerce en `wss/v1`).
- **Medido en el sitio de pruebas** (OpenLiteSpeed, WooCommerce):
  - `get_refreshed_fragments` sin dos plugins de prueba (uno de ellos reserva 6 MB): 15,0 → 8,9 MB (−41 %), 108 → 84 ms.
  - Imagina Search (`wss/v1`, búsqueda y populares) sin los 7 plugins ajenos: 23,7 → 17,0 MB (−28 %), 182 → 151 ms.
  - El −40 % depende de lo que pesen los plugins del sitio: aquí son ligeros. Con Elementor, un SEO o un constructor, la diferencia crece.
- **Detección de diferencias probada**: quitar el plugin que agrega un fragmento al mini-carrito hizo fallar el experimento en el primer par, con la diferencia exacta en la evidencia.
- **Pendiente para pruebas reales**: WPML (no hay licencia en el entorno de pruebas) y plugins con Freemius real.

---

## 5. Navegación instantánea (`Speculation`)

- **Riesgo:** seguro (prefetch) / moderado (prerender). **Por defecto:** prefetch `moderate` activo; prerender `conservative` **inactivo** hasta verificarlo en el sitio (regla 3). El prerender ejecuta JavaScript (analítica, píxeles, carrito) de páginas que quizá nadie vea.
- **Cómo:**
  - Usar la API del core (WP 6.8+): filtros `wp_speculation_rules_configuration` (modo y eagerness), `wp_speculation_rules_href_exclude_paths` (exclusiones) y la acción `wp_load_speculation_rules` para agregar reglas propias *(verificar firmas)*. En WP < 6.8, imprimir el `<script type="speculationrules">` en `wp_footer`.
  - Exclusiones siempre: carrito, checkout, cuenta, logout, `wp-admin`, `wp-login`, `*add-to-cart=*`, `*remove_item=*`, `*_wpnonce=*`, `*action=*`, enlaces con `rel="nofollow"`, descargas y extensiones de archivo.
  - Solo especular URLs que el coordinador marca como cacheables.
  - **Prefetch predictivo**: el RUM registra transiciones página → siguiente (muestreadas). Un job diario calcula las 2–4 siguientes más probables por plantilla y las agrega como regla `immediate` de prefetch. Como los beacons no se autentican, solo entran URLs del mismo origen que existan como contenido publicado y pasen las exclusiones de arriba.
  - Respetar `Save-Data` y conexiones lentas (el script de fallback lo evalúa en el cliente).
  - `itb-prefetch-fallback.js` para Safari/Firefox: prefetch en `touchstart`/`mousedown` y de las URLs predichas, con `IntersectionObserver`.
- **bfcache:** auditar en el admin las causas de exclusión (RUM con `notRestoredReasons` en Chrome) y las cabeceras `no-store` en páginas cacheables. Corregir lo propio; reportar lo de terceros.
- **View Transitions:** opción para agregar `@view-transition { navigation: auto; }` en un `<style>` pequeño.
- **Aceptación:** en Chrome móvil, > 30 % de navegaciones internas con `activationStart > 0` o servidas desde prefetch; cero prefetch a URLs de acción; el servidor no recibe más requests sin caché que antes (medido con las muestras).

### Implementación (fase 6)

API del core verificada en WordPress 7.1 (`wp-includes/speculative-loading.php`):

- Con sesión iniciada o sin enlaces permanentes, la configuración es `null` (desactivado) y se respeta.
- Con enlaces permanentes, el core ya excluye toda URL con query: `add-to-cart`, `_wpnonce`, `action` y logout quedan fuera sin hacer nada. También excluye wp-admin, `wp-*.php`, uploads, plugins y temas.
- Una regla de lista admite `immediate`; una de documento no.

Lo que hace el módulo:

- **Configuración**: `wp_speculation_rules_configuration` devuelve el modo y la anticipación elegidos. Por defecto, prefetch moderado. El prerender pide confirmación (428).
- **Exclusiones**: `wp_speculation_rules_href_exclude_paths` agrega carrito, checkout, cuenta, login y las rutas que nunca se cachean, sacadas de la config compilada.
- **Prefetch predictivo**: una regla de lista (prefetch, `immediate`) con las páginas siguientes de la plantilla actual, sin la página actual. Desde la 0.29.0 va en su propio `<script type="speculationrules">` en `wp_footer` (prioridad 11) con la etiqueta de conjunto `"tag": "itb-predicted"`, y solo cuando el core imprime las suyas (`wp_get_speculation_rules_configuration()` no es `null`: sin sesión y con enlaces permanentes).
- **WordPress < 6.8**: la regla de documento, impresa en `wp_footer` con la etiqueta `"tag": "itb"`.
- **Etiquetas** (0.29.0): Chrome 136+ manda la etiqueta en la cabecera `Sec-Speculation-Tags` y la muestra en DevTools, así los registros del servidor o de Cloudflare distinguen las precargas que pidió Imagina Turbo. Va a nivel de conjunto y no dentro de la regla: Chrome anterior a la 136 descarta una regla con una clave que no conoce (verificado en el código de Chromium 135) e ignora las claves desconocidas del conjunto.
- **Anticipación en la pantalla** (0.29.0): cada opción explica cuándo precarga Chrome. Conservadora: al pulsar o tocar. Moderada: escritorio tras 200 ms con el cursor encima; móvil, los enlaces en pantalla 500 ms después de dejar de desplazarse. Alta («Al rozar el enlace»): escritorio tras 10 ms (Chrome 143+); móvil, 50 ms después de que el enlace aparece en pantalla.
- **Respaldo** (`itb-prefetch.js`, 1,4 KB): solo se descarga si el navegador no entiende Speculation Rules. Precarga al tocar, al pulsar o tras 80 ms de hover, y los enlaces predichos cuando entran en pantalla. Respeta Save-Data y 2G. Las exclusiones con comodín inicial se omiten: un prefijo vacío excluiría todo.
- **View Transitions**: `<style>@view-transition{navigation:auto}</style>` en `wp_head`. Apagado por defecto porque cambia cómo se ve la navegación.
- **bfcache**: la pantalla muestra las causas de exclusión (RUM, `notRestoredReasons`) y las páginas propias que salen con `no-store` según las muestras del perfilador.
- **Medido en Chromium** (sitio de pruebas):
  - Con prefetch moderado, al pasar el cursor y pulsar, la página llegó como `navigational-prefetch`.
  - Atrás y adelante volvieron del bfcache.
  - La regla predicha (portada → `/tienda/`) también sirvió la navegación desde el prefetch.
  - **El prerender no se pudo comprobar**: Chromium headless no lo dispara. Queda para un navegador real.

---

## 6. Escudo de servidor (`Shield`)

- **Riesgo:** seguro, salvo los bloqueos marcados como moderados. **Por defecto:** activos los seguros (`StaticMiss`, `?author=N`). Los moderados (XML-RPC y `/wp-json/wp/v2/users`) se ofrecen activados solo si ningún plugin activo los requiere según la matriz (`requires.xmlrpc`, `requires.rest_users`); si alguno los requiere, quedan desactivados y se explica por qué.
- **Guardia PHP en el loader (antes de cargar plugins):**
  - `XmlRpc` → 403 (o permitir si la matriz lo requiere: Jetpack, app móvil de WordPress, etc.).
  - `?author=N` en anónimo → 404 (solo si no hay cookie `wordpress_logged_in_*`; la validación real de la sesión no existe aún en el loader, así que un logueado conserva el comportamiento del core).
  - `StaticMiss` → 404 con cuerpo vacío y `Cache-Control: public, max-age=600` (10 min: si el archivo aparece después, p. ej. tras regenerar CSS, el 404 no queda cacheado mucho tiempo). Excepciones: `/favicon.ico` y `static_miss_passthrough` de la matriz.
  - `/wp-json/wp/v2/users` en anónimo → 401 (configurable).
- **Cron:** detectar si `DISABLE_WP_CRON` está activo. Si no, mostrar guía para cron del sistema (comando listo para copiar, incluido ServerAvatar/Plesk). No editar `wp-config.php` automáticamente.
- **Heartbeat:** desactivar en el frontend, 60 s en el admin, 15 s en el editor (configurable).
- **Combinaciones de filtros de Woo:** detectar URLs con más de N parámetros `filter_*`/`query_type_*`/`min_price`/`max_price`; agregar `noindex, nofollow` vía cabecera `X-Robots-Tag` y alimentar la regla de rate limit de Cloudflare.
- **Aceptación:** un 404 de imagen se resuelve en < 5 ms de PHP sin cargar plugins ni tema; XML-RPC bloqueado no afecta a Jetpack cuando está instalado.

### Implementación (fase 4)

- **`EarlyGuard`** corre en el loader MU, sin autoloader ni base de datos. Solo se carga para requests candidatos (asset inexistente, XML-RPC, `?author=` o REST con `/users` o `rest_route`): en una página normal cuesta unas comparaciones. Responde con la cabecera `X-ITB-Shield: <motivo>` y termina el request.
- **Credenciales HTTP**: el `.htaccess` de WordPress copia la cabecera `Authorization` a `HTTP_AUTHORIZATION` aunque venga vacía. Solo cuenta si tiene valor; si no, el bloqueo de `/wp/v2/users` nunca se aplicaría (pasó en OpenLiteSpeed).
- **XML-RPC y usuarios**: la config compilada los apaga si un plugin activo los requiere según la matriz (`requires.xmlrpc`, `requires.rest_users`). Comprobado con Jetpack: con él activo, XML-RPC responde 200; sin él, 403.
- **Heartbeat**: se quita del frontend solo para visitantes sin sesión (con sesión, un LMS o un chat puede usarlo, y quitar el script quita también los que dependen de él). En el admin, `heartbeat_settings` fija el intervalo: 60 s, 15 s en el editor.
- **Filtros de Woo**: con más de N parámetros de filtro, `X-Robots-Tag: noindex, nofollow` en `send_headers`.
- **Cron**: la pantalla muestra si `DISABLE_WP_CRON` está activo y los comandos listos para copiar (PHP, WP-CLI y curl; cualquiera de los tres cuenta como cron que corre). No se edita `wp-config.php`.
- **Medido en el sitio de pruebas** (OpenLiteSpeed, contenedor lento): un asset inexistente pasa de 250 ms a 10 ms. Esos 10 ms son el arranque del core de WordPress hasta los MU plugins (medido con un MU plugin que corre antes que el loader); la guardia añade < 0,3 ms. En un servidor normal ese arranque son unos pocos ms. Bajar de ahí exige cortar antes de PHP (reglas del servidor), que es lo que hace la capa del edge.

### Combinaciones de filtros para crawlers (0.21.0)

Los crawlers (Google, Bing, Meta, los de IA) siguen los enlaces de los filtros de la tienda y acaban pidiendo miles de cruces (color × talla × precio × orden…). Cada uno es una página sin caché que pasa por PHP y la base de datos: en tiendas grandes llegan a tumbar el sitio. Google recomienda no dejarlos rastrear la navegación por facetas. Tres capas, cada una con su interruptor:

- **Qué es una combinación** (igual en las tres capas): dos grupos de filtros a la vez (`filter_color` y `filter_talla`, o un filtro con el precio, la valoración o el stock de WoodMart), varios valores de un filtro (`filter_color=rojo,azul`, `%2C` o `filter_color[]`) y, si se incluye «orden y vista», `orderby`, `per_page`, `per_row` o `shop_view`. Un solo filtro con un valor (`?filter_color=rojo`, `?min_price=10&max_price=50`, también paginado) es la base y sigue abierto: el crawler conoce cada filtro, no sus cruces. `query_type_*` solo dice cómo se combinan los valores y no cuenta.
- **Guardia temprana** (`shield_facets`, apagada por defecto): `EarlyGuard` responde 403 con `X-Robots-Tag: noindex, nofollow` y `Cache-Control: no-store`, antes de cargar plugins y tema, si el user agent es de un crawler y el query es una combinación. Crawler: `bot/`, `bot;`, `bot-`, `spider`, `crawl`, `+http` (los que enlazan su ficha), la vista previa de Facebook y Meta, `Mediapartners`, `GoogleOther` y `Google-InspectionTool`. Sin «bot» a secas: los móviles CUBOT lo llevan en el nombre. Con sesión no se toca. La guardia solo se carga si el query contiene algo de filtros, orden o vista (una expresión regular sobre `QUERY_STRING`). Las personas navegan igual; si una persona ya dejó la combinación en la caché de páginas, el crawler recibe la copia (barata).
- **robots.txt** (`shield_facets_robots`, apagado por defecto): `Disallow` de esas combinaciones dentro de cada grupo `User-agent` (un crawler con grupo propio ignora el de `*`), con el patrón de comodines de Google (`/*?*filter_*filter_`, `/*?*filter_*,`, `/*?*filter_*%2C`…). Solo con el robots.txt virtual de WordPress: si hay un archivo físico, la pantalla lo avisa y muestra las reglas para copiarlas. Al cambiarlo se purga `/robots.txt` en el origen y en Cloudflare.
- **Cloudflare** (regla `itb-fw-facets` del firewall, apagada por defecto): la misma definición con el operador `wildcard` (todos los planes) y `cf.client.bot`, para que ni siquiera llegue al servidor. Ocupa una de las 5 reglas del plan Free (las otras tres propias dejan una libre). Ver docs/03, sección 6.
- **Alcance «todos los filtros»** (`shield_facets_scope = all`, 0.21.1): cualquier filtro cuenta, no solo los cruces. Los buscadores solo ven e indexan las URL reales (tienda, categorías, etiquetas, productos), como en el ejemplo de Google. robots.txt pasa a `Disallow: /*?*filter_`, `/*?*rating_filter=`, `/*?*_price=`, `/*?*stock_status=` y `/*?*query_type_`; la regla de Cloudflare, a `contains`.
- **404 cuando un filtro no tiene productos** (`shield_facets_empty404`, 0.21.1, apagado por defecto): recomendación de Google para las combinaciones sin resultados. En `template_redirect` (prioridad 20), si la tienda o una taxonomía de producto filtrada (`filter_*`, precio, valoración o stock; el orden no cuenta) no encuentra productos, responde 404 con la misma plantilla: el visitante ve «No se encontraron productos» con los filtros para cambiarlos. No se aplica a las peticiones de scripts (`X-Requested-With`, `X-PJAX` o `Sec-Fetch-Mode` distinto de `navigate`): los filtros AJAX de WoodMart van por PJAX y su gestor de errores recargaría la página. El coordinador de caché ve el 404 y limita su TTL en el edge a 10 minutos; a LiteSpeed Cache se le pide lo mismo (`litespeed_control_set_ttl`), así un producto que vuelve a tener stock aparece pronto. Cabecera `X-ITB-Shield: empty_filters`.
- **Las personas no se ven afectadas**: el 403, robots.txt y la regla de Cloudflare solo miran crawlers. El 404 de filtros vacíos sí es para todos, pero solo cambia el código de estado.
- **El `noindex` de más de N filtros** para personas se mantiene como estaba.
- **Probado en local**: Googlebot con dos filtros, varios valores, precio con filtro u orden → 403 (`X-ITB-Shield: facets`); un filtro o el precio solo → 200 (403 con «todos los filtros»); un móvil CUBOT con dos filtros → 200. Persona con un precio sin productos → 404 con la página de la tienda («No products were found»), también en una categoría; el mismo filtro por AJAX o `fetch` → 200; con productos → 200. El robots.txt sale con las reglas tras `User-agent: *` y sin las de orden al desmarcar «orden y vista». La regla de Cloudflare (1.838 caracteres) se aplica en el simulador.


### Fuerza bruta y enumeración (0.30.0)

Auditoría de seguridad de la 0.30.0. Todo va en el módulo Escudo, cada parte con su interruptor:

- **Límite de intentos de inicio de sesión** (`shield_login`, seguro, activo por defecto; `shield_login_attempts`, 3 a 50, 10 por defecto). `LoginGuard` cuenta los intentos fallidos por IP en dos ventanas: N en 15 minutos y 5×N en 24 horas. Al pasar cualquiera, esa IP no puede iniciar sesión (wp-login.php, Mi cuenta de WooCommerce, XML-RPC y cualquier vía que use `authenticate`), ni pedir enlaces para recuperar la contraseña, ni usar contraseñas de aplicación hasta que pase la ventana.
  - **La contraseña ni se comprueba**: `wp_authenticate_user` (prioridad 1, antes de `wp_check_password`) devuelve el error del bloqueo y `authenticate` (999) lo repite pase lo que pase antes. Un bot bloqueado no puede saber si acertó ni gasta CPU del servidor en el hash.
  - **La IP**: IPv4 tal cual (también la que llega como `::ffff:a.b.c.d`) e IPv6 por su /64, que es lo que tiene un solo cliente; sin agrupar, un VPS con IPv6 estrenaba dirección en cada intento. La IP sale de `CF-Connecting-IP` solo si la petición viene de Cloudflare (`RumCollector::clientIp`). Las IPs privadas o reservadas no se bloquean: detrás de un proxy que no pasa la IP real todos los visitantes comparten una, y el límite dejaría fuera a todo el mundo. Tampoco cuenta quien tiene la cookie de administrador firmada.
  - **Nunca por usuario** (cualquiera podría dejar fuera al administrador escribiendo su usuario) y **nunca se reinicia al acertar** (con una cuenta de cliente, un atacante reiniciaría su contador entre intentos).
  - **Sin escribir en la base de datos**: `Support\Throttle` cuenta en APCu o en la caché de objetos (contadores atómicos con caducidad) y, si no hay ninguna, en `throttle-login.php` del directorio de datos con bloqueo de archivo, como mucho 1.000 claves (se descartan las más antiguas). Un ataque distribuido no llena `wp_options` de transients.
  - **Solo se carga en peticiones que pueden iniciar sesión**: método distinto de GET, HEAD u OPTIONS, o credenciales HTTP. Una visita normal no lo ve.
  - **Registro**: un aviso `shield/login_locked` con la IP y la ventana cuando una IP llega al límite, como mucho uno cada 15 minutos.
  - **Fuera del conteo**: los fallos de contraseñas de aplicación en la REST no llegan a `wp_login_failed` (el core no lo dispara) y contarlos dejaría fuera a los sitios de pruebas con `.htpasswd`; un sitio bloqueado sí las rechaza. Pedir el enlace de una contraseña con sesión iniciada (el admin que envía «restablecer contraseña» a un usuario) tampoco cuenta.
- **Errores que no dicen si el usuario existe**: «usuario no existe», «email no existe» y «contraseña incorrecta» pasan a un mismo mensaje con el enlace para recuperar la contraseña (`authenticate`, 998; solo se cambia el texto, el código del error sigue siendo el del core para los plugins que lo miran). En «olvidé mi contraseña» el core agrega `invalidcombo` después de los filtros y no se puede igualar: ahí el límite de intentos es la protección.
- **Coexistencia**: si está activo otro limitador de intentos (Wordfence, Solid Security/iThemes, All-In-One WP Security, Shield Security, WP Cerber, Limit Login Attempts y Reloaded, Loginizer, Login LockDown, Defender, NinjaFirewall, SecuPress, BulletProof Security, MalCare), el nuestro queda en pausa (`login_by` en la config compilada y en `GET /shield/status`) y Ajustes rápidos lo dice. Dos bloqueos a la vez confunden al cliente bloqueado y al soporte.
- **Pingbacks**: con XML-RPC abierto porque un plugin lo necesita (Jetpack, la app móvil), `xmlrpc_methods` quita `pingback.ping` y `pingback.extensions.getPingbacks`, la vía con que se usa un sitio para atacar a otro. Va con el interruptor de XML-RPC.
- **Enumeración de usuarios, capa tardía**: la guardia temprana mira la cookie `wordpress_logged_in_*` sin poder validarla, así que una cookie inventada pasaba. Ahora `ShieldModule`, ya con WordPress cargado, repite la comprobación con `is_user_logged_in()`: `?author=N` sin sesión da 404 en `parse_request` (también por POST y con valores como `1abc`, que WP_Query convierte en el usuario 1; `/author/nombre/` sigue igual), `rest_endpoints` quita las rutas `/wp/v2/users` para quien no inició sesión (también las que se piden con `_embed`, `rest_route` por GET o POST o `/index.php/wp-json/`) y el sitemap del core deja de listar autores.
- **Guardia temprana**: `author` y `rest_route` también por POST (WordPress toma los query vars públicos de `$_POST`), rutas `/wp/v2/users` detrás de un idioma o de `index.php` y sin distinguir mayúsculas. En modo seguro la guardia sigue funcionando: antes bastaba con provocar el modo seguro para reabrir XML-RPC y la enumeración.
- **Clasificación de requests**: `rest_route` (por POST antes que por GET) va antes que `?wc-ajax=`, porque WordPress sirve la REST en `parse_request`, antes de que WooCommerce atienda wc-ajax: `/?wc-ajax=x&rest_route=/wc/store/checkout` era la Store API con las reglas de carga condicional de wc-ajax. `/index.php/wp-json/…` se reconoce como REST.

---

## 7. Ajustes rápidos (`Tweaks`) — reemplazo de Perfmatters

- **Riesgo:** seguro, salvo los marcados. **Por defecto:** los seguros activos.
- Lista: desactivar emojis; desactivar embeds (oEmbed discovery y `wp-embed`); quitar RSD, wlwmanifest, shortlink, generator, enlaces REST en `<head>`; dashicons solo para logueados; desactivar self-pingbacks; limitar revisiones (configurable); intervalo de autosave; quitar `wc-password-strength-meter` fuera de cuenta/checkout; desactivar el Marketing Hub, el panel de análisis y los avisos de WooCommerce Admin si no se usan (moderado); desactivar feeds RSS (opcional); desactivar comentarios globalmente (opcional); quitar jQuery Migrate (**invasivo**, solo con verificación); desactivar Google Fonts de temas conocidos (moderado).
- **Aceptación:** cada ajuste tiene su propio interruptor, descripción en español y nivel de riesgo visible.

### Implementación (fase 4)

Hooks verificados en WordPress 7.1 y WooCommerce 11.2.1:

- **Emojis**: `print_emoji_detection_script` (`wp_head` y `admin_print_scripts`), `wp_enqueue_emoji_styles`, `print_emoji_styles`, `wp_staticize_emoji` (feeds y correo) y el filtro `emoji_svg_url`.
- **Limpieza del `<head>`**: `rsd_link`, `wp_generator`, `wp_shortlink_wp_head` y `wp_shortlink_header`. `wlwmanifest_link` ya no está enganchado en el core.
- **Enlaces REST**: `rest_output_link_wp_head` y `rest_output_link_header`.
- **Embeds**: `wp_oembed_add_discovery_links` (prioridad por defecto), `wp_oembed_add_host_js` y el script `wp-embed`.
- **Autoguardado**: `AUTOSAVE_INTERVAL` se define después de `plugins_loaded`, así que la constante se define antes que el core.
- **WooCommerce Admin**: el filtro `woocommerce_admin_features` (quita `marketing`, `analytics`, `remote-inbox-notifications`). `woocommerce_admin_disabled_features` no existe.
- **Medidor de contraseña**: WooCommerce ya lo limita a carrito, checkout y cuenta. El ajuste lo quita en cualquier otra página donde lo encole un plugin.
- **Perfmatters encendido**: el módulo se apaga entero por solapamiento. La migración lee `perfmatters_options` (claves verificadas en 2.5.0 y 2.6.6: las casillas se guardan como `'1'`), propone los equivalentes y lista lo que no tiene, con dónde vive (WooCart, plugin de caché, fases 6 y 7).
- Los ajustes no seguros exigen confirmación en la REST (428) y en la pantalla.
- **Feeds** (0.29.0): con «desactivar feeds», las URL de feed responden **410** (`Este sitio no publica feeds.`, `X-Robots-Tag: noindex`) en lugar de redirigir a la portada. Un 301 hacía que lectores y buscadores siguieran pidiendo el feed y cargaran la portada entera cada vez; un 410 les dice que no existe.
- **Contenido aleatorio** (0.28.0, `random_content`, seguro, activo por defecto): WordPress 7.2 responde `/random/` (también `/random/category/x/` y `?random` en cualquier archivo) con una entrada al azar, una consulta sin caché por visita. El filtro `wp_enable_random_content_redirect` (verificado en 7.2: lo consultan las reglas de reescritura, la variable `random` y la redirección) lo apaga en todo tipo de request. Las reglas guardadas cambian solo al regenerarse: cuando el estado efectivo (módulo y ajuste) cambia al compilar la configuración, al actualizar el plugin o al desactivarlo, `RandomContent::sync` borra `rewrite_rules` y el siguiente request las vuelve a generar (EarlyFilter no oculta plugins en ese request). La migración de Perfmatters lee `disable_random_content` (2.7.2).

---

---

## 8. Gestor de assets por ruta (`AssetManager`)

- **Riesgo:** moderado. **Por defecto:** inactivo.
- **Qué hace:** desencola CSS/JS que una ruta no usa (por handle), en `wp_enqueue_scripts` con prioridad 9999 y en `wp_print_styles`/`wp_print_scripts`. Sin tocar el HTML.
- **Reglas:** por tipo de contenido, plantilla, ID, o "todo excepto". Sugerencias automáticas: assets de formularios fuera de páginas con formulario (CF7, WPForms, Fluent Forms, Gravity Forms detectando shortcode/bloque), assets de Woo fuera de páginas de Woo (moderado, con verificación), assets de sliders fuera de páginas con slider.
- **Aceptación:** UI tipo "script manager" en el admin con previsualización de la ruta; cada regla verificable con el verificador.

### Implementación (fase 7)

- **Reglas** (`itb_asset_rules`): un handle (JS o CSS) y un modo. "Nunca aquí" lo quita en las plantillas, ids o tipos de contenido elegidos; "solo aquí" lo quita en el resto del sitio. "Solo aquí" sin ningún lugar no es válida (lo quitaría en todo el sitio). La barra de administración y los assets propios (`itb-*`) no se pueden quitar.
- **Cómo se quita**: `wp_dequeue_script` / `wp_dequeue_style` en `wp_enqueue_scripts` (9999), `wp_print_styles`, `wp_print_scripts` y `wp_print_footer_scripts` (5, para lo que encolan los shortcodes). Desencolar solo quita la petición directa: si otro asset que se queda lo necesita, WordPress lo imprime igual, así que una regla nunca deja a un script sin su dependencia. Las dependencias que ya nadie necesita desaparecen solas (con CF7, `swv`).
- **Estados**: toda regla nace en prueba. Una regla en prueba solo se aplica al administrador con la sesión iniciada y la cookie firmada `itb_assets_prev` (2 h); esas páginas no se guardan en caché, y al activar o quitar la previsualización se purga su caché privada (LSCache con "Cache Logged-in Users", WP Rocket por usuario). Activar pide confirmar que se revisaron las páginas, guarda quién y cuándo, y purga la caché de páginas.
- **Inventario**: el sitio se pide la ruta a sí mismo como visitante anónimo con una cookie firmada (`itb_assets_inv`, 5 min) y un identificador de petición. Esa petición no aplica reglas, no se cachea y guarda en un transient lo que la página imprimió (handles, origen, dependencias, si se encolaron directamente, si van en el pie, shortcodes y bloques renderizados). No va en el HTML para que ninguna optimización del plugin de caché lo altere.
- **Sugerencias**: se inventaría la portada y una página de cada tipo (entrada, página, producto, tienda). Formularios y sliders (CF7, WPForms, Fluent Forms, Gravity Forms, Ninja Forms, Formidable, Slider Revolution, Smart Slider, MetaSlider): sus assets solo en las páginas cuyo contenido o datos de Elementor tienen su shortcode o bloque. Si aparece en un widget, una plantilla del tema, un bloque reutilizable o una página donde el contenido no lo incluye, se usa en cualquier página y no se sugiere nada. Si no se usa en ningún contenido, se sugiere revisar el plugin. WooCommerce: sus assets solo en la tienda (plantillas de producto y categorías, carrito, checkout, cuenta y páginas con bloques o shortcodes de productos), salvo la atribución de pedidos (registra la página de entrada) y los fragmentos del carrito. Solo se sugieren handles encolados directamente que nada necesita.
- **Delay JS**: las exclusiones de la matriz (globales de pasarelas de pago y las de cada integración activa) se pasan a WP Rocket (`rocket_delay_js_exclusions`, regex) y a LSCache (`litespeed_optm_js_defer_exc`, solo las literales). Solo agregan exclusiones.
  - Ajuste `delay_js_scope` (0.14.3, pantalla Assets → Carga de scripts):
    - `compat` (por defecto): globales, pagos y servicios, más las listas de cada integración activa.
    - `essential`: solo globales, pagos y servicios, más las integraciones marcadas como esenciales.
  - Integraciones esenciales (`delay_js.essential`, matriz 1.2.5): sus scripts no se retrasan con ninguno de los dos ajustes, porque el sitio los necesita al cargar la página. La primera es Total Sucursales: asigna la tienda con `ts_init_store`, y retrasado hasta la primera interacción, el primer «Añadir al carrito» salía sin tienda y Multi Locations lo rechazaba.
  - Una versión nueva cuya matriz cambia esas exclusiones (0.35.0) programa una purga completa al compilar, como `HtmlSettingsWatch`: las páginas guardadas llevan las etiquetas de antes y durarían días. Solo si cambió la versión de la matriz; si cambian por un ajuste o un plugin, ya purgan ellos.
  - Compatibilidad con «Delayed» de LSCache: `assets/js/itb-lsdelay.js` (0.14.5–0.15.0). Retiene `jQuery(fn)`, `load` y `DOMContentLoaded` durante la carga retrasada y los ejecuta en orden. Guarda el primer clic sin manejador. Al terminar reenvía `resize` y `scroll`. Con `lsdelay_timeout` > 0, la carga empieza sola tras ese plazo (apagado por defecto: si cae dentro de la medición de PageSpeed, sube el TBT).
  - Las listas por integración vienen de las «exclusiones en un clic» de WP Rocket, que allí son opcionales. Con WoodMart, Elementor y Site Kit dejan sin retrasar el tema, el constructor y Google.
  - Con «Delayed» de LSCache solo cuenta como excluido el script con `defer` nativo. LSCache quita `async` antes de decidir y sí retrasa esos scripts (`_js_defer`, 7.9.1).
- Probado en el sitio con Contact Form 7 6.2.2: sugerencia "solo en /contacto/", previsualización solo para el admin, y tras activar la portada en caché sin CF7 y el contacto con su formulario.

---

### Hojas de estilo tardías al head (`LateStyles`, 0.16.0)

- **Problema**: WoodMart (y otros temas y constructores que cargan CSS por módulo) imprime hojas de estilo dentro de la página, a veces después del contenido al que dan forma. Hasta que llegan, ese contenido se pinta con otra disposición y luego salta.
  - Medido en La Tienda del Pintor (71 hojas en el `<body>`): `wd-shop-off-canvas-sidebar` apila en móvil la cabecera de la tienda. Llegaba a ~3 s en móvil lento y empujaba la cuadrícula ~90 px.
  - CLS 0,31–0,44 en todas las categorías; 0,13 al adelantarla, y 0,000 al adelantarla y precargar las fuentes.
- **Detección** (Assets → Hojas de estilo tardías → Detectar):
  - Dónde mira: el inventario (petición del sitio a sí mismo con la cookie firmada) inventaría la portada, una página de cada tipo, la tienda y la categoría de productos y de entradas con más contenido.
  - Qué anota: las hojas impresas después del `<head>` (`AssetInventory::lateStyles`, comparando `wp_styles()->done` al terminar el head), externas y del propio sitio, con su URL, versión y media.
- **Aplicar** por plantilla, eligiendo hojas:
  - Solo se aceptan handles de la última detección: el cliente no manda URLs.
  - En esas plantillas, en `wp_head` prioridad 9999, se registran (si el tema aún no lo hizo) con la URL y la versión del inventario y se imprimen con `wp_print_styles`.
  - WordPress las marca como impresas y no las repite cuando el tema las pide después.
  - Van al final del head, detrás de todo el CSS que ya estaba arriba, así que el orden de la cascada respecto al head no cambia.
  - Las hojas en línea no se tocan: se imprimen justo antes de su contenido.
- **Riesgo**: moderado, con el gestor de assets. Guardar purga la caché y queda en el registro. Probado en local: la hoja pasa al head sin duplicarse, solo en las plantillas elegidas; un handle no detectado se rechaza.

### Carga de scripts (`ScriptLoading`, 0.14.0)

Módulo aparte del gestor de assets, riesgo moderado, apagado por defecto. Se ajusta en la pantalla Assets. Sin output buffering: todo va por los filtros de scripts del núcleo.

- **Diferido nativo:** pide la estrategia `defer` de WordPress 6.3+ (`add_data( $handle, 'strategy', 'defer' )`) solo para los scripts que el núcleo de verdad va a diferir.
  - Se replica `WP_Scripts::filter_eligible_strategies`: un script es elegible si no lleva código en línea «after» y todos sus dependientes que se imprimen también son diferibles. Los alias son transparentes.
  - Motivo: si un script de la cabecera pide `defer` y no es elegible, WordPress 6.4+ lo mueve al pie (`do_item`, «Move this script to the footer»). Un código en línea del cuerpo que lo usara fallaría. Se vio en pruebas.
  - Quedan como están: jQuery (`jquery`, `jquery-core`, `jquery-migrate`), los scripts propios, los handles excluidos a mano, y las exclusiones de la matriz y de LiteSpeed Cache con sus dependencias (`DelayJsExclusions::exclusionPatterns`).
  - Las exclusiones de delay JS se aplican también en el carrito, el pago y la cuenta (0.20.0), y siempre incluyen la pareja en línea de WooCommerce `wcUpdateDependencyRegistry` (`DelayJsExclusions::INLINE_PAIRS`). Detalle en docs/05, versión 0.20.0.
- **Prioridad baja** (0.29.0): un script que se difiere lleva además `fetchpriority="low"` (`add_data( $handle, 'fetchpriority', 'low' )`, WordPress 6.9+), salvo que ya tenga una prioridad propia. Así no compite con la imagen LCP ni con las hojas de estilo por el ancho de banda del principio.
- **Retraso selectivo:** solo los scripts cuyo `src` o código en línea contiene uno de los patrones indicados.
  - Las etiquetas pasan a `type="text/plain" data-itb-delay`, con `src` → `data-itb-src`, en `script_loader_tag`, `wp_script_attributes` y `wp_inline_script_attributes`. El código «before», «after» y las traducciones de un handle retrasado también se retrasan.
  - `itb-delay.js` (< 1 KB, en línea) los activa en orden en la primera interacción o tras el plazo configurado. Espera a cada script externo sin `async`/`defer` antes de ejecutar el siguiente.
  - Lo que un plugin imprime con `echo` no se puede retrasar.
  - **Atribución de pedidos** (0.28.0): `wc-order-attribution` y `sourcebuster-js` nunca se retrasan, aunque un patrón los cubra (`ScriptLoadingModule::DELAY_KEEP`, también su código en línea), y con LiteSpeed Cache o WP Rocket se agregan a sus exclusiones (`DelayJsExclusions::WOO_ATTRIBUTION`). Retrasados hasta la interacción, una visita que llega de un anuncio y compra sin tocar antes la página pierde su origen. Verificado en WooCommerce trunk (`OrderAttributionController`); ni WP Rocket 3.24.4 ni LiteSpeed Cache 7.9.5 los excluyen.
- **Coexistencia:**
  - Si LiteSpeed Cache tiene «Load JS Deferred» (cualquier modo) o el modo invitado, o WP Rocket tiene `defer_all_js`/`delay_js`, el diferido no hace nada.
  - Si LiteSpeed «Delayed» o WP Rocket `delay_js` ya retrasan todo, el retraso tampoco.
  - Perfmatters, FlyingPress y NitroPack apagan el módulo.
- **Aceptación** (verificado en una instancia local con WooCommerce 11.2.1, LiteSpeed Cache y EWWW):
  - Librería y dependiente diferidos en orden, con jQuery disponible.
  - El script con código «after» se queda en la cabecera.
  - Los terceros, inertes hasta la interacción y ejecutados en orden después.
  - Con plazo, cargan sin interacción.
  - Agregar al carrito funciona.
  - Sin errores de consola.

## 9. Pistas de frontend (`FrontendHints`)

- **Riesgo:** seguro. **Por defecto:** activo cuando hay datos de RUM.
- **Datos no confiables:** los beacons de RUM no llevan autenticación, así que cualquiera puede enviar datos falsos. Solo se aceptan como LCP URLs del mismo origen que correspondan a un adjunto de la biblioteca de medios (resuelto en el job diario, nunca en el frontend), y solo se usan valores que se repiten en ≥ 50 muestras de ≥ 20 IP-hash distintas en el hub.
- **LCP:** el RUM reporta el elemento LCP por plantilla y dispositivo (URL de imagen y selector). Con ≥ 50 muestras: agregar `fetchpriority="high"` y quitar `loading="lazy"` a esa imagen vía `wp_get_attachment_image_attributes` y `wp_content_img_tag`; `<link rel="preload" as="image">` con `imagesrcset` en `wp_head`.
- **Fachadas:** YouTube y Vimeo con `embed_oembed_html` (miniatura + carga al tocar).
- **Preconnect** a los orígenes de terceros detectados como críticos.
- Delay de JS de terceros y fuentes: **delegar** al plugin de caché, alimentando sus exclusiones con la matriz.
- **Aceptación:** mejora de LCP p75 en móvil en las plantillas afectadas, medida por RUM antes/después.

### Implementación (fase 6)

- **Origen de los datos**: la imagen LCP por plantilla la decide la tarea diaria del RUM (`RumInsights`) con los datos móviles de 14 días. Hacen falta 50 muestras, unos 20 visitantes distintos (estimados con el mapa de bits de IP-hash) y que la misma imagen sea el LCP en al menos el 60 % de las visitas de esa plantilla.
- **Tipos de imagen LCP**:
  - Una imagen fija (la portada, por ejemplo): un adjunto de la biblioteca, resuelto con `attachment_url_to_postid` sobre la ruta sin sufijo de tamaño.
  - **`featured`**: la imagen destacada de cada página (fichas de producto, entradas). El RUM compara el nombre de archivo del LCP con el de la imagen destacada que la página le pasa en su configuración. Así una plantilla con imágenes distintas en cada página también se aprovecha.
- **En la página**:
  - `fetchpriority="high"` y `loading="eager"` en esa imagen (`wp_get_attachment_image_attributes` y `wp_content_img_tag`).
  - Con una imagen fija, además `<link rel="preload" as="image" media="(max-width: 767px)">` con la URL que midió el RUM. Solo en móvil: en escritorio el navegador elegiría otro tamaño y la precarga se desperdiciaría.
- **Fachadas** (`embed_oembed_html`): YouTube con miniatura de `i.ytimg.com` y Vimeo sin miniatura (no hay forma oficial de obtenerla sin pedirla a su API). El iframe se crea al tocar, con `autoplay=1`. No se tocan los iframes con `enablejsapi`. El CSS y el JS (unos cientos de bytes en línea) solo se imprimen en páginas con alguna fachada. Probado en el sitio: sin iframes al cargar y el reproductor aparece al tocar.
- **Con WP Rocket** (0.28.0, `RocketFeatures`): si su optimización de la imagen LCP («above the fold», activa salvo sin licencia o con el filtro `rocket_above_the_fold_optimization`) está activa, no se imprime la precarga propia: el navegador bajaría dos archivos si cada uno elige otro tamaño. La imagen sigue con prioridad alta y sin lazy load. Con su «Preload fonts» (`auto_preload_fonts`) se dejan las fuentes del RUM y quedan solo las elegidas a mano. Navegación lo explica en cada ajuste; Diagnóstico recomienda apagar su «Enable link preloading» (`preload_links`) con la navegación instantánea activa y avisa si su «Lazy render» (`rocket_lrc_optimization`) convive con los elementos diferidos propios. Verificado en WP Rocket 3.24.4.
- **Preconnect**: no implementado. Las imágenes LCP que se aceptan son del mismo origen, y para terceros haría falta medir sus recursos en el RUM. Queda para cuando haya datos reales.
- **Fuentes del primer render** (0.15.0, `hints_fonts`, activo por defecto):
  - El beacon informa hasta 2 fuentes del propio sitio (`woff2`, `woff`, `ttf`, `otf`) pedidas antes del LCP. Son las del primer render: el navegador solo descarga una fuente cuando hay texto que la usa.
  - La tarea diaria elige hasta 2 por plantilla (ambos dispositivos). Requisitos: 30 muestras, 15 visitantes distintos, al menos la mitad de muestras que la más pedida, y que la ruta sea un archivo de fuente que existe bajo la raíz de WordPress (sin `..`).
  - En la página van como `<link rel="preload" as="font" crossorigin>` en `wp_head` prioridad 1 (antes que la imagen LCP) y en la cabecera `Link` (Early Hints con Cloudflare).
  - Sin ellas, la fuente llega tarde y el texto salta al cambiar de la fuente del sistema (CLS).
  - Las de Google Fonts no se precargan: llegan tarde aunque se precarguen (otro origen) y sus URLs cambian. El Diagnóstico recomienda servirlas en local desde el tema o el constructor.
  - **A mano** (0.16.0, `fonts_manual`, Navegación): hasta 3 fuentes del propio sitio para todas las páginas, sin esperar al RUM. Van antes que las del RUM, con un total de hasta 3 por página. Se aceptan URLs del propio host o rutas, con extensión de fuente, sin `..` ni comillas.
- **Elementos diferidos de Elementor** (0.17.0, `LazyElements`, moderado, apagado por defecto: `lazy_elements` y `lazy_documents`, Navegación):
  - Lo que no se ve al cargar se imprime dentro de un `<template>`: el navegador lo lee pero no lo convierte en DOM, no calcula estilos ni maqueta y no descarga sus imágenes. `itb-lazy.js` (2 KB, en línea, sin retrasar) lo pasa al DOM: «al acercarse» (IntersectionObserver, 600 px antes) o «al interactuar» (cursor, toque, tecla o foco: para menús desplegables). Lo oculto (sin caja) también pasa en la primera interacción; todo pasa antes de imprimir y si la URL lleva un ancla.
  - Por documento (bloques HTML de WoodMart, plantillas): filtro `elementor/frontend/the_content`. «Detectar documentos» inventaría las páginas de muestra y lista cada documento con su tamaño, etiquetas, imágenes y dónde se imprime (menú, cabecera, pie o contenido, por la pila de llamadas), con una sugerencia: lo de los menús, al interactuar; el pie y el contenido grande, al acercarse; la cabecera nunca.
  - Por elemento, con clases CSS en Elementor: `itb-lazy`, `itb-lazy-interaction` e `itb-lazy-h600` (alto reservado). `before_render`/`after_render` imprimen comentarios marcadores; la caché de elementos de Elementor (activa por defecto) guarda el HTML con ellos y lo sirve sin pasar por esos hooks, y el filtro del documento los convierte en el envoltorio. Si Imagina Turbo se apaga, quedan como comentarios: el contenido se ve normal. Al cambiar el ajuste se vacía esa caché (`_elementor_element_cache`) y la de fragmentos.
  - Al pasar al DOM: los `<style>` y `<link>` de cada plantilla se mueven al lugar del marcador desde el principio (Elementor y WoodMart imprimen el CSS de un widget solo con su primera aparición), los scripts que el plugin de caché retrasa se ejecutan si su carga ya terminó, y si Elementor ya se inició se le piden los manejadores de cada elemento (`runReadyTrigger`; WoodMart engancha sus carruseles ahí).
  - Probado en la instancia de pruebas (Elementor 4.3.5, LSCache con JS retrasado): 227 nodos al cargar y ninguna imagen del contenedor diferido; el megamenú pasa con la primera interacción, el contenedor al hacer scroll (6 imágenes, 330 nodos) y Elementor inicia sus 38 elementos, sin errores.
  - Límites: hasta que se muestra, lo diferido no lo ven otros scripts que lo buscan al cargar, la búsqueda del navegador ni Google (sus enlaces pueden no contar). Úsalo en contenido sin valor para SEO o repetido en otra parte.

---

## 10. Base de datos (`Database`)

- **Riesgo:** moderado. **Por defecto:** solo auditoría; acciones manuales o programadas por el usuario.
- **Auditoría:** tamaño del autoload y top 20 opciones; opciones de plugins inactivos; transients expirados; Action Scheduler (completadas/fallidas > 30 días); revisiones; postmeta huérfano; estado de HPOS; índices sugeridos para `wp_postmeta` (solo recomendación).
- **Acciones:** limpiar transients expirados, purgar Action Scheduler antiguo, limitar revisiones, cambiar `autoload` a `no` en opciones de plugins inactivos (con confirmación y respaldo de la fila). Nunca borrar tablas automáticamente.
- **Aceptación:** cada acción crea un respaldo restaurable y un evento en el registro.

### Implementación (fase 7)

- **Auditoría** (siempre disponible, solo lectura, a petición): tamaño y top 20 del autoload con su dueño (núcleo, plugin activo, plugin inactivo, desconocido), opciones de plugins inactivos (por el nombre de su carpeta; si coincide también con uno activo, se trata como activo), transients expirados en `wp_options`, Action Scheduler terminado hace más de 30 días, revisiones que sobran, postmeta huérfano, HPOS (y la sincronización), índices de `wp_postmeta` con la recomendación de un índice compuesto a partir de 200.000 filas, y las 15 tablas más grandes.
- **Acciones** (con el módulo activo y confirmación): transients expirados, Action Scheduler antiguo (con sus registros), revisiones que sobran (conserva las N más recientes de cada contenido; N es el de "Limitar revisiones" si ese ajuste está activo) y autoload desactivado en opciones elegidas de plugins inactivos (rechaza cualquier otra). Por tandas de 1.000 filas.
- **Respaldo**: antes de tocar nada, cada fila va a `itb_db_backups` con un lote; si el respaldo no se completa, no se borra nada. Restaurar vuelve a insertar las filas borradas (las que ya existan se dejan) y devuelve los valores cambiados al original exacto (por ejemplo, el `auto` de autoload). Lotes de 30 días.
- **Programación**: opcional, cada N días, con las mismas acciones salvo el autoload (siempre manual), desde la tarea diaria `itb_db_daily`.

### Plugins y temas desinstalados (0.27.0)

Caso real (imaginalaweb.com): autoload de 1,7 MB (4.070 opciones) con «Opciones de plugins inactivos: 0». Unos 935 KB (2.885 opciones) eran restos de plugins y temas que ya no estaban instalados (Jupiter, GOTMLS, Asset CleanUp, Booster, Yoast, LearnDash, Slider Revolution, Jetpack, WooCommerce…) y un payload de spam. Tras limpiarlo, 419 KB. La atribución por carpeta solo ve lo instalado.

- **Dueños conocidos**: la sección `option_owners` de la matriz (versión 1.2.0, esquema en `data/compat-matrix-README.md`) lista por plugin o tema sus prefijos y nombres exactos de opción. Se cruza con `get_plugins()` y `wp_get_themes()`: si nada de la entrada (ni de su familia: `woocommerce-payments` cuenta como WooCommerce, un tema hijo como su tema) está instalado, la opción es huérfana.
- **Nunca se tocan**: las del núcleo, las de algo instalado (activo o no), las de un tema instalado y las de prefijos ambiguos (`edd_` de los actualizadores EDD, `fs_`/Freemius, `perfmatters` que Imagina Turbo importa, `itb_`, `client_`…). Un prefijo que coincide con la carpeta de otra cosa instalada (`pdt_` con un plugin `pdt-…`) también cuenta como compartido. El nombre exacto gana al prefijo compartido (`redux_builder_amp` es de AMP).
- **Agrupadas** por plugin o tema de origen con cantidad, peso y peso con autoload, de la que más pesa a la que menos (los restos de infecciones primero).
- **Acciones** con respaldo restaurable, sobre grupos (la lista se recalcula en el servidor; el admin solo elige grupos): «Quitar del autoload» (`orphans_autoload`, no borra nada) y «Borrar» (`orphans_delete`, solo grupos confirmados; los de prefijos que también traen temas o plugins de terceros, como `option_tree` o `jetpack`, solo se quitan del autoload). Hasta 1.000 opciones por ejecución; si quedan más, lo dice.
- **Opciones grandes sin dueño** (con autoload, 20 KB o más, sin prefijo conocido, como un hash de 208 KB): solo «quitar del autoload», con una vista previa del inicio del valor (sin caracteres de control y con lo que parezca un token tapado) para que el dueño decida.
- **Restos de infecciones**: `client_data_run` (JSON con `stat`, `pages` con slug y artículo, `redirects` y `url_format`, más `client_data_fail` y `client_date_update`) o cualquier opción con la misma forma y palabras de spam (casino, apuestas, farmacia, préstamos…). Alerta de seguridad: resto de una infección; se piden las 3 primeras URLs (200 = error, puede estar publicándose; 404 = aviso) y se recomienda un análisis completo con el antimalware instalado (Wordfence, Sucuri, MalCare…). El grupo «Resto de una infección» se puede borrar.
- **Alerta de autoload**: aviso por encima de ~800 KB con el tamaño, las opciones y cuánto se recuperaría quitando del autoload solo lo huérfano.
- La auditoría se repite sola cada semana en la tarea diaria, para que las alertas estén al día aunque nadie abra la pantalla. Las alertas usan auditorías de los últimos 30 días.
- La matriz va dentro del plugin. Mientras el hub no sirva `/v1/compat/latest`, los prefijos nuevos llegan con las versiones del plugin.
- Probado en el sitio: las cuatro acciones y sus restauraciones devolvieron el estado exacto.

---

## 11. RUM (`Rum`)

- **Riesgo:** seguro. **Por defecto:** activo al 5 %.
- `itb-rum.js` (< 3 KB): LCP (y su elemento), INP aproximado, CLS, TTFB, `activationStart` (prerender), `navigation.type` (`back_forward` = bfcache), `notRestoredReasons` cuando exista, tipo de dispositivo y transición a la siguiente página.
- Envío con `navigator.sendBeacon` en `pagehide`, **directo al hub** (no al servidor del cliente). Sin datos personales; IP no se guarda.
- Alternativa sin hub: endpoint local mínimo con `SHORTINIT` que solo agrega contadores.

### Implementación (fase 6)

- **Carga del script**: un script en línea en cada página del frontend sin sesión guarda la plantilla actual en `sessionStorage` (para medir de qué plantilla viene cada visita) y decide la muestra (5 %). Solo la muestra descarga `itb-rum.js` (2,0 KB). En un prerender espera a `prerenderingchange`.
- **Qué mide**:
  - LCP (y la ruta de su imagen si es del mismo sitio), INP aproximado (Event Timing, umbral de 40 ms), CLS (ventanas de sesión) y TTFB.
  - El tipo de navegación: normal, recarga, atrás sin bfcache, restaurada del bfcache, prerender (`activationStart`) o prefetch (`deliveryType`).
  - `notRestoredReasons` y la transición plantilla anterior → ruta actual.
  - El beacon se envía con `sendBeacon` al ocultarse la página. Una vuelta desde el bfcache envía uno mínimo en `pageshow`.
- **Endpoint local**: `POST /?itb-rum=1`, atendido en el loader MU antes de cargar plugins (como la guardia del escudo). Responde en unos 15 ms en el sitio de pruebas. Valida el origen, limita el tamaño a 2 KB y, si hay APCu, limita a 30 beacons por minuto e IP. Hace dos `INSERT … ON DUPLICATE KEY UPDATE`. Se eligió el loader en vez de `SHORTINIT` porque no exige adivinar la ruta de `wp-load.php` desde un archivo propio.
- **Almacenamiento**: solo contadores.
  - `itb_rum_hist`: histogramas por hora, plantilla, dispositivo y métrica. El p75 sale de los intervalos: 25 ms para LCP y TTFB, 10 ms para INP, 0,01 para CLS.
  - `itb_rum_events`: por día, imagen LCP, página siguiente y causas de bfcache, con un mapa de 64 bits (`ip_bits`): un bit por hash de IP con sal diaria. Con conteo lineal estima visitantes distintos. **La IP no se guarda.**
  - Retención: 30 días.
- **Con hub**: si el sitio está registrado, los beacons van a `{hub}/v1/rum?site={id}` (el hub simulado lo acepta).
- **Probado en Chromium** con la muestra al 100 %: beacons de navegación normal, prefetch, recarga y bfcache, transición portada → tienda, LCP con su imagen, CLS y TTFB.

### Motor del navegador y causa del INP (0.28.0)

- **Por navegador**: el colector clasifica el agente de usuario en Chromium (`c`), Safari/WebKit (`s`, también cualquier navegador de iPhone o iPad) y Firefox (`f`), y guarda además `lcp_{motor}`, `inp_{motor}` y un contador `eng`. Navegación muestra visitas, porcentaje y p75 de LCP e INP por motor: un sitio puede ir bien en Chrome y mal en Safari, que no informa a Chrome UX Report. El agente de usuario no se guarda.
- **Qué frena las interacciones**: con un INP de 200 ms o más, `itb-rum.js` busca en los Long Animation Frames (Chrome 123+) que se solapan con la interacción el script más largo y envía su origen: `p:<plugin>`, `t:<tema>`, `core` o `h:<dominio>`. El colector solo acepta esas formas (y convierte el propio dominio en `site`), y lo guarda como evento `inp` por día. Navegación lista las 10 causas más frecuentes de 7 días. El script queda en 3,0 KB minificado (límite 3 KB).

### Presupuestos de rendimiento (`Budgets`, 0.19.0)

- **Peso de la carga en el RUM**: `itb-rum.js` suma, hasta el evento `load`, las peticiones y los KB de JS, CSS y total (Resource Timing, `encodedBodySize`: el tamaño del cuerpo, sin contar la caché del navegador). De otros dominios los KB solo cuentan si mandan `Timing-Allow-Origin`; la petición sí. El script queda en 2,9 KB minificado. Métricas nuevas del histograma: `req` (intervalos de 5), `js` (10 KB), `css` (5 KB) y `kb` (50 KB).
- **Presupuestos** (ajuste `budgets`, Navegación → Presupuestos de rendimiento): LCP 2.500 ms, INP 200 ms, CLS 0,1, TTFB 800 ms, 80 peticiones, 400 KB de JS, 150 KB de CSS y 2.500 KB en total por defecto. 0 = sin vigilar. Una plantilla de la flota puede fijarlos (`FleetPolicy::SETTINGS`).
- **Comparación diaria** (con la tarea del RUM, o «Comprobar ahora»): el p75 de 7 días del sitio entero por dispositivo (`RumReport::vitals( $rows, true )`) y de cada plantilla con al menos 20 visitas. El registro avisa solo de lo que cambia: lo que pasa a estar por encima (advertencia) y lo que vuelve a estar dentro (info). El mensaje lista tres casos (la columna tiene 255 caracteres) y el contexto del evento, todos.
- **Visitas que no se miden** (0.20.0): las de Lighthouse (también PageSpeed Insights, `Chrome-Lighthouse` en el agente de usuario) y las del verificador (`ImaginaTurboVerifier`). No son visitantes reales y con la muestra al 5 % un par de corridas al día movería el p75 de un sitio pequeño.
- **Hub**: la telemetría lleva `budgets` con los presupuestos, el p75 del sitio por dispositivo y los excesos por plantilla (solo agregados del RUM).
- **Probado en local** con 132 visitas de Chromium (escritorio y móvil): la ficha de producto quedó en 53 peticiones, 515 KB de JS y 478 KB de CSS; avisó del JS y el CSS, y al subir los presupuestos los excesos desaparecieron. Al agregar el sitio entero, una prueba encontró que el mismo intervalo de dos plantillas se sobrescribía en vez de sumarse; quedó corregido antes de publicar.

---

## 12. Integración con Imagina Search (`Integrations/ImaginaSearch`)

- Detectar el plugin. Registrar su namespace REST como tipo de request propio para la carga condicional (cargar solo Imagina Search + WooCommerce si consulta precios/stock).
- Excluir sus URLs de resultados del prerender y del edge si son dinámicas.
- Mostrar en el perfilador el costo de cada búsqueda.

### Implementación (fase 5)

Verificado en `augusto97/imagina-search` (Woo Smart Search 6.0.2):

- Es el plugin `woo-smart-search/woo-smart-search.php`; se reconoce por el archivo aunque cambie la carpeta.
- Namespace REST `wss/v1`. En modo WooCommerce usa `wc_get_product()`, así que WooCommerce queda protegido en su regla.
- Aparece como candidato aunque no haya muestras, con todos los plugins ajenos propuestos y como pruebas una búsqueda real (primera palabra del primer producto) y `/popular`.
- Su límite de 30 búsquedas por minuto e IP (`wss_rate_limit`) se levanta solo en los requests de experimento.
- La página de resultados (`results_page_id`) imprime el término y pide los resultados desde el navegador: el HTML es cacheable por URL. Su ruta va a la config (`imagina_search.results_path`). Como siempre lleva `?q=`, el core ya la excluye de la especulación (con enlaces permanentes excluye toda URL con query).
- El costo de cada búsqueda ya sale en el perfilador, con la ruta `wss/v1`.

---

## 13. Hub (`Hub`) y compatibilidad remota (`Compat\RemoteUpdater`)

- El plugin se identifica con la licencia de Imagina Updater + una clave por sitio (HMAC).
- Envía telemetría agregada cada hora por Action Scheduler (lotes, gzip). Si el hub no responde, reintenta con backoff y descarta después de 24 h.
- Descarga la matriz de compatibilidad firmada (ed25519, `sodium_crypto_sign_verify_detached`, clave pública incluida en el plugin). Si la firma falla, conserva la versión anterior.
- Recibe plantillas de flota (configuración estándar) y reporta desviaciones.

### Implementación de la flota (fase 8)

- **Plantilla**: se descarga del hub en la tarea diaria `itb_fleet_daily` o con "Consultar el hub", firmada en los dos sentidos. Se valida con las mismas reglas que los ajustes y se guarda tal como llegó; si el hub falla o la firma no cuadra, se conserva la anterior (regla 7).
- **Desviaciones**: ajustes, módulos y ajustes rápidos se comparan con la configuración del sitio; Cloudflare, con el plan del sitio filtrado por las reglas y ajustes que pide la plantilla (falta, distinta, cambiada a mano, bloqueada). Se muestran con su riesgo y viajan en la telemetría.
- **Aplicar**: desde el admin, todo lo no invasivo tras confirmar. Antes se guarda un snapshot de lo que la plantilla puede tocar (revertible desde la pantalla) y Cloudflare guarda el suyo de la zona. Se aplica lo del sitio, se recompila, y Cloudflare usa la config nueva (si la plantilla enciende el módulo, sus reglas ya cuentan).
- **Por lotes desde el hub**: solo si el administrador lo autorizó (`fleet_remote`, con confirmación). La petición va firmada con la clave del sitio, caduca en 5 minutos, no se acepta dos veces y está limitada a 60 por hora. El sitio no acepta configuración en la petición: descarga la plantilla del hub y la aplica solo si la versión coincide con la pedida.
- **Nunca por plantilla**: lo invasivo (carga condicional, quitar jQuery Migrate), reglas de Cloudflare que alguien cambió a mano en el panel, Cloudflare con el módulo apagado, DNS, SSL y certificados (regla 8).
- Detalle del protocolo en `docs/04-admin-y-api.md`.

---

## 14. Asistentes de IA (`Integrations/Abilities`, 0.15.0)

- **Qué es**: habilidades registradas en la Abilities API de WordPress (6.9+). Un cliente MCP (con el plugin MCP Adapter) o la REST `wp-abilities/v1` las usa con las credenciales de un administrador. Idea tomada de Warp Performance.
- **Lectura** (siempre, con el permiso del admin): `imagina-turbo/get-status`, `get-vitals` (RUM de 7 o 30 días), `get-cache-status`, `get-platform-audit` y `get-events`.
- **Escritura** (solo con `ai_write`, apagado por defecto; si está apagado ni se registran): `imagina-turbo/purge-cache` (todo, una URL o un tag) y `imagina-turbo/set-module`.
- **Seguridad**:
  - Cada habilidad llama a la ruta REST del admin que ya existe (`rest_do_request`), con sus mismas validaciones.
  - `set-module` no envía `confirm`: un asistente solo puede encender módulos de riesgo seguro (regla 3). Desde la 0.21.2 tampoco apaga los demás: solo toca `Abilities::AI_MODULES` (profiler, tweaks, speculation, rum y frontend_hints), que son seguros y no protegen el sitio. Un asistente lee texto de terceros (reseñas, correos, páginas) que puede traer instrucciones escondidas; «apaga el firewall y Turnstile» no debe funcionar nunca.
  - `purge-cache` va marcada `destructive` (los clientes MCP piden confirmación) y purgar todo, como mucho una vez cada 10 minutos (0.21.2).
  - Toda escritura queda en el registro de eventos con el usuario y la entrada. Activar `ai_write` también queda registrado, como advertencia. Importar ajustes nunca cambia `ai_write` (0.21.2).
- **Costo**: no se registra nada en el HTML público. En las demás peticiones son dos `add_action`; el registro real solo ocurre si algo pide la lista de habilidades.
- **Metadatos**: `meta.public` y `meta.mcp.public`. Anotaciones `readonly`/`idempotent` en las de lectura y `destructive` solo en `purge-cache`.
- **Verificado en el código de WordPress 7.1.3** (`wp-includes/abilities-api.php`). Probado en local: las cinco de lectura, purgar una URL, el rechazo de un módulo moderado, de un módulo desconocido y de un tipo inválido, y el permiso sin sesión.

## 15. Zaraz (`Integrations/ZarazBridge`, 0.18.0)

- **Qué es**: Google Analytics 4 y el píxel de Meta se ejecutan en Cloudflare (Zaraz) en vez de en el navegador. Detalle de la API, el ciclo y los límites: `docs/03`, sección 10.
- **Riesgo**: moderado. Nada cambia hasta que el admin lo aplica desde Cloudflare → Zaraz (con confirmación) y la herramienta queda escrita en Zaraz.
- **En el sitio**, con el reemplazo activo (config compilada `zaraz`):
  - Site Kit deja de imprimir GA4 (`googlesitekit_analytics-4_tag_blocked`) y Meta for WooCommerce deja el píxel y su API de conversiones (`facebook_for_woocommerce_integration_pixel_enabled`). En todas las peticiones, no solo las que traen `CF-Ray`: la caché de páginas es la misma para el origen y el borde.
  - En la ficha, el carrito, el pago y el pedido recibido: `window.itbZaraz` con los datos de e-commerce de WooCommerce y `itb-zaraz.js` (1,3 KB minificado, sin dependencias), que los envía con `zaraz.ecommerce` cuando Zaraz carga y arma «Product Added». El pedido solo con su clave correcta y una vez por navegador.
  - WooCommerce se carga después que Imagina Turbo: la comprobación de que existe se hace al imprimir, no al registrar.
- **Costo**: en las páginas sin WooCommerce, dos `add_filter`. En las de la tienda, un `wp_footer` que lee el carrito ya cargado.
- **Vigilancia**: la tarea horaria devuelve las etiquetas del sitio si Zaraz pierde las herramientas, se apaga o la zona se pausa.
- **Probado en local** con el simulador de la API: aplicar y revertir, publicación en vista previa, configuración con secretos, los dos filtros, los datos de ficha, carrito, pago y pedido (y el pedido con clave incorrecta), «Product Added» por formulario y por `added_to_cart`, y la salud con la zona pausada.

## 16. Auditoría de imágenes (`Core\ImageAudit`, 0.19.0)

- **Qué es**: Diagnóstico → Imágenes. Recorre la biblioteca de medios por lotes (8 s por paso; el admin repite hasta terminar) y revisa el optimizador. Solo lee y recomienda: Imagina Turbo no cambia los ajustes de otro plugin (regla 6).
- **Biblioteca**: imágenes por tipo, peso del archivo que se sirve y de sus tamaños (`filesize` de los metadatos, o del disco), cobertura de WebP y AVIF de los JPG y PNG con todos sus tamaños (en las dos formas de nombrar, `foto.jpg.webp` y `foto.webp`), originales de más de 2.560 px y archivos de más de 1 MB (los 15 más pesados de cada lista, con enlace), adjuntos sin archivo o sin metadatos.
- **EWWW Image Optimizer** (opciones verificadas en el código de la 8.9.0): nivel JPG (Pixel Perfect es sin pérdida), WebP y su calidad efectiva (vacía = 75; EWWW la limita a 92), «Sharpen Images» (sharp YUV al crear el WebP), redimensionado, quitar metadatos, la cola (`ewwwio_queue`, `ewwwio_images.pending`, `ewww_image_optimizer_bulk_resume`), imágenes optimizadas y ahorro. La versión sale de la cabecera del plugin: la constante es un entero (890).
- **Dato del código de EWWW**: convierte los JPG a WebP siempre con pérdida (`cwebp -q` o Imagick con esa calidad) y los PNG sin pérdida. La auditoría lo dice cuando WebP está activo, porque hay clientes que no aceptan ninguna pérdida.
- **Recomendaciones**: sin optimizador o con dos a la vez, WebP apagado, calidad WebP por debajo de 90, Sharpen Images, JPG sin comprimir o con pérdida (Premium), quitar metadatos, redimensionar si hay originales enormes, cola a medias, cobertura WebP por debajo del 90 %, archivos pesados y adjuntos sin archivo.
- **Otros optimizadores detectados**: ShortPixel, Imagify, Smush, Converter for Media, Optimole y TinyPNG (solo el nombre, para avisar del doble procesado).
- **Probado en local** con EWWW 8.9.0 real y dos fotos de prueba: la de 3.200 px la redimensionó EWWW al subirla (por eso no figura como enorme), detectó la calidad 75, la cola de las subidas nuevas y la cobertura WebP del 82 %.

## 17. Turnstile (`Modules\Turnstile`, 0.21.0)

- **Qué es**: la verificación invisible de Cloudflare (gratis, sin límite de uso) en los formularios que atacan los bots. Cada formulario con su interruptor: inicio de sesión, registro, recuperar contraseña y pago. Se puede proteger el login y el registro sin tocar el pago, o al revés.
- **Riesgo**: moderado, apagado por defecto. **Ningún formulario se activa sin probar las claves**: el admin resuelve un widget real con la clave del sitio y el servidor verifica ese token con la clave secreta guardada. La prueba deja una firma de las dos claves; si cualquiera cambia, los formularios se apagan hasta repetirla. Con unas claves mal puestas nadie podría entrar.
- **Clave secreta**: cifrada como el token de Cloudflare (`itb_turnstile_secret`, sodium); solo se ven sus últimos 4 caracteres.
- **Dónde va el widget y dónde se verifica** (WooCommerce 11.2.1, WordPress 6.8):
  - wp-login.php y la URL de acceso que lo carga (WPS Hide Login): `login_form`/`authenticate`, `register_form`/`registration_errors`, `lostpassword_form`/`lostpassword_post`. El de `authenticate` va al final y su error reemplaza al de la contraseña: si no, un bot sabría cuál es la buena por el cambio de mensaje. Solo dentro de wp-login.php (`login_init`): `authenticate` también corre en XML-RPC, en las contraseñas de aplicación y en el login de WooCommerce.
  - Mi cuenta: `woocommerce_login_form`/`woocommerce_process_login_errors`, `woocommerce_register_form`/`woocommerce_process_registration_errors`, `woocommerce_lostpassword_form` + `lostpassword_post` (WooCommerce y el core lo disparan: se verifica una vez por request). También el formulario de acceso del pago y el de un menú o ventana emergente del tema que use `woocommerce_login_form`.
  - Pago clásico: el widget en `woocommerce_checkout_after_customer_details`, fuera del fragmento que se recarga; se verifica en `woocommerce_after_checkout_validation`. Si ya hay otros errores no se gasta el token.
  - **Todas las vías por las que WooCommerce crea un pedido o inicia sesión pasan por la verificación (0.21.2).** Hasta la 0.21.1 solo se comprobaba `?wc-ajax=checkout` y el POST normal, pero WooCommerce procesa el formulario de pago, el login y el registro en `wp_loaded` con cualquier `?wc-ajax=` (también uno inventado), con `admin-ajax.php?action=woocommerce_checkout`, y la Store API sigue respondiendo en `/wc/store/checkout` sin versión. Probado en local: con 0.21.1 las tres creaban pedidos sin token y el login de Mi cuenta por admin-ajax abría sesión. Ahora el módulo no se salta los requests AJAX ni REST y solo hay dos excepciones: el recálculo de totales (`woocommerce_checkout_update_totals`) y los endpoints exprés de `TurnstileModule::EXPRESS_ENDPOINTS` (`wc_stripe_create_order`, `wcpay_create_order`), que tienen su propia protección en la pasarela.
  - Pago por bloques: el contenedor va después del bloque (lo que se mete dentro del árbol de React se pierde) y solo aparece, flotando abajo, si Cloudflare pide interacción. El token viaja en los datos de extensión (`setExtensionData('imagina-turbo', {turnstile})`, registrados con `woocommerce_store_api_register_endpoint_data`) y se verifica en `woocommerce_store_api_checkout_update_order_from_request` solo en el POST que crea el pedido (`RouteException` 400).
  - Los botones exprés (Apple Pay, Google Pay, PayPal) crean el pedido por su propio endpoint y no pasan por aquí. Quien gestiona la tienda (`manage_woocommerce`) tampoco. Lista de pasarelas exentas para casos raros.
- **En el navegador** (`itb-turnstile.js`, 2,6 KB minificado, sin dependencias): la URL de `api.js` es fija en el script (0.21.2; antes venía en un atributo `data-u`, y un autor podía escribir un `<div class="itb-ts" data-u="…">` en una entrada para cargar su propio script). `api.js` de Cloudflare se descarga solo cuando el formulario se ve (IntersectionObserver), recibe el foco o se envía; en el pago, al cargar. Una página sin formularios no lo descarga. Si el formulario se envía sin token (un gestor de contraseñas que rellena y envía), se detiene, espera el token y se reenvía con el mismo botón (`requestSubmit`). En el pago se reinicia tras un error (el token vale una sola vez): `checkout_error` en el clásico y el estado de error del checkout por bloques.
- **Un token, hasta tres usos en sus 5 minutos (0.21.2)**: con la verificación en todas las vías, una pasarela que valida el pago en varios pasos (PayPal Payments valida el formulario por su endpoint y después lo envía) dispara la validación de WooCommerce más de una vez con el mismo token, y `siteverify` solo lo acepta la primera. Un token aprobado se guarda 300 s (transient con el hash del token y la acción) y vale para dos pasos más de la misma acción. Lo que pasó por fallar abierto no se guarda. Además, una segunda comprobación en el mismo request devuelve el mismo resultado que la primera (antes devolvía «pasa» aunque la primera hubiera fallado).
- **Falla abierto** (regla 7): si `siteverify` no responde, responde un error interno o la clave secreta deja de valer, el formulario sigue y el registro avisa (como mucho una vez por hora). Un token caducado o inválido sí se rechaza, con un mensaje para volver a intentarlo. La acción del widget (`login`, `register`, `lostpassword`, `checkout`) tiene que coincidir: un token del login no sirve para el registro.
- **Coexistencia**: avisa si hay otro plugin de captcha activo (Simple Cloudflare Turnstile, reCAPTCHA…), para no pedir dos verificaciones.
- **Endurecido en 0.30.0**:
  - En wp-login.php la verificación va también en `wp_authenticate_user` (prioridad 2), antes de comprobar la contraseña: un bot sin token no hace calcular el hash.
  - Un token reutilizado (los dos usos extra de su acción) solo vale desde la misma IP (IPv6 por /64): copiado a otra máquina se vuelve a verificar con Cloudflare y falla.
  - `siteverify` devuelve el `hostname` donde se resolvió el widget: si no coincide con el del sitio (sin `www.` ni puerto), el token se rechaza. Así no sirve uno resuelto en otro sitio con la misma clave. Las claves de prueba de Cloudflare responden `example.com` y se aceptan.
  - Quien gestiona usuarios (`edit_users`) con sesión iniciada no pasa por Turnstile al enviar «restablecer contraseña» desde el admin (dispara `lostpassword_post` sin widget).
- **Probado en local** con las claves de prueba de Cloudflare contra el `siteverify` real y Chromium: login de wp-login.php (envío inmediato, 3,5 s con la espera del token), login, registro y contraseña de Mi cuenta, pago por bloques y pago clásico (primer intento con un campo vacío, segundo con el widget reiniciado) → pedidos creados. Sin token por curl: login, registro, contraseña, pago clásico y Store API rechazados; contraseña mala sin token → el mensaje de Turnstile, no el de la contraseña; secreto que siempre falla → «caducó o no es válida»; Cloudflare caído → pasa y queda el aviso. La portada no descarga api.js.


## 18. Conector de Claude (`Modules\Connector`, 0.22.0)

- **Qué es**: un servidor MCP propio del sitio. El dueño, sin tocar código ni instalar nada en su computador, conecta Claude (claude.ai, la app de escritorio, el móvil o Claude Code) y le pide que diagnostique y acelere el sitio. Claude recibe una guía con el método de trabajo (`Playbook`) y herramientas que pasan por las rutas del admin de siempre. Las funciones nuevas siguen llegando solo con las versiones del plugin.
- **Riesgo**: moderado, apagado por defecto. Se activa en Avanzado → Conector de Claude (o en el Panel) con confirmación. Necesita HTTPS y enlaces permanentes amigables; para pruebas locales con HTTP, `define( 'ITB_CONNECTOR_ALLOW_HTTP', true );`.
- **Cómo se conecta** (verificado contra la especificación MCP 2025-11-25 y los requisitos de Anthropic para conectores, 2026-11-03):
  - URL: `https://sitio/itb-mcp`. Sin token responde 401 con `WWW-Authenticate: Bearer resource_metadata="…/.well-known/oauth-protected-resource/itb-mcp", scope="itb.read itb.adjust"`, que es lo que abre el inicio de sesión en Claude.
  - Servidor de autorización propio con issuer `https://sitio/itb-oauth`. Sus metadatos (RFC 8414) se sirven en las tres rutas que prueban los clientes: `/.well-known/oauth-authorization-server/itb-oauth`, `/.well-known/openid-configuration/itb-oauth` e `/itb-oauth/.well-known/openid-configuration`. Las rutas no van bajo `/wp-json`, para que un plugin que cierre la REST a anónimos no corte el conector.
  - **Solo Claude**: el cliente se identifica con un Client ID Metadata Document alojado en `claude.ai` o `claude.com` (`client_id_metadata_document_supported` y `"none"` en `token_endpoint_auth_methods_supported`, que es lo que Claude mira para usarlo). No hay registro dinámico: nadie puede registrar un cliente con su propia dirección de vuelta. El documento se pide con `wp_safe_remote_get` (8 KB, sin redirecciones) y se guarda un día. Las direcciones de vuelta se comparan exactas, salvo las de loopback de Claude Code, que se comparan sin el puerto.
  - **Consentimiento** en una página propia (sin el tema, sin marcos): pide iniciar sesión en WordPress, solo deja pasar a quien administra Imagina Turbo, muestra el host que pide acceso, a dónde vuelve, un aviso si vuelve a un programa del computador (Claude Code) y el nivel: «Diagnosticar y ajustar» o «Solo diagnosticar».
  - **Tokens**: código de un solo uso de 10 minutos ligado al cliente, la dirección de vuelta y el reto PKCE S256; access token de 1 hora y refresh token de 30 días que rota en cada renovación. Un refresh token ya usado revoca el acceso entero (alguien lo copió). Solo se guardan sus hashes, en la tabla `itb_connector_tokens`. 20 accesos activos como máximo. Límites: 30 peticiones por minuto e IP en `/token`, 120 por minuto y acceso en `/itb-mcp`.
  - **Transporte**: Streamable HTTP solo con POST y respuesta JSON (sin SSE ni sesiones: el servidor no envía nada por su cuenta); un mensaje por petición; `MCP-Protocol-Version` 2025-11-25, 2025-06-18 o 2025-03-26; `Origin` ajeno, 403.
- **Herramientas** (`Tools`):
  - Lectura (los dos niveles): `diagnose_site` (estado, auditoría de la plataforma, caché, métricas de 7 días, costo por plugin y peticiones por visita de una vez), `get_status`, `get_vitals`, `get_plugin_costs`, `get_slow_routes`, `get_per_visit_requests`, `get_cache_status`, `get_platform_audit`, `get_image_audit`, `get_cacheability_audit`, `run_cacheability_audit`, `get_area` (navegación, ajustes rápidos, Woo, assets, base de datos, escudo, firewall, carga condicional, Cloudflare, Turnstile, módulos, compatibilidad), `get_events`, `measure_page` (una ruta del propio sitio, con o sin la caché de página) y `list_changes`.
  - Ajuste (solo con «Diagnosticar y ajustar»): `purge_cache` (todo, como mucho cada 10 minutos), `set_module` (los módulos seguros que no protegen el sitio), `update_settings` (navegación, ajustes rápidos, caché, Woo y perfilador, sin `confirm`: lo que no es seguro responde que hace falta un lote), `apply_change_set`, `revert_change` y, desde 0.25.4, `propose_asset_rule` y `withdraw_asset_rule` (más abajo).
  - **Lotes con prueba** (`ChangeSet`): copia de `itb_settings`, medición de hasta 8 páginas clave saltando la caché (las del verificador, sin la 404), los pasos con `confirm`, otra medición y, si una página pasa a error, muestra un error de PHP, queda casi vacía o tarda más del doble y 1,5 s más (medido dos veces), restaura la copia. Después purga la caché. Un lote a la vez, hasta 5 pasos; los últimos 20 quedan en `itb_connector_changes` para deshacerlos. Módulos que un lote puede tocar: los seguros que no protegen y los moderados de rendimiento (coordinador de caché, carrito por Store API, gestor de assets, base de datos, carga de scripts).
  - **Nunca**: Cloudflare (token, zona, reglas), firewall, escudo, Turnstile, carga condicional de plugins, flota, hub, verificador, kill switch, importar ajustes ni los permisos de los asistentes. Tampoco archivos, usuarios, pedidos ni otros plugins: para eso la guía le pide a Claude que dé los pasos al dueño.
- **Endurecimiento (0.22.1)**, tras dos auditorías independientes (OAuth y herramientas):
  - **Lista cerrada de ajustes** (`Tools::KEYS`): cada clave con su riesgo (segura: `update_settings`; moderada: solo en un lote), su clave en `itb_settings` y su regla (booleano, valores, rango). Navegación (anticipación conservadora o moderada, predictiva, respaldo, pistas LCP, fuentes y fachadas, muestreo del RUM hasta 0,2; View Transitions, prerender y elementos diferidos solo en lote), ajustes rápidos de rendimiento (emojis, head, enlaces REST, auto-pingbacks, dashicons, medidor de contraseña, embeds), caché (TTL del borde, SWR, SIE, refresco de nonces, recalentado, fragmentos; todo en lote), productos vistos y el muestreo del perfilador hasta 0,1. Fuera, porque borran contenido, rompen lo que la prueba no ve (el pago con JavaScript), purgan todo o escriben archivos: scripts, base de datos, revisiones, feeds, comentarios, jQuery Migrate, modo de cabeceras, variantes del borde, elementos diferidos por documento, fuentes manuales y selectores. Un lote solo enciende o apaga módulos seguros que no protegen y el coordinador de caché.
  - **Deshacer** restaura solo lo que cambió el lote y nunca una clave que el dueño cambió después. Cada escritura de ajustes relee la opción de la base de datos (un request largo no pisa lo que otro cambió mientras tanto).
  - **Lotes a prueba de caídas**: se registran como pendientes con los valores de antes antes de tocar nada; un pendiente de más de 6 minutos se deshace en el siguiente lote, historial o visita al admin. Bloqueo atómico (`INSERT IGNORE`), plazo total de 120 s, 6 páginas con 10 s cada una, `ignore_user_abort`, y 6 lotes o deshacer por hora (cada uno purga todo).
  - **Límites por sitio** (no por acceso) en las herramientas caras y las de escritura; cambios vacíos rechazados; con caché de objetos, contadores atómicos; sin ella, una clave fija por IP (IPv6 por /64).
  - **OAuth**: solo las direcciones de vuelta `https://claude.ai/api/mcp/auth_callback` y `https://claude.com/api/mcp/auth_callback` o de loopback, aunque un documento declare otras; `client_id` sin puerto. Conectar exige sesión de menos de 2 horas. Con una sesión más vieja (0.25.5) se muestra una página propia con «Volver a iniciar sesión», que cierra la sesión (`wp_logout_url`) y vuelve al login con la vuelta a `/authorize`: antes se mandaba al login con `reauth`, y WPS Hide Login (1.9.20, verificado en su código) lleva al escritorio a quien ya tiene sesión y entra al login sin `action`, ignorando `reauth` y `redirect_to`; la conexión se quedaba en el wp-admin. «Solo diagnosticar» marcado por defecto y ajustar solo si Claude lo pidió y el dueño lo elige; Permitir no responde durante el primer segundo (doble clic engañoso). Un código reutilizado revoca el acceso emitido con él. Vida máxima de 90 días. Cambiar la contraseña o el rol, o borrar el usuario, corta sus accesos; apagar el conector (por el admin o una importación) o desactivar el plugin los corta todos; la flota no puede encenderlo. HTTPS obligatorio también en `/token` y `/itb-mcp` (con `ITB_CONNECTOR_ALLOW_HTTP` solo en sitios locales). Las respuestas de las herramientas van marcadas como datos, no instrucciones.
- **Endurecimiento (0.30.0)**:
  - Los límites anónimos (`/token`, `/authorize`, 30 por minuto e IP; IPv6 por /64) y los de cada acceso en `/itb-mcp` (120 por minuto) se cuentan con `Support\Throttle`: APCu, caché de objetos o un archivo con bloqueo, nunca transients. Antes cada petición anónima era una escritura en `wp_options`.
  - Un visitante sin sesión en `/authorize` solo se manda al login si es el estándar (`/wp-login.php` sin parámetros): con un login oculto (WPS Hide Login y similares) `wp_login_url()` devuelve la dirección secreta, y el conector la revelaba a cualquiera. En ese caso se muestra una página que pide iniciar sesión primero.
  - La página de consentimiento advierte que se acepte solo si la conexión se acaba de pedir desde Claude (un enlace enviado por otra persona es phishing de consentimiento).
  - Límites propios en las lecturas caras: `get_area` 30, `get_image_audit` 10 y `get_platform_audit` 20 cada 5 minutos.
- **Propuestas de assets (0.25.4)**: Claude puede proponer reglas del Gestor de assets, pero no aplicarlas. La comprobación de un lote no abre un navegador: quitar una hoja o un script que el pago necesita deja la página con el mismo código y el mismo tamaño, y el lote saldría «verificado» con el checkout roto. Por eso las reglas nacen en prueba (solo con la previsualización del admin) y solo el dueño las activa, con la confirmación de siempre.
  - `inspect_assets(path)` (lectura): inventario de la página por loopback firmado (`/assets/inspect`): handle, dueño, origen, tamaño, si bloquea el render (estilo sin `media="print"`, script en el head sin `defer` ni `async`, según cómo está registrado), si se encola directamente, qué assets lo necesitan, reglas que ya le aplican y `locked`. 20 cada 5 minutos.
  - `propose_asset_rule` (ajuste): `{path, handle, type, mode, templates, ids, post_types, reason}`. Rechaza el núcleo de WordPress y jQuery (`wp-*`, `jquery*`, `jquery-ui-*`, `underscore`, `global-styles`…), `selectWoo`/`select2`, lo que WooCommerce necesita en todo el sitio (`wc-order-attribution`, `sourcebuster-js`, `wc-cart-fragments`) y cualquier asset de WooCommerce (`woocommerce`, `woocommerce-…`, `wc-…`) que la regla quitaría en el carrito o el pago. Comprueba que el handle se carga en `path` con ese tipo, que se encola directamente y que ningún otro lo necesita (si no, quitarlo no tendría efecto). Si un asset de otro plugin se quitaría en el carrito o el pago (una pasarela como Bold), lo crea y avisa. La crea con la ruta del admin (`POST /assets/rules`, siempre en prueba) y la nota «Claude: motivo». 10 por hora.
  - `withdraw_asset_rule` (ajuste): borra una propuesta propia que siga en prueba; no toca las activas ni las del dueño. Activar no existe en el conector.
  - La carga de scripts (defer, retraso de terceros) sigue siendo solo del dueño: retrasar analítica o publicidad no rompe la página, pero en la de «gracias por tu compra» puede impedir que se registre la conversión, y eso no lo ve ninguna prueba.
- **Registro**: cada conexión, uso de una herramienta de ajuste, lote aplicado o deshecho queda en el registro (módulo `connector`) con el usuario y el cliente. Avanzado muestra los accesos activos (cortar uno o todos) y los últimos cambios.
- **Cloudflare**: las peticiones de Anthropic salen de `160.79.104.0/21`. Las reglas del firewall del plugin no tocan estas rutas, pero Bot Fight Mode o reglas propias de la zona podrían bloquearlas: hay que comprobarlo al conectar el primer sitio.
- **Probado en local** (OpenLiteSpeed, con el documento real de Claude Code descargado de `claude.ai`) con un cliente que hace el flujo de Claude Code paso a paso, 38 comprobaciones: 401 y descubrimiento; cliente ajeno y dirección de vuelta ajena rechazados sin redirigir; login, consentimiento y vuelta con `code`, `state` e `iss`; PKCE equivocado y código reutilizado rechazados; `initialize`, notificación 202, 20 herramientas; diagnóstico (9 KB), medición, ajuste seguro y uno de riesgo que pide lote; escudo intocable; un lote aplicado en 8 páginas y deshecho; un lote que rompe el sitio (un mu-plugin de prueba que falla con View Transitions) se deshace solo; renovación, refresh reutilizado que revoca el acceso; solo lectura sin herramientas de ajuste; cortar desde el admin y `Origin` ajeno. Falta la prueba con claude.ai en un sitio real.

## 19. Ajustes manuales y purga visible (0.23.0)

Antes de esta versión, las reglas del firewall y de la caché en Cloudflare solo se podían encender, apagar o aplicar tal como venían, y las reglas de plugins y de scripts no se podían editar. El conector de Claude nunca tuvo acceso a nada de esto: sigue igual. Ahora todo se ajusta a mano en el admin, con valores validados (nunca expresiones escritas a mano) y el mismo ciclo de siempre: proponer, snapshot, aplicar y revertir.

- **Firewall** (pantalla Firewall; detalle en docs/03, sección 6): acción de cada regla (automática, siempre desafío o siempre bloqueo), regla de países (apagada por defecto; los bots verificados siempre pasan), límite de peticiones con cantidad, ventana y bloqueo dentro de lo que admite el plan y rutas extra, excepciones de IP y de ruta que ninguna regla toca (con «Agregar mi IP») y la lista de escáneres (quitar de la lista y agregar propios). Guardar no toca Cloudflare: los cambios aparecen abajo para aplicarlos.
- **Exclusiones de caché** (pantalla Caché, `cache_custom`): rutas y cookies que nunca se cachean. Las rutas entran en `cache.bypass_paths` de la config compilada: la página sale con `no-store` para el edge, el plugin de caché del servidor no la guarda (`noCache`, LSCache por su hook y WP Rocket con `DONOTCACHEPAGE`) y la navegación anticipada no la precarga. Las cookies entran en `bypass_cookies`: la regla del HTML en Cloudflare no sirve copias a quien la tiene y su página no se guarda. Como el servidor puede tener una copia guardada de antes, la pantalla indica dónde agregar la cookie también en LiteSpeed Cache o WP Rocket. Las rutas recién excluidas se purgan al guardar. Funciona con el coordinador de caché activo. También se elige cuánto guarda Cloudflare los estáticos (1, 7 o 30 días, o 1 año).
- **Editar reglas**: en Carga condicional, «Editar» cambia los plugins, los métodos y las peticiones de prueba de una regla (el endpoint no cambia) y la devuelve a prueba con la evidencia a cero: mientras tanto no se aplica. En Assets, si solo cambia la nota la regla conserva su estado; si cambia el asset o los lugares, vuelve a prueba sin verificar.
- **Dejar de gestionar** (pantallas Cloudflare y Firewall): una regla propia modificada en el panel de Cloudflare deja de compararse; el plugin no la cambia, no la borra ni la vuelve a crear hasta «Volver a gestionar» (docs/03, sección 6).
- **Purga visible**: botón «Purgar caché» en todas las pantallas del admin y menú «Turbo» en la barra de administración de WordPress con «Purgar esta página», «Purgar toda la caché» y «Abrir Imagina Turbo». La clase (`Admin\AdminBarPurge`) solo se carga cuando WordPress dibuja la barra: para un visitante anónimo es un `add_action`. Los enlaces llevan nonce, piden el permiso del admin del plugin y solo purgan URLs de este sitio. La purga manual por URL o todo funciona aunque el coordinador esté apagado (por tag, no: los tags los pone el coordinador).

## 20. Perfil de hosting compartido (`Core\Environment\HostingProfile`, 0.25.0)

No todos los sitios de los clientes están en un VPS. En un hosting compartido (cPanel, DirectAdmin, CloudLinux) el plugin funciona igual, pero cambian cosas que daba por hechas. Este perfil las detecta y se adapta.

- **Detección** (Diagnóstico → Hosting): panel por la ruta de la instalación (`/home*/usuario/public_html` o `~/.cpanel` para cPanel; `/home/usuario/domains/…` para DirectAdmin; `/var/www/vhosts/` para Plesk, que no implica compartido), CloudLinux (kernel con «lve» o `/etc/cloudlinux-release`) y restricciones de PHP (open_basedir, funciones deshabilitadas que el plugin usa, memoria por debajo de 256 MB, tiempo máximo por debajo de 60 s). Compartido = CloudLinux, cPanel o DirectAdmin. Se corrige a mano con el ajuste `hosting_profile` (automático, compartido o VPS/dedicado), por ejemplo en un VPS con cPanel. Nunca se mira fuera de lo que permite open_basedir. El perfil efectivo va en la config compilada (`hosting.shared`).
- **Recalentado** (`Warmer`): en compartido la carga del servidor es la de todas las cuentas y no se mira (ni `/proc/cpuinfo`, que open_basedir suele bloquear y dejaba el umbral en un núcleo). Lotes de 3 URLs separados 30 s, y una página que tarde más de 3 s pausa un minuto. En todos los perfiles, un 508 (CloudLinux: «Resource Limit Is Reached»), un 503 o un 429 de la propia página detienen el lote, devuelven lo pendiente a la cola y pausan 15 minutos (30 en compartido). Queda en el estado (`limited_at`, `limited_code`) y en una alerta durante 24 h.
- **Cron:** cada vez que corre el cron se anota la hora (`itb_cron_seen`, como mucho cada 5 minutos): en `wp-cron.php` (por visita o por la tarea del sistema) y desde la consola, donde WP-CLI no pasa por `wp-cron.php`. En la consola cuentan `wp cron event run` (hook `before_invoke:cron event run` de WP-CLI, que define `DOING_CRON` antes de cada evento) y la cola de Action Scheduler (`action_scheduler_before_process_queue`, que cubre `wp action-scheduler run`). El ejecutor asíncrono de Action Scheduler por admin-ajax no cuenta: depende de que alguien navegue por el admin y escondería una tarea del sistema parada. Alertas: si el HTML se guarda en Cloudflare (coordinador en modo cabeceras) y WP-Cron depende de las visitas, aviso con los pasos del panel detectado; si `DISABLE_WP_CRON` está activo y el cron no corre desde hace más de 30 minutos (ni `wp-cron.php` ni WP-CLI, o nunca desde que se vigila), error: la tarea del sistema no funciona y purgas, recalentado y tareas programadas están detenidos. Ajustes rápidos → Cron del sistema da tres comandos (con PHP, `cd ABSPATH && php -q wp-cron.php`, que no pasa por la red ni por Cloudflare; con WP-CLI, `wp cron event run --due-now --quiet`; y con curl) y los pasos de cPanel, DirectAdmin y Plesk.
- **El sitio llamándose a sí mismo** (loopback): pide como visitante la portada, la API REST, admin-ajax y `wp-cron.php`, igual que el recalentado y los experimentos. Clasifica cada respuesta (sin conexión, redirección, contraseña, 403 del firewall del hosting o de Cloudflare, desafío de Cloudflare solo con `cf-mitigated: challenge`, 429/503, 508) y dice qué funciones quedan limitadas y qué pedir al hosting, con la IP del servidor. admin-ajax se pide con la acción `itb_loopback_test`, que el plugin atiende con y sin sesión (`wp_ajax_itb_loopback_test` y `wp_ajax_nopriv_itb_loopback_test`, registradas antes del kill switch) y responde 200 con una marca (`wp_send_json_success`, HMAC de un texto fijo con `wp_salt( 'nonce' )`, 16 caracteres): un 200 con la marca es WordPress; un 200 sin ella es otra cosa contestando en su lugar (página de bloqueo, de mantenimiento o una caché) y se marca `unexpected`. Un 400 con «0» o vacío (versiones sin la acción; Requests descarta un cuerpo «0») también cuenta como WordPress, igual que una REST cerrada a anónimos con su JSON. Antes la acción no tenía manejador y admin-ajax respondía siempre 400 «0», que Requests entregaba vacío: la prueba fallaba en todos los sitios. El informe lleva `version: 2`; uno guardado sin versión se corrige al leerlo (admin-ajax con 400 pasa a bien, los demás fallos se conservan) para que la alerta no espere a la prueba diaria. Se repite sola una vez al día (limpieza diaria) y a mano como mucho una vez por minuto; un fallo en los últimos 7 días es una alerta.
- **Loopback por causa (0.27.0, `version: 3`)**: caso real en imaginalaweb.com (Plesk + nginx + Cloudflare): las cuatro pruebas fallaban sin decir por qué. Cada prueba guarda la URL pedida (sin la consulta) y adónde redirige. Una redirección a la misma ruta (http → https, www) se sigue una vez y se anota (`followed`). Nuevas causas: `access` (Cloudflare Access: la redirección va a `*.cloudflareaccess.com`; consejo: en Zero Trust → Access → Aplicaciones, una aplicación para `admin-ajax.php` y `admin-post.php` con una política «Bypass» para «Everyone»), `redirect_host` (otro dominio: la dirección del sitio no coincide con la que responde), `redirect` (otra página del mismo sitio: mantenimiento, plugin de seguridad o regla del servidor), `timeout` (firewall que descarta o PHP-FPM saturado) y `unexpected`. Si admin-ajax queda tras Access, se mira si el HTML público lo usa: si no, el fallo es `internal` y la alerta baja a informativa («a los visitantes no les afecta»). Con `DISABLE_WP_CRON` y el cron del sistema corriendo en los últimos 30 minutos, el fallo de `wp-cron.php` no cuenta. Un informe de una versión anterior se marca `outdated` (no alerta) y la prueba se repite en un minuto (`itb_loopback_check`).
- **Costo:** nada en el frontend salvo la anotación en `wp-cron.php` y la respuesta a `itb_loopback_test` en admin-ajax (dos `add_action` en las peticiones de admin-ajax). La detección corre en el admin y al compilar.

## 21. Recursos del sitio (`Core\Environment\AssetCheck`, 0.26.0)

> 0.27.0: compara también la portada en caché con la recién generada (alerta `stale_html`, sección 2).

Caso real (mujeron.pe, OpenLiteSpeed + LiteSpeed Cache 7.9.4 + el firewall 8G en las reglas de reescritura): el buscador del encabezado se veía sin estilos. LiteSpeed combina el CSS en `/wp-content/litespeed/css/<32 hex>.css` y el bloque `8G:[REQUEST URI]` bloquea con 403 cualquier URL que contenga `40dd1d` o `70be` (firma `70bex?`). Verificado en el código del 8G v1.5 (20250927): son las únicas firmas hexadecimales, en una línea `RewriteCond %{REQUEST_URI} (…|40dd1d|4price|70bex?|…) [NC,OR]` del bloque que termina en `RewriteRule .* - [F]`. Cada purga genera nombres nuevos: tarde o temprano uno las contiene. `diagnose_site` no lo veía; se encontró en la consola del navegador. Las reglas propias de Imagina Turbo (`.htaccess` y Cloudflare) no incluyen esas firmas.

- **Revisión**: pide la portada, un producto y una categoría (sin WooCommerce, una entrada y una página) como visitante, en escritorio y en móvil (LiteSpeed puede guardar copias distintas), sin saltar la caché. Del HTML saca los CSS (`<link rel=stylesheet>`, precargas `as=style`), JS (`<script src>`, `data-src` de los retrasados) e imágenes (`src`, `data-src`, `data-lazy-src`) del mismo dominio, sin repetir, y pide cada uno: CSS y JS primero, hasta 80 archivos y 40 s (cabe en el tiempo máximo de PHP de un hosting compartido); de cada archivo basta el código (`limit_response_size`). Clasifica: 403/401 bloqueado (firewall o WAF), 404/410 no existe, 5xx o sin respuesta error. Un 403 de un desafío de Cloudflare al propio servidor (`cf-mitigated: challenge`) no cuenta como archivo roto.
- **Prueba del firewall** sin crear archivos: en las carpetas de caché de LiteSpeed Cache, Autoptimize y WP Rocket pide un nombre de 32 caracteres neutro y uno con cada firma. Si el neutro da 404 y alguno con firma 403, hay un firewall que va a bloquear archivos de caché.
- **8G en el .htaccess**: detecta el 8G (o 7G) y si ya tiene la excepción. La excepción que propone, para pegar como primera línea del bloque `# 8G:[REQUEST URI]` (antes de su primer `RewriteCond`, así queda «excepción Y cualquier firma»): `RewriteCond %{REQUEST_URI} !^/wp-content/(litespeed|cache)/.+\.(css|js)$ [NC]` (con la ruta real de `wp-content`). Cubre LiteSpeed Cache, Autoptimize y WP Rocket; un `.php` en esas carpetas sigue bloqueado.
- **Cuándo**: con «Revisar ahora» (Diagnóstico → Recursos del sitio, una vez cada dos minutos), una vez al día (tarea propia `itb_asset_check`, programada por la auditoría diaria) y 15 minutos después de cada purga completa. Nada en el frontend.
- **Alertas** (en el Panel y en `diagnose_site`, durante 3 días): error si el firewall bloquea archivos de caché; error si algún CSS o JS no carga; aviso si solo faltan imágenes. El conector trae el informe en `diagnose_site` (`site_assets`) y la guía le dice a Claude cómo explicarlo.

## 22. OPcache y caché de objetos (0.27.0)

Casos reales de imaginalaweb.com (Plesk, PHP-FPM 8.4):

- **OPcache**: Plesk deshabilita `opcache_get_status` y en PHP 8 una función deshabilitada no existe para `function_exists()`: la alerta «OPcache inactivo» salía con OPcache funcionando. Ahora el estado sale de la extensión (`Zend OPcache`) y de `opcache.enable`: `active`, `no_status` (activo, sin estadísticas: no alerta) u `off`. Va en el entorno detectado (`opcache_state`).
- **Redis**: se recomendaba «activa Redis» porque PHP tenía la extensión, sin servidor detrás. Antes de recomendarlo se prueba si responde (`PING` por socket, 200 ms, en `WP_REDIS_PATH`/`WP_REDIS_HOST`/`WP_REDIS_PORT` o `127.0.0.1:6379`): con servidor, «actívalo en WordPress»; sin servidor, «instala Redis primero»; si el hosting no deja probar, «pregúntale». Sin WooCommerce y con caché de página la prioridad baja a informativa: sobre todo acelera el admin.

## 23. Versión de PHP y beacon de Cloudflare (0.28.0)

- **Versión de PHP** (`PlatformAudit::php`, primera fila de «Servidor» en `/diagnostics/platform` y `get_platform_audit`): fin del soporte de seguridad según php.net (8.1: 31-12-2025; 8.2: 31-12-2026; 8.3: 31-12-2027; 8.4: 31-12-2028; 8.5: 31-12-2029). Advierte desde 180 días antes y cuando ya terminó (también versiones anteriores a la tabla). El consejo: cambiarla a PHP 8.4 en el panel del hosting (ServerAvatar, Plesk o cPanel), revisando antes el tema y los plugins o probándola en una copia.
- **Beacon de Cloudflare Web Analytics** (Recursos del sitio, `cf_beacon`): con la inyección automática, Cloudflare agrega `static.cloudflareinsights.com/beacon.min.js` a cada página: un script de terceros más, que repite lo que ya mide el RUM propio. La revisión lo busca en las páginas de muestra y deja un aviso informativo con los pasos (Cloudflare → Web Analytics → «Manage site» → «Disable», o «Enable with JS Snippet installation» si se quiere conservar). El token de Cloudflare no se usa para esto: cambiarlo es decisión del dueño.

## 24. WooCommerce experimental y modo solo protección (0.29.0)

- **Funciones experimentales de WooCommerce** (`PlatformAudit`, verificado en WooCommerce 11.4):
  - **Caché de instancias de productos** (`product_instance_caching`, opción `woocommerce_feature_product_instance_caching_enabled`, `ProductCacheController` desde la 10.5): guarda en memoria, durante el request, los productos ya cargados. Activa por defecto en instalaciones nuevas desde la 11.0. Si está apagada, aviso informativo para encenderla en WooCommerce → Ajustes → Avanzado → Funciones.
  - **Destruir sesiones vacías** (`destroy-empty-sessions`, opción `woocommerce_feature_destroy-empty-sessions_enabled`, WooCommerce 10.3+): borra la sesión y su cookie cuando el carrito queda vacío, para que la visita vuelva a recibir páginas de la caché. Siempre informativo: es experimental y conviene probar el carrito antes de dejarla.
  - En versiones que no las tienen, la fila no aparece.
- **Modo solo protección** (`KillSwitch::OPTIMIZATIONS_FILE`, Avanzado → «Solo protección»): para descartar a Imagina Turbo cuando algo se ve o funciona mal sin quitar la protección. Se activa con el interruptor, con el archivo `wp-content/imagina-turbo/optimizations-off` o con `define( 'ITB_DISABLE_OPTIMIZATIONS', true )` en `wp-config.php` (la constante manda y no se puede apagar desde el admin).
  - Siguen activos (`KillSwitch::KEEP_ON`): escudo, firewall, Turnstile, coordinador de caché (purga y refresco de nonces de las páginas guardadas), Cloudflare (purga del borde y Zaraz) y el conector.
  - Se apagan: el filtro de plugins, el RUM y el perfilador en la etapa temprana, y en `ModuleRegistry` todos los demás módulos (assets, scripts, navegación, pistas, ajustes rápidos, WooCart, base de datos).
  - Al cambiarlo se programa una purga completa en un minuto (`HtmlSettingsWatch::queue`): las páginas guardadas llevan el HTML optimizado.
  - Diagnóstico lo muestra en `safety.optimizations_off` y con una alerta mientras dure.
