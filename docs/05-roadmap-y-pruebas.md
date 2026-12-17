# 05 — Roadmap y pruebas

## Principio

Se construye de lo más seguro y medible a lo más invasivo. La carga condicional de plugins es la función con más ganancia, pero también la más riesgosa: llega en la fase 5, cuando ya existen el perfilador (para saber qué filtrar) y el verificador (para probarlo sin romper sitios).

Antes de la fase 1, en paralelo: medir 3 sitios representativos (un WooCommerce, un corporativo con Elementor, un blog) con LSCache bien configurado y reglas de Cloudflare a mano. Esa es la línea base contra la que se compara cada fase.

## Fases

### Dependencias externas

- **Hub**: servicio aparte, sin especificación de servidor todavía (solo el protocolo en `docs/04`). La fase 1 envía telemetría; hasta que el hub exista, el cliente se construye contra un servidor simulado y la telemetría queda desactivada. Ninguna fase del plugin se bloquea por el hub (regla 7).
- **Verificador**: servicio aparte (Node + Playwright). Se necesita desde la fase 3 (WooCart) y es obligatorio en la fase 5. Debe especificarse y construirse en paralelo a las fases 1–2. Mientras no exista, la verificación es manual y queda registrada como tal.

### Fase 0 — Fundaciones ✅ (completada, ver "Estado de la fase 0" al final)
- Bootstrap, Composer, contenedor, `ModuleInterface`, registro de módulos.
- MU loader (instalación/actualización/desinstalación automáticas y seguras).
- `ConfigCompiler` + `CompiledConfig` con escritura atómica.
- `RequestClassifier` con pruebas para todos los tipos.
- Kill switch, cookie de bypass, modo seguro por fatales.
- `Detector` y `OverlapGuard`.
- Carga y validación de la matriz de compatibilidad (`Compat\Matrix`, `Resolver`).
- Esqueleto del admin (React + Vite) con Panel, Registro y Avanzado.
- Licencia vía Imagina Updater.
- **Aceptación:** loader < 0,3 ms y < 150 KB medidos con el benchmark; activar/desactivar el plugin no deja residuos; un fatal simulado 3 veces activa el modo seguro (fatal originado en el propio plugin, ya que en la fase 0 aún no se filtran plugins); la matriz compila solo las reglas de los plugins activos; el loader huérfano (plugin borrado por FTP) no produce errores.

### Fase 1 — Perfilador y diagnóstico (solo lectura) ✅ (completada, ver "Estado de la fase 1" al final)
- Módulo `Profiler`, `Server-Timing`, muestras y rollups.
- Pantalla Diagnóstico.
- Auditoría de `Set-Cookie` y de bfcache (lado servidor).
- Hub: registro y telemetría básica.
- **Aceptación:** ranking de plugins coherente con Query Monitor (±15 %); overhead dentro del presupuesto; telemetría llega al hub y el sitio no se afecta si el hub está caído.

### Fase 2 — Caché y Cloudflare (2a ✅ y 2b ✅ contra un simulador de la API; la prueba con una zona real queda para el final, ver "Estado de la fase 2b")
- `CacheCoordinator` completo (cabeceras, tags, mapa de purga, cola, adaptadores LSCache/WP Rocket/Null, recalentado).
- Módulo Cloudflare: token, inspector, plantillas de caché, ajustes de zona, purga, diff, aplicar, snapshots, revertir, deriva.
- Pantallas Caché y Cloudflare.
- Refresco de nonces para formularios en páginas cacheadas (adelantado desde la fase 3). Sin él, edge TTL máximo de 10 h.
- Verificar si LSCache y WP Rocket conservan las cabeceras propias en sus respuestas cacheadas (ver `docs/02`, módulo 2) y elegir el plan B si no.
- **Aceptación:** en el sitio WooCommerce de prueba, > 85 % de aciertos del edge en tráfico anónimo; edición de producto reflejada en < 60 s; revertir un snapshot deja la zona exactamente como estaba (comparación JSON).

### Fase 3 — WooCommerce ✅ (ver "Estado de la fase 3" al final; `cf-cache-status: HIT` y los temas de pago quedan para las pruebas reales)
- `WooCart` (Store API, fragments fuera, cookies neutralizadas, geolocalización).
- **Aceptación:** criterios del módulo 3 en `docs/02-modulos.md`, probados en Astra, Flatsome y Woodmart (o los temas reales de los clientes).

### Fase 4 — Escudo, ajustes y firewall ✅ (ver "Estado de la fase 4" al final; eventos reales, `url_decode` y la autoprueba en Apache quedan para las pruebas reales)
- `Shield`, `Tweaks` (reemplazo de Perfmatters), firewall edge (plantillas, modo desafío → bloqueo), rate limiting, verificación de origen cerrado, `HtaccessWriter` para Apache.
- Migración desde Perfmatters (detección, mapeo de sus ajustes equivalentes, aviso).
- **Aceptación:** requests de basura (404 de assets, XML-RPC, escáneres) no cargan plugins ni tema; ningún webhook de pasarela de pago bloqueado en pruebas; el firewall en desafío no afecta navegación ni checkout de usuarios reales.

### Fase 5 — Carga condicional de plugins ✅ (ver "Estado de la fase 5" al final; WPML, Freemius real y el verificador externo quedan para las pruebas reales)
- `PluginFilter` con todas las protecciones (lecciones de Perfmatters MU).
- Experimentos con el verificador, promoción y vigilancia automática de reglas.
- Integración con Imagina Search.
- Resolver la decisión abierta sobre retirar o mantener el filtro de lectura.
- **Aceptación:** criterios del módulo 4; prueba de estrés con Freemius, WPML y un plugin que hace flush de rewrite rules.

### Fase 6 — Navegación instantánea y RUM ✅ (ver "Estado de la fase 6" al final; prerender, métricas de campo y mejora de LCP quedan para sitios reales)
- `Rum`, `Speculation` (core + predictivo + fallback), bfcache (RUM), View Transitions, `FrontendHints` (LCP, fachadas).
- **Aceptación:** criterios de los módulos 5, 9 y 11.

### Fase 7 — Assets y base de datos
- `AssetManager` con sugerencias y verificación.
- `Database` con auditoría, acciones y respaldos.
- Alimentar exclusiones de delay JS de WP Rocket/LSCache con la matriz.

### Fase 8 — Flota
- Plantillas de configuración estándar desde el hub, detección de desviaciones, aplicación por lotes de reglas de Cloudflare a varias zonas.

## Estrategia de pruebas

### Unitarias (PHPUnit + Brain Monkey)
- `RequestClassifier` (tabla de casos con `$_SERVER` simulado).
- `ConfigCompiler` (salida determinista, escritura atómica).
- Constructores de expresiones de Cloudflare (snapshots de texto esperado, longitud máxima).
- `PlanDiff` (crear/modificar/eliminar/sin cambios, deriva).
- `TagBuilder`, `PurgeMap`.
- Protecciones de `PluginFilter` (escritura de `active_plugins`, `rewrite_rules`, coincidencia por carpeta).

### Integración (wp-env o contenedor con WordPress + WooCommerce)
- Activación/desactivación limpias.
- Flujo de purga real contra LSCache/WP Rocket instalados.
- Cliente de Cloudflare contra un servidor simulado (respuestas grabadas) y, aparte, contra una zona de pruebas real con token de pruebas.

### Rendimiento (`tests/Performance`)
- Benchmark del loader: 10.000 iteraciones del camino del frontend con config compilada; falla si supera el presupuesto.
- Comparación de memoria por tipo de request con y sin reglas de carga condicional.

### Verificador (servicio aparte, Node + Playwright, en el VPS de herramientas)
- Recibe: URL del sitio, lista de páginas clave (home, categoría, producto, carrito, checkout sin pagar, login, un formulario), y opcionalmente una cookie firmada de experimento.
- Comprueba: código de estado, errores de consola, errores PHP reportados por el sitio, diferencia visual con capturas de referencia (umbral configurable), flujo de agregar al carrito con un producto de prueba, presencia y envío de un formulario de prueba, cabeceras de caché esperadas (`cf-cache-status`).
- Devuelve pasa/falla con evidencia. El plugin revierte automáticamente lo probado si falla.
- Autenticación con firma HMAC; nunca guarda credenciales del sitio.

**Implementado en la 0.20.0** (`verifier/`, con su README; en el plugin, Avanzado → Verificador externo):

- Node 22, Playwright 1.56.1 (Chromium móvil, es-CO), Lighthouse 13.5.0 con `chrome-launcher` sobre el mismo Chromium, `pixelmatch` para el cambio visual. Docker (`node:22-bookworm-slim` + `playwright install --with-deps chromium`) con docker-compose, escuchando solo en localhost (TLS con Caddy o un túnel de Cloudflare).
- Firma: la cadena canónica del hub (`Hub\Signer`), ventana de 5 minutos y nonces de un solo uso. La clave la genera el plugin, se guarda cifrada (`TokenVault` en su propia opción) y se copia a `sites.json`. Solo se prueban URLs del mismo host que el sitio y solo se aceptan cookies `itb_*` (nunca una sesión).
- Batería por página: estado (o el 404 esperado), errores de JavaScript, peticiones propias rotas, errores de PHP en el HTML, LCP/CLS/TTFB, cabeceras de caché, captura de la primera pantalla contra una referencia y, en la ficha, añadir al carrito comprobado por la Store API y deshecho después. Interactúa antes de mirar (ratón, desplazamiento, Tab) para que carguen los scripts retrasados y lo diferido.
- **No cubre (todavía)**: enviar el formulario de prueba (en producción mandaría correos), la comprobación del origen desde fuera (IP del servidor con el `Host` del sitio) ni las llamadas de los experimentos de `PluginFilter` y `AssetManager`, que siguen siendo loopback.
- Nocturna: batería + Lighthouse cada día a `NIGHTLY_HOUR`; avisa si una página falla o baja 10 puntos frente a la anterior. El plugin lo lee una vez al día (`itb_verifier_daily`) y lo deja en el registro una sola vez por corrida.
- Probado en local contra el WordPress de pruebas, con el servicio en Node y con la imagen Docker construida: encontró el error de JavaScript que deja a propósito un plugin de pruebas, añadió y quitó el producto del carrito, aceptó la 404 esperada y corrió Lighthouse 13.5.0 dentro del contenedor. Sus propias pruebas encontraron un fallo antes de publicar: el nombre del archivo de referencia de una página con tilde («Categoría») metía un guion de más.

### Herramientas

| Comando | Qué hace |
|---|---|
| `composer test` | Pruebas unitarias (PHPUnit + Brain Monkey) |
| `composer analyse` | PHPStan nivel 8 con stubs de WordPress |
| `composer lint` | PHPCS con WordPress Coding Standards (nombres camelCase y PSR-4 permitidos) |
| `composer bench` | Benchmark de la etapa temprana; falla si supera 0,3 ms o 150 KB |
| `cd admin && npm run build` | Typecheck y build del admin |
| `bin/build.sh` | ZIP de distribución (dependencias sin dev, `classmap-authoritative`, admin compilado) |
| `tests/e2e/` | Procedimiento y prueba E2E en un WordPress real |

### Métricas de éxito del proyecto
- TTFB p75 de páginas anónimas < 100 ms en Colombia/México (desde el edge).
- LCP p75 móvil < 2,0 s en las plantillas principales.
- Requests que llegan a PHP: −70 % frente a la línea base.
- Memoria media por request en `wc-ajax`/REST: −40 %.
- Cero incidentes de funcionalidad rota sin reversión automática.

## Estado de la fase 0

Completada el 2026-10-13. Criterios de aceptación:

| Criterio | Resultado |
|---|---|
| Loader < 0,3 ms y < 150 KB | 0,04 ms y 17 KB con OPcache; 0,04 ms y 137 KB sin OPcache (`composer bench`) |
| Activar/desactivar sin residuos | Verificado en WordPress real: al desactivar no quedan loader, config ni directorio; al desinstalar no quedan tablas, opciones, capacidad ni tareas |
| 3 fatales activan el modo seguro | Verificado en pruebas aisladas y en WordPress real; los fatales de otros plugins no cuentan |
| La matriz compila solo las reglas de plugins activos | Verificado (pruebas y config real: solo WooCommerce y WPS Hide Login) |
| Loader huérfano sin errores | Verificado (plugin borrado por FTP: sitio y admin responden 200) |

Calidad: 117 pruebas unitarias, PHPStan nivel 8 sin errores, PHPCS sin errores, TypeScript estricto, E2E del admin en Chromium.

Pendiente fuera del alcance de la fase 0: el hub (fase 1) y el verificador (servicios aparte), y las pruebas en OpenLiteSpeed/LSPHP reales (la instancia de prueba usó el servidor integrado de PHP).

## Estado de la fase 1

Completada el 2026-10-13 (versión 0.2.0, esquema de base de datos v2). Probada en WordPress 7.1.3 + WooCommerce 11.2.1 + LiteSpeed Cache 7.9.1 + WPS Hide Login, PHP 8.3 con OPcache, MariaDB 10.11.

| Criterio | Resultado |
|---|---|
| Overhead < 0,2 ms sin muestreo | Sin diferencia medible en el benchmark (+0,00–0,01 ms; el loader completo sigue en 0,04 ms y 18 KB) |
| Overhead < 1 ms en request muestreado | Costo propio medido en el sitio real: mediana ~0,5 ms en REST/AJAX y ~0,6–0,9 ms en páginas de WooCommerce (incluye envolver ~180 bloques). Benchmark sintético: 0,27 ms. A/B de tiempo de respuesta muestreado vs no muestreado: diferencia dentro del ruido (< 0,5–1 ms) |
| Totales coherentes con Query Monitor | Tiempo hasta `shutdown` en el mismo request: 180,53 ms (perfilador) vs 180,54 ms (Query Monitor 4.0.7). Memoria y consultas del perfilador son mayores porque se toman al final de `shutdown`, después de que Query Monitor genera su propia salida |
| Ranking de plugins ±15 % | Query Monitor no desglosa tiempo por plugin, así que se validó con A/B (desactivar el plugin y medir): WooCommerce en `/sample-page/` 63,7 ms atribuidos vs 72 ms de A/B (medianas, −11,5 %) y 70,1 vs 80 ms (medias, −12,4 %). LiteSpeed Cache: 3 ms atribuidos, A/B indistinguible del ruido (±2 ms). El orden coincide |
| Telemetría llega al hub; el sitio no se afecta si cae | Hub simulado (`tests/e2e/mock-hub.php`): registro, lote firmado y comprimido, verificación de firma y nonce. Con el hub respondiendo 503 o con el puerto cerrado: error controlado, reintento a 1 h que la tarea horaria respeta, sitio y admin responden 200 en todo momento; al volver el hub, el lote pendiente llega |

Hallazgos corregidos durante la validación:

- Sin atribuir el render de bloques dinámicos, el perfilador solo veía ~56 % del costo real de WooCommerce. Ahora se miden los `render_callback` de plugins (incluidos los de `block.json`).
- El costo propio rondaba 1–1,4 ms: casi todo era resolver a qué plugin pertenece cada callback (~420 callbacks en ~170 archivos). Se dejó de envolver el núcleo y se añadió una caché persistente de atribución (`profiler-symbols.php`, OPcache). Una alternativa probada (listar las funciones del núcleo al arrancar) costaba 0,35–0,8 ms por sí sola y se descartó.
- La telemetría podía marcar como enviada una hora aún no agregada: ahora el envío ejecuta antes el agregado y no pasa de la última hora agregada.
- Los eventos del lote podían repetirse en el siguiente (faltaba el límite superior de la ventana).
- `Server-Timing` con tildes se corrompía (las cabeceras son Latin-1): ahora solo ASCII.
- `Set-Cookie: =valor` se registraba como cookie `valor`.
- El orden de las fases dependía de qué tipos de request se mezclaban; ahora sigue el orden real del request.

Decisiones que cambian los documentos de arquitectura (anotadas en `docs/01` y `docs/02`): en modo seguro el perfilador no corre; no se usa `fastcgi_finish_request()`; `Server-Timing` solo con la cookie de diagnóstico (sin `?itb_debug=1`).

Calidad: 142 pruebas unitarias, PHPStan nivel 8 sin errores, PHPCS sin errores, TypeScript estricto, E2E del admin en Chromium (escritorio y móvil sin desbordes).

Pendiente fuera del alcance: el hub real (servicio aparte; el cliente está probado contra el simulado), causas de bfcache del lado del navegador (RUM, fase 6) y las pruebas en OpenLiteSpeed/LSPHP reales.

## Estado de la fase 2a

Fase 2 dividida en dos entregas: **2a** (coordinador de caché y refresco de nonces, sin Cloudflare) y **2b** (módulo Cloudflare, con una zona de pruebas real). 2a completada el 2026-10-13 (versión 0.3.0, esquema de base de datos v3). Probada en **OpenLiteSpeed 1.9.3 + LiteSpeed Cache 7.9.1** con WordPress 7.1.3, WooCommerce 11.2.1, PHP 8.3 (OPcache) y MariaDB 10.11, y con **WP Rocket 3.23** (código fuente, sin licencia) para el adaptador.

| Criterio | Resultado |
|---|---|
| LSCache reproduce nuestras cabeceras en los aciertos | Sí: `Cloudflare-CDN-Cache-Control` y `Cache-Tag` en el fallo y en el acierto (`x-litespeed-cache: hit`) |
| Lo no cacheable no se guarda en el edge | Carrito, checkout, cuenta, login, 404, búsqueda, logueados y respuestas con `Set-Cookie` (también uno añadido durante el render) salen con `no-store` para el edge |
| Purga por tag propio en LSCache | Purgar `p-2` deja esa página en `miss`; las demás siguen en `hit` |
| Edición de producto reflejada en < 60 s | Cambio de stock por HTTP: producto, categoría, tienda y portada purgados en el origen al instante; tras el vaciado de la cola y el recalentado, todas otra vez en `hit` a los 47 s |
| Purga diferida de LSCache en cron | Validada: el worker hace un request a `admin-ajax.php` y la purga pendiente llega al servidor antes de recalentar |
| Nonces en páginas cacheadas | Endpoint: firma válida → nonces; firma alterada, acción no firmada o fecha cambiada → 400; no lo cachea LSCache. En Chromium con el reloj adelantado 11 h: una sola petición, valores reemplazados en campos, atributos, enlaces y objetos globales (también anidados) |
| WP Rocket | `rocket_clean_files` una vez por request con las URLs correctas; `rocket_clean_domain` se replica como "todo"; en OpenLiteSpeed/nginx el HTML no se deja en el edge (`edge_html = false`) |
| Costo propio en el frontend | 0,075 ms y 27 KB al registrar el módulo en una página (presupuesto: 0,5 ms y 200 KB) |

