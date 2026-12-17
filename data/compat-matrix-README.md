# Matriz de compatibilidad v1 — plugin de rendimiento

Generada el 2026-10-12 a partir de WP Rocket 3.23.5.1 y Perfmatters 2.6.9 (ambos GPLv2+). Los datos se reestructuraron a un esquema propio; no se copió código.

Versión de los datos: 1.2.5 (2026-12-17).

## Contenido de `compat-matrix-v1.json`

| Sección | Qué contiene |
|---|---|
| `core.bypass_cookies` / `bypass_paths` | Lo que nunca se cachea en ningún sitio (logueados, contraseña de post, comentaristas, admin, login, feeds, embeds, REST). |
| `core.ignore_query_params` | 94 parámetros de campañas (utm, fbclid, gclid, gbraid, wbraid, srsltid, hsa_*…) que se quitan de la llave de caché. Se limpiaron errores del origen (`"and hsa_ver"`, `"plus hsa_la"`, duplicados). |
| `core.preload_exclude_patterns` | Enlaces que el crawler nunca debe seguir (mailto, tel, whatsapp, javascript:, jet-popup…). |
| `core.staging_domains` | 61 dominios de staging donde no se aplican reglas de Cloudflare ni purgas. |
| `integrations[]` | 413 entradas (296 plugins, 117 temas). Cada una: `detect`, y según aplique `cache`, `purge`, `preload`, `delay_js`, `filters`, `notes`, `sources`. |
| `third_party_scripts_never_delay` | Analytics, redes de anuncios, pasarelas de pago (Stripe) y otros servicios que se rompen si se retrasan. |
| `delay_js_global_exclusions` | Exclusiones globales de delay/defer (inline y externas). |
| `overlapping_plugins` | Plugins con funciones que se pisan con las nuestras, agrupados por módulo. |

### Exclusiones de delay JS por integración

- `delay_js.exclude_regex` (regex de WP Rocket) y `delay_js.exclude_contains` (texto literal): scripts de esa integración que el plugin de caché no debe retrasar. Vienen de las «exclusiones en un clic» de WP Rocket, que allí son opcionales: con «Solo esenciales» (Assets → Exclusiones del retraso de JS, `delay_js_scope = essential`) no se aplican.
- `delay_js.essential: true` (1.2.5): esas exclusiones se aplican también con «Solo esenciales». Es para los scripts que el sitio necesita al cargar la página, no para los que solo mejoran algo: si esperan a la primera interacción, algo falla.

### Tipos de reglas de caché por integración

- `bypass_paths` / `bypass_paths_dynamic`: no cachear esas rutas. Las dinámicas (IDs de páginas de Woo, slug de login oculto, etc.) se resuelven al compilar la configuración, nunca en cada request.
- `vary_cookies`: la caché se separa por el valor de la cookie (moneda, país, tienda, consentimiento). En el edge impiden guardar la página (o van en la llave con las variantes); la copia del servidor la separa el plugin de caché. La respuesta que crea, cambia o borra una no la guarda ningún nivel (0.32.0).
- `require_cookie_before_cache`: no servir caché hasta que la cookie exista (p. ej. moneda por geolocalización).
- `cart_cookies` (Woo): solo actúan como bypass si el módulo de carrito por Store API está desactivado.
- `cache_key_query_params_conditional`: parámetros que sí deben formar parte de la llave en ciertas configuraciones (`v` de geolocalización de Woo, `lang` de WPML).

### Campos agregados en 1.1.0

| Campo | Uso |
|---|---|
| `requires.xmlrpc` | El plugin necesita `xmlrpc.php` (Jetpack). El Shield y la regla `itb-fw-wp-surface` no lo bloquean. |
| `requires.rest_users` | El plugin necesita `/wp-json/wp/v2/users` en anónimo. |
| `requires.webhook_paths` | Rutas de webhooks para `itb-fw-skip-webhooks`. **Pendiente**: pasarelas de LATAM (Wompi, ePayco, PayU, Mercado Pago), Stripe y WooPayments, verificando la ruta real. Las que usan `/wc-api/` o `?wc-api=` ya quedan cubiertas. |
| `detect.plugin_dir` | Detección por carpeta exacta cuando la fuente no da el archivo principal (`dg-divi-carousel`, `the-post-grid`). |
| `static_miss_passthrough` | Rutas de assets generados bajo demanda: el Shield no les responde 404. |
| `overlapping_plugins.plugin_filtering` | Plugins que filtran `active_plugins`. Si alguno está activo, `PluginFilter` se apaga. |
| `overlapping_plugins.*[].coordinate` | `true` = se coordina, nunca es conflicto (LiteSpeed Cache, plugin oficial de Cloudflare). |

