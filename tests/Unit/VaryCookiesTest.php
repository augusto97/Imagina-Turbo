<?php
/**
 * Cookies de variación (0.31.0): solo impiden guardar la página en el edge. La copia del servidor sigue
 * llevando tags y refresco de nonces. 0.32.0: la respuesta que crea, cambia o borra una no la guarda el
 * plugin de caché del servidor.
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

	/** @var list<string>|null Cabeceras que el emisor ve preparadas (null: ya salieron). */
	private ?array $prepared = [];

	/** @var list<array{0: string, 1: mixed, 2: int}> Acciones que registró el módulo. */
	private array $hooks = [];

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
			CacheModule::edgeVaryCookies( [ self::STORE, 'ts_estado' ], $variants ),
			CacheModule::edgeVaryCookies( [ self::STORE, 'ts_estado', 'wcmlim_selected_location' ], false ),
			fn(): ?array => $this->prepared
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

	/**
	 * Registra el módulo completo y devuelve el emisor que quedó en template_redirect.
	 *
	 * @param list<string>         $vary  Cookies de variación de la config.
	 * @param array<string, mixed> $cache Ajustes de caché.
	 * @return array{0: HeaderEmitter, 1: VaryRecordingAdapter}
	 */
	private function moduleEmitter( array $vary, array $cache ): array {
		Runtime::$config = CompiledConfig::fromArray(
			[
				'v'              => CompiledConfig::FORMAT_VERSION,
				'hash'           => 'x',
				'modules'        => [ 'cache_coordinator' => true ],
				'bypass_cookies' => self::BYPASS,
				'cart_cookies'   => self::CART,
				'vary_cookies'   => $vary,
				'cache'          => $cache,
			]
		);
		$adapter   = new VaryRecordingAdapter();
		$container = new Container();
		$container->instance( TagBuilder::class, new TagBuilder( 'itb' ) );
		$container->instance( CacheAdapter::class, $adapter );
		$container->instance( NonceRefresh::class, new NonceRefresh( 'https://x.test/itb-nonce.js', 'https://x.test/wp-json/itb/v1/nonces' ) );
		$this->hooks = [];
		Functions\when( 'add_action' )->alias(
			function ( string $hook, mixed $callback, int $priority = 10 ): bool {
				$this->hooks[] = [ $hook, $callback, $priority ];
				return true;
			}
		);
		Functions\when( 'add_filter' )->justReturn( true );

		( new CacheModule() )->register( $container, new RequestContext( RequestType::FrontendHtml, '', '/', 'GET' ) );
		$emit = null;
		foreach ( $this->hooks as [ $hook, $callback, $priority ] ) {
			if ( 'template_redirect' === $hook && 99999 === $priority ) {
				$emit = $callback;
			}
		}
		$this->assertIsArray( $emit );
		$this->assertInstanceOf( HeaderEmitter::class, $emit[0] );
		return [ $emit[0], $adapter ];
	}

	/**
	 * @return list<string>
	 */
	private static function setVaryCookies( HeaderEmitter $emitter ): array {
		$value = ( new \ReflectionProperty( HeaderEmitter::class, 'setVaryCookies' ) )->getValue( $emitter );
		self::assertIsArray( $value );
		return $value;
	}

	public function test_module_sends_vary_cookies_only_to_the_edge(): void {
		[ $emitter, $adapter ] = $this->moduleEmitter( [ self::STORE, 'ts_estado' ], [ 'mode' => 'sync' ] );

		$_COOKIE = [ self::STORE => '548' ];
		$emitter->emit();
		$this->assertSame( [ 'itb-all', 'itb-home' ], $adapter->tags, 'la cookie de tienda ya no deja la copia del servidor sin tags' );
		$this->assertContains( 'wp_footer', array_column( $this->hooks, 0 ), 'y arranca el refresco de nonces' );
		$this->assertSame( [], $adapter->noCache );
		$this->assertSame( 'vary_cookie', $emitter->edgeVerdict()['reason'] );
		$this->assertSame( [ self::STORE, 'ts_estado' ], self::setVaryCookies( $emitter ), 'y las vigila al crearse' );
	}

	public function test_module_watches_every_vary_cookie_with_variants(): void {
		[ $emitter ] = $this->moduleEmitter(
			[ self::STORE, 'ts_estado', 'pll_*' ],
			[
				'mode'          => 'headers',
				'edge_variants' => true,
			]
		);

		$_COOKIE = [ self::STORE => '548' ];
		$emitter->emit();
		$this->assertTrue( $emitter->edgeVerdict()['cacheable'], 'con variantes, la de nombre exacto va en la llave del edge' );
		$this->assertSame( [ self::STORE, 'ts_estado', 'pll_' ], self::setVaryCookies( $emitter ), 'pero el plugin de caché separa sus copias por todas' );
	}

	public function test_first_visit_that_creates_the_store_cookie_is_not_stored(): void {
		$this->prepared = [
			'Set-Cookie: ts_tienda=548; path=/',
			'Set-Cookie: wcmlim_selected_location=15; Max-Age=2592000; path=/',
			'Set-Cookie: wcmlim_selected_location_termid=548; Max-Age=2592000; path=/',
			'Set-Cookie: _fbp=fb.1.2.3; path=/',
		];
		[ $emitter, $adapter, $nonces ] = $this->emit( [] );

		$this->assertSame( 'set_cookie', $emitter->verdict()['reason'] );
		$this->assertSame( [ 'vary_cookie_set: wcmlim_selected_location' ], $adapter->noCache, 'LiteSpeed no la guarda como la copia de la tienda' );
		$this->assertSame( [], $adapter->tags );
		$this->assertFalse( $nonces );
		$this->assertFalse( $emitter->edgeVerdict()['cacheable'] );

		$emitter->lateCheck();
		$this->assertCount( 1, $adapter->noCache, 'una sola vez' );
	}

	public function test_returning_visitor_with_the_same_value_is_not_blocked(): void {
		// Un plugin que renueva la caducidad con el mismo valor.
		$this->prepared = [ 'Set-Cookie: wcmlim_selected_location_termid=548; Max-Age=2592000; path=/' ];
		[ $emitter, $adapter ] = $this->emit( [ self::STORE => '548' ] );

		$this->assertSame( 'set_cookie', $emitter->verdict()['reason'], 'como antes: con Set-Cookie no es cacheable para nosotros' );
		$this->assertSame( [], $adapter->noCache );
		$emitter->lateCheck();
		$this->assertSame( [], $adapter->noCache );
	}

	public function test_changing_the_store_is_not_stored(): void {
		$this->prepared = [ 'Set-Cookie: wcmlim_selected_location_termid=612; path=/' ];
		[ , $adapter ] = $this->emit( [ self::STORE => '548' ] );

		$this->assertSame( [ 'vary_cookie_set: wcmlim_selected_location_termid' ], $adapter->noCache );
	}

	public function test_other_cookies_do_not_block(): void {
		$this->prepared = [ 'Set-Cookie: ts_tienda=548; path=/', 'Set-Cookie: ts_tienda_src=auto; path=/' ];
		[ $emitter, $adapter ] = $this->emit( [] );

		$this->assertSame( 'set_cookie', $emitter->verdict()['reason'] );
		$this->assertSame( [], $adapter->noCache, 'solo las cookies de variación; con las demás, como antes' );
	}

	public function test_store_cookie_created_during_render(): void {
		$this->prepared = [ 'Set-Cookie: ts_tienda=548; path=/' ];
		[ $emitter, $adapter ] = $this->emit( [] );
		$this->assertSame( [], $adapter->noCache );

		$this->prepared[] = 'Set-Cookie: wcmlim_selected_location_termid=548; path=/';
		$emitter->lateCheck();
		$this->assertSame( [ 'vary_cookie_set: wcmlim_selected_location_termid' ], $adapter->noCache );
	}

	public function test_late_set_cookie_on_a_cacheable_page_keeps_its_reason(): void {
		[ $emitter, $adapter ] = $this->emit( [] );
		$this->assertTrue( $emitter->verdict()['cacheable'] );

		$this->prepared = [ 'Set-Cookie: wcmlim_selected_location_termid=548; path=/' ];
		$emitter->lateCheck();
		$this->assertSame( [ 'set_cookie' ], $adapter->noCache, 'cualquier Set-Cookie tardío ya lo cubría' );
		$this->assertSame( 'set_cookie', $emitter->verdict()['reason'] );
		$this->assertFalse( $emitter->edgeVerdict()['cacheable'] );
	}

	public function test_headers_already_sent_cannot_be_fixed(): void {
		$this->prepared = null;
		[ $emitter, $adapter ] = $this->emit( [] );
		$emitter->lateCheck();

		$this->assertSame( [], $adapter->noCache );
		$this->assertTrue( $emitter->verdict()['cacheable'], 'sin cabeceras que revisar, el veredicto no cambia' );
	}

	public function test_changed_vary_cookie(): void {
		$vary = [ 'wcmlim_selected_location', 'pll_', 'my.cookie' ];
		$past = 'expires=Thu, 01 Jan 1970 00:00:01 GMT';
		$cases = [
			'crea'                          => [ [ 'Set-Cookie: pll_language=es; path=/' ], [], 'pll_language' ],
			'mismo valor'                   => [ [ 'Set-Cookie: pll_language=es; path=/' ], [ 'pll_language' => 'es' ], null ],
			'cambia'                        => [ [ 'Set-Cookie: pll_language=en' ], [ 'pll_language' => 'es' ], 'pll_language' ],
			'codificada'                    => [ [ 'Set-Cookie: pll_language=a%20b' ], [ 'pll_language' => 'a b' ], null ],
			'con +'                         => [ [ 'Set-Cookie: pll_language=a+b' ], [ 'pll_language' => 'a b' ], null ],
			'cruda'                         => [ [ 'Set-Cookie: pll_language=a+b' ], [ 'pll_language' => 'a+b' ], null ],
			'borra la que tiene'            => [ [ "Set-Cookie: pll_language=deleted; $past; Max-Age=0" ], [ 'pll_language' => 'es' ], 'pll_language' ],
			'borra la que no tiene'         => [ [ "Set-Cookie: pll_language=deleted; $past; Max-Age=0" ], [], null ],
			'Expires en el pasado'          => [ [ "Set-Cookie: pll_language=es; $past" ], [ 'pll_language' => 'es' ], 'pll_language' ],
			'Max-Age manda sobre Expires'   => [ [ "Set-Cookie: pll_language=es; $past; Max-Age=60" ], [], 'pll_language' ],
			'Max-Age negativo'              => [ [ 'Set-Cookie: pll_language=es; Max-Age=-1' ], [ 'pll_language' => 'es' ], 'pll_language' ],
			'vale la última'                => [ [ 'Set-Cookie: pll_language=en', 'Set-Cookie: pll_language=es' ], [ 'pll_language' => 'es' ], null ],
			'nombre con punto en $_COOKIE'  => [ [ 'Set-Cookie: my.cookie=1' ], [ 'my_cookie' => '1' ], null ],
			'nombre con punto, nueva'       => [ [ 'Set-Cookie: my.cookie=1' ], [], 'my.cookie' ],
			'minúsculas'                    => [ [ 'set-cookie: pll_language=en' ], [], 'pll_language' ],
			'otra cookie'                   => [ [ 'Set-Cookie: ts_tienda=1', 'Content-Type: text/html' ], [], null ],
			'valor que no es texto'         => [ [ 'Set-Cookie: pll_language=x' ], [ 'pll_language' => [ 'x' ] ], 'pll_language' ],
			'sin valor'                     => [ [ 'Set-Cookie: pll_language' ], [ 'pll_language' => '' ], null ],
			'nombre numérico (no es de variación)' => [ [ 'Set-Cookie: 123=1' ], [], null ],
		];
		foreach ( $cases as $label => [ $headers, $cookies, $expected ] ) {
			$this->assertSame( $expected, HeaderEmitter::changedVaryCookie( $headers, $cookies, $vary ), $label );
		}
		$this->assertNull( HeaderEmitter::changedVaryCookie( [ 'Set-Cookie: pll_language=es' ], [], [] ), 'sin cookies de variación' );
		$this->assertSame( '123', HeaderEmitter::changedVaryCookie( [ 'Set-Cookie: 123=1' ], [], [ '12' ] ), 'un nombre numérico sigue siendo texto' );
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