Hallazgos corregidos durante la validación:

- LSCache, con sus valores por defecto (caché privada y caché de REST activas), guardaba en caché privada los GET de la API del admin: el panel mostraba un estado viejo (por ejemplo, el kill switch no aparecía activo). Ahora todas las rutas propias envían `litespeed_control_set_nocache`, y al actualizar se descarta la caché privada vieja.
- Con la cookie de diagnóstico, LSCache guardaba la respuesta con `Server-Timing` y la repetía aun después de retirar la cookie. Esas respuestas ya no se guardan.
- LSCache cacheaba el endpoint público de nonces (una semana): ahora recibe `no-cache`.
- LSCache reconstruye su cabecera de purga al final del request con todo lo acumulado: sin filtrar, nuestras propias purgas volvían como "purgar todo". Lo ya purgado en el request no se repite.
- Se recalentaba la URL de `product_type` (taxonomía no pública): solo se usan taxonomías visibles.
- `rocket_clean_files` se llamaba tres veces por request con las mismas URLs.
- Un `Set-Cookie` añadido durante el render no cambiaba la cabecera del edge.

Decisiones que cambian los documentos (anotadas en `docs/02` y `docs/03`): lo no cacheable se marca con `Cloudflare-CDN-Cache-Control: no-store` (el `Cache-Control` del sitio y el bfcache no cambian); la plantilla del HTML nunca usa `override_origin` (Cloudflare quitaría el `Set-Cookie` y guardaría la respuesta); la purga del edge es por tag solo si la caché de origen reproduce `Cache-Tag`; WP Rocket se purga por archivos y dominio porque `rocket_clean_post` solo existe con licencia.

Calidad: 171 pruebas unitarias, PHPStan nivel 8 sin errores, PHPCS sin errores, TypeScript estricto, E2E del admin en Chromium con la pantalla Caché (activar con confirmación, cambiar de modo con confirmación, purgas, probar URLs, escritorio y móvil sin desbordes).

Pendiente para 2b: el módulo Cloudflare (token, plantillas, purga en el edge, snapshots), y con él el criterio de > 85 % de aciertos del edge. WP Rocket en Apache con licencia real queda sin probar en vivo (el bloque de `.htaccess` se genera y se prueba en unitarias).

## Estado de la fase 2b

Completada el 2026-10-13 (versión 0.4.0, esquema de base de datos v4). **Por decisión del usuario, todas las fases se construyen primero y las pruebas con APIs reales (Cloudflare, hub, Imagina Search) se hacen al final.** Hasta entonces, la 2b está validada contra `tests/e2e/mock-cloudflare.php`, un simulador que reproduce la forma documentada de la API (verificada contra la documentación oficial y el esquema OpenAPI de Cloudflare del 2026-10-13: ver `docs/03`). El sitio de pruebas sigue en OpenLiteSpeed + LSCache.

| Criterio | Resultado (simulador) |
|---|---|
| Token cifrado, nunca expuesto | En la base solo hay el cifrado y los últimos 4 caracteres. Si cambian las claves de `wp-config.php`, el token queda "reconectar" (prueba unitaria) |
| Token rechazado / válido | Un token falso da un mensaje claro y no se guarda nada. Con un token válido se encuentran la zona y el plan, y se sondean los permisos de lectura |
| Diff y aplicar | Plan con crear, modificar, eliminar, sin cambios, deriva y bloqueado. Por defecto solo vienen marcados los cambios seguros. Las reglas propias quedan antes de la del cliente, que sigue mandando |
| Validación previa | Cada operación pasa antes por `?dry_run=true`. Con la fase llena (10 reglas en Free) la creación queda bloqueada antes de llamar |
| Fallo a mitad | Con un error persistente en el cuarto cambio, se restaura el snapshot y la zona queda idéntica a la previa (comparación JSON) |
| Revertir un snapshot deja la zona exactamente como estaba | Sí, en comparación JSON sin contar los `id` que asigna Cloudflare. Restaurar un snapshot más nuevo recrea las reglas en su posición |
| Deriva | Una regla cambiada "a mano" en el simulador aparece como "Modificada a mano" y no se marca para aplicar. La tarea horaria la registra una vez |
| Purga en el edge | Por tags desde la cola del coordinador. La sexta purga del minuto en Free recibe el 429 (código 1134): lo pendiente vuelve a la cola y se reintenta a los 60 s que pidió la API |
| Analíticas | 24 h por estado de caché y rutas que más llegan al origen, renovadas cada hora |
| Admin | E2E en escritorio y móvil, sin errores ni desbordes: conectar (token falso y válido), aplicar con confirmación, restaurar con confirmación |

Hallazgos corregidos durante la validación:

- **Fase 2a:** las rutas de bypass de la matriz (páginas dinámicas de integraciones, como EDD o `/wc-api/v*`) llegaban a la config compilada, pero el emisor de cabeceras no las consultaba. Ahora esas páginas salen con `no-store` para el edge. Las rutas del núcleo (admin, login, REST…) ya las cubren los tipos de request.
- La API del admin no actualizaba el esquema de la base: si tras una actualización la primera visita era a la REST, el snapshot fallaba. Al fallar, no se aplicaba nada (lo correcto); ahora las rutas del admin aseguran el esquema.
- Cada lectura de una fase sin ruleset (404 esperado) quedaba en el registro como error.
- Con muchísimas cookies de bypass, la expresión de la regla del HTML no cabía en 4.096 caracteres. Recortar cookies sería inseguro: la regla queda bloqueada con el motivo.

Calidad: 184 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, TypeScript estricto, E2E del admin con la pantalla Cloudflare.

**Pendiente para la prueba con una zona real** (al final del proyecto):

- Conectar un token real y aplicar las plantillas.
- Confirmar con `dry_run` los puntos que la documentación no deja claros: el campo `http.request.uri.args.names` en la reescritura de parámetros, el filtro `clientRequestHTTPHost` en GraphQL y el código de error de un token de cuenta en `/user/tokens/verify`.
- Medir el criterio de más del 85 % de aciertos del edge en tráfico anónimo.

## Estado de la fase 3

Completada el 2026-10-13 (versión 0.5.0). Probada en OpenLiteSpeed + LSCache 7.9.1 + WooCommerce 11.2.1 con los temas **Storefront** y **Astra** (`tests/e2e/woo-e2e.js`, Chromium, visitante anónimo, checkout de bloques con pago contra entrega).

| Criterio | Resultado |
|---|---|
| Contador correcto en < 300 ms tras cargar | 55–143 ms desde `DOMContentLoaded`, con una sola petición a la Store API |
| Sin carrito: ninguna petición | 0 peticiones a la Store API y 0 a fragments |
| Agregar y quitar sin recargar | Agregar desde la tienda (AJAX) y quitar desde el desplegable actualizan contador y total |
| Sin `get_refreshed_fragments` al navegar | 0. Solo una petición al pasar el cursor por el mini-carrito, para el desplegable con los productos |
| El checkout funciona | Pedido completado con el checkout de bloques |
| Páginas con carrito cacheables en el edge | El origen marca `no-store` en la respuesta generada para quien tiene carrito y cacheable en la anónima. Con WooCart, la regla de Cloudflare deja de excluir las cookies de carrito. **`cf-cache-status: HIT` con carrito queda pendiente de la zona real** |
| Productos vistos | La página de producto ya no envía `Set-Cookie`; el navegador escribe `woocommerce_recently_viewed` |

Hallazgos corregidos durante la validación (los tres son de privacidad):

- **LSCache cacheaba la Store API**: con sus valores por defecto, `GET /wc/store/v1/cart` quedaba guardado y se servía a cualquier visitante con el carrito (y la dirección) de otra persona. Ahora Store API y `wc-ajax` nunca se guardan en la caché de página. Corre siempre, incluso con el kill switch, y al actualizar se descartan las respuestas REST guardadas.
- **LSCache guardaba como pública la página de quien tiene carrito**: con temas que imprimen el mini-carrito en el servidor, otros visitantes verían sus productos. Ahora esa respuesta no se guarda en ningún nivel; leer de la caché sigue permitido.
- **Redirecciones antes del emisor**: una salida temprana en `template_redirect` (geolocalización de WooCommerce, `redirect_canonical`) quedaba sin cabecera del edge. Ahora lleva un `no-store` provisional.

Calidad: 190 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, E2E del admin con la pantalla WooCommerce.

Pendiente para las pruebas reales:

- `cf-cache-status: HIT` con un producto en el carrito.
- Flatsome, Woodmart y el widget de carrito de Elementor Pro (selectores marcados como no verificados).
- Pasarelas reales de LATAM.

## Estado de la fase 4

Completada el 2026-10-13 (versión 0.6.0). Probada en OpenLiteSpeed + LSCache + WooCommerce 11.2.1 (tema Astra) y con el simulador de Cloudflare (`tests/e2e/mock-cloudflare.php`, que ahora devuelve eventos del firewall y valida los paréntesis fuera de las cadenas).

| Criterio | Resultado |
|---|---|
| La basura no carga plugins ni tema | Asset inexistente: 404 en 10 ms (antes 250 ms), con `X-ITB-Shield: static_miss` y `Cache-Control: public, max-age=600`. `?author=1` 404, XML-RPC 403, `/wp-json/wp/v2/users` y `?rest_route=/wp/v2/users` 401. Con sesión, `/wp/v2/users` sigue en 200 |
| 404 de imagen en < 5 ms de PHP | La guardia añade < 0,3 ms. Los 10 ms medidos son el arranque del core hasta los MU plugins en este contenedor (medido con un MU plugin previo al loader) |
| XML-RPC bloqueado no afecta a Jetpack | Con Jetpack activo, la config deja XML-RPC abierto (200); al desactivarlo vuelve a 403 |
| Ningún webhook bloqueado | Las reglas del edge excluyen `/wc-api/`, `?wc-api=` y las rutas de la matriz; las del `.htaccess`, `/wc-api/` y `?wc-api=` (comprobado con `../` en el query) |
| El desafío no afecta a la navegación | Las reglas entran en `managed_challenge` y pasan a `block` a los 7 días (plan probado adelantando la fecha). **El efecto sobre visitantes reales queda para la zona real** |
| Firewall en la zona | Crear, pasar a bloqueo y eliminar al apagar el módulo, con snapshot. Rate limit en Free: solo ruta, 10 s |
| `.htaccess` | Bloque al principio, autoprueba (portada, producto, REST), quitar deja el archivo idéntico. En OLS bloquea `.env`, `readme.html`, PHP en uploads, `../`, `<script>` y TRACE tras reiniciar el servidor |
| Ajustes rápidos | Seguros activos por defecto; el HTML sale sin emojis, RSD, generator, shortlink ni enlaces REST. Moderados e invasivos piden confirmación (428). Feeds → 301, jQuery Migrate fuera, oEmbed fuera, Heartbeat 60 s / 15 s en el editor |
| Migración de Perfmatters | Equivalencias y no equivalencias mostradas; importación con confirmación y registrada |

Hallazgo corregido: OpenLiteSpeed (con el `.htaccess` de WordPress) define `HTTP_AUTHORIZATION` vacío en todos los requests y el bloqueo de usuarios no se aplicaba.

Calidad: 203 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, E2E del admin con las pantallas Ajustes rápidos y Firewall (escritorio y móvil), benchmark de la etapa temprana 0,08 ms.

Pendiente para las pruebas reales:

- Eventos reales del firewall (`firewallEventsAdaptive` en Free) y que lleven la descripción de la regla.
- `url_decode()` con `%2e%2e` y `+` en el query, y `dry_run` en las fases WAF y rate limit.
- Autoprueba del `.htaccess` en Apache (Plesk).
- Origen cerrado con tráfico directo real.

## Estado de la fase 5

Completada el 2026-10-13 (versión 0.7.0). Probada en OpenLiteSpeed + LSCache + WooCommerce 11.2.1 con Imagina Search 6.0.2 (código del repositorio) y plugins de prueba que reproducen las trampas conocidas.

| Criterio | Resultado |
|---|---|
| Reducción de memoria y tiempo | `get_refreshed_fragments`: −41 % de memoria (15,0 → 8,9 MB), 108 → 84 ms. Imagina Search: −28 % (23,7 → 17,0 MB), 182 → 151 ms, quitando los 7 plugins ajenos de un sitio ligero |
| Cero desactivaciones permanentes (Freemius) | Un plugin que guarda `active_plugins` en `init` y `shutdown`: 31 requests filtrados sin perder ninguno. Contraprueba: sin la protección, un solo request los desactivaba |
| `rewrite_rules` intactas tras un flush | Flush forzado en `wp_loaded` durante un request filtrado: ruta del plugin oculto intacta. Contraprueba: sin la protección, se perdía |
| Las diferencias se detectan | Quitar el plugin que agrega un fragmento al carrito: el experimento falla en el primer par con la diferencia |
| Vigilancia | Un fatal en un request filtrado desactiva la regla en el siguiente request de admin, con evento |
| Experimentos | 20 pares iguales promueven; revisión diaria con 5 pares; el límite de búsquedas de Imagina Search no interfiere |

Decisión resuelta: los filtros de lectura y de escritura se mantienen todo el request (ver docs/02, módulo 4).

Calidad: 213 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, E2E del admin con la pantalla Carga condicional (revisión de una regla activa, móvil sin desborde), benchmark de la etapa temprana 0,096 ms.

Pendiente para las pruebas reales:

- WPML y un plugin con Freemius real (prueba de estrés del documento).
- Sitios con Elementor, SEO y constructores, para medir el −40 % en condiciones reales.
- El verificador externo con Playwright (páginas completas). Mientras tanto, los experimentos son loopback y comparan respuestas, no efectos fuera de ellas.

## Estado de la fase 6

Completada el 2026-10-13 (versión 0.8.0). Probada en OpenLiteSpeed + LSCache + WooCommerce 11.2.1 (WordPress 7.1, API de Speculation Rules del core) con Chromium (`tests/e2e/nav-e2e.js`).

| Criterio | Resultado |
|---|---|
| > 30 % de navegaciones especuladas en Chrome móvil | Medible: el RUM distingue prerender (`activationStart`) y prefetch (`deliveryType`). En Chromium, hover + clic llegó como `navigational-prefetch`, y también la página predicha. **El porcentaje real sale de visitantes reales** |
| Cero prefetch a URLs de acción | El core excluye toda URL con query; se agregan carrito, checkout, cuenta, login y las rutas sin caché. El respaldo excluye query, extensiones, nofollow, descargas y esas rutas |
| El servidor no recibe más requests sin caché | Solo se especula lo cacheable. El predictivo exige contenido publicado y pasa las mismas exclusiones |
| bfcache | Atrás y adelante restaurados del bfcache y contados por el RUM; causas (`notRestoredReasons`) y páginas propias con no-store en la pantalla |
| Mejora de LCP p75 | La imagen LCP recibe `fetchpriority="high"`, sin lazy load, y precarga móvil con la URL medida (comprobado en el HTML). **La mejora se mide con RUM antes/después en un sitio con tráfico** |
| RUM sin datos personales | Solo contadores; visitantes distintos con un mapa de 64 bits de hash de IP con sal diaria. Endpoint local en 15 ms sin cargar plugins; otro origen → 403, basura → 400 |
| Scripts < 3 KB | `itb-rum.min.js` 2,0 KB, `itb-prefetch.min.js` 1,4 KB |

Hallazgos corregidos durante la validación:

- Un patrón de exclusión con comodín inicial producía un prefijo vacío en el respaldo, y eso habría excluido todos los enlaces en Safari y Firefox.
- El mismo destino desde móvil y escritorio pisaba el mapa de visitantes. Ahora se combina con `BIT_OR` en SQL.
- La tienda de WooCommerce es el archivo del tipo `product`, no una página: ahora cuenta como contenido publicado.

Calidad: 223 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, E2E del admin con la pantalla Navegación (confirmación del prerender, móvil sin desborde), benchmark de la etapa temprana 0,05 ms.

Pendiente para las pruebas reales:

- Prerender en un navegador real (Chromium headless no lo dispara).
- Porcentaje de navegaciones especuladas y mejora de LCP con visitantes reales.
- Beacons al hub real.


## Estado de la fase 7

Completada el 2026-10-13 (versión 0.9.0). Probada en OpenLiteSpeed + LSCache 7.9.1 (con caché de usuarios con sesión) + WooCommerce 11.2.1 + Contact Form 7 6.2.2.

| Criterio | Resultado |
|---|---|
| `AssetManager` con sugerencias y verificación | Inventario por loopback firmado; sugerencias de formularios, sliders y WooCommerce según el uso en el contenido, Elementor y widgets. Cada regla nace en prueba, se ve con la previsualización solo del admin y se activa con confirmación (queda quién y cuándo). Con CF7: portada en caché sin sus assets, contacto con su formulario |
| Sin tocar el HTML | Solo `wp_dequeue_*` en hooks de WordPress; una dependencia que otro asset necesita sigue cargándose |
| `Database` con auditoría, acciones y respaldos | Auditoría siempre disponible; cuatro acciones con respaldo por lote y evento; restaurar devolvió el estado exacto en las cuatro |
| Exclusiones de delay JS desde la matriz | `rocket_delay_js_exclusions` (126 patrones en el sitio) y `litespeed_optm_js_defer_exc` (107 literales), verificados en el código de WP Rocket 3.23.5.1 y LSCache 7.9.1 |

