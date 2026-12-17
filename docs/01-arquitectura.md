# 01 — Arquitectura

## Estructura de carpetas

```
imagina-turbo/
├── imagina-turbo.php            # Bootstrap: constantes, autoload, registro del plugin
├── uninstall.php                # Limpieza: tablas, opciones, MU loader, archivos compilados
├── composer.json
├── package.json / vite.config.ts
├── mu-loader/
│   └── imagina-turbo-loader.php # Se copia a wp-content/mu-plugins/ al activar
├── src/
│   ├── Core/
│   │   ├── Plugin.php
│   │   ├── Container.php
│   │   ├── ModuleInterface.php
│   │   ├── ModuleRegistry.php
│   │   ├── RiskLevel.php                 # enum: Safe, Moderate, Invasive
│   │   ├── Config/
│   │   │   ├── Settings.php              # Lectura/escritura de la opción de ajustes (admin)
│   │   │   ├── ConfigCompiler.php        # Genera wp-content/imagina-turbo/config.php
│   │   │   └── CompiledConfig.php        # Lectura tipada del archivo compilado
│   │   ├── Request/
│   │   │   ├── RequestType.php           # enum (ver abajo)
│   │   │   └── RequestClassifier.php     # Sin WordPress cargado: solo $_SERVER/$_GET
│   │   ├── Environment/
│   │   │   ├── Detector.php              # Servidor, plugin de caché, Woo, idioma, moneda, Cloudflare
│   │   │   └── OverlapGuard.php          # Apaga módulos que se solapan con otros plugins
│   │   ├── Safety/
│   │   │   ├── KillSwitch.php
│   │   │   ├── SafeMode.php
│   │   │   └── AdminBypassCookie.php     # Cookie HMAC para desactivar por request
│   │   └── Events/EventLog.php           # Registro de cambios + snapshots
│   ├── Compat/
│   │   ├── Matrix.php                    # Carga y valida data/compat-matrix-*.json
│   │   ├── Resolver.php                  # Reglas aplicables a los plugins/tema activos
│   │   └── RemoteUpdater.php             # Descarga matriz firmada desde el hub
│   ├── Modules/
│   │   ├── Profiler/
│   │   ├── PluginFilter/
│   │   ├── CacheCoordinator/
│   │   │   ├── Adapters/{LiteSpeedAdapter,WpRocketAdapter,NullAdapter}.php
│   │   │   ├── TagBuilder.php
│   │   │   ├── HeaderEmitter.php
│   │   │   ├── PurgeMap.php
│   │   │   ├── PurgeQueue.php
│   │   │   └── Warmer.php
│   │   ├── Cloudflare/
│   │   │   ├── Client.php
│   │   │   ├── TokenVault.php
│   │   │   ├── ZoneInspector.php
│   │   │   ├── RulesetManager.php
│   │   │   ├── Templates/{CacheRules,WafRules,RateLimitRules,ZoneSettings}.php
│   │   │   ├── PlanDiff.php
│   │   │   ├── Snapshot.php
│   │   │   ├── Analytics.php
│   │   │   └── Optimizer.php
│   │   ├── Firewall/{EdgeRuleBuilder,HtaccessWriter,PhpGuard,OriginLockCheck}.php
│   │   ├── WooCart/
│   │   ├── Speculation/
│   │   ├── Shield/
│   │   ├── Tweaks/
│   │   ├── AssetManager/
│   │   ├── FrontendHints/
│   │   ├── Database/
│   │   ├── Rum/
│   │   └── Hub/
│   ├── Integrations/ImaginaSearch.php
│   ├── Licensing/ImaginaUpdater.php
│   ├── Rest/                             # Controladores REST del admin
│   ├── Admin/{Menu,AssetsLoader}.php
│   ├── Repository/                       # Acceso a tablas propias
│   └── Support/
├── admin/                                # App React (src/, components/ui con prefijo itb-)
├── assets/js/                            # Scripts frontend vanilla
│   ├── itb-cart.js                       # Mini-carrito por Store API
│   ├── itb-nonce.js                      # Refresco de nonces en páginas cacheadas
│   ├── itb-rum.js                        # Métricas reales muestreadas
│   └── itb-prefetch-fallback.js          # Prefetch para navegadores sin Speculation Rules
├── data/compat-matrix-v1.json
├── languages/
├── tests/{Unit,Integration,Performance}
└── docs/
```

