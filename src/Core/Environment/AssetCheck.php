<?php
/**
 * Recursos del sitio (0.26.0): ¿cargan para un visitante los CSS, JS e imágenes del propio dominio?
 *
 * Caso real (mujeron.pe): OpenLiteSpeed + LiteSpeed Cache + el firewall 8G en las reglas de
 * reescritura. LiteSpeed combina el CSS en /wp-content/litespeed/css/<32 hex>.css y el bloque
 * 8G:[REQUEST URI] (v1.5, verificado en su código) bloquea con 403 toda URL que contenga «40dd1d» o
 * «70be» (firma «70bex?»), las únicas firmas hexadecimales del 8G. Cada purga genera nombres
 * nuevos: tarde o temprano un hash las contiene y ese CSS deja de cargar. Nadie lo ve salvo en la
 * consola del navegador.
 *
 * - Pide la portada, un producto y una categoría (o una entrada y una página) como visitante, en
 *   escritorio y en móvil (LiteSpeed puede guardar copias distintas), sin saltar la caché: lo que ve
 *   un visitante. Después pide cada CSS, JS e imagen del mismo dominio que aparezca en el HTML.
 * - Prueba del firewall sin crear archivos: pide nombres de caché inexistentes con «70be» y «40dd1d»
 *   y uno neutro. Si el neutro da 404 y los otros 403, hay un firewall que va a bloquear archivos de
 *   caché. Se prueba la carpeta de LiteSpeed Cache, la de Autoptimize y la de WP Rocket.
 * - Busca el 8G en el .htaccess y si ya tiene la excepción.
 *
 * Corre en el admin (botón), una vez al día y 15 minutos después de una purga completa, con un
 * presupuesto de tiempo y de peticiones. Nada en el frontend.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Core\Environment;

use ImaginaTurbo\Verifier\VerifierService;

/**
 * Revisión, clasificación y alertas.
 *
 * @phpstan-type Asset array{url: string, type: string}
 * @phpstan-type Failure array{url: string, type: string, status: int, kind: string, pages: list<string>}
 * @phpstan-type Probe array{id: string, label: string, control: int, signatures: array<string, int>, blocked: bool}
 * @phpstan-type Stale array{missing: list<string>, cache_status: string, age: int}
 * @phpstan-type Report array{at: int, pages: list<array{label: string, path: string, device: string, status: int}>, checked: int, skipped: int, failures: list<Failure>, challenged: bool, firewall: array{probes: list<Probe>, blocked: bool, eight_g: array{found: bool, exception: bool}, line: string}, stale: Stale|null}
 */
final class AssetCheck {

	public const OPTION = 'itb_asset_check';

	/** Recursos distintos que se piden como mucho (primero CSS y JS). */
	public const MAX_ASSETS = 80;

	/** Segundos de la revisión completa: cabe en el tiempo máximo de PHP de un hosting compartido. */
	public const TIME_BUDGET = 40;

	/** Un informe más viejo que esto ya no da alertas. */
	public const MAX_AGE = 3 * 86400;

	/**
	 * Cargadores que Imagina Turbo imprime en toda página para un visitante (RUM y navegación
	 * instantánea). Si la portada fresca los trae y la que sirve la caché no, la caché guarda HTML de
	 * antes de Imagina Turbo (0.27.0, imaginalaweb.com: 42 h en Cloudflare sin ellos).
	 */
	public const LOADERS = [ 'itb-rum-loader', 'itb-prefetch-loader' ];

	/** Firmas hexadecimales del 8G v1.5 (bloque REQUEST URI): «40dd1d» y «70bex?». */
	public const SIGNATURES = [ '70be', '40dd1d' ];

	private const UA = [
		'desktop' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 ImaginaTurbo-Check/1.0',
		'mobile'  => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 ImaginaTurbo-Check/1.0',
	];