Hallazgos corregidos durante la validación:

- Con "Cache Logged-in Users" de LSCache, el admin veía su copia en caché de antes de la previsualización: ahora activar o quitar la previsualización purga su caché privada.
- La atribución de pedidos de WooCommerce aparecía como sugerencia "solo en la tienda", pero registra la página de entrada del visitante: queda fuera de las sugerencias.
- `wp_user_roles` se atribuía a un plugin desconocido; ahora es núcleo.

Calidad: 233 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, E2E del admin con las pantallas Assets y Base de datos (móvil sin desborde), benchmark de la etapa temprana 0,06 ms.

Pendiente para las pruebas reales:

- El verificador externo con Playwright para comprobar cada regla de assets en páginas completas (hoy la verificación es la previsualización del admin).
- Sitios con Elementor y formularios en plantillas del tema, para afinar la detección de uso.
- Bases grandes (millones de filas en `wp_postmeta` y Action Scheduler) para medir las tandas.

## Estado de la fase 8

Completada el 2026-10-13 (versión 0.10.0), del lado del plugin. El hub es un servicio aparte: se probó con el hub simulado (`tests/e2e/mock-hub.php`), que implementa la plantilla firmada y el envío por lotes, y con el simulador de Cloudflare.

| Criterio | Resultado |
|---|---|
| Plantillas de configuración estándar desde el hub | Plantilla firmada en los dos sentidos; lista blanca de ajustes; nada invasivo; lo ignorado se informa. Una firma inválida conserva la anterior |
| Detección de desviaciones | Ajustes, módulos, ajustes rápidos y Cloudflare (falta, distinta, cambiada a mano). En la pantalla Flota y en la telemetría |
| Aplicación por lotes de reglas de Cloudflare a varias zonas | El hub llama al endpoint firmado de cada sitio; cada uno aplica en su zona con su token, snapshot y evento. Probado: estado (dry run), rechazo sin autorización (403), aplicación de 4 ajustes y 4 cambios de Cloudflare, versión desfasada (409), repetición del mismo nonce (401) y una regla cambiada a mano en el panel que se deja sin pisar |
| Reversible | Snapshot de ajustes por aplicación (revertir probado) y snapshot de la zona en Cloudflare |

Hallazgos corregidos durante la validación:

- Con el módulo Cloudflare apagado y el token conectado, la plantilla habría tocado la zona: ahora Cloudflare solo se comprueba y aplica con el módulo activo (o si la misma plantilla lo enciende).
- El sitio y el hub se llaman mutuamente durante un lote (el sitio descarga la plantilla mientras el hub espera): el hub simulado necesita `PHP_CLI_SERVER_WORKERS`.

Calidad: 238 pruebas unitarias, PHPStan nivel 8 y PHPCS sin errores, E2E del admin con la pantalla Flota (móvil sin desborde).

Pendiente para las pruebas reales:

- El hub real (gestión de plantillas, grupos de sitios, orquestación de lotes con pausa ante errores).
- Lotes contra zonas reales de Cloudflare con tokens de prueba.

## Versión 0.10.1 — antes de las pruebas en producción

Revisión de la regla 4 (todo cambio es reversible) antes de instalar en un sitio real:

- **Cloudflare**: botón "Quitar todo lo de Imagina Turbo" (reglas propias fuera, ajustes devueltos a su valor original, con snapshot) y aviso en la pantalla de plugins y al desconectar el token si quedan cosas en la zona. Probado con el simulador: aplicar 7 reglas y 5 ajustes con una regla del cliente en la misma fase → quitar todo (la del cliente intacta, ajustes como al principio) → deshacer con el snapshot → quitar todo otra vez. El E2E compara la zona final con la inicial.
- **`.htaccess`**: el bloque del firewall se quita al desactivar el plugin (en OpenLiteSpeed hace falta reiniciar para aplicarlo).
- **Recalentado**: se pausa un minuto si una página tarda más de 5 s. En el servidor de pruebas (10 procesos PHP) hubo una saturación mientras recalentaba tras purgar todo; la carga de CPU no la detectaba.

Lo que sigue sin ser reversible está en la pantalla correspondiente: purgas de caché (se rehace sola), "Limitar revisiones" (WordPress borra las sobrantes al guardar, sin respaldo) y respaldos de base de datos de más de 30 días.

## Versión 0.10.2

Detección de Cloudflare Access (Zero Trust) en las peticiones del sitio a sí mismo: el error dice que Access bloqueó la ruta y cómo permitirla. Probado simulando Access delante de `/contacto/` y `admin-ajax.php`: el inventario de assets, la inspección de caché y un experimento de carga condicional devolvieron el mensaje; la portada siguió funcionando.

## Versión 0.10.3 — primera instalación fuera del entorno de pruebas

La primera instalación en un WordPress ajeno (TasteWP) sacó a la luz:

- **Pantalla Caché en blanco en un sitio nuevo**: sin purgas previas, el estado llegaba como `[]` (arreglo PHP vacío) y en JavaScript `[].at` es una función, que se tomaba por la fecha. Corregido en la API (objeto) y en `formatDate` (solo texto o número). El sitio de pruebas siempre había tenido purgas, por eso no se vio.
- **Un error en una pantalla dejaba todo el admin en blanco**: ahora cada pantalla tiene una barrera de errores que muestra el mensaje y deja el resto del plugin funcionando.
- **El ZIP llevaba el repositorio `.git`, las pruebas y la documentación de Action Scheduler** (5,8 MB, superaba el límite de subida de 2 MB de muchos hostings, y un `.git` dentro de un plugin hace saltar los escáneres de seguridad). Ahora pesa 1 MB y el empaquetado falla si queda un `.git`.
- **Nueva prueba `tests/e2e/screens-e2e.js`**: abre cada pantalla en una carga nueva y falla ante errores de JavaScript, 5xx o pantallas vacías. Se corre en el sitio de pruebas y en un WordPress limpio (sin plugin de caché ni WooCommerce).
- **TasteWP suspendió el sitio** (por su escáner, sin motivo concreto). No se reprodujo la pantalla en blanco al activar: en un WordPress limpio, con y sin permisos de escritura en `wp-content`, el plugin se activa y el Panel explica lo que falta. Los sandboxes con escáneres agresivos no sirven para probar plugins que escriben su loader en `mu-plugins` y su configuración compilada.

## Versión 0.10.4 — lo aprendido en el primer sitio de producción

Revisión de un WooCommerce real (WoodMart + Elementor, OpenLiteSpeed con LiteSpeed Cache, ServerAvatar):

- **Scripts que no se difieren y sus dependencias.** Con "Load JS Deferred" de LSCache, la página de producto daba `Cannot read properties of undefined (reading 'use')`. Las exclusiones de la matriz (heredadas de WP Rocket, donde el delay mueve todo junto) dejaban `api-fetch`, `i18n` y `hooks` sin diferir, mientras `url`, `private-apis` y `wp-polyfill`, de los que dependen, sí se diferían: el excluido corría antes que sus dependencias. Ahora, al imprimir cada script (`script_loader_tag`), las dependencias de todo script excluido (por su src o por su código en línea, con las exclusiones de Turbo y las escritas a mano en LSCache) se marcan con `data-no-defer` (LSCache, verificado en `src/optimize.cls.php` 7.9.1) y `nowprocket` (WP Rocket). Reproducido en la instancia de pruebas: sin el arreglo, los mismos dos errores; con él, ninguno y `api-fetch` funcional.
- **Alertas nuevas en el Panel** (`Core\EnvironmentChecks`, solo admin):
  - OPcache lleno o con pocos aciertos. En el sitio, 128 MB llenos y 44 % de aciertos: WordPress tardaba 1,5 s en arrancar; con 512 MB a nivel de servidor (en ServerAvatar la opción de la aplicación no aplica a OPcache), 0,35 s y un tercio de la memoria.
  - EWWW Image Optimizer genera WebP sin método de entrega (10 MB de PNG por página; con la reescritura por JS, 1,4–2,5 MB) o los entrega por `.htaccess` detrás de Cloudflare.
  - LiteSpeed Cache guarda la página de acceso: la copia no envía `wordpress_test_cookie` y el primer intento de acceso falla con "las cookies están bloqueadas".

## Versión 0.10.5

- **Auditoría de cacheabilidad sin falsas alarmas.** Si una página envía cookies a un visitante anónimo, se pide otra vez: cuando la segunda llega sin cookies (la sirvió la caché de página, que guarda la copia sin `Set-Cookie`), la cookie solo la recibe quien regenera la página y queda como nota ("Cacheable"), no como problema. Una página marcada `no-cache` a propósito por el plugin de caché (resultados de búsqueda, formularios) también es una nota. Cookies conocidas nuevas: `_fbp`/`_fbc` (Meta), `se-recently-viewed` (Searchanise), WoodMart, YITH Request a Quote, sourcebuster, PixelYourSite, Complianz, CookieYes. En el sitio real eran los 6 avisos de la auditoría y ninguno impedía la caché.
- **Gestor de assets**: una regla "nunca aquí" sin lugares no hacía nada y ahora se rechaza (igual que "solo aquí" sin lugares). Las sugerencias de WooCommerce reconocen los widgets de productos de Elementor y WoodMart: antes, una portada de WoodMart con carruseles de productos parecía no usar la tienda y se sugería quitar `wc-add-to-cart` de ella.
- Reglas aplicadas en el sitio real con previsualización, prueba funcional (carrito, cotización de YITH con variación, formulario de Contact Form 7, checkout) y verificación como visitante por el `id` de cada script (LiteSpeed renombra las URLs al minificar): YITH Request a Quote y jQuery UI solo en productos y en la lista de cotización, Contact Form 7 solo en su página, fuentes Roboto de Elementor fuera (no se usaban). Unas 30 peticiones menos por página.

## Versión 0.10.6

- **La pantalla Base de datos no cargaba en el sitio real**: el servidor respondía 403 a cualquier URL con `/database/` (reglas tipo 7G/8G de firewalls de servidor y de plugins), antes de llegar a WordPress. Las rutas pasan a `/db/status`, `/db/audit`, `/db/actions/{acción}`, `/db/restore/{lote}` y `/db/settings`. Se probaron las 73 rutas de la API contra ese firewall: era la única afectada.

## Versión 0.10.7

- **"Delayed" de LiteSpeed sin romper WooCommerce.** LSCache no retrasa ninguna etiqueta que contenga "defer" (`_js_defer` en `src/optimize.cls.php` 7.9.1). Los scripts que WordPress imprime con `defer` nativo (estrategia de WP 6.3+, como `add-to-cart-variation` de WooCommerce) corrían al cargar la página, con sus dependencias sin `defer` (`wp-util`, `underscore`) retrasadas hasta la interacción: "wp.template is not a function" al elegir una variación en el sitio real. Con el modo Delayed activo, esos scripts cuentan como excluidos y sus dependencias se marcan para no retrasarse. Reproducido en la instancia de pruebas con un producto variable: sin el arreglo, "wp is not defined"; con él, sin errores.
- **Los scripts propios no se difieren ni se retrasan** (`/imagina-turbo/assets/js/`): con Delayed, el contador del carrito se quedaba en 0 hasta que el visitante movía el ratón.
- **Carga condicional en el sitio real**: `admin-ajax: woodmart_load_html_dropdowns` (el menú desplegable de WoodMart, una vez por visitante nuevo) sin 27 plugins ajenos: 632 → 278 ms y 63 → 49 MB, 20 pares idénticos. El primer intento falló porque Meta for WooCommerce pone `_fbp` en esa respuesta: se dejó cargado.

## Versión 0.10.8

Segunda prueba de "Delayed" en el sitio real (con la 0.10.7), revertida al encontrar dos fallos:

- **Los datos de los scripts marcados se retrasaban.** `wp_localize_script` imprime `var itbCart = {...}` (id `{handle}-js-extra`) fuera de `script_loader_tag`: el script del carrito corría sin su configuración y el contador quedaba en 0. Ahora `wp_inline_script_attributes` marca también los bloques en línea (`-js-extra`, `-js-before`, `-js-after`, `-js-translations`) de los scripts que no se retrasan. Verificado en la instancia de pruebas: `itbCart` y `wc_add_to_cart_variation_params` existen sin interacción.
- **LSCache no repite el primer clic.** Carga el JS retrasado con la primera interacción (`assets/js/js_delay.js`), pero el clic que la dispara se pierde: "Añadir al presupuesto" (`href="#"`) no hacía nada si era lo primero que tocaba el visitante. Con Delayed activo, un script en línea (menos de 1 KB, no se retrasa) guarda ese primer clic en un control que depende de JS (botón, campo, enlace sin destino) y lo repite al recibir `DOMContentLiteSpeedLoaded`. Los enlaces normales navegan como siempre. Probado en la instancia de pruebas con un botón cuyo comportamiento agrega un script retrasado: sin la repetición, el clic se perdía en escritorio y en móvil; con ella, llega una vez.
- La comprobación de LSCache se hace al imprimir, no al registrar: LSCache carga después de Imagina Turbo.

## Versión 0.10.9

Tercera prueba de "Delayed" en el sitio real (con la 0.10.8), revertida: el contador del carrito seguía en 0. Las etiquetas estaban bien marcadas (`itbCart` y el script del carrito sin retrasar), pero LSCache **minifica** también los scripts que no retrasa, y en modo Delayed su filtro `litespeed_optm_cssjs` cambia `DOMContentLoaded` por `DOMContentLiteSpeedLoaded` en todo el JS minificado (`src/optimize.cls.php`, 7.9.1). El script del carrito, cargado al leer la página, esperaba un evento que solo llega tras la primera interacción.

- Con Delayed activo, los scripts marcados (y sus bloques en línea) llevan además `data-no-optimize="1"`: LSCache los deja intactos (ni minifica, ni combina, ni retrasa). En los demás modos se siguen minificando.
- `itb-cart.js` ya no contiene el nombre literal del evento, por si otro optimizador lo reescribe.
- La barra lateral del admin muestra la versión instalada en lugar de un rótulo de desarrollo ("Fase 8 · Flota…").

## Versión 0.11.0

Lo que faltaba de la lista de mejoras, medido en la tienda real (WooCommerce + WoodMart + Elementor, LiteSpeed Cache, EWWW, Cloudflare).

- **"Delayed" de LiteSpeed, descartado en este sitio.** Con la 0.10.9 el contador del carrito ya funcionaba, pero tras la primera interacción LiteSpeed carga 56 scripts uno detrás de otro (7 s sin respuesta) y los plugins que llegan tarde (YITH) no ven lo que el visitante ya hizo: el botón de presupuesto quedaba desactivado aunque la variación estaba elegida. Sin Delayed funciona en escritorio y móvil.
- **Imagen principal sin esperar a JavaScript.** La imagen LCP de producto y de categoría salía con `src="data:..."` (lazy load de EWWW) y, aunque no fuera perezosa, la "reescritura de WebP por JS" de EWWW también la cambiaba por un marcador; EWWW además ignora `fetchpriority="high"` si la imagen tiene `srcset`. LCP en móvil con 4G lento: 8,7 s en producto, 11 s en categoría. Ahora la imagen principal (la del RUM; sin datos, la de la ficha de producto y la primera de los dos primeros productos de un listado) lleva `data-skip-lazy` / `data-no-lazy`, queda fuera de la reescritura por JS y apunta a la copia `.webp` que ya existe. No vale "la primera imagen": el megamenú de WoodMart imprime ~25 imágenes de producto antes del contenido.
- **Dos lazy load a la vez.** EWWW no difería las tres primeras imágenes (logo, cabecera) y LiteSpeed las difería igual: el logo era el LCP de una categoría. Con solo el de EWWW, 4,7 → 3,2 s. Nueva revisión del entorno `double_lazy`.
- **Peticiones de los visitantes después de cargar la página** (Diagnóstico): AJAX, REST y Store API de visitantes sin sesión, con frecuencia, CPU por día y proporción por página vista (RUM). Columna `anon` en las muestras (esquema 9).
- **Renderizado diferido** (`content-visibility`, moderado, por reglas): en una categoría con 56 productos, el re-maquetado tras una interacción bajó de 267 a 213 ms y el TBT ~90 ms (móvil, CPU 4x). Sugerencias por tema.
- **Base de datos:** retención de Action Scheduler (filtro `action_scheduler_retention_period`), dueño de cada tabla grande (48 MB de tablas de Wordfence y Simple History desinstalados en el sitio real; solo se informa) y plugins incompatibles con HPOS.
- **Speed Brain de Cloudflare.** Con Speed Brain activo y el HTML fuera de la caché del edge, Cloudflare responde 503 (`cf-speculation-refused: prefetch refused: not eligible`) a toda petición con `Sec-Purpose: prefetch`, también a las de Imagina Turbo: 0 de 45 navegaciones del RUM salieron precargadas. El prerender sí pasa. Se detecta con una petición a la propia portada y se avisa con las salidas (desactivar Speed Brain, caché de HTML en el edge o prerender). Además el escudo rechaza con 503 las precargas de URL con efectos (agregar al carrito, cerrar sesión, nonces, carrito, pago, cuenta), vengan de donde vengan.
- Probado sin cambios visibles en el sitio: "Optimized Markup" de Elementor quitaba 0–57 elementos de ~4.000 y movía 92 px una categoría; se dejó apagado.

## Versión 0.12.0

Lo que quedaba del informe de investigación (lo que hacen WP Rocket, FlyingPress, LiteSpeed, Object Cache Pro, Kinsta y WooCommerce), todo por hooks y sin costo en las páginas en caché.