## Ciclo de vida de un request

1. WordPress carga los MU-plugins. **`imagina-turbo-loader.php`** se ejecuta primero (nombre con prefijo para orden alfabético; aun así, no asumir que es el primero).
2. El loader:
   0. Comprueba que el plugin principal existe en disco (`WP_PLUGIN_DIR/imagina-turbo/imagina-turbo.php`). Si se borró por FTP sin pasar por `uninstall.php`, el loader queda huérfano: no hace nada y no lanza errores. El plugin principal, al cargarse, comprueba además que está en `active_plugins`; si el loader se ejecuta con el plugin inactivo, tampoco hace nada (la config compilada se borra al desactivar).
   1. Revisa el kill switch (constante `ITB_DISABLE`, archivo `wp-content/imagina-turbo/disable`, cookie de bypass de admin válida). Si aplica, termina sin hacer nada.
   2. Revisa el modo seguro (`wp-content/imagina-turbo/safe-mode.php`; `safe-mode.flag` hasta la 0.21.1). Si existe, termina sin hacer nada más. *(Cambio en la fase 1: el borrador decía "solo carga el perfilador pasivo". Se descartó porque el perfilador envuelve callbacks de otros plugins y escribe en la base de datos; en modo seguro el plugin no debe tocar nada del sitio. El diagnóstico se retoma al salir del modo seguro.)*
   2b. Lee el modo solo protección (0.29.0: constante `ITB_DISABLE_OPTIMIZATIONS` o archivo `wp-content/imagina-turbo/optimizations-off`). Si está activo, tras clasificar el request solo ejecuta la guardia del escudo y los fragmentos del coordinador (pasos 5 y 7); sin filtro de plugins, RUM ni perfilador.
   3. Incluye `wp-content/imagina-turbo/config.php` (array PHP, OPcache). Si no existe o la versión no coincide, no aplica nada en el frontend (sin guardia ni filtros) y el plugin principal la recompila en el siguiente request de admin o cron. No se activa el modo seguro por esto: una config ausente no es un fallo, es un estado inicial.
   4. Clasifica el request con `RequestClassifier`. Lee solo `$_SERVER`, `$_GET`, `$_POST['action']` (admin-ajax recibe `action` casi siempre por POST; PHP ya parseó el cuerpo) y constantes ya definidas. La ruta se normaliza quitando el path de `home_url` (WordPress en subcarpeta) y el prefijo REST real (`rest_get_url_prefix()`, que puede cambiar por filtro) viene de la config compilada.
   5. Ejecuta la **guardia PHP** del escudo (bloqueos baratos: XML-RPC, enumeración de autores, 404 de assets) antes de cargar plugins.
   6. Registra el filtro de `option_active_plugins` si la carga condicional está activa para ese tipo de request.
   7. Registra el `shutdown` para detectar fatales.
   8. Decide si el request entra en la muestra del perfilador (cookie de diagnóstico válida, muestreo intensivo vigente o un número aleatorio contra la tasa). Solo si entra, carga `Collector` (ver `docs/02`, módulo 1).
3. Se cargan los plugins. El plugin principal registra solo los módulos activos para ese tipo de request.
4. Los módulos actúan por hooks. Ninguno usa output buffering.

## Tipos de request (`RequestType`)

