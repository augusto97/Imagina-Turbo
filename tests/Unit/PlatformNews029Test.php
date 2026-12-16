<?php
/**
 * 0.29.0: prioridad de scripts, etiquetas de speculation, Super Page Cache Pro, WooCommerce, zstd,
 * feeds, modo desarrollo de Cloudflare y modo seguro de rendimiento.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Cloudflare\Inspector;
use ImaginaTurbo\Cloudflare\Phases;
use ImaginaTurbo\Cloudflare\Response;
use ImaginaTurbo\Cloudflare\Planner;
use ImaginaTurbo\Cloudflare\PlanLimits;
use ImaginaTurbo\Cloudflare\SiteContext;
use ImaginaTurbo\Cloudflare\State;
use ImaginaTurbo\Cloudflare\Templates;
use ImaginaTurbo\Core\Config\CompiledConfig;
use ImaginaTurbo\Core\Container;
use ImaginaTurbo\Core\ModuleInterface;
use ImaginaTurbo\Core\ModuleRegistry;
use ImaginaTurbo\Core\PlatformAudit;
use ImaginaTurbo\Core\Request\RequestContext;
use ImaginaTurbo\Core\Request\RequestType;
use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Core\Safety\KillSwitch;
use ImaginaTurbo\Modules\CacheCoordinator\Adapters\SuperPageCacheAdapter;
use ImaginaTurbo\Modules\CacheCoordinator\PurgeRequest;
use ImaginaTurbo\Modules\ScriptLoading\ScriptLoadingModule;
use ImaginaTurbo\Modules\Speculation\SpeculationModule;
use ImaginaTurbo\Modules\Tweaks\TweakCatalog;
use ImaginaTurbo\Modules\Tweaks\TweaksModule;

final class CountingModule029 implements ModuleInterface {

	/** @var list<string> */
	public static array $ids = [];

	public function register( Container $container, RequestContext $request ): void {
		self::$ids[] = $request->path;
	}
}

final class PlatformNews029Test extends TestCase {

	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function test_deferred_scripts_get_low_fetch_priority(): void {
		// WP_Scripts mínimo: lo que leen markDefer y DelayJsExclusions::graph.
		eval(
			'class WP_Scripts {
				public array $registered = [];
				public array $queue = [];
				public function add_data( $handle, $key, $value ) { $this->registered[ $handle ]->extra[ $key ] = $value; return true; }
				public function get_data( $handle, $key ) { return $this->registered[ $handle ]->extra[ $key ] ?? false; }
			}'
		);
		$dep     = static fn( string $src, array $deps = [], array $extra = [] ): object => (object) [
			'src'   => $src,
			'deps'  => $deps,
			'extra' => $extra,
		];
		$scripts = new \WP_Scripts();
		$scripts->registered = [
			'jquery'   => $dep( '' , [ 'jquery-core' ] ),
			'jquery-core' => $dep( '/wp-includes/js/jquery/jquery.min.js' ),
			'slider'   => $dep( '/wp-content/plugins/slider/slider.js', [ 'jquery' ] ),
			'hero'     => $dep( '/wp-content/themes/t/hero.js', [], [ 'fetchpriority' => 'high' ] ),
			'inline'   => $dep( '/wp-content/plugins/x/x.js', [], [ 'after' => [ 'x();' ] ] ),
		];
		$scripts->queue = [ 'slider', 'hero', 'inline' ];
		$GLOBALS['wp_scripts'] = $scripts;

		ScriptLoadingModule::markDefer();

