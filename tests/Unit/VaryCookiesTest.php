<?php
/**
 * Cookies de variación (0.31.0): solo impiden guardar la página en el edge. La copia del servidor sigue
 * llevando tags y refresco de nonces.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Compat\Matrix;
use ImaginaTurbo\Compat\Resolver;
use ImaginaTurbo\Core\Config\CompiledConfig;
use ImaginaTurbo\Core\Container;
use ImaginaTurbo\Core\Request\RequestContext;
use ImaginaTurbo\Core\Request\RequestType;
use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Modules\CacheCoordinator\Adapters\CacheAdapter;
use ImaginaTurbo\Modules\CacheCoordinator\CacheModule;
use ImaginaTurbo\Modules\CacheCoordinator\HeaderEmitter;
use ImaginaTurbo\Modules\CacheCoordinator\NonceRefresh;
use ImaginaTurbo\Modules\CacheCoordinator\PurgeRequest;
use ImaginaTurbo\Modules\CacheCoordinator\TagBuilder;

/**
 * Adaptador que anota los tags y los noCache que recibe.
 */
final class VaryRecordingAdapter implements CacheAdapter {

	/** @var list<string> */
	public array $tags = [];

	/** @var list<string> */
	public array $noCache = [];

	public function id(): string {
		return 'test';
	}

	public function addResponseTags( array $tags ): void {
		$this->tags = array_merge( $this->tags, $tags );
	}

	public function noCache( string $reason ): void {
		$this->noCache[] = $reason;
	}

	public function purge( PurgeRequest $request, array $tags ): void {
	}

	public function listen( callable $onPurge ): void {
	}

	public function hasDeferredPurge(): bool {
		return false;
	}

	public function headersOnHit(): bool {
		return true;
	}
}

final class VaryCookiesTest extends TestCase {