| Tipo | Detección (sin WordPress cargado) |
|---|---|
| `FrontendHtml` | GET/HEAD que no cae en ningún otro tipo |
| `WcAjax` | `$_GET['wc-ajax']` presente (guardar el endpoint) |
| `AdminAjax` | ruta termina en `/wp-admin/admin-ajax.php` (guardar `action`) |
| `Rest` | ruta empieza por `/wp-json/` o existe `rest_route` (guardar namespace) |
| `StoreApi` | REST con namespace `wc/store` |
| `Cron` | `wp-cron.php` o `DOING_CRON` |
| `Cli` | `WP_CLI` |
| `Admin` | ruta bajo `/wp-admin/` (excepto admin-ajax) |
| `Login` | `wp-login.php` o slug de login personalizado (resuelto en la config compilada) |
| `XmlRpc` | `xmlrpc.php` |
| `Feed`, `Sitemap`, `Robots` | patrones de ruta conocidos |
| `StaticMiss` | extensión de asset (`.jpg .jpeg .png .gif .webp .avif .css .js .woff .woff2 .ttf .svg .ico .map`) que llegó a PHP: el archivo no existe. **Excepciones** (se tratan como `FrontendHtml`): `/favicon.ico` (el core redirige al ícono del sitio desde WP 5.4) y las rutas que la matriz declara en `static_miss_passthrough` (plugins que generan imágenes o assets bajo demanda cuando el archivo no existe). |
| `Checkout`, `Cart`, `Account` | rutas resueltas de las páginas de Woo (config compilada, incluye traducciones) |
| `Other` | frontend con método distinto de GET/HEAD (formularios que envían a una página) y scripts del core que no son páginas (`wp-comments-post.php`, `wp-signup.php`…). Nunca se cachea ni se filtra |

Orden de evaluación: CLI → cron → XML-RPC → admin-ajax → admin → login → wc-ajax → REST → scripts del core → checkout/carrito/cuenta (cualquier método) → `Other` (no GET/HEAD) → robots → sitemap → feed → `StaticMiss` → `FrontendHtml`. El namespace REST se toma hasta el segmento de versión (`wc/store/v1`, `wp/v2`, `oembed/1.0`).

## Configuración compilada

- Los ajustes del admin viven en la opción `itb_settings` (**autoload = no**).
- `ConfigCompiler` genera `wp-content/imagina-turbo/config.php` cada vez que cambian los ajustes, se activa o desactiva un plugin, cambia el tema, cambian las páginas de Woo o se actualiza la matriz.
- **Después de actualizar el plugin (0.34.0).** La config guarda la versión del plugin que la compiló (`plugin_version`). Si no coincide con la cargada, o falta, se recompila en el siguiente request de admin y también en el siguiente cron (`wp-cron.php`, también con `php wp-cron.php`, o `wp cron event run`), con el mismo mantenimiento que en el admin: esquema de la base, capacidad, archivos de datos, loader MU y tareas programadas. Así una actualización automática, desde Imagina Updater o por WP-CLI no se queda con la config anterior hasta que alguien abra wp-admin (en Total Tools, tras pasar de la 0.29.0 a la 0.33.0, la protección del login de la 0.30.0 no estaba en la config). Con la config al día, el cron solo la lee. Otros comandos de WP-CLI no lo hacen: pueden ir como root y dejarían archivos que el servidor web no puede reescribir. No corre en modo seguro ni con plugins ocultos (carga condicional o experimento), igual que la compilación.
- **No se compila a mitad de una actualización (0.34.0).** El request que actualiza el plugin sigue con el código anterior en memoria y ya tiene los archivos nuevos en el disco. Si la cabecera `Version:` de `imagina-turbo.php` en el disco no es la versión cargada (o el archivo no está, a mitad de la copia), la compilación se aplaza al siguiente request. Antes, `upgrader_process_complete` compilaba ahí y la config quedaba con la versión anterior.
- **Sin servidor web (0.34.0).** El cron del sistema con `php wp-cron.php` y WP-CLI no tienen `SERVER_SOFTWARE`: la familia del servidor (`cache.server`) se toma de la compilación anterior. Antes quedaba `unknown`, y con WP Rocket en Apache el HTML dejaba de ir al edge.
- Escritura atómica: archivo temporal + `rename()`, luego `opcache_invalidate()`.
- Contenido (ejemplo):