	/**
	 * Revisa y guarda el informe.
	 *
	 * @param list<array{label: string, url: string}>|null $pages Páginas (null: las de siempre).
	 * @return Report
	 */
	public static function run( ?array $pages = null ): array {
		$start = microtime( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::TIME_BUDGET + 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- algunos hostings la deshabilitan.
		}
		$host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$visits = [];
		$assets = [];
		$cached = null;
		$beacon = false;
		foreach ( $pages ?? self::pages() as $page ) {
			foreach ( self::UA as $device => $agent ) {
				$response = wp_remote_get( home_url( $page['url'] ), self::args( $agent, 15, 3, false ) );
				$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
				$visits[] = [
					'label'  => $page['label'],
					'path'   => $page['url'],
					'device' => $device,
					'status' => $status,
				];
				if ( 200 !== $status || is_wp_error( $response ) ) {
					continue;
				}
				$beacon = $beacon || self::hasCloudflareBeacon( (string) wp_remote_retrieve_body( $response ) );
				// La portada tal como la sirve la caché, para compararla con una recién generada.
				if ( '/' === $page['url'] && 'desktop' === $device ) {
					$cached = [
						'body'   => (string) wp_remote_retrieve_body( $response ),
						'status' => self::header( $response, 'cf-cache-status' ),
						'age'    => (int) self::header( $response, 'age' ),
					];
				}
				foreach ( self::extract( (string) wp_remote_retrieve_body( $response ), home_url( $page['url'] ), $host ) as $asset ) {
					$assets[ $asset['url'] ]['type']    = $asset['type'];
					$assets[ $asset['url'] ]['pages'][] = $page['label'] . ( 'mobile' === $device ? ' (móvil)' : '' );
				}
			}
		}
		// Primero lo que rompe el diseño o el funcionamiento.
		uksort( $assets, static fn( string $a, string $b ): int => ( 'img' === $assets[ $a ]['type'] ) <=> ( 'img' === $assets[ $b ]['type'] ) ?: strcmp( $a, $b ) );

		$failures   = [];
		$checked    = 0;
		$challenged = false;
		foreach ( $assets as $url => $asset ) {
			if ( $checked >= self::MAX_ASSETS || microtime( true ) - $start > self::TIME_BUDGET ) {
				break;
			}
			++$checked;
			$response = wp_remote_get( $url, self::args( self::UA['desktop'], 8, 3, true ) );
			$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$kind     = self::classify( $status );
			if ( 'ok' === $kind ) {
				continue;
			}
			// Cloudflare desafiando al propio servidor no es un archivo roto para los visitantes.
			$mitigated = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'cf-mitigated' );
			if ( 'challenge' === strtolower( is_array( $mitigated ) ? implode( ',', $mitigated ) : $mitigated ) ) {
				$challenged = true;
				continue;
			}
			$failures[] = [
				'url'    => $url,
				'type'   => $asset['type'],
				'status' => $status,
				'kind'   => $kind,
				'pages'  => array_values( array_unique( $asset['pages'] ) ),
			];
		}

		$stale = null;
		if ( null !== $cached ) {
			$fresh = wp_remote_get( home_url( '/' ) . '?itb_nc=' . bin2hex( random_bytes( 4 ) ), self::args( self::UA['desktop'], 15, 3, false ) );
			if ( ! is_wp_error( $fresh ) && 200 === (int) wp_remote_retrieve_response_code( $fresh ) ) {
				$stale = [
					'missing'      => self::staleLoaders( (string) $cached['body'], (string) wp_remote_retrieve_body( $fresh ) ),
					'cache_status' => (string) $cached['status'],
					'age'          => (int) $cached['age'],
				];
			}
		}