Cambios de datos en 1.1.0: valores en texto libre convertidos a datos procesables (`pa_*`, cookie de Polylang, condición de WPML por parámetro); `generic_legacy_optimizers` ya no repite los plugins de `cache_or_full_optimization` (incluía LiteSpeed Cache, que se coordina).

### Campos agregados en 1.2.0

`option_owners`: dueños conocidos de opciones de `wp_options`, para que la auditoría de base de datos encuentre lo que dejaron los plugins y temas que **ya no están instalados** (la atribución por carpeta solo ve los instalados).

| Campo | Uso |
|---|---|
| `ambiguous[]` | Prefijos que nunca se atribuyen: los comparten varios plugins (`edd_` de los actualizadores EDD, `fs_`/`freemius` de Freemius, `puc_`, `redux`, `client_`) o los usa Imagina Turbo (`itb_`, `perfmatters` para importar ajustes) o el núcleo (`theme_mods_`, `widget_`). |
| `entries[].id` | `plugin:{slug}` o `theme:{slug}`. Es el grupo que ve el admin y el que viaja en la acción `orphans_*`. |
| `entries[].plugins` / `themes` | Carpetas del plugin o del tema. Cuenta la familia: `woocommerce` cubre `woocommerce-payments`, y un tema cubre su tema hijo (`jupiter` → `jupiter-child`). Si cualquiera está instalado, nada de la entrada es huérfano. |
| `entries[].prefixes` | Prefijos de las opciones (3 caracteres o más, en minúsculas). Gana el más largo. Si un prefijo coincide con la carpeta de otra cosa instalada (`pdt_` con un plugin `pdt-…`), se trata como compartido. |
| `entries[].names` | Nombres exactos (`redux_builder_amp`, `wp_reset`). Ganan a un prefijo compartido. |
| `entries[].delete` | `false`: el grupo solo se puede quitar del autoload, no borrar (prefijos que también traen temas o plugins de terceros dentro: `option_tree`, `jetpack`). |

### Cambios de datos en 1.2.1

- Fuente nueva `imagina`: plugins propios de Imagina WP o comprobados en sitios de clientes.
- **Total Sucursales** (propio): `vary_cookies` `wcmlim_selected_location_termid` y `ts_estado` (tienda y estado del cliente).
- **MULTILOCA – Multi Locations Inventory Management**: `vary_cookies` `wcmlim_selected_location` y `wcmlim_selected_location_termid`, que el plugin pone siempre juntas (`public/js/wcmlim-public.js`). Las de posición (`wcmlim_user_lat`/`lng`) no se usan como variante.
- Desde la 0.31.0 de Imagina Turbo, una `vary_cookie` solo impide guardar la página en el edge (o va en su llave con las variantes). La copia del plugin de caché del servidor sigue llevando tags y refresco de nonces. Ese plugin la separa por la cookie si el plugin que la pone se lo pide (en LiteSpeed Cache, «Vary Cookies»).

### Cambios de datos en 1.2.2

- **Total Sucursales**: la nota explica lo que hace Imagina Turbo desde la 0.32.0 con la primera visita, que recibe la tienda automática en el mismo HTML. Esa respuesta crea una `vary_cookie`, así que tampoco la guarda el plugin de caché del servidor: la copia de cada tienda la crea la siguiente visita, que ya trae la cookie. Reenviar el mismo valor no cuenta.

### Cambios de datos en 1.2.3

- **Total Sucursales**: la nota ya no dice que el recalentado no llena la caché. Desde la 0.33.0 de Imagina Turbo, el recalentado vuelve a pedir la página que crea una `vary_cookie` con las cookies que recibió (menos las de sesión y carrito), así que la copia de la tienda automática queda recalentada.