```php
<?php return [
  'v'        => 3,                       // versión del formato
  'hash'     => 'a1b2c3',                // hash de ajustes + plugins activos
  'modules'  => ['profiler' => true, 'woo_cart' => true, /* ... */],
  'paths'    => ['cart' => ['/carrito/'], 'checkout' => ['/finalizar-compra/'], 'login' => ['/acceso/']],
  'filter'   => [                         // carga condicional, solo plugins a QUITAR
     'WcAjax:add_to_cart' => ['elementor-pro/elementor-pro.php', 'wordpress-seo/wp-seo.php'],
     'Rest:imagina-search/v1' => [/* ... */],
  ],
  'shield'   => ['xmlrpc' => 'block', 'author_enum' => 'block', 'static_miss' => true],
  'tags'     => ['prefix' => 'k7'],       // prefijo por sitio para Cache-Tag
  'bypass_cookies' => ['wordpress_logged_in_', 'wp-postpass_', 'comment_author_'],
];
```

- Las regex y la matriz completa **nunca** se leen en el frontend; el compilador deja solo lo que aplica a ese sitio.
- Además de `v` y `hash`, la config incluye `home_path` (path de `home_url`, sin barra final) y `rest_prefix` para que el clasificador no dependa de WordPress.
- **Multisite**: un archivo por sitio, `config-{blog_id}.php`. El loader resuelve el `blog_id` con `$GLOBALS['blog_id']` (ya definido cuando cargan los MU-plugins). En instalación simple es `config.php`. La carga condicional en multisite queda fuera del alcance hasta la fase 5.

### Escrituras en el frontend (excepción acotada a la regla 1)

La regla "sin consultas en el frontend" admite solo estas excepciones, todas muestreadas o fuera del camino crítico:

- Muestras del perfilador (1 %, con la auditoría pasiva de `Set-Cookie` en la misma fila): se escriben en `shutdown` con un solo `INSERT`. *(Cambio en la fase 1: no se llama a `fastcgi_finish_request()`/`litespeed_finish_request()`. Cerrar la respuesta antes de tiempo hace que se pierda la salida que otros plugins emiten en `shutdown`, y ese fallo aparecería solo en el 1 % de los requests, imposible de diagnosticar. El `INSERT` cuesta décimas de milisegundo y solo en la muestra.)*
- Caché de atribución del perfilador (`wp-content/imagina-turbo/profiler-symbols.php`): archivo PHP escrito de forma atómica solo en requests muestreados que descubren funciones o clases nuevas; se sirve desde OPcache.
- Contador de fatales del modo seguro: archivo, no base de datos.
- Endpoint RUM local (solo sin hub): `POST /?itb-rum=1`, atendido en el loader MU antes de cargar plugins, con dos `INSERT ... ON DUPLICATE KEY UPDATE` (contadores, sin IP). *(Cambio en la fase 6: en lugar de `SHORTINIT`, que exigía un archivo propio que adivine la ruta de `wp-load.php`.)*
- Cola de purga (fase 2a): solo cuando un request del frontend **cambia contenido** (un pedido en el checkout que baja el stock, un comentario aprobado automáticamente). Se agrupa todo en `shutdown` en un `INSERT IGNORE` por tipo. Ver una página nunca escribe.

- Experimentos de carga condicional (fase 5): una línea en `experiments/{id}.php` por request firmado con la cookie `itb_exp` (solo los que hace el propio sitio). Y `filter-faults.php` cuando un request filtrado termina por un plugin que falta.
- Contadores de fallos (0.30.0, `Support\Throttle`): intentos de inicio de sesión fallidos, firmas de flota no válidas y peticiones anónimas del conector. En APCu o en la caché de objetos; sin ninguna, en `throttle-<ámbito>.php` con bloqueo (como mucho 1.000 claves). Solo cuando algo falla o en endpoints que no sirven páginas: ver una página nunca cuenta.