	private const BYPASS = [ 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_' ];

	private const CART = [ 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_' ];

	private const STORE = 'wcmlim_selected_location_termid';

	/** @var array<string, string> */
	private array $cookieBackup = [];

	protected function setUp(): void {
		parent::setUp();
		$this->cookieBackup = $_COOKIE;
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( true );
		Functions\when( 'is_home' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'is_category' )->justReturn( false );
		Functions\when( 'is_tag' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'is_author' )->justReturn( false );
	}

	protected function tearDown(): void {
		$_COOKIE = $this->cookieBackup;
		parent::tearDown();
	}

	/**
	 * Emite para la portada con las cookies dadas y devuelve el emisor, el adaptador y si se refrescaron
	 * los nonces.
	 *
	 * @param array<string, string> $cookies  Cookies del visitante.
	 * @param string                $mode     sync o headers.
	 * @param bool                  $variants Variantes por cookie en el edge.
	 * @return array{0: HeaderEmitter, 1: VaryRecordingAdapter, 2: bool}
	 */
	private function emit( array $cookies, string $mode = 'sync', bool $variants = false ): array {
		$_COOKIE  = $cookies;
		$adapter  = new VaryRecordingAdapter();
		$nonces   = false;
		$settings = [
			'mode'          => $mode,
			'edge_ttl'      => 86400,
			'swr'           => 86400,
			'sie'           => 259200,
			'nonce_refresh' => true,
			'edge_html'     => true,
			'bypass_paths'  => [],
			'edge_variants' => $variants,
		];
		$emitter = new HeaderEmitter(
			$settings,
			array_merge( self::BYPASS, self::CART ),
			new TagBuilder( 'itb' ),
			$adapter,
			new RequestContext( RequestType::FrontendHtml, '', '/', 'GET' ),
			static function () use ( &$nonces ): void {
				$nonces = true;
			},
			self::CART,
			CacheModule::edgeVaryCookies( [ self::STORE, 'ts_estado' ], $variants )
		);
		$emitter->emit();
		return [ $emitter, $adapter, $nonces ];
	}

	public function test_sync_store_cookie_keeps_tags_and_nonce_refresh(): void {
		[ $emitter, $adapter, $nonces ] = $this->emit( [ self::STORE => '548' ] );

		$this->assertTrue( $emitter->verdict()['cacheable'], 'el servidor sí la guarda' );
		$this->assertSame( [ 'itb-all', 'itb-home' ], $adapter->tags, 'la copia del servidor lleva sus tags' );
		$this->assertTrue( $nonces, 'y refresco de nonces' );
		$this->assertSame( [], $adapter->noCache );
		$this->assertSame( 'vary_cookie', $emitter->edgeVerdict()['reason'], 'el edge no la guarda' );
	}

	public function test_headers_mode_store_cookie_is_no_store_only_at_the_edge(): void {
		[ $emitter, $adapter, $nonces ] = $this->emit( [ 'ts_estado' => 'miranda' ], 'headers' );

		$edge = $emitter->edgeVerdict();
		$this->assertFalse( $edge['cacheable'] );
		$this->assertSame( [ 'Cloudflare-CDN-Cache-Control: no-store' ], HeaderEmitter::edgeHeaders( $edge, $adapter->tags, 86400, 259200 ), 'sin Cache-Tag ni Vary' );
		$this->assertSame( [ 'itb-all', 'itb-home' ], $adapter->tags );
		$this->assertTrue( $nonces );
		$this->assertSame( [], $adapter->noCache );
	}

	public function test_variants_put_exact_cookies_in_the_key(): void {
		[ $emitter, $adapter ] = $this->emit( [ self::STORE => '548' ], 'headers', true );

		$edge = $emitter->edgeVerdict();
		$this->assertTrue( $edge['cacheable'], 'con variantes, la de nombre exacto va en la llave' );
		$this->assertSame(
			[
				'Cloudflare-CDN-Cache-Control: max-age=86400, stale-while-revalidate=86400, stale-if-error=259200',
				'Cache-Tag: itb-all,itb-home',
				'Vary: X-Itb-Variant',
			],
			HeaderEmitter::edgeHeaders( $edge, $adapter->tags, 86400, 259200 )
		);
	}

	public function test_cart_wins_over_store_cookie(): void {
		foreach ( [ [ 'woocommerce_items_in_cart' => '1' ], [ 'woocommerce_items_in_cart' => '1', self::STORE => '548' ] ] as $cookies ) {
			[ $emitter, $adapter, $nonces ] = $this->emit( $cookies );
			$this->assertFalse( $emitter->verdict()['cacheable'] );
			$this->assertSame( [ 'cart' ], $adapter->noCache );
			$this->assertSame( [], $adapter->tags );
			$this->assertFalse( $nonces );
			$this->assertFalse( $emitter->edgeVerdict()['cacheable'] );
		}
	}

	public function test_without_cookies_nothing_changes(): void {
		[ $emitter, $adapter, $nonces ] = $this->emit( [ '_ga' => 'GA1.1' ], 'headers' );

		$this->assertTrue( $emitter->verdict()['cacheable'] );
		$this->assertSame( $emitter->verdict(), $emitter->edgeVerdict() );
		$this->assertSame( [ 'itb-all', 'itb-home' ], $adapter->tags );
		$this->assertTrue( $nonces );
		$this->assertSame( [], $adapter->noCache );
	}

	public function test_logged_in_still_blocks_both(): void {
		[ $emitter, $adapter, $nonces ] = $this->emit( [ 'wordpress_logged_in_abc' => 'x', self::STORE => '548' ] );

		$this->assertSame( 'cookie', $emitter->verdict()['reason'] );
		$this->assertSame( 'cookie', $emitter->edgeVerdict()['reason'] );
		$this->assertSame( [], $adapter->tags );
		$this->assertFalse( $nonces );
		$this->assertSame( [], $adapter->noCache, 'como antes: la sesión la excluye LSCache por su cuenta' );
	}

	public function test_module_sends_vary_cookies_only_to_the_edge(): void {
		Runtime::$config = CompiledConfig::fromArray(
			[
				'v'              => CompiledConfig::FORMAT_VERSION,
				'hash'           => 'x',
				'modules'        => [ 'cache_coordinator' => true ],
				'bypass_cookies' => self::BYPASS,
				'cart_cookies'   => self::CART,
				'vary_cookies'   => [ self::STORE, 'ts_estado' ],
				'cache'          => [ 'mode' => 'sync' ],
			]
		);
		$adapter   = new VaryRecordingAdapter();
		$container = new Container();
		$container->instance( TagBuilder::class, new TagBuilder( 'itb' ) );
		$container->instance( CacheAdapter::class, $adapter );
		$container->instance( NonceRefresh::class, new NonceRefresh( 'https://x.test/itb-nonce.js', 'https://x.test/wp-json/itb/v1/nonces' ) );
		$hooks = [];
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, mixed $callback, int $priority = 10 ) use ( &$hooks ): bool {
				$hooks[] = [ $hook, $callback, $priority ];
				return true;
			}
		);
		Functions\when( 'add_filter' )->justReturn( true );

		( new CacheModule() )->register( $container, new RequestContext( RequestType::FrontendHtml, '', '/', 'GET' ) );
		$emit = null;
		foreach ( $hooks as [ $hook, $callback, $priority ] ) {
			if ( 'template_redirect' === $hook && 99999 === $priority ) {
				$emit = $callback;
			}
		}
		$this->assertIsCallable( $emit );

		$_COOKIE = [ self::STORE => '548' ];
		$emit();
		$this->assertSame( [ 'itb-all', 'itb-home' ], $adapter->tags, 'la cookie de tienda ya no deja la copia del servidor sin tags' );
		$this->assertContains( 'wp_footer', array_column( $hooks, 0 ), 'y arranca el refresco de nonces' );
		$this->assertSame( [], $adapter->noCache );
		$this->assertSame( 'vary_cookie', $emit[0]->edgeVerdict()['reason'] );
	}

