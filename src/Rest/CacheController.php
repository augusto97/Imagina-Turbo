<?php
/**
 * Caché: GET /cache/status, PUT /cache/settings, POST /cache/purge, POST /cache/warm, POST /cache/inspect.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Rest;

use ImaginaTurbo\Cloudflare\EdgeOptions;
use ImaginaTurbo\Core\Config\ConfigCompiler;
use ImaginaTurbo\Core\Config\Settings;
use ImaginaTurbo\Core\Diagnostics;
use ImaginaTurbo\Core\Environment\Detector;
use ImaginaTurbo\Core\Events\EventLog;
use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Modules\AssetManager\AssetScanner;
use ImaginaTurbo\Modules\CacheCoordinator\Adapters\CacheAdapter;
use ImaginaTurbo\Modules\CacheCoordinator\AjaxFragments;
use ImaginaTurbo\Modules\CacheCoordinator\Adapters\WpRocketAdapter;
use ImaginaTurbo\Modules\CacheCoordinator\CacheModule;
use ImaginaTurbo\Modules\CacheCoordinator\Edge\EdgePurger;
use ImaginaTurbo\Modules\CacheCoordinator\FragmentCache;
use ImaginaTurbo\Modules\CacheCoordinator\FragmentVerifier;
use ImaginaTurbo\Modules\CacheCoordinator\HeaderEmitter;
use ImaginaTurbo\Modules\CacheCoordinator\PurgeRequest;
use ImaginaTurbo\Modules\CacheCoordinator\PurgeWorker;
use ImaginaTurbo\Modules\CacheCoordinator\Purger;
use ImaginaTurbo\Modules\CacheCoordinator\ServerCaches;
use ImaginaTurbo\Modules\CacheCoordinator\TagBuilder;
use ImaginaTurbo\Modules\CacheCoordinator\Warmer;
use ImaginaTurbo\Repository\PurgeQueueRepository;
use ImaginaTurbo\Support\CloudflareAccess;

/**
 * Estado, ajustes y acciones de caché.
 */
final class CacheController extends Controller {