- **Precarga y Early Hints de la imagen principal.** En la ficha de producto (tamaño `woocommerce_gallery_image_size`) y en los listados (el primer producto de la consulta principal, tamaño `single_product_archive_thumbnail_size`): `<link rel="preload" imagesrcset imagesizes fetchpriority="high">` en el `<head>` y la misma precarga como cabecera `Link`, que Cloudflare guarda y envía como 103 Early Hints. Mismo tamaño que pide WooCommerce, así que el navegador elige el mismo archivo: verificado en móvil y escritorio, una sola descarga. La cabecera no admite comillas ni saltos de línea.
- **Ajustes de la plataforma** (Diagnóstico): Elementor (íconos SVG, caché de elementos, CSS externo, Font Awesome 4, `font-display`, fondos diferidos, Google Fonts locales, markup optimizado), WooCommerce (caché de pedidos HPOS, tabla de búsqueda de atributos y su regeneración), caché de objetos persistente (aviso si PHP tiene Redis y WordPress no lo usa) e índices (Index WP MySQL For Speed con más de 100.000 filas en postmeta). Opciones verificadas en el código de Elementor 4.3.5 y WooCommerce 11.2. Solo recomienda.
- **Trabajadores PHP ocupados** (Diagnóstico): media y hora pico de procesos PHP trabajando a la vez (ley de Little sobre el muestreo aleatorio), qué rutas ocupan el tiempo y cuántas pasan de 5 s. Con LiteSpeed se compara con `LSAPI_CHILDREN`.
- No se construye: Zaraz (requiere el token de Cloudflare y verificar su API) ni caché por tipo de dispositivo en el edge (módulo Cloudflare, con token).

## Versión 0.13.0

- **Caché por tipo de dispositivo en Cloudflare.** Si el plugin de caché guarda una copia para móviles (LiteSpeed Cache «Caché para móviles», `litespeed.conf.cache-mobile`; WP Rocket `cache_mobile` + `do_caching_mobile_files`), la regla de caché del HTML agrega `cache_key.cache_by_device_type` (todos los planes; Cloudflare envía `CF-Device-Type` al origen). Sin esto, el primer visitante decidía qué versión recibían todos. Verificado en la documentación de Cloudflare (repositorio `cloudflare-docs`, `cache/how-to/cache-rules/settings.mdx`).
- **Speed Brain** entra en los ajustes de zona que gestiona el módulo Cloudflare (`PATCH /zones/{id}/settings/speed_brain`, `value` on/off, verificado en `speed/optimization/content/speed-brain.mdx`): recomendado apagado mientras el HTML no esté en la caché del edge, encendido cuando sí.
- **WoodMart** en Ajustes de la plataforma: Google Fonts locales, `font-display`, precarga de la fuente de íconos, doble lazy load con EWWW y doble precarga de la imagen LCP. Claves de `xts-woodmart-options` leídas de la pantalla de ajustes de WoodMart 8.5.4 en un sitio real.
- **Consultas de la base de datos** en el request de diagnóstico de un administrador: la etapa temprana activa `SAVEQUERIES` solo con la cookie de diagnóstico válida y el filtro `log_query_custom_data` anota qué plugin o tema lanzó cada consulta. Diagnóstico muestra el total, las lentas (≥ 50 ms), las repetidas (el mismo patrón 3 o más veces: suele ser un bucle) y el tiempo por componente. Los valores literales se reemplazan por `?`: no se guarda ningún dato. En la instancia de pruebas detectó 33 lecturas de opciones una por una.
- No se construye la migración automática a Zaraz: mover Google Analytics y el píxel de Meta a Cloudflare exige configurar cada herramienta, el consentimiento y la atribución en Zaraz y quitar los scripts del sitio a mano; hacerlo por fe rompería la medición. Queda como recomendación cuando haya token.

## Versión 0.13.1

Arreglos que salieron de la verificación en vivo en un sitio real (WooCommerce 11.2.1, WoodMart, LiteSpeed Cache 7.9.1, Meta for WooCommerce 3.7.8) y de la lectura del código de WooCommerce, WordPress, OpenLiteSpeed y la documentación de Cloudflare.

- **Login de la cabecera para invitados con sesión.** WooCommerce calcula los nonces `woocommerce*` de un invitado con sesión con su `customer_id` (`maybe_update_nonce_user_logged_out`, desde la 5.3), así que el de la copia compartida (`b953d78a66`) no valía para esa sesión (`195672abd9`): `process_login` no hacía nada y la página se recargaba sin aviso, también con el carrito ya vaciado. LiteSpeed sirve esa copia a quien tiene la cookie de sesión aunque WooCart esté apagado. Ahora:
  - `SessionMarker` escribe `itb_wcs=1` (legible por JavaScript, sin datos) junto con la cookie de sesión de WooCommerce, que es HttpOnly, y la borra con ella (filtro `woocommerce_set_cookie_enabled`, WooCommerce 6.3+).
  - `itb-nonce.js` pide los nonces de esa sesión al cargar si ve la marca, sin esperar a las 10 h. Sin la marca (sesiones anteriores), los pide justo antes de enviar un formulario que lleve un nonce `woocommerce*` y lo reenvía con el mismo botón (`requestSubmit`; WooCommerce exige el `name` del botón, p. ej. `login`). Probado en Chromium con las dos rutas.
- **`_fbp` y `_fbc` ya no bloquean la caché del edge** (cambio de criterio aprobado por Edison). Meta for WooCommerce 3.7.8 envía `_fbp` en `init` (ParamBuilder) a quien no la tiene. Turbo marcaba no cacheable la respuesta que regenera la página; OpenLiteSpeed la guarda igual (sin `Set-Cookie`, `respCookieCache=1`) pero con `Cloudflare-CDN-Cache-Control: no-store`, sin los tags propios y sin el refresco de nonces, y repetía eso en cada acierto. `Cacheability::REGEN_COOKIES` las excluye del veredicto `set_cookie`; Cloudflare sigue sin guardar la respuesta concreta que lleva la cookie (respeta al origen). La auditoría de cacheabilidad avisa si otra cookie de «solo quien regenera» deja la copia en no-store para el edge.
- **Mini-Cart de bloques (WooCommerce 10.7+).** Su store pide `GET /wc/store/v1/cart` sin caché en cada vista (desde la 10.7.0; la 10.4 solo lo pedía ante eventos) y refresca su propio nonce. Si la página lo pinta y el tema no tiene contadores, `itb-cart.js` no repite la petición (`itbCart.b`). Diagnóstico avisa en temas de bloques con el Mini-Cart, como advertencia si la navegación está en modo prerender.
- **Diagnóstico de bfcache.** «Páginas propias con no-store» cuenta solo visitantes anónimos con respuesta 200: el `no-store` de las sesiones (WordPress 6.3+) y de los 404 (6.8+) es del core. El texto ya no dice que `no-store` impide el bfcache en todos los navegadores: es así en Firefox; Chrome guarda la página y la descarta si cambian las cookies.
- **Always Online** entra en los ajustes de zona, recomendado apagado: con él activo Cloudflare ignora `stale-while-revalidate` (documentación `cache/concepts/cache-control.mdx`). `stale-if-error` ya cubre la caída del servidor.
- Confirmado sin cambios: las cabeceras del edge (`max-age` + `stale-while-revalidate`, sin `s-maxage`, que lo anularía) y las exclusiones de carrito, checkout y cuenta en las Speculation Rules.

## Versión 0.14.0

Lo que salió del análisis de cómo cargan rápido Shopify, Tiendanube y VTEX. Todos sirven HTML guardado: Shopify en sus servidores, Tiendanube en Cloudflare durante 24 h, VTEX FastStore en CloudFront con stale-while-revalidate. La diferencia con WooCommerce está en cuántas visitas reciben la copia guardada y en cuánto tarda la página cuando no la hay (1,8 s medidos en un sitio real).

- **Carga de scripts** (módulo nuevo `script_loading`, moderado, apagado por defecto): diferido nativo de WordPress solo donde el núcleo lo aplica, y retraso solo de los scripts de terceros indicados. Ver docs/02, «Carga de scripts».
- **`Clear-Site-Data: "prefetchCache", "prerenderCache"`** al agregar, quitar o cambiar productos del carrito, aplicar o quitar cupones, iniciar o cerrar sesión (`ClearSpeculations`), como Shopify (shopify.dev, «use-speculation-rules»). Chrome 138+ descarta lo precargado con el estado anterior; los demás navegadores la ignoran. Nunca `"cache"`.
- **Desglose del TTFB en el RUM:**
  - El cargador lleva la hora de generación del HTML (`g`). En una copia guardada queda la de la regeneración.
  - El beacon agrega la conexión (`k`, redirecciones + DNS + TCP + TLS), la espera del servidor (`w`) y la edad de la copia (`a`), solo en navegaciones que fueron a la red.
  - El colector guarda `conn`, `waith`/`waitm` (espera con copia guardada o generada; una copia de menos de 30 s cuenta como generada) y `hit`.
  - Navegación muestra «De dónde sale el TTFB» por dispositivo: dice si el TTFB es de la red del visitante (lo arregla un nodo cercano) o del servidor (lo arreglan más aciertos de caché). Sin cambios de esquema: la columna `metric` es `varchar(8)`.

## Versión 0.14.1

- **Purga por impacto.** Antes, cada venta purgaba la portada, la tienda y todas las categorías del producto. Ahora una venta (solo cambia la cantidad) purga únicamente la página del producto. Un producto agotado, de vuelta en stock o con cambio de precio purga todo lo que lo muestra, incluidas las páginas donde aparece como relacionado o en un carrusel (tag `l-ID`, anotado al generar cada página). En la práctica hay menos purgas que antes y los precios y el stock quedan bien también en los relacionados. Ver docs/02, «Purga por impacto».
- **Aviso de LiteSpeed Cache** con «Product Update Interval» en 0 (su valor por defecto) o 3: purga en cada venta y, con sus reglas de purga automática, también la portada, las páginas y las categorías. Se recomienda la opción 1 (purgar el producto y las categorías solo cuando cambia el estado del stock). Verificado en `thirdparty/woocommerce.cls.php` y `data/const.default.json` de LiteSpeed Cache.

## Versión 0.14.2

- **Searchanise: productos vistos en el navegador.** Al verificar la 0.14.1 en un sitio real, las páginas de producto seguían sin refresco de nonces ni tags. Causa: Smart Search & Product Filter (Searchanise, `smart-search-for-woocommerce` 1.0.21) escribe la cookie `se-recently-viewed-products` con `wc_setcookie` en cada producto e imprime su valor en `searchanise_options.recentlyViewedProducts`.
  - La página quedaba personal: LiteSpeed Cache guardaba la lista de quien la regeneró y se la servía a todos. Verificado enviando una cookie con IDs inventados: aparecían en el HTML.
  - `Integrations\SearchaniseRecentlyViewed` (con el coordinador de caché activo) hace tres cosas:
    - bloquea esa cookie en `woocommerce_set_cookie_enabled`;
    - genera la página sin la lista, salvo en la búsqueda, que no se cachea;
    - agrega antes del script de Searchanise uno en línea que actualiza la cookie en el navegador con la misma lógica (el producto primero, sin repetir, máximo 20, 180 días) y completa la configuración con la lista anterior a esa vista, como hacía el servidor.

## Versión 0.14.3

- **Retraso de JS que retrasa de verdad.** Con «Delayed» de LiteSpeed Cache en un sitio con WoodMart, Elementor y Site Kit, casi todo el JavaScript seguía cargando al abrir la página. Medido en móvil: el TBT seguía en 0,8–1,7 s y la portada no mejoraba. Dos causas:
  - **La matriz**: sus listas por tema y plugin vienen de las «exclusiones en un clic» de WP Rocket, que allí son opcionales y Turbo aplicaba siempre. El nuevo ajuste `delay_js_scope` = `essential` usa solo las globales, las de pagos y las de servicios (captcha, mapas, chats, lazy load), más las que se escriban a mano en el plugin de caché. El valor por defecto sigue siendo `compat`.
  - **`async`**: los scripts con `async` nativo contaban como excluidos, pero LSCache les quita el atributo y los retrasa. Marcarlos dejaba sin retrasar gtag de Site Kit y sus dependencias. Ahora solo cuenta `defer`.


## Versión 0.14.4

- **Exclusiones escritas a mano en LiteSpeed Cache.** Su admin guarda «JS Deferred/Delayed Excludes» como texto JSON (`Root::_maybe_encode`, 7.9.1), y Turbo lo leía por líneas. El resultado era un único elemento que no coincidía con nada, así que las dependencias de esas exclusiones no se marcaban (fallo presente desde la 0.10.4). `DelayJsExclusions::litespeedList()` acepta JSON, array y texto por líneas.
- Detectado al verificar la 0.14.3 en un sitio real con «Solo esenciales»:
  - `swatchesVariations` de WoodMart estaba excluido a mano y corría al cargar, pero `woodmart-theme` (su dependencia) seguía retrasado: «woodmartThemeModule is not defined», y la cotización de YITH no recibía la variación.
  - Con la 0.14.4 las dependencias de las exclusiones a mano tampoco se retrasan.

## Versión 0.14.5

Compatibilidad con «Load JS Delayed» de LiteSpeed Cache, ahora en `assets/js/itb-lsdelay.js` (2,4 KB, en línea con `data-no-optimize`). Se detectó al activar «Solo esenciales» en un sitio con WoodMart, YITH Request a Quote y Searchanise.

- **jQuery listo y `load`.** jQuery no se retrasa, así que cuando LSCache carga lo retrasado ya pasaron `DOMContentLoaded`, `load` y el «documento listo» de jQuery. Efectos:
  - Cada `jQuery(fn)` corría en el acto, antes de los scripts que venían detrás: `productsLoadMore` llamaba a `clickOnScrollButton` antes de que existiera.
  - Los manejadores de `load` nunca se ejecutaban: el menú móvil de WoodMart se inicia en `load` y no abría.
  - Arreglo: desde la primera interacción (los mismos eventos que `js_delay.js` de LSCache) se retienen `jQuery(fn)`/`.ready(fn)` y los `load`/`DOMContentLoaded` de window y document. Al llegar `DOMContentLiteSpeedLoaded` se ejecutan en el orden de una carga normal, como hace WP Rocket.
- **Primer clic.**
  - Pasa sin esperar si el control ya tiene un manejador de jQuery. Antes, «Añadir al presupuesto» de YITH (excluido del retraso) se retenía 5–8 s hasta que LSCache terminaba.
  - Un enlace sin destino pasa normal y solo se guarda para repetirlo si nadie llamó a `preventDefault`. El menú móvil de WoodMart, enlazado sin jQuery, abre en ~130 ms en vez de ~4,5 s.
- **En el sitio de prueba se excluyeron a mano** en LSCache Searchanise (`smart-search-for-woocommerce`, `searchanise`) y `mobileNavigation`. El autocompletado de Searchanise no pintaba resultados con su JS retrasado, tampoco con «Compatibilidad máxima».

## Versión 0.14.6

- **`itb-lsdelay.js` empezaba a retener demasiado pronto.** Chrome envía `mouseover` cuando la página se pinta bajo el cursor, todavía cargando. En ese momento el cargador de LSCache (en el pie) aún no escuchaba y no arrancaba, pero Turbo ya retenía los `DOMContentLoaded`. El de `itb-cart.js` quedaba esperando a una carga que no llegaba, y el contador del carrito se quedaba en 0 en las páginas guardadas.
- Arreglo: solo se retiene cuando existe el cargador de LSCache (`litespeed_load_delayed_js_force`). Si la página todavía se está leyendo, desde `DOMContentLoaded`, igual que hace LSCache.
- Detectado al verificar la 0.14.5 en el sitio: «contador correcto en otra página» fallaba siempre en la batería.

## Versión 0.15.0

Lo que conviene copiar de Warp Performance (análisis de su sitio, funciones y changelog 2.2.2), adaptado a las reglas del proyecto: nada de CSS crítico, minificado ni caché de página propia, que siguen siendo del plugin de caché.

- **Red de seguridad del JS retrasado de LSCache** (`itb-lsdelay.js`):
  - Al terminar la carga retrasada reenvía `resize` y `scroll`, para que los sliders, contadores y animaciones que se inician en ese momento arranquen sin esperar otro gesto.
  - Plazo opcional `lsdelay_timeout` (Assets → Carga de scripts; 0 = nunca, por defecto): carga lo retrasado sin interacción tras N segundos desde `load`, respetando el prerender. Si cae dentro de la medición de PageSpeed sube el TBT; por eso viene apagado.
- **Precarga de fuentes guiada por RUM** (`hints_fonts`, activo por defecto): el beacon informa las fuentes del propio sitio pedidas antes del LCP, y la tarea diaria precarga hasta 2 por plantilla (`<link rel="preload" as="font">` y cabecera `Link`), antes que la imagen LCP. Ver docs/02 módulo 9.
  - Medido en La Tienda del Pintor: el CLS de la categoría (0,3–0,45) viene de las fuentes. La de íconos de WoodMart llega a 1,5 s con precarga (antes 3,2 s). Work Sans viene de Google y llega tarde aunque se precargue: para eso está la recomendación de fuentes locales del Diagnóstico.
- **Asistentes de IA** (Abilities API de WordPress 6.9+, docs/02 módulo 14): cinco habilidades de lectura y, solo con «Permitir cambios», purgar la caché y encender o apagar módulos seguros. Usan las mismas rutas REST del admin y quedan en el registro.
- **No copiado, con motivo**:
  - Secciones dinámicas («Dynamic Cache»): hoy el carrito, los nonces y los productos vistos ya se resuelven sin ellas. Cada visitante con la función genera una página entera sin caché. Se retoma cuando haya un caso real (precio por rol, multimoneda).
  - Alojar gtag en local: con el JS retrasado aporta poco.
  - Cabeceras de seguridad y CORS: no son rendimiento.
  - APO de Cloudflare: se salta la caché en tiendas.

## Versión 0.16.0

El CLS de las categorías de La Tienda del Pintor (0,31–0,44 en móvil lento) tenía dos causas, medidas una por una:

