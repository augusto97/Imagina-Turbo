<?php
/**
 * Auditoría de la plataforma (0.11.1): ajustes de Elementor y WooCommerce que cambian la velocidad,
 * caché de objetos e índices de la base. Solo lectura, solo en el admin, a petición. Recomienda; no
 * cambia nada.
 *
 * Opciones verificadas en el código (2026-10-15):
 * - Elementor 4.3.5: experimentos con Plugin::$instance->experiments->is_feature_active()
 *   (e_font_icon_svg, e_optimized_markup); elementor_element_cache_ttl ("disable" = apagado),
 *   elementor_css_print_method, elementor_google_font ("1" por defecto), elementor_local_google_fonts,
 *   elementor_font_display, elementor_lazy_load_background_images ("1" por defecto) y
 *   elementor_load_fa4_shim ("yes" = cargando).
 * - WooCommerce 11.2: woocommerce_custom_orders_table_enabled, woocommerce_hpos_datastore_caching_enabled
 *   (función "HPOS Data Caching", solo con HPOS, recomendada con caché de objetos),
 *   woocommerce_attribute_lookup_enabled y su regeneración (_regeneration_in_progress, _aborted).
 * - PHP (0.28.0): fin de los parches de seguridad según php.net/supported-versions (2026-12-16):
 *   8.1 → 31-12-2025, 8.2 → 31-12-2026, 8.3 → 31-12-2027, 8.4 → 31-12-2028, 8.5 → 31-12-2029.
 * - WoodMart 8.5.4: opción xts-woodmart-options, claves leídas de su pantalla de ajustes en un sitio
 *   real: local_google_fonts, google_font_display, font_icon_woff2_preload, lazy_loading,
 *   preload_lcp_image, remove_jquery_migrate.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Core;

/**
 * Lectura del entorno y evaluación pura.
 *
 * @phpstan-type Check array{id: string, label: string, status: string, advice: string}
 */
final class PlatformAudit {

	/** Filas de wp_postmeta desde las que conviene revisar los índices. */
	public const INDEX_ROWS = 100000;

	/** Último día con parches de seguridad de cada versión de PHP (php.net/supported-versions). */
	public const PHP_SECURITY_END = [
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
		'8.5' => '2029-12-31',
	];

	/** Versión de PHP que se recomienda al cambiar. */
	public const PHP_RECOMMENDED = '8.4';

	/** Días antes del fin de los parches desde los que se avisa. */
	private const PHP_NOTICE_DAYS = 180;

	/** WooCommerce 10.3 trae «destruir sesiones vacías» (WC_Session_Handler::destroy_session_if_empty). */
	private const EMPTY_SESSIONS_SINCE = '10.3';