	public function registerRoutes(): void {
		$this->route( '/cache/status', \WP_REST_Server::READABLE, fn(): \WP_REST_Response => $this->ok( $this->status() ) );
		$this->route(
			'/cache/settings',
			'PUT',
			[ $this, 'updateSettings' ],
			[
				'mode'          => [
					'type' => 'string',
					'enum' => [ 'sync', 'headers' ],
				],
				'edge_ttl'      => [
					'type'    => 'integer',
					'minimum' => 60,
					'maximum' => YEAR_IN_SECONDS,
				],
				'swr'           => [
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 7 * DAY_IN_SECONDS,
				],
				'sie'           => [
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 30 * DAY_IN_SECONDS,
				],
				'nonce_refresh' => [ 'type' => 'boolean' ],
				'warm'          => [ 'type' => 'boolean' ],
				'fragments'     => [ 'type' => 'boolean' ],
				'edge_variants' => [ 'type' => 'boolean' ],
				// Exclusiones manuales y TTL de los estáticos en el edge (0.23.0), validados con EdgeOptions.
				'custom'        => [ 'type' => 'object' ],
				// Varnish y nginx (0.24.0): {varnish: auto|off|direct, varnish_address, nginx: auto|off}.
				'server'        => [ 'type' => 'object' ],
				'confirm'       => [
					'type'    => 'boolean',
					'default' => false,
				],
			]
		);
		$this->route(
			'/cache/purge',
			\WP_REST_Server::CREATABLE,
			[ $this, 'purge' ],
			[
				'type'    => [
					'type'     => 'string',
					'enum'     => [ 'all', 'url', 'tag' ],
					'required' => true,
				],
				'value'   => [
					'type'      => 'string',
					'maxLength' => 2000,
					'default'   => '',
				],
				'confirm' => [
					'type'    => 'boolean',
					'default' => false,
				],
			]
		);
		$this->route(
			'/cache/warm',
			\WP_REST_Server::CREATABLE,
			[ $this, 'warm' ],
			[
				'action' => [
					'type'     => 'string',
					'enum'     => [ 'seed', 'stop' ],
					'required' => true,
				],
			]
		);
		$this->route( '/cache/fragments/verify', \WP_REST_Server::CREATABLE, [ $this, 'verifyFragments' ] );
		// Cachés del servidor (0.24.0): detectar por las cabeceras de la portada y probar la dirección de Varnish.
		$this->route( '/cache/server/detect', \WP_REST_Server::CREATABLE, [ $this, 'detectServer' ] );
		$this->route(
			'/cache/server/test',
			\WP_REST_Server::CREATABLE,
			[ $this, 'testServer' ],
			[
				'address' => [
					'type'      => 'string',
					'maxLength' => 60,
					'required'  => true,
				],
			]
		);
		$this->route(
			'/cache/inspect',
			\WP_REST_Server::CREATABLE,
			[ $this, 'inspect' ],
			[
				'url' => [
					'type'      => 'string',
					'maxLength' => 2000,
					'required'  => true,
				],
			]
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function status(): array {
		$settings = $this->container->get( Settings::class );
		$compiled = CacheModule::settings();
		$adapter  = $this->container->get( CacheAdapter::class );
		$enabled  = false;
		foreach ( $this->container->get( Diagnostics::class )->modules() as $module ) {
			if ( 'cache_coordinator' === ( $module['id'] ?? null ) ) {
				$enabled = true === ( $module['enabled'] ?? false );
			}
		}
		$queue = $this->container->get( PurgeQueueRepository::class )->counts();
		return [
			'enabled'        => $enabled,
			'settings'       => [
				'mode'          => $settings->get( 'cache_mode', 'sync' ),
				'edge_ttl'      => $settings->get( 'cache_edge_ttl', DAY_IN_SECONDS ),
				'swr'           => $settings->get( 'cache_swr', DAY_IN_SECONDS ),
				'sie'           => $settings->get( 'cache_sie', 3 * DAY_IN_SECONDS ),
				'nonce_refresh' => $settings->get( 'cache_nonce_refresh', true ),
				'warm'          => $settings->get( 'cache_warm', true ),
				'fragments'     => $settings->get( 'cache_fragments', false ),
				'edge_variants' => $settings->get( 'cache_edge_variants', false ),
				'custom'        => EdgeOptions::cache( (array) $settings->get( 'cache_custom', [] ) ),
			],
			'custom_options' => [
				'static_ttls' => EdgeOptions::STATIC_TTLS,
				'max_paths'   => EdgeOptions::MAX_CACHE_PATHS,
				'max_cookies' => EdgeOptions::MAX_CACHE_COOKIES,
			],
			'server_cache'   => $this->serverStatus(),
			// Cookies de variación de los plugins activos (moneda, idioma, consentimiento): hoy impiden la caché
			// del HTML en el edge; con variantes, van en la llave (0.18.0).
			'vary_cookies'   => array_values( array_filter( (array) ( null !== Runtime::$config ? Runtime::$config->get( 'vary_cookies', [] ) : [] ), 'is_string' ) ),
			'fragments'      => [
				'available' => FragmentCache::available(),
				'ajax'      => AjaxFragments::KNOWN[ (string) get_template() ] ?? [],
				'verify'    => is_array( get_option( FragmentVerifier::OPTION ) ) ? get_option( FragmentVerifier::OPTION ) : null,
			],
			'adapter'        => [
				'id'             => $compiled['adapter'],
				'server'         => $compiled['server'],
				'headers_on_hit' => $adapter->headersOnHit(),
				'edge_html'      => $compiled['edge_html'],
				'verified'       => 'litespeed' !== $compiled['adapter'] || 'openlitespeed' === $compiled['server'],
			],
			'edge'           => [
				'available'     => $this->container->get( EdgePurger::class )->available(),
				'supports_tags' => $this->container->get( EdgePurger::class )->supportsTags(),
				// Super Page Cache purga Cloudflare con su propia conexión: las purgas llegan al borde por él.
				'via'           => 'super-page-cache' === $compiled['adapter'] ? 'super-page-cache' : '',
			],
			'tags'           => [
				'prefix' => $this->container->get( TagBuilder::class )->prefix(),
			],
			'queue'          => [
				'tags' => $queue[ PurgeQueueRepository::KIND_TAG ],
				'urls' => $queue[ PurgeQueueRepository::KIND_URL ],
				'all'  => $queue[ PurgeQueueRepository::KIND_ALL ] > 0,
				'warm' => $queue[ PurgeQueueRepository::KIND_WARM ],
			],
			// Objeto aunque esté vacío: [] en JSON tiene métodos de arreglo en JavaScript (last.at).
			'last'           => (object) PurgeWorker::lastState(),
			'warmer'         => $this->container->get( Warmer::class )->state(),
			'sitemaps'       => $compiled['sitemaps'],
		];
	}

	public function updateSettings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$changes = [];
		foreach ( [
			'mode'          => 'cache_mode',
			'edge_ttl'      => 'cache_edge_ttl',
			'swr'           => 'cache_swr',
			'sie'           => 'cache_sie',
			'nonce_refresh' => 'cache_nonce_refresh',
			'warm'          => 'cache_warm',
			'fragments'     => 'cache_fragments',
			'edge_variants' => 'cache_edge_variants',
		] as $param => $key ) {
			if ( null !== $request->get_param( $param ) ) {
				$changes[ $key ] = $request->get_param( $param );
			}
		}
		$settings = $this->container->get( Settings::class );
		$custom   = $request->get_param( 'custom' );
		$added    = [];
		if ( is_array( $custom ) ) {
			// Nada se descarta en silencio: si una entrada no vale, no se guarda nada y se dice cuál.
			$problems = EdgeOptions::problems( $custom, 'cache' );
			if ( [] !== $problems ) {
				return $this->error( 'itb_cache_custom', implode( ' · ', $problems ), 400 );
			}
			$before                  = EdgeOptions::cache( (array) $settings->get( 'cache_custom', [] ) );
			$changes['cache_custom'] = EdgeOptions::cache( $custom );
			$added                   = array_values( array_diff( $changes['cache_custom']['bypass_paths'], $before['bypass_paths'] ) );
		}
		$server = $request->get_param( 'server' );
		if ( is_array( $server ) ) {
			$address = is_string( $server['varnish_address'] ?? null ) ? trim( $server['varnish_address'] ) : '';
			if ( '' !== $address && null === ServerCaches::address( $address ) ) {
				return $this->error( 'itb_server_address', __( 'Dirección de Varnish no válida: una IP de este servidor o de la red privada, opcionalmente con puerto (127.0.0.1:6081 o [::1]:6081).', 'imagina-turbo' ), 400 );
			}
			if ( 'direct' === ( $server['varnish'] ?? null ) && '' === $address ) {
				return $this->error( 'itb_server_address', __( 'El modo directo necesita la dirección de Varnish.', 'imagina-turbo' ), 400 );
			}
			$changes['server_cache'] = ServerCaches::settings( $server );
		}
		// Emitir cabeceras al edge es el paso sensible del módulo: se confirma explícitamente (regla 3).
		if ( 'headers' === ( $changes['cache_mode'] ?? null ) && 'headers' !== $settings->get( 'cache_mode', 'sync' ) && true !== $request->get_param( 'confirm' ) ) {
			return $this->error( 'itb_confirm', __( 'Confirma que verificaste el sitio antes de emitir cabeceras para el edge.', 'imagina-turbo' ), 428 );
		}
		// Caché de fragmentos: sin una verificación aprobada en los últimos 7 días, se confirma (moderado).
		if ( true === ( $changes['cache_fragments'] ?? null ) && ! (bool) $settings->get( 'cache_fragments', false ) && true !== $request->get_param( 'confirm' ) && ! self::fragmentsVerified() ) {
			return $this->error( 'itb_confirm', __( 'La caché de fragmentos no tiene una verificación aprobada reciente. Verifícala o confirma que revisarás las páginas.', 'imagina-turbo' ), 428 );
		}
		$wasVariants = (bool) $settings->get( 'cache_edge_variants', false );
		$settings->update( $changes );
		$result = $this->container->get( ConfigCompiler::class )->compile();
		if ( array_key_exists( 'cache_fragments', $changes ) ) {
			FragmentCache::flush();
		}
		// Las copias guardadas antes no llevan la variante en la llave: se purga todo (0.18.0).
		if ( array_key_exists( 'cache_edge_variants', $changes ) && (bool) $changes['cache_edge_variants'] !== $wasVariants ) {
			$this->container->get( Purger::class )->purge( PurgeRequest::all( 'edge_variants' ) );
		}
		if ( 'wp-rocket' === CacheModule::settings()['adapter'] ) {
			WpRocketAdapter::flushHtaccess();
		}
		// Una ruta recién excluida puede tener copias guardadas: se purgan esas URLs.
		if ( [] !== $added ) {
			// Las rutas son las de la URL (con el subdirectorio, si lo hay): se unen al origen del sitio.
			$origin = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url() );
			$urls   = [];
			foreach ( $added as $path ) {
				$urls[] = $origin . $path;
				$urls[] = $origin . $path . '/';
			}
			$purger = $this->container->get( Purger::class );
			$purger->purge( new PurgeRequest( [], $urls, false, 'cache_exclusions' ) );
			$purger->flushToQueue();
		}
		$this->container->get( EventLog::class )->log(
			'cache_coordinator',
			'settings',
			isset( $changes['cache_mode'] ) || true === ( $changes['cache_fragments'] ?? null ) ? EventLog::WARNING : EventLog::INFO,
			__( 'Ajustes de caché actualizados.', 'imagina-turbo' ),
			[
				'user'    => get_current_user_id(),
				'changes' => $changes,
				'config'  => $result['ok'],
			]
		);
		return $this->ok( $this->status() );
	}