- **Una hoja de estilo de WoodMart impresa después de la cuadrícula** (`wd-shop-off-canvas-sidebar`, apila la cabecera de la tienda en móvil). Al llegar, empujaba la cuadrícula ~90 px. Arreglo general: **hojas de estilo tardías al head** (docs/02, gestor de assets): se detectan por plantilla y se imprimen al final del head. Con la hoja en el head, el CLS medido baja a 0,13.
- **Las fuentes del texto y de íconos llegan tarde** (~3–4,5 s): el texto cambia de ancho al llegar y la cuadrícula baja otros ~35 px.
  - En el sitio se activó «Load Google Fonts locally» de WoodMart: ninguna petición a Google, Work Sans, Mulish y Lato en woff2 locales.
  - En Turbo, precarga manual de hasta 3 fuentes (`fonts_manual`) además de la del RUM.
  - Con la hoja en el head y las fuentes precargadas: **CLS 0,000** en 4 de 4 mediciones (Chromium con CPU ×4 y red de 1,6 Mbps, HTML modificado solo en el navegador de pruebas).

## Versión 0.17.0

Menos DOM y menos PHP en las páginas que no salen de la caché, medido primero en La Tienda del Pintor:

- **Perfil del sitio** (cookie de diagnóstico, un administrador): las páginas sin caché tardan 0,9–2,8 s en PHP. En una categoría, 277 ms de `init` y 1,2 s de render; 49 lecturas de entradas una por una de WoodMart (17 ms: la base de datos no es el cuello). JetFormBuilder cuesta 35–45 ms en cada página y solo se usa en un formulario: candidato a carga condicional.
- **El menú «Categorías» de WoodMart** imprime 10 bloques HTML de Elementor en todas las páginas: 287 KB de los 680 KB de la portada, ~4.900 etiquetas y 92 imágenes. Y cada megamenú cargado por AJAX (`woodmart_load_html_dropdowns`) tarda 1,3 s en PHP la primera vez que un visitante pasa el cursor.
- **Elementos diferidos de Elementor** (docs/02 módulo 9): esos bloques, fuera del DOM hasta la primera interacción; el pie y el contenido de abajo, hasta acercarse. Por documento o por clase CSS, compatible con la caché de elementos de Elementor.
- **Caché de fragmentos** (docs/02 módulo 2): los menús de las páginas sin caché y las respuestas AJAX de solo render del tema, desde Redis, con verificación automática antes de activarla.
- **QUIC.cloud** (revisado en el sitio, solo lectura): los servicios en línea de LiteSpeed Cache no están activados; el CSS único y el crítico están apagados y la cuota gratuita sin usar. Activarlo implica aceptar el servicio de QUIC.cloud: queda como decisión del dueño del sitio. Imagina Turbo no genera CSS crítico (es del plugin de caché).

## Versión 0.18.0

Menos JavaScript de terceros y más visitas servidas desde el edge, sin costos nuevos:

- **Zaraz** (docs/03 sección 10, docs/02 módulo 15): Google Analytics 4 (Site Kit) y el píxel de Meta (Meta for WooCommerce) pasan a ejecutarse en Cloudflare, con los eventos de e-commerce de WooCommerce. Gratis hasta 1 millón de eventos al mes por cuenta. Detecta, aplica con confirmación, vigila cada hora y revierte.
- **Variantes por cookie en el edge** (docs/03 sección 4.5): las visitas con la cookie del banner de consentimiento, la moneda o el idioma se sirven desde el edge con una copia por combinación. Regla de transformación más `vary` de Cache Rules, ambos en el plan gratuito.
- **Sin Worker**: las islas en el borde eran para cachear páginas con cookies por visita. Con lo anterior no hace falta pagar Workers Paid ni mantener código en el borde, y el carrito ya va por Store API.
- **Ya existían y solo esperan el token de Cloudflare**: la regla de caché del HTML en el edge y los ajustes de zona (HTTP/3, Early Hints, Smart Tiered Cache, Speed Brain, Always Online, Rocket Loader apagado), desde la fase 2b.

**Criterios de aceptación** (probados en local con el simulador de la API, `tests/e2e/mock-cloudflare.php`):

- [x] La regla de variantes y la del HTML con `vary` se aplican con `dry_run`; la cookie de variación deja de estar en la expresión del HTML; el origen manda `Vary: X-Itb-Variant` también con la cookie.
- [x] Zaraz: aplicar con y sin vista previa, con secretos (usa la exportación) y con un borrador sin publicar (se niega); revertir quita solo lo propio.
- [x] Con el reemplazo activo, los filtros de Site Kit y Meta for WooCommerce devuelven lo esperado y los datos de ficha, carrito, pago y pedido recibido salen bien; un pedido con clave incorrecta no se informa.
- [x] En el navegador, con un Zaraz simulado que carga tarde: los eventos esperan en cola, «Product Added» sale del formulario y de `added_to_cart`, sin errores.
- [x] La salud devuelve falso con la zona pausada y verdadero al reanudarla.
- [ ] En un sitio real con token: aplicar Zaraz en una zona de pruebas y comparar en GA4 (DebugView) y en el Administrador de eventos de Meta que llegan la vista de página y las compras, sin duplicados.

## Versión 0.19.0

Saber cuándo un sitio empeora sin mirarlo, y qué pasa con sus imágenes:

- **Presupuestos de rendimiento** (docs/02 módulo 11): límites para el p75 de visitantes reales (Core Web Vitals, TTFB y, nuevo en el RUM, peticiones y KB de JS, CSS y total). Comparación diaria del sitio entero y de cada plantilla; el registro avisa de lo que cambia y el hub recibe el resultado. La flota puede fijar los presupuestos por plantilla.
- **Auditoría de imágenes** (docs/02 módulo 16): biblioteca de medios (peso, WebP/AVIF, originales enormes, archivos pesados) y ajustes y cola de EWWW, con recomendaciones. Solo lee.
- **Desinstalación**: borra también las opciones de 0.17–0.19 (`itb_frag_verify`, `itb_zaraz_state`, `itb_zaraz_scan`, `itb_budgets_state`, `itb_image_audit`), que se habían quedado fuera de la lista.

**Criterios de aceptación** (probados en local):

- [x] El RUM manda peticiones y KB por visita (132 visitas de Chromium) y el script sigue por debajo de 3 KB (2,9 KB).
- [x] La comparación avisa de los excesos del sitio y de cada plantilla, el mensaje cabe en el registro y al subir los presupuestos los excesos desaparecen; una clave desconocida responde 400.
- [x] La auditoría recorre la biblioteca con EWWW 8.9.0 real y da la calidad WebP efectiva, la cola y la cobertura.
- [ ] En La Tienda del Pintor (cuando instale 0.19): fijar los presupuestos con los datos de una semana de RUM y revisar la biblioteca (la cola de EWWW quedó a medias, tarea pendiente).

## Versión 0.20.0

- **Verificador externo** (sección «Verificador» de este documento y `verifier/README.md`): servicio Node + Playwright + Lighthouse para el VPS, con la batería funcional por página y la corrida nocturna. En el plugin: configuración con clave cifrada, prueba de conexión, «Ejecutar batería» (con o sin Lighthouse), resultados por página, referencia visual y el aviso diario de la nocturna.
- **El RUM ya no cuenta** las visitas de Lighthouse, PageSpeed Insights ni del verificador.
- **Dos fallos de JavaScript encontrados por el verificador en su primera corrida** (con LiteSpeed Cache en «Delayed», como en La Tienda del Pintor):
  - **Mi cuenta**: «woocommerce_params is not defined». Las exclusiones de delay JS (`DelayJsExclusions`) solo se registraban en las páginas `FrontendHtml`. En el carrito, el pago y la cuenta, `woocommerce.min.js` corría (defer nativo) y sus datos en línea (`woocommerce-js-extra`) esperaban a la interacción. Ahora se registran también en esos tres tipos.
  - **Carrito y pago con bloques**: al arreglar lo anterior apareció «Cannot read properties of undefined (reading 'wcUpdateDependencyRegistry')». WooCommerce 11.2 imprime a mano dos scripts en línea que van en orden (`wc-dependency-detection` en la cabecera, el registro en el pie). El registro lleva las URL de todos los scripts, así que alguna exclusión coincidía y no se retrasaba, pero la cabecera sí. Las dos contienen `wcUpdateDependencyRegistry`, que pasa a ser una exclusión fija (`DelayJsExclusions::INLINE_PAIRS`): así ninguna se retrasa.
  - Después de los dos arreglos, las 10 páginas pasan (portada, entrada, página, producto con el carrito, tienda, categoría, carrito, pago, cuenta y la 404).
- **CSS crítico**: no se genera aquí (lo hace el plugin de caché; ver el README del verificador).

**Criterios de aceptación** (probados en local):

- [x] La firma del plugin (PHP) y la del verificador (Node) coinciden byte a byte (vector fijo en las pruebas de los dos lados); firma, ventana, nonce repetido y ruta distinta se rechazan.
- [x] Una corrida pedida desde el admin del plugin llega firmada, corre y se lee desde el admin.
- [x] La imagen Docker se construye y corre la batería y Lighthouse dentro del contenedor.
- [ ] En el VPS de Hetzner: instalar, conectar La Tienda del Pintor y revisar la primera nocturna.

## Versión 0.21.0

Lo gratuito de Cloudflare que faltaba, cada cosa con su interruptor, y los crawlers fuera de las combinaciones de filtros:

- **Combinaciones de filtros para crawlers** (docs/02, Escudo): guardia temprana que responde 403 a un crawler que pide dos filtros a la vez, varios valores de uno o el precio con otro (y, opcional, el orden o la vista); reglas en el robots.txt virtual; y la regla `itb-fw-facets` en Cloudflare. Cada filtro por separado sigue abierto. Las tres apagadas por defecto.
- **Ajustes de la zona con valor elegido** (docs/03, 4.4): un selector por ajuste con sus opciones y «No tocar». Nuevos: 0-RTT y las políticas de bots de IA por comportamiento (entrenamiento: bloquear; búsqueda y agentes: sin gestionar). Smart Shield en solo lectura y enlaces al panel para Crawler Hints y AI Crawl Control. Permiso opcional nuevo del token: Bot Management.
- **Turnstile** (docs/02, sección 17; docs/03, sección 11): módulo nuevo con interruptor para el inicio de sesión, el registro, la contraseña y el pago (clásico y por bloques). Prueba de claves obligatoria, falla abierto si Cloudflare no responde.
- **Sin cambios de pago**: Argo Smart Routing, Cache Reserve y Regional Tiered Cache solo se muestran.

**Criterios de aceptación** (probados en local):

- [x] La guardia: 403 a Googlebot, Facebook y Meta con combinaciones; 200 con un filtro o el precio solo, para un móvil CUBOT y con sesión. El robots.txt lleva las reglas en cada grupo y cambia al desmarcar «orden y vista» (con la caché purgada: en el sitio de pruebas con puerto, LSCache calcula mal la etiqueta de la URL y la purga por URL no le llega; en un dominio sin puerto sí).
- [x] La regla `itb-fw-facets` se propone solo al activarla, cabe en una regla y se aplica en el simulador.
- [x] Preferencias de la zona: «No tocar» deja el ajuste fuera del plan; un valor inválido o un ajuste de solo lectura responden 400; las políticas de IA se aplican con un `PUT` parcial (Bot Fight Mode intacto) y el snapshot las devuelve; sin el permiso del token quedan bloqueadas con el motivo.
- [x] Turnstile con las claves de prueba contra el `siteverify` real y Chromium: login (también enviado al instante), registro, contraseña, pago por bloques y pago clásico tras un error; sin token, todo rechazado; contraseña mala sin token no se delata; secreto que siempre falla, rechazado; Cloudflare caído, pasa con aviso; la portada no descarga api.js.
- [x] La prueba de claves desde el admin con el widget real.
- [ ] En La Tienda del Pintor: crear el widget de Turnstile, probar las claves y activar login y registro; activar la guardia de filtros y vigilar en Search Console que los filtros base sigan rastreándose.
- [ ] En la zona real: añadir el permiso Bot Management al token, aplicar «entrenamiento: bloquear» y 0-RTT, y validar la regla `itb-fw-facets` con `dry_run`.

## Versión 0.21.1

- **Bloquear todos los filtros para crawlers** (opción «Qué cortar» del escudo): además de «solo las combinaciones», «todos los filtros», para que solo se indexen las URL reales (tienda, categorías, etiquetas y productos). Aplica a la guardia, al robots.txt y a la regla de Cloudflare.
- **404 cuando un filtro no tiene productos** (recomendación de Google), con la misma página para el visitante y sin tocar los filtros AJAX del tema.
- Las personas siguen navegando y filtrando igual: lo que corta solo mira el user agent de los crawlers.

**Criterios de aceptación** (probados en local):

- [x] Con «todos los filtros», Googlebot con un solo filtro → 403; sin filtros → 200; una persona con filtros → 200. El robots.txt lista los cinco parámetros más orden y vista.
- [x] Precio sin productos en la tienda y en una categoría → 404 con la plantilla de la tienda; la segunda visita sale de LSCache igual (404) y con 10 minutos en el edge; por AJAX o `fetch` → 200; con productos → 200.
- [x] La prueba del escudo incluye el caso del filtro vacío.
- [ ] En La Tienda del Pintor: probar el 404 con los filtros AJAX de WoodMart (PJAX) en el navegador y revisar en Search Console las URL con filtros antes de activar el robots.txt.

## Versión 0.21.2 (seguridad)

Revisión de seguridad completa del plugin con cuatro auditorías independientes (superficie pública, admin y REST, archivos y secretos, scripts del frontend), cada hallazgo verificado en el código y, los graves, reproducidos en local antes de arreglarlos. Sin ejecución remota de código, inyección SQL, `unserialize` de datos externos ni forma de saltarse las firmas. Lo encontrado:

- **Turnstile en todas las vías** (grave): WooCommerce procesa el pago, el login y el registro con cualquier `?wc-ajax=`, con admin-ajax y con la Store API sin versión. Con 0.21.1 tres de esas vías creaban pedidos sin token y el login de Mi cuenta por admin-ajax abría sesión. Ahora todas pasan por la verificación (docs/02, sección 17). Para no romper las pasarelas que validan el pago en varios pasos, un token aprobado vale hasta tres veces en sus 5 minutos. Y una segunda comprobación en el mismo request ya no pasa si la primera falló.
- **Carga condicional sin abuso** (grave): `?wc-ajax=` solo en la raíz, POST de login, pago, registro y comentarios nunca filtrados, plugins de seguridad, antispam, 2FA, membresías y LMS nunca quitados (docs/02, módulo 4). En multisitio, un administrador de sitio no quita plugins de red.
- **Scripts del frontend**: un autor (sin `unfiltered_html`) podía escribir en una entrada elementos que los scripts del plugin leían: la URL de la fachada de un video (`javascript:`), la de `api.js` de Turnstile y el bloque de nonces. La fachada solo acepta YouTube y Vimeo, la URL de Turnstile es fija y el refresco de nonces solo acepta su `<script type="application/json">` con URL del mismo origen y nonces de 10 caracteres hex. JSON de RUM y Speculation con `JSON_HEX_TAG`.
- **RUM**: IP de Cloudflare solo desde sus rangos, tope global por minuto y por día, plantillas conocidas (docs/04).
- **Cachés de fragmentos**: sin guardar para visitantes con carrito o sesión de Woo, un tope de escrituras por hora y el menú no se guarda con parámetros que no sean de campañas: antes, URLs inventadas llenaban la caché de objetos.
- **Verificador**: URL `https` sin usuario, parámetros ni fragmento y `wp_safe_remote_request` (sin redes privadas salvo `ITB_VERIFIER_ALLOW_LOCAL`). Enlaces del admin solo `http(s)`.
- **Bajos**: escudo de enumeración de usuarios también en `?wc-ajax`, REST con prefijo de idioma y portada; endpoint de la flota con la firma antes del límite y solo los fallos contando; licencia solo al hub del servidor de licencias o de `ITB_HUB_URL`; inspección de caché solo al puerto del sitio; acciones de red solo con `manage_network_options`; archivos internos `.php` con guarda y regla para OpenLiteSpeed (docs/01); modo seguro y reglas solo por fatales de símbolos que faltan; Zaraz solo informa el pedido si WooCommerce lo mostró (tras su verificación por email); la importación no abre accesos ni enciende módulos no seguros; los asistentes de IA solo tocan módulos seguros que no protegen el sitio; el token de Cloudflare, el secreto de Turnstile y la clave del verificador no se guardan si faltan `AUTH_KEY`/`SECURE_AUTH_SALT` únicos.

**Riesgos que quedan** (aceptados y por qué):

- Los botones exprés (`wc_stripe_create_order`, `wcpay_create_order`) no pasan por Turnstile: el pago lo autoriza la pasarela, que tiene su propia protección contra el fraude.
- Un autor puede escribir un contenedor `.itb-ts` con otra clave del sitio: el widget aparece, pero el servidor verifica con la clave secreta propia y el token no vale.
- La clave del hub (`itb_site_key`) sigue en claro en la base de datos. Con ella se puede firmar como el sitio ante el hub o pedirle al sitio que aplique la plantilla del hub real (el cuerpo nunca trae configuración, y solo si el sitio autorizó la flota). Cifrarla como el token de Cloudflare queda pendiente para cuando el hub esté en producción.
- El `.htaccess` nuevo del directorio de datos puede necesitar reiniciar OpenLiteSpeed; mientras, protege la guarda de los archivos.

**Criterios de aceptación** (probados en local):

