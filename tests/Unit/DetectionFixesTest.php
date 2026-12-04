<?php
/**
 * 0.27.0: Super Page Cache, OPcache con opcache_get_status deshabilitada, Redis sin servidor y
 * purga de la caché al cambiar ajustes que tocan el HTML.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Core\Environment\AssetCheck;
use ImaginaTurbo\Core\Environment\Detector;
use ImaginaTurbo\Core\PlatformAudit;
use ImaginaTurbo\Modules\CacheCoordinator\Adapters\SuperPageCacheAdapter;
use ImaginaTurbo\Modules\CacheCoordinator\HtmlSettingsWatch;
use ImaginaTurbo\Modules\CacheCoordinator\PurgeRequest;

final class DetectionFixesTest extends TestCase {

	private const SPC = 'wp-cloudflare-page-cache/wp-cloudflare-super-page-cache.php';

	public function test_super_page_cache_is_detected(): void {
		$this->assertSame( 'super-page-cache', Detector::cachePlugin( [ self::SPC => 0 ] ) );
		$this->assertSame( 'super-page-cache', Detector::cachePlugin( [], true ), 'Pro (u otra carpeta): por la constante SWCFPC_VERSION' );
		$this->assertNull( Detector::cachePlugin( [ 'akismet/akismet.php' => 0 ] ) );
		$this->assertSame(
			'litespeed-cache',
			Detector::cachePlugin(
				[
					'litespeed-cache/litespeed-cache.php' => 0,
					self::SPC                             => 1,
				]
			),
			'LiteSpeed Cache manda si están los dos'
		);
		$this->assertSame( 'wp-rocket', Detector::cachePlugin( [ 'wp-rocket/wp-rocket.php' => 0 ], true ) );
	}

	public function test_super_page_cache_adapter_purges_through_its_api(): void {
		$calls = [];
		Functions\when( 'has_action' )->justReturn( true );
		Functions\when( 'do_action' )->alias(
			static function ( string $hook, ...$args ) use ( &$calls ): void {
				$calls[] = [ $hook, $args ];
			}
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://imaginalaweb.com' . $path );
		Functions\when( 'get_feed_link' )->justReturn( 'https://imaginalaweb.com/feed/' );

		$adapter = new SuperPageCacheAdapter();
		$this->assertSame( 'super-page-cache', $adapter->id() );
		$this->assertFalse( $adapter->headersOnHit(), 'sus aciertos no llevan nuestras cabeceras: el edge se purga por URL' );
		$this->assertFalse( $adapter->hasDeferredPurge() );

		$adapter->purge( PurgeRequest::all( 'manual' ), [] );
		$this->assertSame( [ [ 'swcfpc_purge_cache', [] ] ], $calls, 'todo: la acción sin argumentos' );

		$calls = [];
		$adapter->purge( new PurgeRequest( [ 'home', 'feed' ], [ 'https://imaginalaweb.com/blog/', 'no-es-url', 'https://imaginalaweb.com/blog/' ] ), [ 'itb_home', 'itb_feed' ] );
		$this->assertSame(
			[ [ 'swcfpc_purge_cache', [ [ 'https://imaginalaweb.com/blog/', 'https://imaginalaweb.com/', 'https://imaginalaweb.com/feed/' ] ] ] ],
			$calls,
			'los tags se traducen a URLs, sin repetir'
		);

		$calls = [];
		$adapter->purge( new PurgeRequest( [], [ 'no-es-url' ] ), [] );
		$this->assertSame( [], $calls, 'nada que purgar: no se llama' );

		Functions\when( 'has_action' )->justReturn( false );
		$adapter->purge( PurgeRequest::all( 'manual' ), [] );
		$this->assertSame( [], $calls, 'sin Super Page Cache cargado no hace nada' );

		$filters = [];
		Functions\when( 'add_filter' )->alias(
			static function ( string $hook, $callback ) use ( &$filters ): bool {
				$filters[ $hook ] = $callback;
				return true;
			}
		);
		$adapter->noCache( 'rest' );
		$this->assertSame( '__return_true', $filters['swcfpc_cache_bypass'] ?? null );
	}

	public function test_super_page_cache_adapter_replicates_its_own_purges(): void {
		$actions = [];
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, callable $callback ) use ( &$actions ): bool {
				$actions[ $hook ][] = $callback;
				return true;
			}
		);
		$seen    = [];
		$adapter = new SuperPageCacheAdapter();
		$adapter->listen(
			static function ( PurgeRequest $request ) use ( &$seen ): void {
				$seen[] = $request;
			}
		);
		$adapter->listen( static fn() => null );
		$this->assertCount( 1, $actions['swcfpc_purge_all'], 'escucha una sola vez' );

		( $actions['swcfpc_purge_all'][0] )();
		( $actions['swcfpc_purge_urls'][0] )( [ 'https://imaginalaweb.com/a/', 5 ] );
		( $actions['swcfpc_purge_urls'][0] )( 'x' );
		$this->assertCount( 2, $seen );
		$this->assertTrue( $seen[0]->all );
		$this->assertSame( [ 'https://imaginalaweb.com/a/' ], $seen[1]->urls );
		$this->assertSame( 'super-page-cache', $seen[1]->reason );
	}

	public function test_settings_that_change_the_html_purge_the_cache(): void {
		$old = [
			'rum_rate'            => 0.1,
			'spec_eagerness'      => 'moderate',
			'cache_warm'          => true,
			'hints_lcp'           => true,
			'modules'             => [
				'rum'      => true,
				'profiler' => true,
			],
			'woo_count_selectors' => [ '.a', '.b' ],
		];
		$this->assertSame( [], HtmlSettingsWatch::changed( $old, $old ) );
		$this->assertSame( [], HtmlSettingsWatch::changed( $old, [ 'cache_warm' => false ] + $old ), 'el recalentado no cambia el HTML' );
		$this->assertSame(
			[],
			HtmlSettingsWatch::changed(
				$old,
				[
					'modules' => [
						'rum'      => true,
						'profiler' => false,
					],
				] + $old
			),
			'el perfilador tampoco'
		);
		$this->assertSame( [ 'rum_rate' ], HtmlSettingsWatch::changed( $old, [ 'rum_rate' => 0.2 ] + $old ) );
		$this->assertSame( [ 'module:rum' ], HtmlSettingsWatch::changed( $old, [ 'modules' => [ 'rum' => false ] ] + $old ) );
		$this->assertSame(
			[ 'module:speculation' ],
			HtmlSettingsWatch::changed(
				$old,
				[
					'modules' => [
						'rum'         => true,
						'speculation' => true,
					],
				] + $old
			)
		);
		$this->assertSame(
			[ 'spec_eagerness', 'hints_lcp' ],
			HtmlSettingsWatch::changed(
				$old,
				[
					'spec_eagerness' => 'eager',
					'hints_lcp'      => false,
				] + $old
			)
		);
		$this->assertSame( [], HtmlSettingsWatch::changed( null, null ) );

		// Al guardar: se acumula lo cambiado y se programa una sola purga.
		$transients = [];
		$scheduled  = 0;
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) use ( &$transients ) {
				return $transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $key, $value ) use ( &$transients ): bool {
				$transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			static function () use ( &$scheduled ) {
				return $scheduled > 0 ? time() + 60 : false;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			static function () use ( &$scheduled ): bool {
				++$scheduled;
				return true;
			}
		);
		HtmlSettingsWatch::onUpdate( $old, [ 'cache_warm' => false ] + $old );
		$this->assertSame( 0, $scheduled, 'sin cambios en el HTML no se purga' );
		HtmlSettingsWatch::onUpdate( $old, [ 'rum_rate' => 0.2 ] + $old );
		HtmlSettingsWatch::onUpdate( $old, [ 'hints_lcp' => false ] + $old );
		$this->assertSame( 1, $scheduled );
		$this->assertSame( [ 'rum_rate', 'hints_lcp' ], $transients[ HtmlSettingsWatch::PENDING ] );
	}

	public function test_cached_html_without_the_loaders_is_stale(): void {
		$fresh = '<html><head><script id="itb-rum-loader">x</script><script id=\'itb-prefetch-loader\'>y</script></head></html>';
		$this->assertSame( [], AssetCheck::staleLoaders( $fresh, $fresh ) );
		$this->assertSame( [ 'itb-rum-loader', 'itb-prefetch-loader' ], AssetCheck::staleLoaders( '<html><head></head></html>', $fresh ) );
		$this->assertSame( [ 'itb-prefetch-loader' ], AssetCheck::staleLoaders( '<script id=itb-rum-loader>', $fresh ) );
		$this->assertSame( [], AssetCheck::staleLoaders( '<html>', '<html>' ), 'sin RUM ni navegación instantánea no hay nada que comparar' );
		$this->assertSame( [], AssetCheck::staleLoaders( '', '<script id="itb-rum-loader-extra">' ), 'el id tiene que coincidir entero' );

		Functions\when( 'number_format_i18n' )->alias( static fn( float $n, int $d = 0 ): string => number_format( $n, $d, ',', '.' ) );
		$now    = 1800000000;
		$report = [
			'at'       => $now - 60,
			'failures' => [],
			'firewall' => [ 'blocked' => false ],
			'stale'    => [
				'missing'      => [ 'itb-rum-loader' ],
				'cache_status' => 'HIT',
				'age'          => 7200,
			],
		];
		$alerts = AssetCheck::alerts( $report, $now );
		$this->assertSame( [ [ 'warning', 'stale_html' ] ], array_map( static fn( array $a ): array => [ $a['level'], $a['code'] ], $alerts ) );
		$this->assertStringContainsString( 'itb-rum-loader', $alerts[0]['message'] );
		$this->assertStringContainsString( 'HIT', $alerts[0]['message'] );
		$this->assertStringContainsString( 'hace 2,0 h', $alerts[0]['message'] );
		$this->assertStringContainsString( 'Purga toda la caché', $alerts[0]['message'] );

		$report['stale']['missing'] = [];
		$this->assertSame( [], AssetCheck::alerts( $report, $now ), 'la caché ya trae los cargadores' );
		$report['stale'] = null;
		$this->assertSame( [], AssetCheck::alerts( $report, $now ), 'informes de 0.26.0, sin la comparación' );
	}

	public function test_opcache_without_opcache_get_status(): void {
		$this->assertSame( 'active', Detector::opcache( true, '1', true ) );
		$this->assertSame( 'no_status', Detector::opcache( true, '1', false ), 'opcache_get_status en disable_functions: está activo, solo no se ve el detalle' );
		$this->assertSame( 'no_status', Detector::opcache( true, 'On', false ) );
		$this->assertSame( 'off', Detector::opcache( true, '0', false ) );
		$this->assertSame( 'off', Detector::opcache( true, '', true ) );
		$this->assertSame( 'off', Detector::opcache( false, '1', false ), 'sin la extensión' );
	}

	public function test_redis_probe(): void {
		$reply = static fn( ?string $r ): \Closure => static fn( string $target, float $timeout ): ?string => $r;
		$this->assertSame( 'server', PlatformAudit::redisProbe( 'tcp://127.0.0.1:6379', $reply( "+PONG\r\n" ) ) );
		$this->assertSame( 'server', PlatformAudit::redisProbe( 'tcp://127.0.0.1:6379', $reply( "-NOAUTH Authentication required.\r\n" ) ), 'con contraseña también hay servidor' );
		$this->assertSame( 'no_server', PlatformAudit::redisProbe( 'tcp://127.0.0.1:6379', $reply( null ) ), 'conexión rechazada' );
		$this->assertSame( 'no_server', PlatformAudit::redisProbe( 'tcp://127.0.0.1:6379', $reply( 'HTTP/1.1 400' ) ), 'otro servicio en el puerto' );
		$seen = [];
		PlatformAudit::redisProbe(
			'unix:///var/run/redis.sock',
			static function ( string $target, float $timeout ) use ( &$seen ): ?string {
				$seen = [ $target, $timeout ];
				return null;
			}
		);
		$this->assertSame( [ 'unix:///var/run/redis.sock', 0.2 ], $seen, 'como mucho 200 ms' );

		// Un puerto cerrado de verdad: la conexión falla enseguida.
		$this->assertSame( 'no_server', PlatformAudit::redisProbe( 'tcp://127.0.0.1:1' ) );

		$this->assertSame( 'tcp://127.0.0.1:6379', PlatformAudit::redisTarget() );
	}

	public function test_redis_advice_depends_on_the_server(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ): string => (string) $n );
		$object = static fn( string $redis, bool $low = false ): array => PlatformAudit::server( false, $redis, 1000, false, $low )[0];

		$server = $object( 'server' );
		$this->assertSame( 'warn', $server['status'] );
		$this->assertStringContainsString( 'servidor Redis respondiendo', $server['advice'] );

		$extension = $object( 'extension' );
		$this->assertSame( 'info', $extension['status'], 'sin servidor no es un ajuste pendiente' );
		$this->assertStringContainsString( 'no hay ningún servidor Redis', $extension['advice'] );
		$this->assertStringContainsString( 'activar un plugin no basta', $extension['advice'] );

		$this->assertStringContainsString( 'no deja comprobar', $object( 'unknown' )['advice'] );
		$this->assertStringContainsString( 'Pide Redis', $object( 'none' )['advice'] );

		$low = $object( 'server', true );
		$this->assertSame( 'info', $low['status'], 'sin WooCommerce y con caché de página rinde poco' );
		$this->assertStringContainsString( 'rinde poco', $low['advice'] );
		$this->assertStringNotContainsString( 'rinde poco', $server['advice'] );

		$this->assertSame( 'ok', PlatformAudit::server( true, 'none', 1000, false )[0]['status'], 'ya hay caché de objetos' );
	}
}