	public static function fragmentsVerified(): bool {
		$last = get_option( FragmentVerifier::OPTION );
		return is_array( $last ) && true === ( $last['pass'] ?? false ) && (int) ( $last['at'] ?? 0 ) > time() - 7 * DAY_IN_SECONDS;
	}

	/**
	 * Compara páginas renderizadas de cero con las mismas servidas desde la caché de fragmentos.
	 */
	public function verifyFragments(): \WP_REST_Response {
		$scanner = $this->container->get( AssetScanner::class );
		$paths   = $scanner->samplePaths();
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( [ 'cart', 'myaccount' ] as $page ) {
				$link = get_permalink( (int) wc_get_page_id( $page ) );
				$home = untrailingslashit( home_url() );
				if ( is_string( $link ) && str_starts_with( $link, $home ) ) {
					$paths[] = '/' . ltrim( substr( $link, strlen( $home ) ), '/' );
				}
			}
		}
		$result = ( new FragmentVerifier() )->run( $paths );
		update_option( FragmentVerifier::OPTION, $result, false );
		$this->container->get( EventLog::class )->log(
			'cache_coordinator',
			'fragments_verify',
			$result['pass'] ? EventLog::INFO : EventLog::WARNING,
			$result['pass'] ? __( 'Caché de fragmentos verificada: las páginas son iguales con y sin ella.', 'imagina-turbo' ) : __( 'La verificación de la caché de fragmentos no pasó.', 'imagina-turbo' ),
			[
				'user'  => get_current_user_id(),
				'pages' => array_map( static fn( array $p ): string => $p['path'] . ' ' . $p['result'], $result['pages'] ),
				'error' => $result['error'],
			]
		);
		return $this->ok( $this->status() );
	}

	public function purge( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$type  = (string) $request->get_param( 'type' );
		$value = trim( (string) $request->get_param( 'value' ) );
		if ( 'all' === $type ) {
			if ( true !== $request->get_param( 'confirm' ) ) {
				return $this->error( 'itb_confirm', __( 'Confirma la purga completa.', 'imagina-turbo' ), 428 );
			}
			$purge = PurgeRequest::all( 'manual' );
		} elseif ( 'url' === $type ) {
			$url = esc_url_raw( $value );
			// Mismo host y mismo puerto que el sitio (0.21.2: con otro puerto se podía consultar un servicio local).
			if ( '' === $url || (string) wp_parse_url( $url, PHP_URL_HOST ) !== (string) wp_parse_url( home_url(), PHP_URL_HOST ) || wp_parse_url( $url, PHP_URL_PORT ) !== wp_parse_url( home_url(), PHP_URL_PORT ) ) {
				return $this->error( 'itb_url', __( 'La URL debe ser de este sitio.', 'imagina-turbo' ), 400 );
			}
			$purge = new PurgeRequest( [], [ $url ], false, 'manual' );
		} else {
			$tags = $this->container->get( TagBuilder::class );
			$name = $tags->strip( $value ) ?? $value;
			if ( '' === $tags->tag( $name ) ) {
				return $this->error( 'itb_tag', __( 'Tag no válido. Ejemplos: home, p-123, t-45, pt-product, shop.', 'imagina-turbo' ), 400 );
			}
			$purge = new PurgeRequest( [ $name ], [], false, 'manual' );
		}

		$purger = $this->container->get( Purger::class );
		$purger->purge( $purge );
		$purger->flushToQueue();
		$summary = $this->container->get( PurgeWorker::class )->run();
		$this->container->get( EventLog::class )->warning(
			'cache_coordinator',
			'manual_purge',
			__( 'Purga manual.', 'imagina-turbo' ),
			[
				'user'  => get_current_user_id(),
				'type'  => $type,
				'value' => $value,
			]
		);
		return $this->ok( array_merge( $this->status(), [ 'result' => $summary ] ) );
	}

	public function warm( \WP_REST_Request $request ): \WP_REST_Response {
		$warmer = $this->container->get( Warmer::class );
		if ( 'stop' === $request->get_param( 'action' ) ) {
			$removed = $warmer->stop();
			return $this->ok( array_merge( $this->status(), [ 'result' => [ 'removed' => $removed ] ] ) );
		}
		$added = $warmer->seed();
		return $this->ok( array_merge( $this->status(), [ 'result' => [ 'added' => $added ] ] ) );
	}

	/**
	 * Pide una URL como visitante anónimo y muestra las cabeceras de caché que salen del origen.
	 */
	/**
	 * Varnish y nginx: ajustes, qué se coordina, plugins presentes, avisos y la última detección.
	 *
	 * @return array<string, mixed>
	 */
	private function serverStatus(): array {
		$active   = $this->container->get( Detector::class )->activePlugins();
		$resolved = CacheModule::settings()['server_cache'];
		$cf       = null !== Runtime::$config && Runtime::$config->moduleEnabled( 'cloudflare' );
		$helper   = in_array( ServerCaches::NGINX_HELPER_FILE, $active, true );
		return [
			'settings' => ServerCaches::settings( (array) $this->container->get( Settings::class )->get( 'server_cache', [] ) ),
			'resolved' => [
				'varnish' => $resolved['varnish'],
				'nginx'   => $resolved['nginx'],
			],
			'plugins'  => [
				'proxy_cache_purge' => in_array( ServerCaches::PCP_FILE, $active, true ),
				'breeze'            => in_array( ServerCaches::BREEZE_FILE, $active, true ),
				'nginx_helper'      => $helper,
			],
			'warnings' => array_values(
				array_filter(
					[
						$helper && ! ServerCaches::nginxHelperPurges() ? __( 'Nginx Helper tiene la purga apagada («Enable Purge»): actívala para que Imagina Turbo pueda purgar la caché de nginx.', 'imagina-turbo' ) : '',
						$helper && $cf && ServerCaches::nginxHelperCloudflare() ? __( 'Nginx Helper también está conectado a Cloudflare y purgaría la zona por su lado. Con el módulo Cloudflare de Imagina Turbo activo, quita la conexión de Cloudflare en Nginx Helper.', 'imagina-turbo' ) : '',
					]
				)
			),
			'detect'   => ServerCaches::lastDetect(),
		];
	}

	public function detectServer(): \WP_REST_Response {
		ServerCaches::detect();
		return $this->ok( $this->status() );
	}

	public function testServer( \WP_REST_Request $request ): \WP_REST_Response {
		$result = ServerCaches::test( (string) $request->get_param( 'address' ) );
		$this->container->get( EventLog::class )->info(
			'cache_coordinator',
			'server_test',
			$result['message'],
			[
				'user'   => get_current_user_id(),
				'status' => $result['status'],
			]
		);
		return $this->ok( $result );
	}

	public function inspect( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$url = esc_url_raw( trim( (string) $request->get_param( 'url' ) ) );
		// Mismo host y mismo puerto que el sitio (0.21.2: con otro puerto se podía consultar un servicio local).
		if ( '' === $url || (string) wp_parse_url( $url, PHP_URL_HOST ) !== (string) wp_parse_url( home_url(), PHP_URL_HOST ) || wp_parse_url( $url, PHP_URL_PORT ) !== wp_parse_url( home_url(), PHP_URL_PORT ) ) {
			return $this->error( 'itb_url', __( 'La URL debe ser de este sitio.', 'imagina-turbo' ), 400 );
		}
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => 15,
				'redirection' => 0,
				'cookies'     => [],
				'user-agent'  => Warmer::USER_AGENT,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core para loopback.
			]
		);
		if ( is_wp_error( $response ) ) {
			return $this->error( 'itb_inspect', $response->get_error_message(), 502 );
		}
		if ( CloudflareAccess::blockedResponse( $response ) ) {
			return $this->error( 'itb_access', CloudflareAccess::message( $url ), 502 );
		}
		$headers = [];
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}
		$keep = [];
		foreach ( [ 'cache-control', strtolower( HeaderEmitter::HEADER ), 'cache-tag', 'x-litespeed-cache', 'x-litespeed-tag', 'x-litespeed-cache-control', 'cf-cache-status', 'age', 'vary', 'expires', 'last-modified' ] as $name ) {
			if ( isset( $headers[ $name ] ) ) {
				$keep[ $name ] = substr( $headers[ $name ], 0, 1000 );
			}
		}
		$cookies = [];
		foreach ( wp_remote_retrieve_cookies( $response ) as $cookie ) {
			$cookies[] = $cookie->name;
		}
		return $this->ok(
			[
				'url'     => $url,
				'status'  => (int) wp_remote_retrieve_response_code( $response ),
				'headers' => (object) $keep,
				'cookies' => $cookies,
			]
		);
	}
}