		$this->assertSame( 'defer', $scripts->get_data( 'slider', 'strategy' ) );
		$this->assertSame( 'low', $scripts->get_data( 'slider', 'fetchpriority' ), 'diferido: prioridad baja' );
		$this->assertSame( 'high', $scripts->get_data( 'hero', 'fetchpriority' ), 'la del dueño se respeta' );
		$this->assertFalse( $scripts->get_data( 'inline', 'fetchpriority' ), 'con código after no se difiere ni se toca' );
		$this->assertFalse( $scripts->get_data( 'jquery-core', 'fetchpriority' ), 'jQuery queda como está' );
		$this->assertFalse( $scripts->get_data( 'jquery', 'fetchpriority' ), 'un alias no lleva prioridad' );
	}

	public function test_predicted_rules_go_in_their_own_tagged_set(): void {
		$this->assertNull( SpeculationModule::predictedRules( [] ), 'sin predicciones no se imprime nada' );
		$this->assertSame(
			[
				'tag'      => 'itb-predicted',
				'prefetch' => [
					[
						'source'    => 'list',
						'urls'      => [ 'https://tienda.test/b/' ],
						'eagerness' => 'immediate',
					],
				],
			],
			SpeculationModule::predictedRules( [ 'https://tienda.test/b/' ] ),
			'la etiqueta va en el conjunto, no en la regla: Chrome < 136 descarta reglas con claves que no conoce'
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function test_predicted_set_printed_only_when_core_prints_rules(): void {
		Runtime::$config = CompiledConfig::fromArray(
			[
				'v'           => CompiledConfig::FORMAT_VERSION,
				'hash'        => 'x',
				'speculation' => [ 'predicted' => [ 'temprano' => [ '/a/', '/b/' ] ] ],
			]
		);
		$_SERVER['REQUEST_URI']                = '/a/?utm=1';
		$this->options['permalink_structure'] = '/%postname%/';
		$logged                                = false;
		$core                                  = [ 'mode' => 'prefetch', 'eagerness' => 'moderate' ];
		Functions\when( 'is_user_logged_in' )->alias( static function () use ( &$logged ): bool {
			return $logged;
		} );
		Functions\when( 'wp_get_speculation_rules_configuration' )->alias( static function () use ( &$core ): ?array {
			return $core;
		} );
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://tienda.test' . $path );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			static function ( string $js, array $attrs ): void {
				echo '<script type="' . $attrs['type'] . '">' . $js . '</script>';
			}
		);

		ob_start();
		SpeculationModule::printPredicted();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<script type="speculationrules">', $html );
		$this->assertStringContainsString( '"tag":"itb-predicted"', $html );
		$this->assertStringContainsString( '"urls":["https://tienda.test/b/"]', $html, 'sin la página actual' );

		$core = null;
		ob_start();
		SpeculationModule::printPredicted();
		$this->assertSame( '', ob_get_clean(), 'si el core no especula (filtro a null), tampoco la regla predictiva' );

		$core   = [ 'mode' => 'prefetch', 'eagerness' => 'moderate' ];
		$logged = true;
		ob_start();
		SpeculationModule::printPredicted();
		$this->assertSame( '', ob_get_clean(), 'con sesión no se precarga nada' );
	}

	public function test_super_page_cache_pro_purges_post_tags(): void {
		$this->assertSame( [ 12, 7 ], SuperPageCacheAdapter::postIds( [ 'p-12', 't-3', 'p-12', 'p-0', 'home', 'p-7' ] ) );
		$many = array_map( static fn( int $i ): string => 'p-' . $i, range( 1, 80 ) );
		$this->assertCount( SuperPageCacheAdapter::MAX_POST_TAGS, SuperPageCacheAdapter::postIds( $many ), 'con tope' );

		$listeners = [ 'swcfpc_purge_cache' => true, 'spc_purge_post_tags' => true ];
		$calls     = [];
		Functions\when( 'has_action' )->alias( static function ( string $hook ) use ( &$listeners ): bool {
			return $listeners[ $hook ] ?? false;
		} );
		Functions\when( 'do_action' )->alias(
			static function ( string $hook, ...$args ) use ( &$calls ): void {
				$calls[] = [ $hook, $args ];
			}
		);
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'get_term' )->justReturn( null );

		$adapter = new SuperPageCacheAdapter();
		$adapter->purge( new PurgeRequest( [ 'p-12', 't-3' ], [ 'https://tienda.test/x/' ] ), [] );
		$this->assertSame(
			[
				[ 'swcfpc_purge_cache', [ [ 'https://tienda.test/x/' ] ] ],
				[ 'spc_purge_post_tags', [ 12, [] ] ],
			],
			$calls,
			'las URLs por su acción y cada entrada por la señal de la Pro, con todo lo relacionado'
		);

		$calls                              = [];
		$listeners['spc_purge_post_tags'] = false;
		$adapter->purge( new PurgeRequest( [ 'p-12' ], [ 'https://tienda.test/x/' ] ), [] );
		$this->assertSame( [ [ 'swcfpc_purge_cache', [ [ 'https://tienda.test/x/' ] ] ] ], $calls, 'sin la Pro (o con Cache Tags apagadas) nadie escucha: no se dispara' );

		$calls                              = [];
		$listeners['spc_purge_post_tags'] = true;
		$adapter->purge( PurgeRequest::all( 'manual' ), [] );
		$this->assertSame( [ [ 'swcfpc_purge_cache', [] ] ], $calls, 'purgar todo ya incluye los tags' );
	}

	public function test_woocommerce_product_cache_and_empty_sessions(): void {
		$woo    = [
			'hpos'           => false,
			'hpos_cache'     => false,
			'lookup'         => true,
			'lookup_running' => false,
			'lookup_aborted' => false,
		];
		$status = static function ( array $checks ): array {
			$out = [];
			foreach ( $checks as $c ) {
				$out[ $c['id'] ] = $c['status'];
			}
			return $out;
		};
		$this->assertSame( [ 'wc_lookup' => 'ok' ], $status( PlatformAudit::woocommerce( $woo, true ) ), 'WooCommerce sin esas funciones: no se mencionan' );
		$this->assertSame(
			[
				'wc_lookup'         => 'ok',
				'wc_product_cache'  => 'info',
				'wc_empty_sessions' => 'info',
			],
			$status(
				PlatformAudit::woocommerce(
					[
						'product_cache'  => false,
						'empty_sessions' => false,
					] + $woo,
					false
				)
			),
			'experimentales: se sugieren, no se exigen'
		);
		$checks = PlatformAudit::woocommerce(
			[
				'product_cache'  => true,
				'empty_sessions' => true,
			] + $woo,
			true
		);
		$this->assertSame( 'ok', $status( $checks )['wc_product_cache'] );
		$this->assertStringContainsString( 'está activa', $checks[2]['advice'], 'activa: se dice qué hacer si una extensión se queja' );
	}

	public function test_zstandard_rule_outside_free(): void {
		Functions\when( 'update_option' )->justReturn( true );
		$site   = new SiteContext( 'tienda.example.com', '', 'wp-json', [], [ 'wordpress_logged_in_' ], [], [], 'itb-k7-', true, 86400 );
		$limits = static fn( string $plan ): PlanLimits => PlanLimits::fromFile( $plan, self::pluginDir() . '/data/cloudflare-limits.json' );
		$refs   = static fn( array $rules ): array => array_map( static fn( array $r ): string => $r['rule']->ref, $rules );

		$this->assertNotContains( 'itb-k7-compress-zstd', $refs( ( new Templates( $site, $limits( 'free' ) ) )->rules() ), 'Free ya comprime con Zstandard por defecto' );
		$rules = ( new Templates( $site, $limits( 'pro' ) ) )->rules();
		$zstd  = array_values( array_filter( $rules, static fn( array $r ): bool => 'itb-k7-compress-zstd' === $r['rule']->ref ) )[0];
		$body  = $zstd['rule']->body();
		$this->assertSame( Phases::COMPRESSION, $zstd['rule']->phase );
		$this->assertSame( 'compress_response', $body['action'] );
		$this->assertSame( [ 'zstd', 'brotli', 'gzip', 'auto' ], array_column( $body['action_parameters']['algorithms'], 'name' ), 'auto al final, como pide Cloudflare' );
		$this->assertStringStartsWith( '(http.host eq "tienda.example.com" and http.response.content_type.media_type in {"text/html" ', $body['expression'] );
		$this->assertLessThanOrEqual( Templates::MAX_EXPRESSION, strlen( $body['expression'] ) );
		$this->assertSame( 25, $limits( 'pro' )->rulesFor( Phases::COMPRESSION ) );

		// Token sin «Response Compression»: no se lee la fase y el plan dice qué permiso falta.
		$zone    = [
			'phases'   => [
				Phases::COMPRESSION => [
					'readable' => false,
					'exists'   => false,
					'id'       => '',
					'rules'    => [],
					'error'    => 'Authentication error',
				],
			],
			'settings' => [],
		];
		$changes = array_column( ( new Planner( [ $zstd ], [ Phases::COMPRESSION ], [], 'itb-k7-', $limits( 'pro' ), new State() ) )->plan( $zone ), null, 'ref' );
		$this->assertSame( 'blocked', $changes['itb-k7-compress-zstd']['action'] );
		$this->assertStringContainsString( 'Zone → Response Compression → Edit', $changes['itb-k7-compress-zstd']['reason'] );

		// Con permiso y sin la regla: crearla.
		$zone['phases'][ Phases::COMPRESSION ]['readable'] = true;
		$changes = array_column( ( new Planner( [ $zstd ], [ Phases::COMPRESSION ], [], 'itb-k7-', $limits( 'pro' ), new State() ) )->plan( $zone ), null, 'ref' );
		$this->assertSame( 'create', $changes['itb-k7-compress-zstd']['action'] );
		$this->assertContains( Phases::COMPRESSION, Phases::OPTIONAL );
	}

	public function test_disabled_feeds_answer_gone(): void {
		$status = 0;
		Functions\when( 'status_header' )->alias(
			static function ( int $code ) use ( &$status ): void {
				$status = $code;
			}
		);
		Functions\expect( 'wp_safe_redirect' )->never();
		$this->assertStringContainsString( '410', TweakCatalog::all()['feeds']['description'] ?? '' );
		$this->expectOutputString( 'Este sitio no publica feeds.' );
		TweaksModule::gone();
		$this->assertSame( 410, $status, 'ya no existe: sin redirigir a la portada' );
	}

	public function test_cloudflare_development_mode_state(): void {
		$read = static fn( array $result ): ?array => Inspector::developmentState( Response::fromHttp( 200, (string) json_encode( [ 'success' => true, 'result' => $result ] ) ) );
		$this->assertSame(
			[
				'on'        => true,
				'remaining' => 10800,
				'editable'  => true,
			],
			$read( [ 'id' => 'development_mode', 'value' => 'on', 'editable' => true, 'time_remaining' => 10800 ] )
		);
		$this->assertFalse( $read( [ 'id' => 'development_mode', 'value' => 'on', 'time_remaining' => -60 ] )['on'], 'caducado: Cloudflare ya lo apagó' );
		$this->assertSame( 0, $read( [ 'id' => 'development_mode', 'value' => 'off', 'time_remaining' => false ] )['remaining'], 'nunca activado: time_remaining es false' );
		$this->assertNull( Inspector::developmentState( Response::failure( 403, 'x', 'Authentication error' ) ) );
		$this->assertSame( '/zones/z1/settings/development_mode', Inspector::settingPath( 'z1', 'development_mode' ) );
	}

	public function test_optimizations_off_flag_reads_file(): void {
		$dir = $this->tmp . '/data';
		mkdir( $dir, 0777, true );
		$this->assertNull( KillSwitch::optimizationsOff( $dir ) );
		$this->assertNull( KillSwitch::optimizationsOff( '' ), 'sin directorio de datos no hay modo' );
		$this->assertTrue( KillSwitch::setFile( $dir, true, KillSwitch::OPTIMIZATIONS_FILE ) );
		$this->assertSame( KillSwitch::REASON_FILE, KillSwitch::optimizationsOff( $dir ) );
		$this->assertFalse( KillSwitch::fileActive( $dir ), 'no es el kill switch' );
		$this->assertFalse( KillSwitch::setFile( $dir, false, KillSwitch::OPTIMIZATIONS_FILE ) );
		$this->assertNull( KillSwitch::optimizationsOff( $dir ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function test_optimizations_constant_wins(): void {
		define( 'ITB_DISABLE_OPTIMIZATIONS', true );
		$this->assertTrue( KillSwitch::optimizationsConstant() );
		$this->assertSame( KillSwitch::REASON_CONSTANT, KillSwitch::optimizationsOff( '' ) );
	}

	public function test_protection_only_boots_only_protection_modules(): void {
		$config = CompiledConfig::fromArray(
			[
				'v'       => 1,
				'hash'    => 'x',
				'modules' => [
					'shield'            => true,
					'firewall'          => true,
					'cache_coordinator' => true,
					'tweaks'            => true,
					'speculation'       => true,
					'asset_manager'     => true,
				],
			]
		);
		$this->assertNotNull( $config );
		$map     = array_fill_keys( [ 'shield', 'firewall', 'cache_coordinator', 'tweaks', 'speculation', 'asset_manager' ], CountingModule029::class );
		$request = new RequestContext( RequestType::FrontendHtml, '', '/', 'GET' );

		Runtime::$optimizationsOff = KillSwitch::REASON_FILE;
		$this->assertSame( [ 'shield', 'firewall', 'cache_coordinator' ], ( new ModuleRegistry( $map ) )->boot( new Container(), $config, $request ) );

		Runtime::$optimizationsOff = null;
		$this->assertCount( 6, ( new ModuleRegistry( $map ) )->boot( new Container(), $config, $request ), 'sin el modo arrancan todos' );
	}
}