**Archivos internos que no se pueden leer por URL (0.21.2).** El directorio de datos lleva `index.php`, `web.config` (IIS) y un `.htaccess` con `Require all denied` (Apache) y, desde la 0.21.2, `RewriteRule .* - [F,L]`, que es lo que aplica OpenLiteSpeed (no aplica `Require`; las reglas nuevas pueden necesitar un reinicio del servidor). En nginx no hay nada que valga. Por eso los archivos con detalles (bandera y contador del modo seguro, fallos de reglas, registros de experimentos, contadores del RUM) son `.php` que empiezan con `<?php exit; __halt_compiler(); ?>` (`Core\Safety\DataFile`): pedidos por URL, PHP termina sin mostrar nada y el resto ni se interpreta. Las líneas se escriben con `JSON_HEX_TAG`, sin `<` ni `>`, así que no pueden contener una etiqueta de PHP. Hasta la 0.21.1 eran `.json` y `.log`, y en OpenLiteSpeed se descargaban (probado en local: `fatals.json` respondía 200). Los antiguos se migran o se borran en el siguiente request de admin (la bandera del modo seguro se conserva). La config compilada y `profiler-symbols.php` ya eran PHP que no imprime nada.

Cualquier otra escritura en el frontend es un error.

## Modo seguro y kill switch

- **Kill switch** (desactiva todo excepto el admin del plugin):
  - `define('ITB_DISABLE', true);` en `wp-config.php`.
  - Archivo `wp-content/imagina-turbo/disable`.
  - Cookie `itb_bypass` = `user_id|expira|hmac_sha256(user_id|expira, clave)`, con `clave = hash_hmac('sha256', 'itb_bypass', AUTH_KEY . AUTH_SALT)`. Emitida desde el admin (`HttpOnly`, `Secure` si el sitio es HTTPS, `SameSite=Lax`, máximo 8 h). Se valida en el loader sin funciones pluggable y con `hash_equals`. Sirve para probar el sitio "como si el plugin no existiera" solo para ese admin.
  - **Ojo con el edge**: la cookie no evita que Cloudflare entregue páginas ya cacheadas. Por eso `itb_bypass` forma parte de las `bypass_cookies` de la config y de la expresión de la regla `itb-cache-html` (ver `docs/03`).
- **Solo protección** (0.29.0, desactiva las optimizaciones pero no la protección): `define('ITB_DISABLE_OPTIMIZATIONS', true);`, el archivo `wp-content/imagina-turbo/optimizations-off` o el interruptor de Avanzado (`POST /safety/optimizations`). Solo arrancan escudo, firewall, Turnstile, coordinador de caché, Cloudflare y conector (`KillSwitch::KEEP_ON`). Sirve para descartar a Imagina Turbo sin dejar el sitio expuesto, que es lo que pasa con el kill switch. Al cambiarlo se purga la caché en un minuto.
- **Modo seguro automático**: el loader registra `register_shutdown_function`; si `error_get_last()` es fatal (E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR) **y** el archivo del error está dentro del propio plugin o el request filtró plugins y el error es el de un símbolo que falta (función, método, clase o constante; desde la 0.21.2, antes contaba cualquiera), incrementa un contador en archivo con ventana de 5 minutos (escritura con `flock`). Con 3 fatales en la ventana, crea `safe-mode.php`, registra el evento y notifica (correo al admin + hub). Los fatales ajenos (otro plugin que falla por sí solo) no cuentan: no es culpa nuestra y el modo seguro no los arreglaría. Tampoco un agotamiento de memoria o de tiempo en un endpoint filtrado: los endpoints con reglas los puede llamar cualquiera, y tres fatales provocados a propósito apagaban el plugin entero, escudo incluido. Desde la 0.30.0 el agotamiento de memoria o tiempo no cuenta en ningún request (cae donde se acabe, no en el código culpable), el patrón del símbolo que falta va anclado al principio del mensaje (antes bastaba con que una excepción repitiera el query, `?x=call to undefined function`) y, aun en modo seguro, la guardia temprana del escudo sigue funcionando: si no, provocar el modo seguro bastaba para reabrir XML-RPC y la enumeración de usuarios.
- Al salir del modo seguro (manual desde el admin), se borra el contador y se recompila la configuración.

## Coexistencia