	/**
	 * @return array{elementor: list<Check>|null, woodmart: list<Check>|null, woocommerce: list<Check>|null, server: list<Check>}
	 */
	public static function current(): array {
		global $wpdb;
		$elementor = null;
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			$experiments = class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->experiments ) ? \Elementor\Plugin::$instance->experiments : null;
			$active      = static fn( string $name ): ?bool => is_object( $experiments ) && is_callable( [ $experiments, 'is_feature_active' ] ) ? (bool) $experiments->is_feature_active( $name ) : null;
			$elementor   = self::elementor(
				[
					'icons_svg'        => $active( 'e_font_icon_svg' ),
					'optimized_markup' => $active( 'e_optimized_markup' ),
					'element_cache'    => 'disable' !== (string) get_option( 'elementor_element_cache_ttl', '' ),
					'css_print'        => (string) get_option( 'elementor_css_print_method', 'external' ),
					'google_fonts'     => '1' === (string) get_option( 'elementor_google_font', '1' ),
					'local_fonts'      => (bool) get_option( 'elementor_local_google_fonts', '0' ),
					'font_display'     => (string) get_option( 'elementor_font_display', 'auto' ),
					'lazy_bg'          => '1' === (string) get_option( 'elementor_lazy_load_background_images', '1' ),
					'fa4_shim'         => 'yes' === get_option( 'elementor_load_fa4_shim' ),
				]
			);
		}
		$woodmart = null;
		$options  = get_option( 'xts-woodmart-options' );
		if ( 'woodmart' === get_template() && is_array( $options ) ) {
			$flag     = static fn( string $key ): bool => in_array( $options[ $key ] ?? '0', [ '1', 1, true, 'yes', 'on' ], true );
			$hints    = Runtime::$config?->get( 'hints', [] );
			$woodmart = self::woodmart(
				[
					'local_fonts'  => $flag( 'local_google_fonts' ),
					'font_display' => is_string( $options['google_font_display'] ?? null ) ? $options['google_font_display'] : 'disable',
					'icon_preload' => $flag( 'font_icon_woff2_preload' ),
					'lazy'         => $flag( 'lazy_loading' ),
					'lcp_preload'  => $flag( 'preload_lcp_image' ),
				],
				defined( 'EWWW_IMAGE_OPTIMIZER_VERSION' ) && (bool) get_option( 'ewww_image_optimizer_lazy_load' ),
				! is_array( $hints ) || false !== ( $hints['lcp'] ?? true )
			);
		}
		$persistent = (bool) wp_using_ext_object_cache();
		$woo        = null;
		if ( class_exists( 'WooCommerce' ) ) {
			$woo = self::woocommerce(
				[
					'hpos'           => 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ),
					'hpos_cache'     => 'yes' === get_option( 'woocommerce_hpos_datastore_caching_enabled' ),
					'lookup'         => 'yes' === get_option( 'woocommerce_attribute_lookup_enabled' ),
					'lookup_running' => 'yes' === get_option( 'woocommerce_attribute_lookup_regeneration_in_progress' ),
					'lookup_aborted' => 'yes' === get_option( 'woocommerce_attribute_lookup_regeneration_aborted' ),
					// Funciones experimentales (FeaturesController, verificado en WooCommerce 11.4): null si
					// esta versión no las tiene.
					'product_cache'  => class_exists( 'Automattic\\WooCommerce\\Internal\\Caches\\ProductCacheController' ) ? 'yes' === get_option( 'woocommerce_feature_product_instance_caching_enabled' ) : null,
					'empty_sessions' => defined( 'WC_VERSION' ) && version_compare( (string) constant( 'WC_VERSION' ), self::EMPTY_SESSIONS_SINCE, '>=' ) ? 'yes' === get_option( 'woocommerce_feature_destroy-empty-sessions_enabled' ) : null,
				],
				$persistent
			);
		}
		$sql  = $wpdb->prepare( 'SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->postmeta );
		$rows = null === $sql ? 0 : (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- consulta de diagnóstico en el admin, preparada arriba.
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return [
			'elementor'   => $elementor,
			'woodmart'    => $woodmart,
			'woocommerce' => $woo,
			'server'      => array_merge( [ self::php( PHP_VERSION, time() ) ], self::server( $persistent, $persistent ? 'none' : self::redis(), $rows, is_plugin_active( 'index-wp-mysql-for-speed/index-wp-mysql-for-speed.php' ), self::lowObjectCacheBenefit() ) ),
		];
	}

	/**
	 * @param array{icons_svg: bool|null, optimized_markup: bool|null, element_cache: bool, css_print: string, google_fonts: bool, local_fonts: bool, font_display: string, lazy_bg: bool, fa4_shim: bool} $v Ajustes.
	 * @return list<Check>
	 */
	public static function elementor( array $v ): array {
		$out   = [];
		$out[] = self::check( 'el_icons', __( 'Íconos en SVG en línea', 'imagina-turbo' ), false !== $v['icons_svg'], __( 'Activa «Inline Font Icons» (Elementor → Ajustes → Funciones): los íconos van como SVG y no se descargan las fuentes de íconos (Font Awesome, eicons).', 'imagina-turbo' ) );
		$out[] = self::check( 'el_cache', __( 'Caché de elementos', 'imagina-turbo' ), $v['element_cache'], __( 'Activa la caché de elementos (Elementor → Ajustes → Rendimiento): Elementor guarda el HTML de cada widget y no lo vuelve a construir en cada página sin caché.', 'imagina-turbo' ) );
		$out[] = self::check( 'el_css', __( 'CSS en archivo externo', 'imagina-turbo' ), 'internal' !== $v['css_print'], __( 'Usa «Archivo externo» como método de impresión del CSS (Elementor → Ajustes → Rendimiento): el navegador lo guarda y no viaja dentro de cada página.', 'imagina-turbo' ) );
		$out[] = self::check( 'el_fa4', __( 'Sin compatibilidad con Font Awesome 4', 'imagina-turbo' ), ! $v['fa4_shim'], __( 'Desactiva «Cargar compatibilidad con Font Awesome 4» (Elementor → Ajustes → Avanzado) si no usas íconos de la versión 4: es una hoja de estilos más en cada página.', 'imagina-turbo' ) );
		$out[] = self::check( 'el_display', __( 'font-display: swap', 'imagina-turbo' ), 'swap' === $v['font_display'], __( 'Usa «Swap» en la carga de fuentes de Google (Elementor → Ajustes → Avanzado): el texto se ve de inmediato con una fuente del sistema.', 'imagina-turbo' ) );
		$out[] = self::check( 'el_lazy_bg', __( 'Fondos diferidos', 'imagina-turbo' ), $v['lazy_bg'], __( 'Activa la carga diferida de imágenes de fondo (Elementor → Ajustes → Rendimiento).', 'imagina-turbo' ) );
		if ( $v['google_fonts'] ) {
			$out[] = self::check( 'el_fonts', __( 'Google Fonts en el propio servidor', 'imagina-turbo' ), $v['local_fonts'], __( 'Elementor pide las fuentes a Google: activa «Cargar Google Fonts localmente» (Elementor → Ajustes → Rendimiento) o desactívalas si el tema ya define las fuentes. Una conexión menos y sin enviar datos a Google.', 'imagina-turbo' ) );
		}
		if ( false === $v['optimized_markup'] ) {
			$out[] = [
				'id'     => 'el_markup',
				'label'  => __( 'Markup optimizado', 'imagina-turbo' ),
				'status' => 'info',
				'advice' => __( '«Optimized Markup» quita envoltorios del HTML. Pruébalo con capturas antes y después: cambia el HTML y en algunos temas descuadra secciones (en un sitio con WoodMart quitaba muy poco y movía una categoría).', 'imagina-turbo' ),
			];
		}
		return $out;
	}

	/**
	 * @param array{local_fonts: bool, font_display: string, icon_preload: bool, lazy: bool, lcp_preload: bool} $v Ajustes de WoodMart.
	 * @return list<Check>
	 */
	public static function woodmart( array $v, bool $ewwwLazy, bool $turboLcp ): array {
		$out   = [];
		$out[] = self::check( 'wd_local_fonts', __( 'Google Fonts en el propio servidor', 'imagina-turbo' ), $v['local_fonts'], __( 'El tema pide las fuentes a Google (dos conexiones más antes de mostrar el texto). Activa «Load Google Fonts locally» (Opciones del tema → Tipografía → Fuentes).', 'imagina-turbo' ) );
		$out[] = self::check( 'wd_font_display', __( 'font-display de las fuentes de texto', 'imagina-turbo' ), in_array( $v['font_display'], [ 'swap', 'fallback', 'optional' ], true ), __( 'Pon «"font-display" for text fonts» en «swap» (Opciones del tema → Tipografía → Fuentes): el texto se ve de inmediato con una fuente del sistema en lugar de quedar invisible.', 'imagina-turbo' ) );
		$out[] = self::check( 'wd_icon_preload', __( 'Precarga de la fuente de íconos', 'imagina-turbo' ), $v['icon_preload'], __( 'Activa «Preload key request for "woodmart-font.woff2"» (Opciones del tema → Tipografía → Fuentes): los íconos del encabezado (carrito, búsqueda, menú) aparecen antes.', 'imagina-turbo' ) );
		if ( $v['lazy'] && $ewwwLazy ) {
			$out[] = self::check( 'wd_lazy', __( 'Un solo lazy load', 'imagina-turbo' ), false, __( 'El lazy load del tema y el de EWWW están activos a la vez. Desactiva «Lazy loading for images» del tema (Opciones del tema → Rendimiento → Lazy loading) y deja el de EWWW, que además entrega los WebP.', 'imagina-turbo' ) );
		}
		if ( $v['lcp_preload'] && $turboLcp ) {
			$out[] = [
				'id'     => 'wd_lcp',
				'label'  => __( 'Precarga de la imagen LCP', 'imagina-turbo' ),
				'status' => 'info',
				'advice' => __( 'El tema y Imagina Turbo precargan la imagen principal. Si los dos eligen archivos distintos, el navegador baja dos: deja solo uno (desactiva «Preload LCP Image» del tema o «Prioridad de la imagen LCP» en Navegación).', 'imagina-turbo' ),
			];
		}
		return $out;
	}

	/**
	 * Caché de productos (0.29.0): «Cache Product Objects» guarda cada producto en la caché de objetos
	 * no persistente durante la petición, así una página con muchos productos no los carga dos veces.
	 * WooCommerce 11.0+ la activa en tiendas nuevas; las existentes la tienen que encender. Es
	 * experimental: se sugiere (info), no se exige.
	 *
	 * Sesiones vacías (0.29.0): «Clear Customer Sessions When Empty» borra la cookie de sesión de un
	 * visitante sin datos, así sus páginas siguientes vuelven a salir de caché. Experimental y con avisos
	 * de compatibilidad de WooCommerce: solo se informa.
	 *
	 * @param array{hpos: bool, hpos_cache: bool, lookup: bool, lookup_running: bool, lookup_aborted: bool, product_cache?: bool|null, empty_sessions?: bool|null} $v Ajustes.
	 * @return list<Check>
	 */
	public static function woocommerce( array $v, bool $persistentCache ): array {
		$out = [];
		if ( $v['hpos'] ) {
			$out[] = $persistentCache
				? self::check( 'wc_hpos_cache', __( 'Caché de pedidos (HPOS)', 'imagina-turbo' ), $v['hpos_cache'], __( 'Activa «HPOS Data Caching» (WooCommerce → Ajustes → Avanzado → Funciones): con caché de objetos, las pantallas de pedidos y la REST hacen muchas menos consultas.', 'imagina-turbo' ) )
				: [
					'id'     => 'wc_hpos_cache',
					'label'  => __( 'Caché de pedidos (HPOS)', 'imagina-turbo' ),
					'status' => 'info',
					'advice' => __( 'La caché de pedidos de WooCommerce rinde con una caché de objetos persistente (Redis), que este sitio no tiene.', 'imagina-turbo' ),
				];
		}
		if ( $v['lookup_running'] ) {
			$out[] = [
				'id'     => 'wc_lookup',
				'label'  => __( 'Tabla de atributos', 'imagina-turbo' ),
				'status' => 'info',
				'advice' => __( 'WooCommerce está regenerando la tabla de búsqueda de atributos.', 'imagina-turbo' ),
			];
		} elseif ( $v['lookup_aborted'] ) {
			$out[] = [
				'id'     => 'wc_lookup',
				'label'  => __( 'Tabla de atributos', 'imagina-turbo' ),
				'status' => 'warn',
				'advice' => __( 'La regeneración de la tabla de búsqueda de atributos se interrumpió: reanúdala en WooCommerce → Estado → Herramientas antes de usarla.', 'imagina-turbo' ),
			];
		} else {
			$out[] = self::check( 'wc_lookup', __( 'Tabla de atributos', 'imagina-turbo' ), $v['lookup'], __( 'Activa «Usar la tabla de búsqueda» (WooCommerce → Ajustes → Productos → Avanzado): los filtros por color, talla o presentación consultan una tabla en lugar de recorrer todas las variaciones. Si nunca se generó, regenérala primero en WooCommerce → Estado → Herramientas.', 'imagina-turbo' ) );
		}
		$productCache = $v['product_cache'] ?? null;
		if ( null !== $productCache ) {
			$out[] = [
				'id'     => 'wc_product_cache',
				'label'  => __( 'Caché de productos', 'imagina-turbo' ),
				'status' => $productCache ? 'ok' : 'info',
				'advice' => $productCache ? '' : __( 'Prueba «Cache Product Objects» (WooCommerce → Ajustes → Avanzado → Funciones): las páginas con muchos productos dejan de cargar el mismo producto varias veces. WooCommerce la marca como experimental: actívala y revisa la tienda, el carrito y el pago.', 'imagina-turbo' ),
			];
		}
		$emptySessions = $v['empty_sessions'] ?? null;
		if ( null !== $emptySessions ) {
			$out[] = [
				'id'     => 'wc_empty_sessions',
				'label'  => __( 'Sesiones vacías', 'imagina-turbo' ),
				'status' => 'info',
				'advice' => $emptySessions
					? __( '«Clear Customer Sessions When Empty» está activa: WooCommerce borra la cookie de sesión de quien vacía el carrito y sus páginas vuelven a salir de caché. Si una extensión deja de recordar algo del visitante sin carrito, apágala.', 'imagina-turbo' )
					: __( '«Clear Customer Sessions When Empty» (WooCommerce → Ajustes → Avanzado → Funciones) borra la cookie de sesión de quien vacía el carrito, así sus páginas vuelven a salir de caché. Es experimental y WooCommerce avisa de que puede chocar con extensiones que usan esa cookie: actívala solo si probaste la tienda con ella.', 'imagina-turbo' ),
			];
		}
		return $out;
	}

	/**
	 * Redis en este servidor (0.27.0): la extensión de PHP no basta, tiene que responder un servidor.
	 * En imaginalaweb.com solo estaba la extensión (6.3.0) y el consejo «actívalo» no servía.
	 *
	 * @return string server (responde) | extension (solo la extensión de PHP) | unknown (no se pudo
	 *                comprobar) | none (ni extensión ni servidor)
	 */
	public static function redis(): string {
		$extension = extension_loaded( 'redis' ) || extension_loaded( 'relay' ) || class_exists( 'Redis' );
		$probe     = self::redisProbe( self::redisTarget() );
		return match ( true ) {
			'server' === $probe => 'server',
			! $extension => 'none',
			'unknown' === $probe => 'unknown',
			default => 'extension',
		};
	}

	/**
	 * Dónde buscar el servidor: WP_REDIS_PATH (socket), o WP_REDIS_HOST y WP_REDIS_PORT (Redis Object
	 * Cache), o 127.0.0.1:6379.
	 */
	public static function redisTarget(): string {
		$path = defined( 'WP_REDIS_PATH' ) ? (string) constant( 'WP_REDIS_PATH' ) : '';
		if ( '' !== $path ) {
			return 'unix://' . $path;
		}
		$host = defined( 'WP_REDIS_HOST' ) ? (string) constant( 'WP_REDIS_HOST' ) : '127.0.0.1';
		$port = defined( 'WP_REDIS_PORT' ) ? (int) constant( 'WP_REDIS_PORT' ) : 6379;
		if ( str_starts_with( $host, 'unix://' ) || str_starts_with( $host, '/' ) ) {
			return 'unix://' . preg_replace( '#^unix://#', '', $host );
		}
		return 'tcp://' . preg_replace( '#^(tcp|tls|rediss?)://#i', '', $host ) . ':' . ( $port > 0 ? $port : 6379 );
	}

	/**
	 * ¿Responde un servidor Redis? Se conecta con 200 ms de espera y manda PING: «+PONG», o un error
	 * como «-NOAUTH» (pide contraseña), es un servidor. Sin poder abrir conexiones: unknown.
	 *
	 * @param string                                      $target  tcp://host:puerto o unix:///ruta.
	 * @param (\Closure(string, float): (string|null))|null $connect Para pruebas: respuesta al PING, o null si no conecta.
	 */
	public static function redisProbe( string $target, ?\Closure $connect = null ): string {
		if ( null === $connect ) {
			if ( ! function_exists( 'stream_socket_client' ) ) {
				return 'unknown';
			}
			$connect = static function ( string $target, float $timeout ): ?string {
				$errno  = 0;
				$errstr = '';
				$socket = @stream_socket_client( $target, $errno, $errstr, $timeout ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- sin servidor la conexión falla: es la respuesta esperada.
				if ( ! is_resource( $socket ) ) {
					return null;
				}
				stream_set_timeout( $socket, 0, (int) ( $timeout * 1000000 ) );
				fwrite( $socket, "PING\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- socket, no archivo.
				$reply = (string) fgets( $socket, 64 );
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- socket, no archivo.
				return $reply;
			};
		}
		$reply = $connect( $target, 0.2 );
		if ( null === $reply ) {
			return 'no_server';
		}
		return str_starts_with( $reply, '+' ) || str_starts_with( $reply, '-' ) ? 'server' : 'no_server';
	}

	/**
	 * Sin WooCommerce y con caché de página, casi todo el tráfico anónimo no pasa por PHP: la caché de
	 * objetos acelera sobre todo el admin.
	 */
	private static function lowObjectCacheBenefit(): bool {
		if ( class_exists( 'WooCommerce' ) ) {
			return false;
		}
		$cache = Runtime::$config?->get( 'cache', [] );
		return is_array( $cache ) && 'none' !== ( $cache['adapter'] ?? 'none' );
	}

	/**
	 * @param string $redis       server | extension | unknown | none (ver redis()).
	 * @param bool   $lowBenefit  Sin WooCommerce y con caché de página.
	 * @return list<Check>
	 */
	public static function server( bool $persistent, string $redis, int $postmetaRows, bool $indexPlugin, bool $lowBenefit = false ): array {
		$out = [];
		if ( $persistent ) {
			$out[] = self::check( 'object_cache', __( 'Caché de objetos persistente', 'imagina-turbo' ), true, '' );
		} else {
			$advice = match ( $redis ) {
				'server' => __( 'Hay un servidor Redis respondiendo, pero WordPress no lo usa: actívalo (LiteSpeed Cache → Caché → Objeto, o el plugin Redis Object Cache). El admin, el carrito y los AJAX dejan de repetir consultas.', 'imagina-turbo' ),
				'extension' => __( 'PHP tiene la extensión de Redis, pero no hay ningún servidor Redis respondiendo: activar un plugin no basta. Primero hay que instalar Redis en el servidor (o pedírselo al hosting) y después conectarlo desde WordPress (Redis Object Cache o LiteSpeed Cache → Caché → Objeto).', 'imagina-turbo' ),
				'unknown' => __( 'PHP tiene la extensión de Redis, pero el hosting no deja comprobar si hay un servidor Redis. Pregúntale si Redis está instalado antes de activarlo en WordPress.', 'imagina-turbo' ),
				default => __( 'Sin caché de objetos persistente cada petición sin caché repite las mismas consultas. Pide Redis en el servidor.', 'imagina-turbo' ),
			};
			if ( $lowBenefit ) {
				$advice .= ' ' . __( 'En este sitio rinde poco: no hay WooCommerce y las páginas de los visitantes salen de la caché de página, así que sobre todo acelera el admin.', 'imagina-turbo' );
			}
			$out[] = [
				'id'     => 'object_cache',
				'label'  => __( 'Caché de objetos persistente', 'imagina-turbo' ),
				'status' => 'server' === $redis && ! $lowBenefit ? 'warn' : 'info',
				'advice' => $advice,
			];
		}
		if ( $indexPlugin ) {
			$out[] = self::check( 'indexes', __( 'Índices de la base de datos', 'imagina-turbo' ), true, '' );
		} elseif ( $postmetaRows >= self::INDEX_ROWS ) {
			$out[] = [
				'id'     => 'indexes',
				'label'  => __( 'Índices de la base de datos', 'imagina-turbo' ),
				'status' => 'warn',
				/* translators: %s: filas de wp_postmeta */
				'advice' => sprintf( __( 'wp_postmeta tiene %s filas. «Index WP MySQL For Speed» agrega índices compuestos a postmeta, usermeta y options y se puede revertir. Aplícalo con un respaldo y fuera de horas de tráfico: cambiar los índices bloquea la tabla mientras dura.', 'imagina-turbo' ), number_format_i18n( $postmetaRows ) ),
			];
		}
		return $out;
	}

	/**
	 * Versión de PHP: avisa desde 180 días antes de que deje de recibir parches de seguridad. Una
	 * versión más nueva que la tabla (8.6, 9.x) se da por buena.
	 *
	 * @return Check
	 */
	public static function php( string $version, int $now ): array {
		$minor = implode( '.', array_slice( explode( '.', $version ), 0, 2 ) );
		$label = __( 'Versión de PHP', 'imagina-turbo' ) . ' (' . $minor . ')';
		$end   = self::PHP_SECURITY_END[ $minor ] ?? null;
		if ( null === $end && version_compare( $minor, (string) array_key_first( self::PHP_SECURITY_END ), '<' ) ) {
			$end = '2000-01-01';
		}
		$endTs = null === $end ? null : (int) strtotime( $end . ' 23:59:59 UTC' );
		if ( null === $endTs || $endTs - $now > self::PHP_NOTICE_DAYS * 86400 ) {
			return self::check( 'php_version', $label, true, '' );
		}
		$how = sprintf(
			/* translators: %s: versión recomendada */
			__( 'Cámbiala a PHP %s en el panel del hosting (ServerAvatar, Plesk o cPanel: versión de PHP del sitio). Antes revisa que el tema y los plugins la soporten, o pruébala en una copia.', 'imagina-turbo' ),
			self::PHP_RECOMMENDED
		);
		return [
			'id'     => 'php_version',
			'label'  => $label,
			'status' => 'warn',
			'advice' => ( $endTs < $now
				/* translators: 1: versión, 2: fecha */
				? sprintf( __( 'PHP %1$s dejó de recibir parches de seguridad el %2$s.', 'imagina-turbo' ), $minor, gmdate( 'd/m/Y', $endTs ) )
				/* translators: 1: versión, 2: fecha */
				: sprintf( __( 'PHP %1$s deja de recibir parches de seguridad el %2$s.', 'imagina-turbo' ), $minor, gmdate( 'd/m/Y', $endTs ) )
			) . ' ' . $how,
		];
	}

	/**
	 * @return Check
	 */
	private static function check( string $id, string $label, bool $ok, string $advice ): array {
		return [
			'id'     => $id,
			'label'  => $label,
			'status' => $ok ? 'ok' : 'warn',
			'advice' => $ok ? '' : $advice,
		];
	}
}
