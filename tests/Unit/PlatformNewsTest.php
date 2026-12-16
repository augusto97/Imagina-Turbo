<?php
/**
 * 0.28.0: novedades de la plataforma (PHP, WP Rocket, contenido aleatorio, recalentado móvil).
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use ImaginaTurbo\Core\Config\CompiledConfig;
use ImaginaTurbo\Core\Diagnostics;
use ImaginaTurbo\Core\Environment\RocketFeatures;
use ImaginaTurbo\Core\PlatformAudit;
use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Modules\CacheCoordinator\DelayJsExclusions;
use ImaginaTurbo\Modules\Rum\RumCollector;
use ImaginaTurbo\Modules\Rum\RumReport;
use ImaginaTurbo\Modules\ScriptLoading\ScriptLoadingModule;
use ImaginaTurbo\Modules\Tweaks\PerfmattersMigration;
use ImaginaTurbo\Modules\Tweaks\RandomContent;
use ImaginaTurbo\Modules\Tweaks\TweakCatalog;

final class PlatformNewsTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
	}

	public function test_php_version_support(): void {
		$dec2026 = (int) strtotime( '2026-12-16 12:00:00 UTC' );
		$jun2026 = (int) strtotime( '2026-06-01 12:00:00 UTC' );
		$feb2027 = (int) strtotime( '2027-02-01 12:00:00 UTC' );

		$this->assertSame( 'ok', PlatformAudit::php( '8.4.16', $dec2026 )['status'] );
		$this->assertSame( 'ok', PlatformAudit::php( '8.3.29', $dec2026 )['status'], 'a un año del fin todavía no avisa' );
		$this->assertSame( 'ok', PlatformAudit::php( '8.6.0', $dec2026 )['status'], 'una versión más nueva que la tabla' );
		$this->assertSame( 'Versión de PHP (8.4)', PlatformAudit::php( '8.4.16', $dec2026 )['label'] );

		$soon = PlatformAudit::php( '8.2.30', $dec2026 );
		$this->assertSame( 'warn', $soon['status'] );
		$this->assertStringContainsString( 'deja de recibir parches de seguridad el 31/12/2026', $soon['advice'] );
		$this->assertStringContainsString( 'PHP 8.4', $soon['advice'] );
		$this->assertSame( 'ok', PlatformAudit::php( '8.2.30', $jun2026 )['status'], 'a más de 180 días no avisa' );

		$this->assertStringContainsString( 'dejó de recibir parches de seguridad el 31/12/2026', PlatformAudit::php( '8.2.30', $feb2027 )['advice'] );
		$this->assertStringContainsString( 'dejó de recibir parches de seguridad el 31/12/2025', PlatformAudit::php( '8.1.33', $dec2026 )['advice'] );
		$this->assertSame( 'warn', PlatformAudit::php( '8.0.30', $dec2026 )['status'], 'anterior a la tabla' );
	}

	public function test_order_attribution_is_never_delayed(): void {
		ScriptLoadingModule::reset();
		DelayJsExclusions::reset();
		Runtime::$config = CompiledConfig::fromArray(
			[
				'v'        => CompiledConfig::FORMAT_VERSION,
				'hash'     => 'x',
				'scripts'  => [ 'delay' => [ 'woocommerce/assets', 'wc_order_attribution', 'sbjs' ] ],
				'delay_js' => [ 'mine' ],
			]
		);
		// Ni sus datos (wp_localize_script) ni su código en línea, aunque un patrón coincida.
		$extra = [ 'id' => 'wc-order-attribution-js-extra' ];
		$this->assertSame( $extra, ScriptLoadingModule::delayInline( $extra, 'var wc_order_attribution = {"params":{}};' ) );
		$before = [ 'id' => 'sourcebuster-js-js-before' ];
		$this->assertSame( $before, ScriptLoadingModule::delayInline( $before, 'sbjs.init()' ) );
		$this->assertSame( [ 'wc-order-attribution', 'sourcebuster-js' ], array_values( array_diff( ScriptLoadingModule::DELAY_KEEP, ScriptLoadingModule::KEEP ) ) );
		// Los datos de otro script siguen retrasándose si coinciden.
		$this->assertTrue( ScriptLoadingModule::delayInline( [ 'id' => 'otro-js-extra' ], 'var sbjs_x = 1;' )['data-itb-delay'] ?? false );

		// WP Rocket y LiteSpeed: con WooCommerce se excluyen del retraso.
		$this->assertContains( '/assets/js/sourcebuster/sourcebuster', DelayJsExclusions::patterns( true ) );
		$this->assertContains( '/assets/js/frontend/order-attribution', DelayJsExclusions::patterns( true ) );
		$this->assertNotContains( '/assets/js/sourcebuster/sourcebuster', DelayJsExclusions::patterns( false ) );
		$this->assertSame( 1, preg_match( '#' . DelayJsExclusions::WOO_ATTRIBUTION[1] . '#i', '<script src="https://x.com/wp-content/plugins/woocommerce/assets/js/frontend/order-attribution.min.js?ver=11.2" id="wc-order-attribution-js"></script>' ) );
	}

	public function test_rum_browser_engine_and_inp_culprit(): void {
		$this->assertSame( 'c', RumCollector::engine( 'Mozilla/5.0 (Linux; Android 14; SM-A145M) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/27.0 Chrome/125.0.0.0 Mobile Safari/537.36' ) );
		$this->assertSame( 'c', RumCollector::engine( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0' ) );
		$this->assertSame( 's', RumCollector::engine( 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.2 Safari/605.1.15' ) );
		$this->assertSame( 's', RumCollector::engine( 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/143.0 Mobile/15E148 Safari/604.1' ), 'Chrome en iOS es WebKit' );
		$this->assertSame( 'f', RumCollector::engine( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:146.0) Gecko/20100101 Firefox/146.0' ) );
		$this->assertSame( '', RumCollector::engine( 'curl/8.5.0' ) );

		$this->assertSame( 'p:woo-variation-swatches', RumCollector::culprit( 'p:woo-variation-swatches', 'tienda.co' ) );
		$this->assertSame( 't:woodmart', RumCollector::culprit( 'T:WoodMart', 'tienda.co' ) );
		$this->assertSame( 'core', RumCollector::culprit( 'core', 'tienda.co' ) );
		$this->assertSame( 'site', RumCollector::culprit( 'h:tienda.co', 'tienda.co:443' ), 'el propio dominio (código en línea incluido)' );
		$this->assertSame( 'site', RumCollector::culprit( 'h:www.tienda.co', 'tienda.co' ) );
		$this->assertSame( 'h:connect.facebook.net', RumCollector::culprit( 'h:connect.facebook.net', 'tienda.co' ) );
		$this->assertSame( '', RumCollector::culprit( 'p:<script>', 'tienda.co' ) );
		$this->assertSame( '', RumCollector::culprit( 'x:algo', 'tienda.co' ) );
		$this->assertSame( '', RumCollector::culprit( [ 'p:x' ], 'tienda.co' ) );

		$now  = 1800000000;
		$rows = RumCollector::rows(
			[
				't'  => 'portada',
				'd'  => 'm',
				'l'  => 2600,
				'i'  => 320,
				'n'  => 'n',
				'is' => 'p:woo-variation-swatches',
			],
			'1',
			$now,
			[],
			's',
			'tienda.co'
		);
		$metrics = array_column( $rows['hist'], 3 );
		$this->assertContains( 'lcp_s', $metrics );
		$this->assertContains( 'inp_s', $metrics );
		$this->assertContains( 'eng', $metrics );
		$this->assertSame( [ 'inp', 'p:woo-variation-swatches' ], [ $rows['events'][0][1], $rows['events'][0][4] ] );
		$this->assertNotContains( 'eng', array_column( RumCollector::rows( [ 't' => 'portada', 'd' => 'm', 'l' => 100 ], '1', $now )['hist'], 3 ), 'sin User-Agent conocido no se cuenta' );

		// Informe: 12 visitas en Safari y 4 en Chrome.
		$report = [];
		foreach ( [ [ 'eng', 1, 12 ], [ 'eng', 0, 4 ], [ 'lcp_s', 100, 12 ], [ 'inp_s', 30, 12 ], [ 'lcp_c', 50, 4 ] ] as [ $metric, $bucket, $n ] ) {
			$report[] = [
				'template' => 'portada',
				'device'   => 'm',
				'metric'   => $metric,
				'bucket'   => $bucket,
				'n'        => $n,
			];
		}
		$engines = RumReport::engines( $report );
		$this->assertSame( [ 'c', 's' ], array_column( $engines, 'engine' ) );
		$this->assertSame( 75.0, $engines[1]['pct'] );
		$this->assertSame( 2513, $engines[1]['lcp'] );
		$this->assertSame( 305, $engines[1]['inp'] );
		$this->assertNull( $engines[0]['lcp'], 'menos de 10 muestras' );
	}

	public function test_rocket_alerts(): void {
		$state = [
			'active'        => true,
			'lcp'           => true,
			'fonts'         => false,
			'lazy_render'   => true,
			'preload_links' => true,
		];
		$this->assertSame( [ 'rocket_preload_links', 'rocket_lazy_render' ], array_column( Diagnostics::rocketAlerts( $state, true, true ), 'code' ) );
		$this->assertSame( [], Diagnostics::rocketAlerts( $state, false, false ), 'sin especulación ni reglas diferidas no hay solape' );
		$this->assertStringContainsString( 'Enable link preloading', Diagnostics::rocketAlerts( $state, true, false )[0]['message'] );
		$this->assertSame( [ 'active' => false, 'lcp' => false, 'fonts' => false, 'lazy_render' => false, 'preload_links' => false ], RocketFeatures::state(), 'sin WP Rocket' );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_rocket_features_follow_its_settings(): void {
		define( 'WP_ROCKET_VERSION', '3.24.4' );
		$this->options['wp_rocket_settings'] = [
			'auto_preload_fonts' => 1,
			'preload_links'      => 0,
		];
		$this->assertTrue( RocketFeatures::aboveTheFold(), 'con licencia y sin filtro' );
		$this->assertTrue( RocketFeatures::fontPreload() );
		$this->assertTrue( RocketFeatures::lazyRender() );
		$this->assertFalse( RocketFeatures::preloadLinks() );

		Filters\expectApplied( 'rocket_above_the_fold_optimization' )->andReturn( false );
		$this->assertFalse( RocketFeatures::aboveTheFold(), 'apagado con su filtro' );

		$this->options['wp_rocket_no_licence'] = 1;
		$this->assertFalse( RocketFeatures::lazyRender(), 'sin licencia no optimiza' );
		$this->assertFalse( RocketFeatures::fontPreload() );
	}

	public function test_random_content_tweak(): void {
		$tweak = TweakCatalog::all()['random_content'];
		$this->assertSame( 'safe', $tweak['risk'] );
		$this->assertTrue( $tweak['default'], 'apagado por defecto' );
		$this->assertTrue( TweakCatalog::resolve( [] )['random_content'] );

		$on  = [
			'modules' => [ 'tweaks' => true ],
			'tweaks'  => [ 'on' => [ 'random_content' => true ] ],
		];
		$off = [
			'modules' => [ 'tweaks' => true ],
			'tweaks'  => [ 'on' => [ 'random_content' => false ] ],
		];
		$this->assertTrue( RandomContent::off( $on ) );
		$this->assertFalse( RandomContent::off( $off ) );
		$this->assertFalse( RandomContent::off( [ 'modules' => [ 'tweaks' => false ] ] + $on ), 'con el módulo apagado vuelve' );
		$this->assertFalse( RandomContent::off( [] ) );

		$map = PerfmattersMigration::map( [ 'disable_random_content' => '1' ] );
		$this->assertTrue( $map['changes']['tweaks']['random_content'] ?? false );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function test_random_content_rules_follow_the_setting(): void {
		$on  = [
			'modules' => [ 'tweaks' => true ],
			'tweaks'  => [ 'on' => [ 'random_content' => true ] ],
		];
		$off = [
			'modules' => [ 'tweaks' => true ],
			'tweaks'  => [ 'on' => [ 'random_content' => false ] ],
		];

		$deleted = 0;
		Functions\when( 'delete_option' )->alias(
			static function ( string $name ) use ( &$deleted ): bool {
				self::assertSame( 'rewrite_rules', $name );
				++$deleted;
				return true;
			}
		);
		// Antes de WordPress 7.2 no hay reglas que regenerar.
		$this->assertFalse( RandomContent::sync( $off, $on ) );
		$this->assertSame( 0, $deleted );

		Functions\when( 'wp_is_random_content_redirect_enabled' )->justReturn( true );
		$this->assertFalse( RandomContent::sync( $on, $on ), 'sin cambio no se tocan' );
		$this->assertFalse( RandomContent::sync( $off, $off ) );
		$this->assertTrue( RandomContent::sync( $off, $on ), 'se apaga' );
		$this->assertTrue( has_filter( RandomContent::FILTER, '__return_false' ) !== false, 'y el filtro rige en este mismo request' );
		$this->assertTrue( RandomContent::sync( $on, [] ), 'desactivar el plugin lo devuelve' );
		$this->assertFalse( has_filter( RandomContent::FILTER, '__return_false' ) );
		$this->assertTrue( RandomContent::sync( null, $on ), 'sin configuración previa (activación o actualización)' );
		$this->assertSame( 3, $deleted );
	}
}