### Cambios de datos en 1.2.4

- **Total Sucursales**: la nota cuenta lo comprobado en totaltoolsoficial.com.ve con Imagina Turbo 0.33.0. La versión en uso asigna la tienda automática desde el navegador (AJAX con `ts_front_nonce`, incluido en el refresco de nonces): la portada, los productos y las páginas de tienda sin cookies ya no crean las cookies de tienda y se guardan como la copia sin tienda. Solo el carrito las crea en el HTML. Lo de la 0.32.0 y la 0.33.0 queda para las versiones que la asignen en el HTML.

### Cambios de datos en 1.2.5

- **Total Sucursales**: sus scripts (`/total-sucursales/`) no se retrasan nunca (`delay_js` con `essential`). En totaltoolsoficial.com.ve, LiteSpeed Cache los combinaba en un paquete retrasado hasta la primera interacción: la tienda automática (`ts_init_store`) no empezaba a pedirse hasta que el visitante tocaba la página. Si ese primer toque era «Añadir al carrito», el pedido salía sin tienda y Multi Locations respondía `{"error":true}`. Al asignar la tienda, además, recargaba la página cuando el visitante ya la estaba usando.

Para añadir un plugin o un tema basta con una entrada nueva. Mientras no exista el endpoint de la matriz en el hub (`/v1/compat/latest`, sin implementar), la tabla viaja con cada versión del plugin.

### Qué es dato fuerte y qué hay que validar

- **Delay JS (`delay_js`, scripts de terceros):** es la parte más sólida; son listas mantenidas en producción por ambos plugins.
- **Cookies, rutas y purga (19 integraciones con reglas de caché):** extraídas a mano de las integraciones de WP Rocket. Revisarlas contra la versión actual de cada plugin antes de marcarlas como verificadas.
- **`overlapping_plugins.cache_or_full_optimization`:** lista curada, no viene de los ZIP.
- Las listas de hostings administrados (Kinsta, WP Engine, etc.) se dejaron fuera porque no aplican a VPS propios.

## Lecciones de diseño (no son datos, van al CLAUDE.md)

1. **Desactivar plugins por ruta tiene trampas reales.** Perfmatters MU las documenta en su código:
   - Si otro código lee `active_plugins` mientras está filtrado y lo vuelve a guardar (Freemius lo hace al incluirse), los plugins ocultos quedan **desactivados de forma permanente**. Hay que interceptar `pre_update_option_active_plugins` y reinsertar los ocultos.
   - Si WordPress regenera `rewrite_rules` mientras faltan plugins, sus rutas se pierden hasta el próximo flush. Hay que bloquear esa escritura durante el request y no filtrar nada si `rewrite_rules` está vacío.
   - No filtrar cuando otro mu-plugin lee la opción antes de que WordPress cargue `vars.php`.
   - Comparar por carpeta exacta (`woocommerce/`), no por prefijo, o se desactiva también `woocommerce-memberships/`.
   - Perfmatters resuelve la URL a un post ID antes de cargar WordPress (instancia `WP_Rewrite` y consulta la base). Nosotros decidimos por tipo de request y prefijo de ruta con una configuración compilada en PHP, sin consultas.
   - Perfmatters nunca filtra en REST, AJAX ni cron. Nosotros sí queremos hacerlo (es donde más se gana), pero solo con reglas por endpoint aprendidas y verificadas.
2. **Cachear la respuesta del carrito vacío.** WP Rocket guarda en un transient, por idioma, la respuesta de `get_refreshed_fragments` cuando no hay carrito. Es una idea barata y aplicable aunque usemos Store API.
3. **Purga correcta en Woo y Elementor.** Al guardar una variación se purga el producto padre. Cuando Elementor regenera su CSS global se purga todo.
4. **Sitemaps como fuente de precarga.** Yoast y Rank Math (`/sitemap_index.xml`), SEOPress (`/sitemaps.xml`), AIOSEO, The SEO Framework y Jetpack (`/sitemap.xml`), solo si el módulo de sitemap está activo.
5. **Trampas de crawler.** Calendarios (The Events Calendar: `/{eventsSlug}/20*`) y popups/menús de JetEngine/JetMenu generan URLs infinitas.