- [x] Guion de ataque con curl (pruebas locales, fuera del repositorio): con 0.21.1, `?wc-ajax=x`, admin-ajax y `/wc/store/checkout` crean pedidos sin token y el login por admin-ajax abre sesión; con 0.21.2, las siete vías se rechazan y un pago con token válido (claves de prueba que siempre aprueban) crea el pedido.
- [x] OpenLiteSpeed: `fatals.json` respondía 200; tras actualizar, el siguiente request de admin borra los antiguos, reescribe el `.htaccess` y el directorio responde 403. Sin `.htaccess` (como en nginx), un archivo con guarda responde 200 con 0 bytes.
- [x] Importar un archivo con `ai_write`, otro `hub_url`, `fleet_remote` y el firewall encendido: nada de eso cambia y la respuesta lista `firewall` y `script_loading` como no encendidos.
- [x] Portada, tienda, producto, cuenta, búsqueda, filtros, página de gracias y admin responden igual; `/wp-json/wp/v2/users` 401 y `?author=1` 404 sin sesión.
- [x] 338 pruebas unitarias, PHPStan, PHPCS y el benchmark del loader (0,047 ms).
- [ ] En La Tienda del Pintor: instalar la 0.21.2, abrir el admin una vez (migra los archivos) y comprobar que el pago y el login siguen funcionando.
- [ ] Con Turnstile en el pago y PayPal Payments (u otra pasarela con botón propio en el pago clásico): un pedido de prueba completo.

## Versión 0.22.0 (conector de Claude)

Para que cada cliente que compre el plugin acelere su propio sitio con Claude, sin acceso al chat de desarrollo ni a nada más que los ajustes de Imagina Turbo (docs/02, sección 18):

- **Conector MCP propio** en `https://sitio/itb-mcp`, con su propio inicio de sesión OAuth 2.1 en el WordPress del cliente. Solo acepta a Claude, que se identifica con un documento de cliente alojado por Anthropic. No hay registro dinámico.
- **Consentimiento** con dos niveles: «Diagnosticar y ajustar» o «Solo diagnosticar». Cada acceso se puede cortar desde Avanzado.
- **Guía para Claude** con el método de trabajo (diagnóstico, prioridades, cambiar poco, medir, explicar, dar los pasos de lo que va fuera del plugin) y un punto de partida, «Acelerar mi sitio». Viaja con cada versión.
- **20 herramientas**: diagnóstico completo, métricas, costo por plugin, caché, auditorías y medición de páginas; ajustes seguros directos; lotes de riesgo moderado con prueba en las páginas clave y vuelta atrás automática.
- **Fuera del alcance de Claude**: Cloudflare, el firewall, el escudo, Turnstile, la carga condicional de plugins ni nada que no sea Imagina Turbo.

**Criterios de aceptación** (probados en local):

- [x] Cliente que imita a Claude Code paso a paso contra OpenLiteSpeed, con el documento real de `claude.ai`: 38 comprobaciones de descubrimiento, rechazo de clientes y direcciones ajenas, consentimiento, PKCE, código de un solo uso, MCP, herramientas, alcances, lotes, rotación y revocación, sin fallos (dos corridas).
- [x] Un lote que rompe el sitio (mu-plugin de prueba) se deshace solo y los ajustes vuelven a como estaban; uno correcto se aplica tras medir 8 páginas y se deshace con `revert_change`.
- [x] 348 pruebas unitarias, PHPStan, PHPCS y el benchmark del loader.
- [ ] Conectar desde claude.ai (web) y Claude Code contra un sitio real con HTTPS. Comprobar que Cloudflare (Bot Fight Mode, reglas de la zona) deja pasar `160.79.104.0/21` a `/itb-mcp` y `/itb-oauth/`.
- [ ] Una sesión real «Acelerar mi sitio» en La Tienda del Pintor, revisando qué propone y qué cambia.

## Versión 0.22.1 (seguridad del conector)

Dos auditorías independientes del conector (OAuth y herramientas), sin hallazgos críticos ni altos. Lo medio y bajo, corregido (docs/02, sección 18, «Endurecimiento»):

- Lista cerrada de ajustes con riesgo y límites. Fuera: scripts, base de datos, revisiones, feeds, comentarios, jQuery Migrate, modo de cabeceras y variantes del borde.
- Deshacer solo lo que cambió el lote, sin pisar lo que el dueño cambió después. Ajustes releídos antes de escribir.
- Lotes a prueba de caídas, con bloqueo atómico y plazo total; límites por sitio.
- OAuth: direcciones de vuelta solo de Claude o de loopback, sesión reciente, solo lectura por defecto, código reutilizado que revoca, accesos ligados a la contraseña y el rol del usuario, 90 días como máximo y HTTPS en todo.

**Criterios de aceptación** (probados en local):

- [x] 50 comprobaciones de punta a punta. Entre ellas: vuelta ajena rechazada, código reutilizado que revoca, scripts, revisiones y base de datos rechazados, lote interrumpido recuperado y cambio de rol que corta el acceso. Al terminar no queda bloqueo ni lote pendiente.
- [x] La prueba encontró un error y quedó corregido: un lote rechazado por el límite por hora dejaba tomado el bloqueo.
- [x] 352 pruebas unitarias, PHPStan, PHPCS y el benchmark del loader.

## Versión 0.23.0 (ajustes manuales y purga visible)

Lo que antes solo se podía aplicar tal como venía ahora se ajusta a mano, con valores validados (docs/02, sección 19; docs/03, sección 6):

- Firewall: acción por regla, regla de países, límite de peticiones ajustable por plan, excepciones de IP y de ruta, lista de escáneres editable. Protección para no bloquearse a uno mismo por país.
- Caché: rutas y cookies que nunca se cachean (servidor y edge) y TTL de los estáticos en Cloudflare.
- Editar reglas de carga condicional y de assets (vuelven a prueba).
- Dejar de gestionar una regla modificada a mano en Cloudflare, y volver a gestionarla.
- Purga visible: botón en todas las pantallas del admin y menú «Turbo» en la barra de WordPress («Purgar esta página», «Purgar toda la caché»).

**Criterios de aceptación**:

- [x] Sin ajustes, cada regla del firewall y de la caché sale con el mismo hash que antes (los sitios que ya las aplicaron no ven cambios). 363 pruebas unitarias (11 nuevas: validación de IPs, rutas, user agents y países, excepciones, acciones, países, límite por plan, bloqueo propio, TTL, importación y reglas gestionadas a mano), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada en Chromium: 25 comprobaciones (lo que envía cada pantalla, error de validación visible, «Dejar de gestionar», purga desde la cabecera, edición de reglas, sin desborde en móvil y sin errores de JavaScript).
- [ ] En un WordPress real: guardar el firewall con excepciones y aplicarlo en Cloudflare (que `dry_run` acepte las expresiones con `ip.src` y `ip.src.country`), excluir una ruta y ver `no-store` y que LiteSpeed no la guarda, editar una regla de plugins y una de assets, «Dejar de gestionar» con una regla cambiada en el panel, y purgar desde la barra de WordPress. No se pudo hacer en esta sesión: el entorno no permitió descargar WordPress.

## Versión 0.24.0 (Varnish y caché de nginx)

Imagina Turbo coordina también las cachés del servidor que van delante de WordPress (docs/02, módulo 2, «Cachés del servidor»):

- **Varnish**: a través de Proxy Cache Purge o Breeze (Cloudways) si están activos, o enviando `PURGE` a la dirección de Varnish (modo directo, con prueba).
- **nginx** (FastCGI o Redis): a través de Nginx Helper.
- Purga antes que Cloudflare y el recalentado, cabeceras para que no guarden lo que no debe guardarse, y su «purgar todo» se replica en el edge.
- Tarjeta «Caché del servidor» en la pantalla Caché: detección por cabeceras, modo de cada caché, prueba de la dirección y avisos (purga apagada en Nginx Helper, Nginx Helper conectado también a Cloudflare).

Verificado antes de implementar: el código de Proxy Cache Purge 5.2.0, Nginx Helper 3.0.0 y la purga de Varnish de Breeze, la documentación de nginx (`X-Accel-Expires`) y el `builtin.vcl` de Varnish.

**Criterios de aceptación**:

- [x] 369 pruebas unitarias (6 nuevas: direcciones, ajustes y resolución, Proxy Cache Purge y Breeze, modo directo con su petición exacta, Nginx Helper con la purga apagada y sin cargar, y escucha sin bucles), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada: 30 comprobaciones (5 nuevas de la tarjeta: avisos, detección, prueba y guardar el modo directo).
- [ ] En un servidor real con Varnish (Cloudways con Breeze, o Proxy Cache Purge) y en uno con caché de nginx y Nginx Helper: editar un producto, purgar desde la pantalla y desde la barra, y comprobar con `X-Varnish`/`X-Cache` que la copia se renueva antes que la de Cloudflare.

## Versión 0.25.0 (perfil de hosting compartido)

Para los sitios de clientes en hosting compartido con cPanel (docs/02, sección 20):

- Detección del hosting compartido (cPanel, DirectAdmin, CloudLinux, restricciones de PHP) con ajuste manual, en Diagnóstico → Hosting.
- Recalentado que no mira la carga de todo el servidor, va más despacio y se pausa ante un 508, 503 o 429 (en cualquier hosting).
- Alertas de cron: WP-Cron que depende de visitas con el HTML en Cloudflare, y tarea del sistema que no corre. Comando con PHP y pasos de cPanel en Ajustes rápidos.
- Prueba del sitio llamándose a sí mismo, con qué queda limitado y qué pedir al hosting.

**Criterios de aceptación**:

- [x] 373 pruebas unitarias (4 nuevas con 72 comprobaciones: detección por rutas, kernel y restricciones; perfil efectivo; comandos y alertas de cron; clasificación de respuestas; recalentado ante 508 y 503 con la cola real en memoria), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada: 8 comprobaciones de la tarjeta Hosting y las 30 anteriores sin cambios.
- [ ] En un cPanel compartido real: que la detección acierte, crear la tarea con el comando PHP y ver «corrió hace N min», y la prueba de loopback con y sin ModSecurity bloqueando.

## Versión 0.25.1 (alertas falsas de cron y loopback)

Dos alertas falsas en sitios sanos (vistas en OpenLiteSpeed + WooCommerce + LiteSpeed Cache + Cloudflare):

- `cron_stalled` (error) con el cron del sistema por WP-CLI (`wp cron event run --due-now`): solo se anotaba el cron en `wp-cron.php`. Ahora también al invocar `wp cron event run` y cuando la cola de Action Scheduler corre desde la consola. Textos de la alerta y de Ajustes rápidos → Cron del sistema con la variante WP-CLI (comando con `--quiet`).
- `loopback` por admin-ajax en todos los sitios: la acción `itb_loopback_test` no tenía manejador, admin-ajax respondía 400 «0» y Requests descarta un cuerpo «0». Ahora el plugin la atiende y responde 200 con una marca que la prueba comprueba; un 400 con «0» o vacío sigue contando como WordPress. El resultado ya guardado por 0.25.0 se corrige al leerlo, así que la alerta se va al actualizar sin esperar a la prueba diaria.

**Criterios de aceptación**:

- [x] 375 pruebas unitarias (2 nuevas y 2 ampliadas: latido del cron por WP-CLI y su límite de una escritura cada 5 minutos, otros comandos que no cuentan, la alerta que desaparece; marca de admin-ajax estable y ligada a las sales; prueba completa de loopback sana, como antes y con otra página contestando; informe guardado por 0.25.0 que deja de avisar salvo por otro fallo; `classify()` con 200 y marca, 200 sin marca, 400 vacío y 400 «0»), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada: 7 comprobaciones nuevas (textos del cron con WP-CLI, comando con `--quiet`, admin-ajax interceptado y su consejo) y las 38 anteriores sin cambios.
- [ ] En latienditadelamor.com.co (cron por WP-CLI y loopback sano): tras actualizar, «Probar ahora» en Diagnóstico → Hosting da las cuatro pruebas bien y desaparecen las alertas `cron_stalled` y `loopback`.


## Versión 0.25.2 (estado real de Cloudflare y alerta de OPcache)

- **Textos de «llega en la fase N»** que quedaban de la construcción por fases, aunque todo eso ya existe. Panel → Cloudflare muestra el estado real de la conexión por API (conectado con zona y plan, módulo apagado, token ilegible, sin conectar aunque las visitas pasen por Cloudflare, no detectado), con la misma consulta que la pantalla Cloudflare. También en Panel → Métricas, Caché, Avanzado, la importación de Perfmatters, la auditoría de cacheabilidad y los permisos del token.
- **Alerta falsa de OPcache «lleno»** tras un reinicio de PHP o de OPcache (por ejemplo «Purgar todo» de LiteSpeed Cache, que llama a `opcache_reset()`): la tasa de aciertos se cuenta desde el último arranque o reinicio (verificado en php-src 8.3: `hits` y `misses` vuelven a cero, `start_time` y `last_restart_time`), así que durante 6 horas no se juzga. Cada causa tiene su texto: memoria (también si OPcache se vació solo por falta de memoria, `oom_restarts`), cadenas internas, tabla de archivos (`num_cached_keys`/`max_cached_keys` o `hash_restarts`) y aciertos bajos con espacio (aviso informativo `opcache_hits`, sin «lleno»). Si el ajuste del servidor ya está en lo recomendado (512 MB, 64 MB, 100000), no se repite «sube a…»: se propone el siguiente paso.

**Criterios de aceptación**:

- [x] 376 pruebas unitarias (OPcache: reinicio reciente con aciertos bajos sin alerta, PHP recién arrancado, aciertos bajos pasadas 6 h, memoria llena, cadenas al 99 %, valores ya recomendados, vaciados por falta de memoria y tabla de archivos llena), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada: 6 comprobaciones nuevas de la tarjeta de Cloudflare del Panel y las 45 anteriores sin cambios.
- [ ] En latienditadelamor.com.co: tras «Purgar todo» de LiteSpeed Cache, sin alerta de OPcache; el Panel muestra Cloudflare «Conectado» con la zona.

## Versión 0.25.3 (permisos de edición del token de Cloudflare)

Al aplicar una regla del firewall Cloudflare respondía «0: request is not authorized» aunque la pantalla mostraba el permiso del firewall: solo se comprobaba la lectura.

- Los permisos de edición de reglas (caché, transform, WAF, rate limiting) se comprueban con una regla inerte y `?dry_run=true`, que no guarda nada. Al conectar y con «Comprobar permisos», sin volver a pegar el token.
- Aviso antes de aplicar, en Cloudflare → Conexión y en Firewall, con el permiso exacto: «El token no tiene «Zone → Zone WAF → Edit». Edítalo en Cloudflare → Mi perfil → API Tokens y agrega el permiso; el token no cambia.» El mismo texto si Cloudflare rechaza por permiso al aplicar.
- El enlace de creación del token sigue rellenando solo lo que Cloudflare permite (claves cortas documentadas); WAF, Cache Rules y Transform Rules se listan para agregarlos a mano.

**Criterios de aceptación**:

- [x] 379 pruebas unitarias (enlace solo con claves documentadas y lista de permisos a mano; errores de autorización frente a cupos y otros; mensaje accionable; sondeo que solo escribe con `dry_run=true`, con regla desactivada sobre un host `.invalid`, y que no decide ante errores ajenos al permiso), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada: 6 comprobaciones nuevas (aviso, fila «Firewall: editar», «Comprobar permisos», permisos a mano sin conectar) y las 51 anteriores.
- [ ] En latienditadelamor.com.co: con el token sin *Zone WAF → Edit*, la pantalla avisa; tras agregarlo en Cloudflare y pulsar «Comprobar permisos», el aviso desaparece y la regla del firewall se aplica.

## Versión 0.25.4 (Claude propone reglas de assets)

Un asistente identificaba assets que sobraban (caso real: la hoja de Bold `woocommerce_bold_gateway_form_css`, del pago, cargada en toda la tienda e importando Montserrat, ~1 s de LCP) y el dueño tenía que pegar los handles a mano. Se descartó aplicarlas con `apply_change_set`: su prueba no abre un navegador y no vería un pago roto.

- `inspect_assets` (lectura): los assets de una página con tamaño, si bloquean el render, quién los necesita y si están bloqueados para propuestas.
- `propose_asset_rule`: crea la regla en prueba, con el asset comprobado en la página; nunca el núcleo de WordPress, jQuery ni WooCommerce en el carrito o el pago; avisa si otro plugin se quitaría ahí. El dueño la previsualiza y la activa en Assets.
- `withdraw_asset_rule`: retira una propuesta propia en prueba.
- Playbook y página de consentimiento actualizados. La carga de scripts sigue siendo del dueño.
- El inventario de assets indica si cada uno bloquea el render.

**Criterios de aceptación**:

- [x] 385 pruebas unitarias (6 nuevas: bloqueos del núcleo y WooCommerce, hoja de Bold solo en el pago con aviso del carrito, WooCommerce en el carrito y el pago, handle que no está en la página o con otro tipo, dependencias, reglas sin lugar, resumen del inventario y «bloquea», herramientas y alcances: activar no existe), PHPStan nivel 8 y PHPCS.
- [ ] En un sitio con el conector: `inspect_assets` en la portada lista la hoja de Bold; `propose_asset_rule` con `mode: only` y el id del pago la crea en prueba con la nota de Claude; la previsualización muestra la portada sin ella y el pago con ella; el dueño la activa.

## Versión 0.25.5 (reconectar Claude con un plugin que oculta el login)

Al reconectar Claude en un sitio, la autorización terminaba en el wp-admin sin pedir acceso. Conectar exige haber iniciado sesión hace menos de 2 horas; con una sesión más vieja el conector mandaba al login con `reauth`, y WPS Hide Login lleva al escritorio a quien ya tiene sesión, sin respetar a dónde volver. La primera conexión funcionaba porque la sesión era reciente.

- Con una sesión vieja, el conector muestra su propia página: «Volver a iniciar sesión» cierra la sesión y abre el login con la vuelta a la autorización. Sin sesión, cualquier plugin de login muestra el formulario.

**Criterios de aceptación**:

- [x] 386 pruebas unitarias (la vuelta pasa por cerrar sesión, sin `reauth`, y termina en `/authorize` con los mismos parámetros), PHPStan nivel 8 y PHPCS.
- [ ] En latienditadelamor.com.co, con la sesión de WordPress abierta hace más de 2 horas: conectar desde Claude muestra «Vuelve a iniciar sesión»; tras entrar, la pantalla de acceso y la conexión.