| Plugin detectado | Comportamiento |
|---|---|
| LiteSpeed Cache | Adaptador LiteSpeed. Nuestro plugin no hace caché de página ni optimiza HTML. Sincroniza purgas en ambos sentidos. |
| WP Rocket | Adaptador WP Rocket. Igual que arriba. Además, alimenta sus exclusiones de Delay JS con la matriz (`rocket_delay_js_exclusions`). |
| Perfmatters | Apaga carga condicional de plugins, gestor de assets y ajustes equivalentes. Muestra aviso de migración. |
| Autoptimize, W3TC, WP Super Cache, WP Fastest Cache, FlyingPress, NitroPack, WP-Optimize, Breeze, Hummingbird, SG Optimizer | Aviso de conflicto. Apaga módulos equivalentes. Recomienda un solo plugin de caché. |
| Plugin oficial de Cloudflare | Se coordina: nuestro módulo gestiona reglas y purga; recomendar desactivar APO del plugin oficial si está activo. |
| Plugins que filtran `active_plugins` (Perfmatters MU, Plugin Organizer, Freesoul Deactivate Plugins, Asset CleanUp Pro con descarga de plugins) | Apaga `PluginFilter` sin excepción: solo un plugin puede filtrar `active_plugins`. Lista en `overlapping_plugins.plugin_filtering` de la matriz. |

Mapeo de solapamientos (en `OverlapGuard`, curado): `plugin_filtering` → apaga `PluginFilter`; Perfmatters → `PluginFilter`, `AssetManager` y `Tweaks`; FlyingPress y NitroPack → `Speculation` y `FrontendHints`; el resto de plugins de caché y optimizadores antiguos solo generan aviso (no hacemos minificación ni caché de página). Más de un plugin de caché de página activo genera una alerta.

`OverlapGuard` lee solo las listas de `overlapping_plugins` por módulo. LiteSpeed Cache y el plugin oficial de Cloudflare **nunca** se tratan como conflicto aunque aparezcan en listas heredadas: se coordinan.

## Tareas en segundo plano

Action Scheduler (incluido vía Composer) se carga solo en admin, admin-ajax (su ejecutor asíncrono), cron y CLI; en el frontend no se paga su costo. Si WooCommerce está activo, ya viene cargado por él. Si Action Scheduler no está disponible, se usa WP-Cron como respaldo y se migra solo cuando aparece.

## Licencia (Imagina Updater)

Verificado en `augusto97/imagina-updater` (commit 617d439): no hay SDK que integrar. Al subir el ZIP marcado como Premium, la extensión de licencias **inyecta un bloque de protección en el archivo principal**, justo después de la comprobación de `ABSPATH`; si la licencia no es válida, ese bloque hace `return` y el resto del archivo no se ejecuta. Consecuencias para este plugin:

- `imagina-turbo.php` no declara `strict_types` ni `namespace`, conserva `if ( ! defined( 'ABSPATH' ) ) { exit; }` seguido de salto de línea, y es el único `.php` de la raíz con `Plugin Name:` (el injector toma el primero que encuentre). `uninstall.php` no debe contener esa cadena.
- Slug = `Text Domain` (`imagina-turbo`); clase inyectada `ILP_8491d0eb`; licencia en la opción `ilp_license_8491d0eb`. `Licensing\ImaginaUpdater` solo lee ese estado.
- Si el archivo principal no arranca (licencia, PHP antiguo), el loader MU lo detecta en el siguiente request de admin y borra la config compilada: deja de aplicar nada hasta que el plugin vuelva a arrancar.
- **Costo a tener en cuenta (del lado de imagina-updater):** el código inyectado llama a `get_transient()` en cada request. Sin caché de objetos persistente, un transient con expiración no es autoload y cuesta consultas a la base en el frontend, en contra de la regla 1 de este proyecto. Conviene que imagina-updater use una opción autoload pequeña o la caché de objetos.

## Almacenamiento

- Tablas propias (prefijo `{$wpdb->prefix}itb_`): `events`, `metrics_hourly`, `route_samples`, `purge_queue`, `cf_snapshots`, `rum_hist`, `rum_events`. Detalle en `docs/04-admin-y-api.md`.
- Archivos: `wp-content/imagina-turbo/` (config compilada, banderas, contador de fatales, caché de la matriz). Proteger con `index.php` vacío y reglas de denegación.
- Retención: rollups horarios 30 días, eventos 180 días, muestras crudas 48 h.