		$report = [
			'at'         => time(),
			'pages'      => $visits,
			'checked'    => $checked,
			'skipped'    => max( 0, count( $assets ) - $checked ),
			'failures'   => array_slice( $failures, 0, 50 ),
			'challenged' => $challenged,
			'firewall'   => self::firewall(),
			'stale'      => $stale,
			'cf_beacon'  => $beacon,
		];
		update_option( self::OPTION, $report, false );
		return $report;
	}

	/**
	 * Último informe.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function last(): ?array {
		$value = get_option( self::OPTION, null );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Portada y, con WooCommerce, un producto y una categoría; si no, una entrada y una página.
	 *
	 * @return list<array{label: string, url: string}>
	 */
	public static function pages(): array {
		$all     = array_values( array_filter( VerifierService::defaultPages(), static fn( array $p ): bool => ! isset( $p['expect'] ) ) );
		$byLabel = array_column( $all, 'url', 'label' );
		$want    = [ __( 'Portada', 'imagina-turbo' ), __( 'Producto', 'imagina-turbo' ), __( 'Categoría', 'imagina-turbo' ) ];
		if ( ! isset( $byLabel[ $want[1] ] ) ) {
			$want = [ $want[0], __( 'Entrada', 'imagina-turbo' ), __( 'Página', 'imagina-turbo' ) ];
		}
		$out = [];
		foreach ( $want as $label ) {
			if ( isset( $byLabel[ $label ] ) && is_string( $byLabel[ $label ] ) ) {
				$out[] = [
					'label' => $label,
					'url'   => $byLabel[ $label ],
				];
			}
		}
		return $out;
	}

	/**
	 * CSS, JS e imágenes del mismo dominio que aparecen en el HTML (función pura).
	 *
	 * @return list<Asset>
	 */
	public static function extract( string $html, string $pageUrl, string $host ): array {
		$found = [];
		// <link> de hojas y precargas.
		if ( preg_match_all( '#<link\b[^>]*>#i', $html, $links ) ) {
			foreach ( $links[0] as $tag ) {
				$rel  = strtolower( self::attr( $tag, 'rel' ) );
				$href = self::attr( $tag, 'href' );
				if ( str_contains( $rel, 'stylesheet' ) ) {
					$found[] = [ $href, 'css' ];
				} elseif ( str_contains( $rel, 'preload' ) || str_contains( $rel, 'modulepreload' ) ) {
					$as      = strtolower( self::attr( $tag, 'as' ) );
					$found[] = [ $href, 'style' === $as ? 'css' : ( 'image' === $as ? 'img' : ( 'script' === $as || str_contains( $rel, 'modulepreload' ) ? 'js' : '' ) ) ];
				}
			}
		}
		if ( preg_match_all( '#<script\b[^>]*>#i', $html, $scripts ) ) {
			foreach ( $scripts[0] as $tag ) {
				$found[] = [ self::attr( $tag, 'src' ), 'js' ];
				$found[] = [ self::attr( $tag, 'data-src' ), 'js' ];
			}
		}
		if ( preg_match_all( '#<img\b[^>]*>#i', $html, $images ) ) {
			foreach ( $images[0] as $tag ) {
				foreach ( [ 'src', 'data-src', 'data-lazy-src' ] as $name ) {
					$found[] = [ self::attr( $tag, $name ), 'img' ];
				}
			}
		}
		$out = [];
		foreach ( $found as [ $raw, $type ] ) {
			$url = self::absolute( html_entity_decode( trim( $raw ), ENT_QUOTES | ENT_HTML5 ), $pageUrl );
			if ( '' === $url || strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host ) {
				continue;
			}
			$type = '' !== $type ? $type : self::typeOf( $url );
			if ( '' !== $type && ! isset( $out[ $url ] ) ) {
				$out[ $url ] = [
					'url'  => $url,
					'type' => $type,
				];
			}
		}
		return array_values( $out );
	}

	/**
	 * Cargadores de Imagina Turbo que trae la página fresca y no la que sirve la caché (función pura).
	 *
	 * @return list<string>
	 */
	public static function staleLoaders( string $cachedHtml, string $freshHtml ): array {
		$missing = [];
		foreach ( self::LOADERS as $id ) {
			$pattern = '#\sid\s*=\s*["\']?' . preg_quote( $id, '#' ) . '["\'\s>]#i';
			if ( 1 === preg_match( $pattern, $freshHtml ) && 1 !== preg_match( $pattern, $cachedHtml ) ) {
				$missing[] = $id;
			}
		}
		return $missing;
	}

	/**
	 * ¿Trae la página el beacon de Cloudflare Web Analytics? Cloudflare lo inyecta en el borde
	 * (o lo pega un plugin con el fragmento JS): un script y una petición más por visita a otro
	 * dominio, para medir lo mismo que ya mide el RUM de Imagina Turbo (función pura).
	 */
	public static function hasCloudflareBeacon( string $html ): bool {
		return 1 === preg_match( '#<script\b[^>]*(static\.cloudflareinsights\.com/beacon|data-cf-beacon)#i', $html );
	}

	/**
	 * Qué significa un código para un recurso.
	 */
	public static function classify( int $status ): string {
		return match ( true ) {
			$status >= 200 && $status < 400 => 'ok',
			401 === $status || 403 === $status => 'blocked',
			404 === $status || 410 === $status => 'missing',
			default => 'error',
		};
	}

	/**
	 * Prueba del firewall: nombres de caché que no existen, uno neutro y uno con cada firma.
	 *
	 * @return array{probes: list<Probe>, blocked: bool, eight_g: array{found: bool, exception: bool}, line: string}
	 */
	public static function firewall(): array {
		$content = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		$probes  = [];
		foreach ( self::probePaths( $content ) as $id => [ $label, $pattern ] ) {
			$code       = static function ( string $name ) use ( $pattern ): int {
				$response = wp_remote_get( home_url( sprintf( $pattern, $name ) ), self::args( self::UA['desktop'], 8, 0, true ) );
				return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			};
			$control    = $code( str_repeat( '0', 32 ) );
			$signatures = [];
			foreach ( self::SIGNATURES as $signature ) {
				$signatures[ $signature ] = $code( self::hashWith( $signature ) );
			}
			$probes[] = [
				'id'         => $id,
				'label'      => $label,
				'control'    => $control,
				'signatures' => $signatures,
				'blocked'    => self::probeBlocked( $control, $signatures ),
			];
		}
		$htaccess = ABSPATH . '.htaccess';
		$content8 = is_readable( $htaccess ) ? (string) file_get_contents( $htaccess ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local.
		return [
			'probes'  => $probes,
			'blocked' => [] !== array_filter( $probes, static fn( array $p ): bool => $p['blocked'] ),
			'eight_g' => self::eightG( $content8 ),
			'line'    => self::exceptionLine( $content ),
		];
	}

	/**
	 * Carpetas de caché con nombres hash: LiteSpeed Cache, Autoptimize y WP Rocket.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function probePaths( string $content ): array {
		$content = rtrim( $content, '/' );
		return [
			'litespeed'   => [ 'LiteSpeed Cache', $content . '/litespeed/css/%s.css' ],
			'autoptimize' => [ 'Autoptimize', $content . '/cache/autoptimize/css/autoptimize_%s.css' ],
			'wp_rocket'   => [ 'WP Rocket', $content . '/cache/min/1/itb-check-%s.css' ],
		];
	}

	/**
	 * Nombre de 32 caracteres hexadecimales con la firma en medio.
	 */
	public static function hashWith( string $signature ): string {
		$pad = 32 - strlen( $signature );
		return str_repeat( '0', intdiv( $pad, 2 ) ) . $signature . str_repeat( '0', $pad - intdiv( $pad, 2 ) );
	}

	/**
	 * Bloquea archivos de caché: el nombre neutro no da 403 y alguno con firma sí.
	 *
	 * @param array<string, int> $signatures Código de cada firma.
	 */
	public static function probeBlocked( int $control, array $signatures ): bool {
		return 403 !== $control && 0 !== $control && in_array( 403, $signatures, true );
	}

	/**
	 * ¿Hay 8G en el .htaccess y tiene la excepción de las carpetas de caché?
	 *
	 * @return array{found: bool, exception: bool}
	 */
	public static function eightG( string $htaccess ): array {
		$found = 1 === preg_match( '/#\s*[78]G\s*(FIREWALL|:\s*\[)/i', $htaccess );
		return [
			'found'     => $found,
			'exception' => $found && 1 === preg_match( '#RewriteCond\s+%\{REQUEST_URI\}\s+!\^?\S*wp-content\S*(litespeed|cache)#i', $htaccess ),
		];
	}

	/**
	 * La excepción para pegar como primera línea del bloque 8G:[REQUEST URI] (antes de su primer
	 * RewriteCond): queda «excepción Y (una firma O la otra…)». Cubre los CSS y JS de las carpetas de
	 * caché de LiteSpeed Cache, Autoptimize y WP Rocket.
	 */
	public static function exceptionLine( string $content ): string {
		return 'RewriteCond %{REQUEST_URI} !^' . str_replace( '.', '\.', rtrim( $content, '/' ) ) . '/(litespeed|cache)/.+\.(css|js)$ [NC]';
	}

	/**
	 * Alertas del último informe (función pura).
	 *
	 * @param array<string, mixed>|null $report Informe.
	 * @return list<array{level: string, code: string, message: string}>
	 */
	public static function alerts( ?array $report, int $now ): array {
		if ( null === $report || (int) ( $report['at'] ?? 0 ) < $now - self::MAX_AGE ) {
			return [];
		}
		$alerts   = [];
		$firewall = is_array( $report['firewall'] ?? null ) ? $report['firewall'] : [];
		if ( true === ( $firewall['blocked'] ?? false ) ) {
			$alerts[] = [
				'level'   => 'error',
				'code'    => 'asset_firewall',
				'message' => __( 'Un firewall del servidor bloquea (403) los archivos de caché cuyo nombre contiene «70be» o «40dd1d», dos firmas del firewall 8G. LiteSpeed Cache, Autoptimize y WP Rocket nombran sus CSS y JS combinados con códigos así: tarde o temprano una purga crea uno y esa página se ve sin estilos o sin funciones. Agrega la excepción que muestra Diagnóstico → Recursos del sitio al firewall (el .htaccess o las reglas de reescritura del servidor).', 'imagina-turbo' ),
			];
		}
		$stale = is_array( $report['stale'] ?? null ) ? $report['stale'] : [];
		if ( [] !== ( $stale['missing'] ?? [] ) ) {
			$age      = (int) ( $stale['age'] ?? 0 );
			$alerts[] = [
				'level'   => 'warning',
				'code'    => 'stale_html',
				'message' => sprintf(
					/* translators: 1: cargadores que faltan, 2: estado de la caché y edad. */
					__( 'La caché está sirviendo HTML de antes de Imagina Turbo: a la portada que ven los visitantes le faltan %1$s, que la página recién generada sí trae%2$s. Las métricas reales y la navegación instantánea no llegan a los visitantes. Purga toda la caché.', 'imagina-turbo' ),
					implode( ', ', array_map( 'strval', (array) $stale['missing'] ) ),
					'' !== (string) ( $stale['cache_status'] ?? '' ) ? sprintf( ' (Cloudflare: %1$s%2$s)', (string) $stale['cache_status'], $age > 0 ? sprintf( ', copia de hace %s h', number_format_i18n( $age / 3600, 1 ) ) : '' ) : ''
				),
			];
		}
		if ( true === ( $report['cf_beacon'] ?? false ) ) {
			$alerts[] = [
				'level'   => 'info',
				'code'    => 'cf_beacon',
				'message' => __( 'Cloudflare Web Analytics agrega su beacon (static.cloudflareinsights.com) a cada página: un script y una petición más por visita a otro dominio, para medir lo mismo que ya miden las métricas reales de Imagina Turbo. Quítalo en Cloudflare → Web Analytics → «Manage site» del dominio → «Disable» (o elige «Enable with JS Snippet installation» para que deje de inyectarlo). Si lo pega un plugin o el tema con el fragmento JS, quítalo de ahí.', 'imagina-turbo' ),
			];
		}
		$counts = [
			'blocked' => 0,
			'missing' => 0,
			'error'   => 0,
		];
		$code   = false;
		foreach ( is_array( $report['failures'] ?? null ) ? $report['failures'] : [] as $failure ) {
			if ( ! is_array( $failure ) || ! isset( $counts[ $failure['kind'] ?? '' ] ) ) {
				continue;
			}
			++$counts[ $failure['kind'] ];
			$code = $code || in_array( $failure['type'] ?? '', [ 'css', 'js' ], true );
		}
		$total = array_sum( $counts );
		if ( $total > 0 ) {
			$parts    = array_filter(
				[
					/* translators: %d: cantidad. */
					$counts['blocked'] > 0 ? sprintf( _n( '%d bloqueado (403: un firewall o WAF)', '%d bloqueados (403: un firewall o WAF)', $counts['blocked'], 'imagina-turbo' ), $counts['blocked'] ) : '',
					/* translators: %d: cantidad. */
					$counts['missing'] > 0 ? sprintf( _n( '%d no existe (404)', '%d no existen (404)', $counts['missing'], 'imagina-turbo' ), $counts['missing'] ) : '',
					/* translators: %d: cantidad. */
					$counts['error'] > 0 ? sprintf( _n( '%d con error del servidor', '%d con error del servidor', $counts['error'], 'imagina-turbo' ), $counts['error'] ) : '',
				]
			);
			$alerts[] = [
				'level'   => $code ? 'error' : 'warning',
				'code'    => 'asset_broken',
				'message' => sprintf(
					/* translators: 1: cantidad, 2: detalle. */
					_n( '%1$d archivo del propio sitio no carga para los visitantes: %2$s.', '%1$d archivos del propio sitio no cargan para los visitantes: %2$s.', $total, 'imagina-turbo' ),
					$total,
					implode( ', ', $parts )
				) . ' ' . ( $code ? __( 'Hay CSS o JS entre ellos: alguna página se ve sin estilos o sin funciones.', 'imagina-turbo' ) . ' ' : '' ) . __( 'Lista en Diagnóstico → Recursos del sitio.', 'imagina-turbo' ),
			];
		}
		return $alerts;
	}

	/**
	 * Una cabecera de la respuesta como texto.
	 *
	 * @param array<string, mixed> $response Respuesta.
	 */
	private static function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ',', $value ) : $value;
	}

	/**
	 * Argumentos de las peticiones: como un visitante, sin sesión.
	 *
	 * @return array<string, mixed>
	 */
	private static function args( string $agent, int $timeout, int $redirects, bool $codeOnly ): array {
		return [
			'timeout'             => $timeout,
			'redirection'         => $redirects,
			// Las URL salen del HTML: el mismo sitio, o direcciones públicas en puertos web, también tras redirigir.
			'reject_unsafe_urls'  => true,
			'user-agent'          => $agent,
			'cookies'             => [],
			// De un recurso basta el código: se corta la descarga.
			'limit_response_size' => $codeOnly ? 4096 : null,
			'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core para loopback.
		];
	}

	/**
	 * Atributo de una etiqueta (comillas dobles, simples o sin comillas).
	 */
	private static function attr( string $tag, string $name ): string {
		if ( 1 === preg_match( '#\s' . preg_quote( $name, '#' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $tag, $m ) ) {
			return $m[1] . ( $m[2] ?? '' ) . ( $m[3] ?? '' );
		}
		return '';
	}

	/**
	 * URL absoluta (o vacío si no es http/https).
	 */
	private static function absolute( string $url, string $pageUrl ): string {
		if ( '' === $url || str_starts_with( $url, 'data:' ) || str_starts_with( $url, '#' ) || str_starts_with( $url, 'blob:' ) || str_starts_with( $url, 'javascript:' ) ) {
			return '';
		}
		$scheme = (string) wp_parse_url( $pageUrl, PHP_URL_SCHEME );
		if ( str_starts_with( $url, '//' ) ) {
			return $scheme . ':' . $url;
		}
		if ( str_starts_with( $url, '/' ) ) {
			return $scheme . '://' . wp_parse_url( $pageUrl, PHP_URL_HOST ) . ( null !== wp_parse_url( $pageUrl, PHP_URL_PORT ) ? ':' . wp_parse_url( $pageUrl, PHP_URL_PORT ) : '' ) . $url;
		}
		return 1 === preg_match( '#^https?://#i', $url ) ? $url : '';
	}

	/**
	 * Tipo por la extensión.
	 */
	private static function typeOf( string $url ): string {
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		return match ( true ) {
			str_ends_with( $path, '.css' ) => 'css',
			str_ends_with( $path, '.js' ) || str_ends_with( $path, '.mjs' ) => 'js',
			1 === preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|ico)$/', $path ) => 'img',
			default => '',
		};
	}
}