## Versión 0.25.6 (aviso de «Purgar toda la caché» en la barra)

El aviso del navegador al pulsar «Purgar toda la caché» en la barra de WordPress se veía como «u00bfPurgar toda la cachu00e9?». `WP_Admin_Bar` imprime el `onclick` de cada nodo con `esc_js()` (verificado en `class-wp-admin-bar.php` y `formatting.php`), que quita las barras invertidas, y `wp_json_encode()` escribía los acentos como `\u00bf`.

- El texto se codifica sin escapes de Unicode ni de barras (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`), y una comilla de una traducción se cambia por la tipográfica (el atributo va entre comillas simples y `esc_js()` también rompería `\"`).

**Criterios de aceptación**:

- [x] 387 pruebas unitarias (reproduce el aviso roto con el mismo algoritmo de `esc_js()` y comprueba el texto bien, también con comillas y barras en una traducción) y en Chromium con el marcado de la barra: antes «u00bfPurgar…», ahora «¿Purgar toda la caché?…». PHPStan nivel 8 y PHPCS.

## Versión 0.26.0 (recursos del sitio y firewall 8G)

En mujeron.pe el CSS combinado de LiteSpeed Cache no cargaba cuando su nombre contenía «70be»: el firewall 8G lo bloqueaba con 403 (docs/02, sección 21). Nada lo detectaba.

- Diagnóstico → Recursos del sitio: la portada, un producto y una categoría en escritorio y móvil, y cada CSS, JS e imagen propios con su código (403 bloqueado, 404 no existe, error).
- Prueba del firewall en las carpetas de caché de LiteSpeed Cache, Autoptimize y WP Rocket, detección del 8G en el .htaccess y la línea de excepción para copiar.
- A diario, 15 minutos después de cada purga completa y con un botón. Alertas en el Panel y en `diagnose_site`.

**Criterios de aceptación**:

- [x] 392 pruebas unitarias (5 nuevas: extracción de recursos del HTML, clasificación, prueba del firewall y nombres con las firmas, 8G y su excepción (comprobada contra la lógica del servidor con rutas de LiteSpeed, Autoptimize y WP Rocket), alertas, y la revisión completa simulando mujeron.pe), PHPStan nivel 8 y PHPCS.
- [x] Interfaz con la REST simulada: 9 comprobaciones de la tarjeta nueva y las anteriores sin cambios.
- [ ] En mujeron.pe con la excepción quitada: la revisión marca el CSS bloqueado y la prueba del firewall; con la excepción, todo en verde.

## Versión 0.27.0 (Super Page Cache, Plesk y restos de plugins desinstalados)

En imaginalaweb.com (Plesk + nginx + PHP-FPM 8.4, Cloudflare, Super Page Cache 5.3.11 + Pro) varias detecciones fallaban: el plugin de caché no se reconocía, OPcache salía inactivo, se recomendaba Redis sin servidor, la prueba de loopback fallaba sin causa y la auditoría de base de datos no veía 935 KB de autoload que habían dejado plugins y temas desinstalados (docs/02, secciones 2, 10, 20 y 22).

- Super Page Cache: detección, adaptador de purga con su API (tags traducidos a URLs), sin cabeceras propias del borde, purga completa al cambiar ajustes que tocan el HTML y comparación de la portada en caché con la recién generada (alerta `stale_html`).
- OPcache activo aunque `opcache_get_status` esté deshabilitada.
- Redis: se prueba si hay servidor antes de recomendarlo; prioridad baja sin WooCommerce y con caché de página.
- Loopback: URL pedida y redirección, una redirección a la misma ruta se sigue, Cloudflare Access con el consejo de Zero Trust, consejos por causa y sin aviso de WP-Cron si la tarea del sistema corre.
- Base de datos: opciones de plugins y temas desinstalados (tabla de prefijos en la matriz 1.2.0) agrupadas por origen, quitar del autoload o borrar con respaldo; opciones grandes sin dueño con vista previa; restos de infecciones (`client_data_run`) con alerta de seguridad; alerta de autoload por encima de ~800 KB con lo recuperable.

**Criterios de aceptación**:

- [x] 408 pruebas unitarias (16 nuevas: detección y adaptador de Super Page Cache, purga al cambiar ajustes, cargadores ausentes en la caché, OPcache, Redis, loopback con Access, www, tiempo agotado y cron del sistema, dueños de opciones con familias y prefijos compartidos, grupos, payload de spam, vista previa y alertas), PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto.
- [x] Interfaz con la REST simulada: 16 comprobaciones de la pantalla Base de datos (aviso de infección, grupos, «Borrar» solo en grupos confirmados, grupos enviados, opción grande sin dueño) y las anteriores sin cambios.
- [ ] En imaginalaweb.com: `diagnose_site` muestra Super Page Cache y OPcache activo, sin las alertas de OPcache ni de plugin de caché; el consejo de Redis dice que no hay servidor; el loopback explica Cloudflare Access.
- [ ] Purgar desde Imagina Turbo y comprobar en la portada `cf-cache-status` MISS y después HIT, con `itb-rum-loader` en el HTML.
- [ ] En un sitio con restos (una copia de imaginalaweb.com antes de la limpieza): los grupos de Jupiter, GOTMLS, Asset CleanUp y demás salen con su peso; quitar del autoload y restaurar devuelven el estado exacto.

## Versión 0.28.0 (novedades de WordPress 7.2, PHP, WP Rocket y el RUM por navegador)

Revisión de lo nuevo en la plataforma (WordPress 7.2, WooCommerce, PHP, Chrome) y de las últimas versiones de WP Rocket (3.24.4) y Perfmatters (2.7.2), que se usa solo como fuente de ideas: en los sitios conviven LiteSpeed Cache o WP Rocket con Imagina Turbo (docs/02, secciones 2, 7, 8, 9, 11, 21 y 23).

- **Contenido aleatorio de WordPress 7.2** (ajuste rápido seguro, activo por defecto): `/random/` y `?random` dejan de redirigir a una entrada al azar (una consulta sin caché por visita). Las reglas de reescritura se regeneran al cambiar el ajuste o el módulo, al actualizar y al desactivar el plugin. La migración de Perfmatters lo importa.
- **WP Rocket**: con su optimización de la imagen LCP activa, la precarga propia se aparta (la imagen sigue con prioridad alta); con su «Preload fonts», solo quedan las fuentes elegidas a mano. Diagnóstico recomienda apagar su «Enable link preloading» con la navegación instantánea y avisa si su «Lazy render» convive con los elementos diferidos.
- **Atribución de pedidos de WooCommerce**: `wc-order-attribution` y `sourcebuster-js` nunca se retrasan, y se agregan a las exclusiones de retraso de LiteSpeed Cache y WP Rocket. Retrasados, una compra sin interacción previa perdía su origen.
- **RUM**: LCP e INP por motor del navegador (Chromium, Safari/WebKit, Firefox) y, con un INP lento, el script que lo causó según los Long Animation Frames (plugin, tema, núcleo o dominio externo). `itb-rum.js` queda en 3,0 KB.
- **Recalentado de la copia móvil** cuando la caché guarda aparte la versión móvil (LiteSpeed «Cache Mobile», WP Rocket «Caché separada para móviles»), con las mismas peticiones por lote.
- **Versión de PHP** en Ajustes de la plataforma, con su fin de soporte (8.2 termina el 31-12-2026) y el consejo de pasar a 8.4.
- **Beacon de Cloudflare Web Analytics**: Recursos del sitio lo detecta y explica cómo quitarlo.

**Criterios de aceptación**:

- [x] 417 pruebas unitarias (9 nuevas: beacon de Cloudflare, versión de PHP, atribución de pedidos sin retraso, motor del navegador y causa del INP, avisos y ajustes de WP Rocket, contenido aleatorio y sus reglas, recalentado móvil), PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto. `itb-rum.js` probado en Node con entradas simuladas de Long Animation Frames (plugin, tema, dominio externo, sin origen, INP rápido, frame que no se solapa).
- [x] Interfaz con la REST simulada en Chromium: 11 comprobaciones (tarjetas por navegador y de causas del INP, los cuatro avisos de WP Rocket en Navegación, aviso del beacon y versión de PHP en Diagnóstico, sin errores de JavaScript).
- [ ] En un sitio con WordPress 7.2: `/random/` responde 404 (o la página normal) y vuelve a redirigir al apagar el ajuste o desactivar el plugin.
- [ ] En un sitio con WP Rocket: el HTML lleva una sola precarga de la imagen LCP (la de WP Rocket) y Diagnóstico muestra el consejo de la precarga de enlaces.
- [ ] En una tienda con LiteSpeed Cache «Cache Mobile»: tras una purga, la portada en un teléfono sale `x-litespeed-cache: hit` sin visita previa.
- [ ] Tras una semana de visitas, Navegación muestra el reparto por navegador y las causas del INP lento.

## Versión 0.29.0 (prioridades, etiquetas de precarga, Zstandard y modo solo protección)

Segunda parte de la revisión de novedades (Chrome, WooCommerce 11.4, Super Page Cache 5.4.0, Cloudflare). docs/01 (modo seguro y kill switch), docs/02 (secciones 2, 5, 7, 8 y 24) y docs/03 (4.6 y 4.7).

- **Scripts diferidos con prioridad baja**: `fetchpriority="low"` en lo que se difiere, para no competir con la imagen LCP.
- **Navegación**: cada nivel de anticipación explica cuándo precarga Chrome (la alta pasa a llamarse «Al rozar el enlace»). Las reglas propias llevan etiqueta de conjunto (`itb-predicted`, `itb`), que Chrome 136+ manda en `Sec-Speculation-Tags`; la predictiva va en su propio script y solo cuando el core imprime las suyas.
- **Super Page Cache Pro**: purga por las etiquetas de cada entrada (`spc_purge_post_tags`) además de por URL.
- **WooCommerce**: Ajustes de la plataforma muestra la caché de instancias de productos y «destruir sesiones vacías», con su consejo.
- **Cloudflare**: regla de compresión Zstandard en Pro, Business y Enterprise (permiso opcional *Response Compression*; sin él, el resto del plan se aplica igual) y botón del modo desarrollo en la tarjeta «Zona».
- **Feeds desactivados**: responden 410 en lugar de redirigir a la portada.
- **Modo solo protección** (Avanzado, archivo `optimizations-off` o `ITB_DISABLE_OPTIMIZATIONS`): apaga las optimizaciones y deja escudo, firewall, Turnstile y la coordinación de caché; purga la caché al cambiarlo.

**Criterios de aceptación**:

- [x] 428 pruebas unitarias (11 nuevas: prioridad de los diferidos, etiquetas y regla predictiva solo con las reglas del core, tags de Super Page Cache, funciones de WooCommerce, regla Zstandard fuera de Free y motivo del permiso, feeds 410, estado del modo desarrollo, archivo y constante del modo solo protección, módulos que arrancan en ese modo), PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,033 ms).
- [x] Interfaz con la REST simulada en Chromium: 14 comprobaciones (textos de anticipación y cambio a «Al rozar el enlace», tarjeta «Solo protección» con confirmación, envío y estado, modo desarrollo con sus minutos, apagado y envío, sin errores de JavaScript).
- [ ] En un sitio con Chrome 136+: DevTools → Application → Speculative loads muestra la regla con la etiqueta `itb-predicted`, y el registro del servidor recibe `Sec-Speculation-Tags`.
- [ ] En una zona Pro con el permiso: aplicar el plan crea la regla de compresión y `curl -H 'Accept-Encoding: zstd' -I` devuelve `content-encoding: zstd`; sin el permiso, el plan explica cuál falta.
- [ ] Activar el modo desarrollo desde la tarjeta y comprobar `cf-cache-status: DYNAMIC`; apagarlo y ver de nuevo HIT.
- [ ] Con «Solo protección»: tras la purga, la portada sale sin `itb-rum-loader`, sin reglas de speculation propias y sin scripts retrasados; el escudo sigue bloqueando `/?author=1`. Al apagarlo, todo vuelve.
- [ ] En imaginalaweb.com (Super Page Cache Pro): editar una entrada purga sus etiquetas en Cloudflare (registro de Super Page Cache).

## Versión 0.30.0 (auditoría de seguridad: fuerza bruta, bots y ataques de denegación)

Revisión completa de seguridad en cinco frentes (escudo y loader, firewall en Cloudflare y en el servidor, Turnstile, conector de Claude y rutas del admin y la flota) más las dependencias del admin. Ninguna corrección cambia lo que ve un visitante normal. docs/01 (escrituras en el frontend y modo seguro), docs/02 (secciones 5, 6, 17 y 18), docs/03 (sección 6) y docs/04.

- **Límite de intentos de inicio de sesión** (Escudo, activo por defecto): N fallos en 15 minutos o 5×N en un día por IP (IPv6 por /64) cierran el login, la recuperación de contraseña y las contraseñas de aplicación de esa IP; ni se comprueba la contraseña. Sin escrituras en la base de datos, nunca por usuario, en pausa si otro plugin ya lo hace. Los errores de login dejan de decir si el usuario existe.
- **XML-RPC abierto sin pingbacks**; enumeración de usuarios cerrada también con la sesión validada (`?author=` por POST, `/wp/v2/users` por `_embed`, `rest_route` o `/index.php/wp-json`, sitemap de autores); la guardia temprana sigue en modo seguro.
- **Firewall en Cloudflare**: exención de webhooks sin atajos (`?wc-api=` solo en la portada; rutas sin `..` ni `%`), host con y sin `www.`, más variantes de inyección SQL, PHP en uploads con cualquier extensión ejecutable, países sin bloquear el cron ni al propio servidor, límite de peticiones con las variantes de las rutas y `rest_route`. URL del token sin «todas las zonas».
- **`.htaccess`**: ruta real de la instalación en las excepciones, las mismas variantes de SQL y de PHP en uploads; aviso y botón «Actualizar las reglas» cuando las escritas son de una versión anterior.
- **Origen**: una `CF-Ray` inventada ya no hace pasar una petición directa por Cloudflare.
- **Turnstile**: antes de comprobar la contraseña, tokens reutilizados solo desde la misma IP, `hostname` del token comparado con el del sitio, el admin que envía «restablecer contraseña» no lo necesita.
- **Carga condicional**: nunca con parámetros que WooCommerce atiende en cualquier ruta (`wc-api`, `add-to-cart`, `pay_for_order`…); una regla con un fatal pendiente deja de aplicarse en el acto; `rest_route` (también por POST) manda sobre `?wc-ajax=`; más plugins de seguridad que nunca se ocultan.
- **Modo seguro**: el agotamiento de memoria o tiempo no cuenta y el patrón del símbolo que falta va anclado (un query con ese texto ya no lo dispara).
- **RUM y fragmentos**: límite por IP (IPv6 por /64) antes del global, así un solo cliente no se come el cupo de todos; copias de fragmentos AJAX comprimidas y de como mucho 256 KB; un 404 ya no crea una copia de la cabecera por URL inventada.
- **Conector de Claude**: límites anónimos sin escribir en la base de datos, el login oculto ya no se revela en `/authorize`, aviso contra el phishing de consentimiento y límites en las lecturas caras.
- **Peticiones del servidor**: la dirección de Varnish solo puede ser de este servidor o de la red privada, y las comprobaciones que siguen enlaces del HTML o de los sitemaps (assets, recalentado, auditoría de caché, prueba del firewall, detección de Varnish) usan `reject_unsafe_urls`: nunca piden una dirección interna ni un puerto raro, tampoco tras una redirección. Los sitemaps hijos de otro dominio no se piden.
- **Flota**: `/fleet/remote` responde 404 sin registro en el hub y cuenta los fallos sin transients; una plantilla aplicada desde el hub solo puede endurecer la protección (nunca apaga escudo, firewall, Turnstile ni sus interruptores, no sube límites, no toca la base de datos, muestreos con tope).
- **Dependencias del admin**: Vite 7.3.8 (`npm audit` sin avisos).

**Criterios de aceptación**:

- [x] 448 pruebas unitarias (20 nuevas: contadores por ventanas con su caducidad y el tope de claves, límite de intentos con sus dos ventanas, un solo aviso en el registro, errores genéricos, recuperar contraseña y sesión de admin, peticiones que cargan el límite, pingbacks, otros limitadores, Turnstile con el `hostname`, la IP y antes del hash, variantes del `.htaccess` y del edge, `CF-Ray` inventada, rutas de la REST por POST y con `index.php`, parámetros con efectos, IP de Varnish, plantillas del hub que solo endurecen, login oculto en el conector), PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,031 ms).
- [x] Interfaz con la REST simulada en Chromium: 9 comprobaciones (límite de intentos y su campo en Ajustes rápidos, envío de `login` y `login_attempts`, aviso con otro limitador activo, aviso de reglas del `.htaccess` antiguas, «Actualizar las reglas» y su envío, sin errores de JavaScript).
- [ ] En un sitio real: 11 intentos fallidos en wp-login.php desde una IP → el 11.º dice que hay que esperar y el registro muestra `login_locked`; desde otra IP se entra normal. Con Wordfence activo, Ajustes rápidos dice «Ya lo hace Wordfence».
- [ ] `curl -X POST -d 'author=1' https://sitio/` y `curl 'https://sitio/?rest_route=/wp/v2/users'` sin sesión → 404 / 401; con sesión de administrador, normales.
- [ ] Cloudflare → Plan muestra las reglas del firewall como cambio pendiente; aplicarlas y comprobar que `https://www.sitio/?x=union%20all%20select` responde 403 (desafío o bloqueo) y que un webhook de la pasarela sigue entrando.
- [ ] En un sitio Apache con las reglas del `.htaccess`: aparece el aviso de reglas antiguas, «Actualizar las reglas» las reescribe y la autoprueba pasa.
- [ ] Turnstile en el login: entrar normal; un token copiado a otra máquina se rechaza.
- [ ] Hub: una plantilla que apaga `shield_login` aplicada desde el hub queda en `skipped`; aplicada desde el admin, sí se aplica.