	public function test_edge_vary_cookies(): void {
		$vary = [ 'aelia_cs_selected_currency', 'pll_*', 'wcmlim_selected_location_termid', '*', 'pll_' ];
		$this->assertSame( [ 'aelia_cs_selected_currency', 'pll_', 'wcmlim_selected_location_termid' ], CacheModule::edgeVaryCookies( $vary, false ) );
		$this->assertSame( [ 'pll_' ], CacheModule::edgeVaryCookies( $vary, true ), 'con variantes solo quedan los prefijos' );
		$this->assertSame( [], CacheModule::edgeVaryCookies( 'x', false ) );
	}

	public function test_edge_decision_prefixes(): void {
		$ok = [
			'cacheable' => true,
			'reason'    => 'ok',
			'ttl'       => 600,
		];
		$this->assertSame( 'vary_cookie', HeaderEmitter::edgeDecision( $ok, [ 'pll_language' ], [ 'pll_' ] )['reason'] );
		$this->assertSame( $ok, HeaderEmitter::edgeDecision( $ok, [ '_ga' ], [ 'pll_' ] ) );
		$no = [
			'cacheable' => false,
			'reason'    => 'status',
			'ttl'       => 0,
		];
		$this->assertSame( $no, HeaderEmitter::edgeDecision( $no, [ 'pll_language' ], [ 'pll_' ] ), 'el motivo del servidor manda' );
	}

	public function test_matrix_has_store_plugins(): void {
		$matrix = Matrix::fromFile( self::pluginDir() . '/data/compat-matrix-v1.json' );

		$sucursales = ( new Resolver() )->resolve( $matrix, [ 'woocommerce/woocommerce.php', 'total-sucursales/total-sucursales.php' ], 'greenshift', 'greenshift' );
		$this->assertContains( 'wcmlim_selected_location_termid', $sucursales['vary_cookies'] );
		$this->assertContains( 'ts_estado', $sucursales['vary_cookies'] );

		$multi = ( new Resolver() )->resolve( $matrix, [ 'WooCommerce-Multi-Locations-Inventory-Management/wcmlim.php' ], 'greenshift', 'greenshift' );
		$this->assertContains( 'wcmlim_selected_location_termid', $multi['vary_cookies'] );
		$this->assertNotContains( 'ts_estado', $multi['vary_cookies'] );
	}
}