## Versión 0.31.0 (cookies de variación solo en el edge; tiendas por sucursal en la matriz)

Pedido desde Total Tools (Total Sucursales + Multi Locations, OpenLiteSpeed con LiteSpeed Cache, coordinador en sync). docs/02 (coordinador de caché, variantes por cookie), docs/03 (regla del HTML) y `data/compat-matrix-README.md`.

- **Dos veredictos en el coordinador.** Una cookie de variación de la matriz (moneda, tienda, idioma, consentimiento) ya solo impide guardar la página en el edge, o va en su llave con las variantes. La copia que guarda el plugin de caché del servidor sigue recibiendo tags (también `l-ID`), refresco de nonces y la revisión final. Antes la perdía en cualquier modo: hoy pasa en los sitios con Cookie Notice, WooCommerce Multilingual, Aelia, GDPR o UK Cookie Consent, para cada visitante con esas cookies. Las purgas por producto no le llegaban y sus nonces caducaban en copias de varios días. El carrito sigue mandando (`no-cache`). Un `nombre*` de la matriz ahora sí se compara por prefijo.
- **Matriz 1.2.1** (413 entradas, 296 plugins), con la fuente nueva `imagina`:
  - **Total Sucursales:** `wcmlim_selected_location_termid` y `ts_estado`.
  - **MULTILOCA – Multi Locations Inventory Management:** `wcmlim_selected_location` y `wcmlim_selected_location_termid`, que el plugin pone siempre juntas.
  - Si un día se activa el HTML en Cloudflare, nadie recibe la página de otra tienda.
- **Pantalla Caché**: el texto de las variantes dice que esas cookies solo afectan al edge.

**Criterios de aceptación**:

- [x] 458 pruebas unitarias (10 nuevas):
  - con la cookie de tienda en modo sync, el plugin de caché recibe los tags y arranca el refresco de nonces, también registrando el módulo completo;
  - modo cabeceras sin variantes: `no-store` solo para el edge;
  - con variantes, la cookie de nombre exacto va en la llave;
  - carrito con y sin cookie de tienda: `no-cache`;
  - sin cookies y con sesión iniciada, todo igual que antes;
  - prefijos con `*` y el resolutor con los dos plugins.
- [x] La prueba del módulo completo falla si las cookies de variación vuelven a mezclarse con las del servidor.
- [x] PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,042 ms).
- [x] En totaltoolsoficial.com.ve, tras actualizar: Caché muestra las cookies de tienda en «Variantes por cookie en el edge» (comprobado con la 0.33.0 en el estado de la caché: `wcmlim_selected_location`, `wcmlim_selected_location_termid`, `ts_estado`).
- [x] Como un visitante que vuelve (todas sus cookies de tienda: `wcmlim_selected_location`, `wcmlim_selected_location_termid`, `wcmlim_nearby_location`, `ts_tienda`, `ts_tienda_src`), pedir una página recién purgada: la respuesta no trae `Set-Cookie` de tienda, `x-litespeed-tag` lleva `itb-all` y los `itb-l-…`, y el HTML trae el refresco de nonces (`<script id="itb-nonce">`). Comprobado ya en 0.29.0 (sin cookies de variación en la matriz). Con 0.31.0 debe seguir igual, y sin el arreglo se perdía. Comprobado con la 0.33.0 (17-12-2026) en un producto: sin `Set-Cookie` de tienda, `itb-all`, `itb-p-13307` y los `itb-l-…`, refresco de nonces, y `hit` la segunda y la tercera vez.
- [ ] Agotar o cambiar el precio de un producto de prueba que salga en una categoría, y pedir esa categoría con la cookie de una tienda: sale regenerada (`x-litespeed-cache: miss` la primera vez) y con el producto actualizado.

**Limitación conocida (resuelta en la 0.32.0 con la segunda salida).** En Total Tools, la primera visita recibe la tienda automática en el mismo HTML. Se ve en el `Set-Cookie` de `ts_tienda` y de las `wcmlim_*`, y lo mismo le pasa al recalentado, que no manda cookies. LiteSpeed Cache guarda esa respuesta como la copia de esa tienda. Imagina Turbo la trata como no cacheable (`set_cookie`), así que esa copia sale sin tags ni refresco de nonces. Hay tres salidas:
- que Total Sucursales asigne la tienda por AJAX;
- que el coordinador le diga a LiteSpeed que no guarde esa respuesta;
- que la trate como cacheable solo en el servidor (LiteSpeed la separa por la cookie nueva).

La tercera toca la regla de no cachear respuestas con `Set-Cookie`.

## Versión 0.32.0 (el plugin de caché no guarda la respuesta que crea una cookie de variación)

Edison eligió la segunda salida de la limitación conocida de la 0.31.0. docs/02 (coordinador de caché), docs/03 (regla del HTML) y `data/compat-matrix-README.md`.

- **Qué cambia.** Si la respuesta crea, cambia o borra una cookie de variación de la matriz, el plugin de caché del servidor recibe `no-cache`:
  - LiteSpeed Cache: `litespeed_control_set_nocache` con el motivo `vary_cookie_set: <cookie>`;
  - WP Rocket: `DONOTCACHEPAGE`;
  - Varnish y nginx: `Surrogate-Control`/`X-Accel-Expires`.

  Se mira en `template_redirect` y otra vez en `shutdown`, por si la cookie aparece durante el render. Cuenta cualquier cookie de variación, también las de nombre exacto con las variantes activas. Antes LiteSpeed guardaba esa respuesta como la copia del valor nuevo, sin tags ni refresco de nonces.
- **Qué no cambia.**
  - Reenviar el valor que el visitante ya tiene (un plugin que renueva la caducidad) no cuenta: esa copia se guarda como antes.
  - Las demás cookies (`ts_tienda`, `ts_tienda_src`) siguen como antes.
  - El edge no cambia: una respuesta con `Set-Cookie` ya salía `no-store`.
- **Costo.** En Total Tools la primera visita ya salía siempre `miss`. Ahora no deja copia, y la copia buena la crea la siguiente visita que trae la cookie. El recalentado, que pedía sin cookies, dejaba de llenar la caché en los sitios cuyo plugin crea la cookie en la primera visita (como Total Tools). Resuelto en la 0.33.0.
- **Matriz 1.2.2**: la nota de Total Sucursales cuenta este comportamiento.

**Criterios de aceptación**:

- [x] 467 pruebas unitarias (9 nuevas):
  - la primera visita que crea la cookie de tienda: `no-cache` una sola vez, sin tags ni refresco de nonces;
  - cambiar de tienda: `no-cache`;
  - una cookie de tienda creada durante el render, después de otro `Set-Cookie`: `no-cache` en `shutdown`;
  - reenviar el mismo valor y crear otras cookies: nada cambia;
  - un `Set-Cookie` tardío en una página cacheable sigue con su motivo (`set_cookie`);
  - con las cabeceras ya enviadas no se corrige nada;
  - el módulo completo vigila todas las cookies de variación, también con variantes;
  - la detección: valor codificado, `+`, borrar con `Max-Age` o `Expires`, `Max-Age` manda, vale la última, puntos en el nombre, nombres numéricos.
- [x] Sin el arreglo fallan las pruebas de crear, cambiar y crear durante el render.
- [x] PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,041 ms).
- [x] En totaltoolsoficial.com.ve, tras actualizar, con una URL nueva (`?itbprobe=…`), comprobado con la 0.33.0 (17-12-2026):
  1. Sin cookies: la respuesta trae los `Set-Cookie` de las `wcmlim_*` y `x-litespeed-cache-control: no-cache`. Ya no aplica a las páginas públicas: la versión de Total Sucursales en uso asigna la tienda desde el navegador, y la portada, los productos y las páginas de tienda sin cookies salen sin `Set-Cookie` de tienda y se guardan (`miss` con tags y refresco de nonces). Solo el carrito la crea en el HTML, y sale `no-cache`.
  2. Con las cookies que asignó: `miss`, `x-litespeed-tag` con `itb-all` y los `itb-l-…`, y `<script id="itb-nonce">` en el HTML.
  3. La tercera vez: `hit`.
- [ ] Sigue pendiente el criterio de agotar o cambiar el precio de la 0.31.0.

## Versión 0.33.0 (el recalentado repite con las cookies de variación que recibe)

Edison lo aprobó para cerrar el costo de la 0.32.0. docs/02 (coordinador de caché, recalentado) y `data/compat-matrix-README.md`.

- **Qué cambia.** El recalentado empieza sin cookies. Si una respuesta 200 crea, cambia o borra una cookie de variación de la matriz, la URL se vuelve a pedir una vez con las cookies que la página creó, como haría un navegador. Esa primera respuesta no la guarda el plugin de caché (0.32.0); la segunda sí, como la copia de ese valor, con tags y refresco de nonces.
- **Qué cookies se envían.** Todas las que creó la página, menos las de sesión y carrito (`bypass_cookies` y `cart_cookies` de la matriz, como `wp_woocommerce_session_`). Si faltara `ts_tienda`, Total Sucursales la volvería a crear y la copia saldría sin tags. Los valores van tal como los mandó el servidor.
- **Hasta cuándo.** Durante el lote y por agente (escritorio y móvil): las demás URLs del lote ya salen con la tienda y no se repiten. Al terminar el lote se olvidan.
- **Qué no cambia.** Sin cookies de variación en la matriz no se leen ni las cabeceras. No se repite tras un error, una redirección, un 508/503/429 ni una página lenta, y nunca más de una vez por URL y agente.
- **Costo.** Una petición más por lote y agente en los sitios con tienda automática. La pantalla Caché cuenta las repeticiones («repetidas con cookies de variación»).
- **Matriz 1.2.3**: la nota de Total Sucursales lo cuenta.

**Criterios de aceptación**:

- [x] 471 pruebas unitarias (4 nuevas):
  - con tres URLs, la primera se pide dos veces (sin cookies y con las de la tienda) y las otras dos una vez, con las cookies de la tienda y sin la de sesión;
  - sin cookies de variación no se envía ninguna;
  - una sola repetición por URL, y ninguna tras un error;
  - las cookies que se repiten: crear, cambiar, borrar, reenviar el mismo valor, sesión y carrito fuera.
- [x] Sin el arreglo fallan las pruebas de repetir con la cookie de tienda y de repetir una sola vez.
- [x] PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,050 ms).
- [x] En totaltoolsoficial.com.ve, tras actualizar y purgar todo: Caché muestra «repetidas con cookies de variación» en el recalentado. No aplica con la versión de Total Sucursales en uso: ninguna página pública crea la cookie de tienda, así que el contador queda en 0, que es lo correcto (17-12-2026).
- [x] Después del recalentado, pedir una página recalentada con las cookies de la tienda automática: `x-litespeed-cache: hit`, `x-litespeed-tag` con `itb-all` y los `itb-l-…`, y `<script id="itb-nonce">` en el HTML. Con la tienda asignada desde el navegador, el recalentado llena la copia sin tienda; la de cada tienda la crea su primera visita, con tags y refresco de nonces (comprobado en un producto: `miss` y después `hit`).
- [ ] Sigue pendiente el criterio de agotar o cambiar el precio de la 0.31.0.

## Versión 0.35.0 (los scripts de Total Sucursales no se retrasan)

Edison lo aprobó tras el aviso de un error en Total Tools: el carrito fallaba si se pulsaba antes de que terminara `ts_init_store`. Comprobado en el sitio: `POST /?wc-ajax=add_to_cart` sin cookies responde `{"error":true}`, y LiteSpeed Cache combinaba el JS de Total Sucursales en un paquete de 4 MB retrasado hasta la primera interacción, mientras el `add-to-cart.js` de WooCommerce no se retrasa. docs/02 (Delay JS) y `data/compat-matrix-README.md`.

- **Qué cambia.**
  - **Matriz 1.2.5.** Campo nuevo `delay_js.essential`: las exclusiones de esa integración se aplican también con «Solo esenciales». Total Sucursales lo lleva con `/total-sucursales/`: su script y su configuración (`ts_params`) se cargan con la página, sin combinar ni retrasar, junto con lo que necesitan (jQuery). La tienda automática se pide al cargar y no al primer toque, y la recarga que hace al asignarla llega antes de que el visitante use la página.
  - **Purga al llegar una matriz que cambia esas exclusiones.** Las páginas guardadas antes de actualizar seguirían retrasando el script hasta que caducaran (siete días en Total Tools). Si la versión de la matriz cambió y la lista de exclusiones también, la compilación programa la purga completa de `HtmlSettingsWatch` (un minuto después; el registro dice «la versión nueva de Imagina Turbo cambia qué scripts no se retrasan»).
- **Qué no cambia.** Imagina Turbo solo añade exclusiones: nunca retrasa más. Sitios sin Total Sucursales no cambian (sin purga: su lista es la misma). El arreglo de fondo es de Total Sucursales (asignar la tienda en el servidor cuando llega un «Añadir al carrito» sin ella); esto acorta la ventana en la que falla.
- **Visible en el sitio.** Con la detección por GPS de Total Sucursales (`detect_state = gps_default`, la de Total Tools), el navegador pide la ubicación al cargar la página recargada, no después del primer toque.

**Criterios de aceptación**:

- [x] 482 pruebas unitarias (3 nuevas):
  - con Total Sucursales activo, `/total\-sucursales/` está en las dos listas (compatibilidad y esenciales); sin él, no; LSCache la recibe como `/total-sucursales/`;
  - su script y jQuery quedan marcados para no retrasarse; Multi Locations sigue como esté;
  - `matrixHtmlChanges`: sin config anterior, con la misma matriz o con la misma lista en otro orden, nada; con otra matriz y otra lista, `matrix:delay_js`;
  - compilar con una config de otra matriz y otra lista programa una purga; con la misma lista, no.
- [x] Sin el arreglo fallan la prueba de Total Sucursales y la de la purga.
- [x] PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,048 ms; el loader no cambia).
- [ ] En totaltoolsoficial.com.ve, tras actualizar: el registro muestra la purga de la versión nueva, y en una categoría sin caché el script de Total Sucursales sale como archivo propio, sin `type="litespeed/javascript"`, y `ts_init_store` se pide al cargar sin tocar la página.
- [ ] Visitante nuevo en el móvil: el primer toque en «Añadir al carrito» añade el producto.

## Versión 0.34.0 (la config compilada se pone al día sola después de una actualización)

Edison lo aprobó tras revisar Total Tools con la 0.33.0: el sitio venía de la 0.29.0 y la config compilada seguía con esa versión, sin la protección del login de la 0.30.0, porque solo se recompilaba al abrir wp-admin. docs/01 (configuración compilada) y `data/compat-matrix-README.md`.

- **Qué cambia.**
  - **Cron.** Si la config compilada es de otra versión del plugin, o falta, el siguiente `wp-cron.php` (por visita o con `php wp-cron.php`) o `wp cron event run` hace el mismo mantenimiento que el admin: esquema de la base, capacidad, archivos de datos, loader MU, config compilada y tareas programadas. Cubre las actualizaciones automáticas, las de Imagina Updater y las de WP-CLI, que no pasan por el admin. Los demás comandos de WP-CLI no lo hacen: pueden ir como root y dejarían archivos que el servidor web no puede reescribir.
  - **A mitad de una actualización no se compila.** El request que actualiza tiene el código anterior en memoria y los archivos nuevos en el disco. Si la cabecera `Version:` de `imagina-turbo.php` no es la versión cargada, la compilación se aplaza al siguiente request. Antes, `upgrader_process_complete` compilaba ahí y dejaba la config con la versión anterior.
  - **Sin servidor web** (cron del sistema con `php wp-cron.php`, WP-CLI) la familia del servidor se toma de la compilación anterior. Antes quedaba `unknown` y, con WP Rocket en Apache, el HTML dejaba de ir al edge. Ya pasaba al compilar desde WP-CLI por otros motivos (activar un plugin).
- **Qué no cambia.** Con la config al día, el cron solo la lee (un `include` que sirve OPcache). En modo seguro o con plugins ocultos (carga condicional o experimento) espera, como la compilación. El frontend no compila nunca.
- **Matriz 1.2.4**: la nota de Total Sucursales cuenta que la versión en uso asigna la tienda desde el navegador.
- **Comprobado en Total Tools con la 0.33.0** (17-12-2026): las páginas públicas sin cookies ya no crean la cookie de tienda; con las cookies de la tienda, un producto sale `miss` con `itb-all`, `itb-p-…` y los `itb-l-…` y el refresco de nonces (que incluye `ts_front_nonce` y `wcmlim_locations_nonce`), y después `hit`.

**Criterios de aceptación**:

- [x] 479 pruebas unitarias (8 nuevas):
  - la config de otra versión, o sin config, se pone al día desde el cron (compilación al final del request y tareas programadas);
  - con la config al día, el cron no hace nada; en modo seguro, con plugins ocultos o con un experimento, espera;
  - a mitad de una actualización (archivo principal ausente o con otra versión) no se compila; con la versión del disco, sí;
  - sin `SERVER_SOFTWARE` se conserva el servidor de la compilación anterior; con servidor web, no se lee; uno desconocido sigue siendo `unknown`;
  - compilar sin `SERVER_SOFTWARE` después de compilar con Apache deja `apache`;
  - `outdated`: sin config, otra versión y la misma.
- [x] Sin el arreglo fallan las pruebas del cron (dos), la de la actualización a medias y la del servidor sin `SERVER_SOFTWARE`.
- [x] PHPStan nivel 8 y PHPCS. Benchmark del loader dentro del presupuesto (0,062 ms; el loader no cambia).
- [ ] En totaltoolsoficial.com.ve, actualizar a la 0.34.0 y, sin abrir wp-admin, esperar al siguiente cron: el estado (`config.version`) dice 0.34.0.
- [ ] En un sitio con el cron del sistema por `php wp-cron.php`, tras una actualización: la config se pone al día y el servidor sigue siendo el de antes (Caché → adaptador).
