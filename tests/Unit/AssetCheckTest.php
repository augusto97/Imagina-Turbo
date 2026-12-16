<?php
/**
 * 0.26.0: recursos del sitio que no cargan y firewall 8G que bloquea archivos de caché.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Core\Environment\AssetCheck;

final class AssetCheckTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = [];

	/** El bloque 8G:[REQUEST URI] de la v1.5 (la línea con las firmas hexadecimales). */
	private const EIGHT_G = "# 8G FIREWALL v1.5 20250927\n# 8G:[REQUEST URI]\n<IfModule mod_rewrite.c>\n\tRewriteCond %{REQUEST_URI} (@md5|00.temp00|0byte|0d4y|0day|0xor|wso1337|1h6j5|3xp|40dd1d|4price|70bex?|a57bze893) [NC,OR]\n\tRewriteCond %{REQUEST_URI} (sym403|telerik) [NC]\n\tRewriteRule .* - [F]\n</IfModule>\n";

	protected function setUp(): void {
		parent::setUp();
		$this->options = [];
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $component = -1 ) => parse_url( $url, $component ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
	}

	public function test_extracts_own_css_js_and_images(): void {
		$html   = <<<'HTML'
<link rel='stylesheet' id='a' href='https://mujeron.pe/wp-content/litespeed/css/0f1e70be2c3d4e5f60718293a4b5c6d7.css?ver=1' media='all' />
<link rel="preload" as="style" href="/wp-content/themes/t/style.css?a=1&amp;b=2">
<link rel="preload" as="font" href="/wp-content/fonts/x.woff2" crossorigin>
<link rel="preconnect" href="https://fonts.gstatic.com">
<script src="//mujeron.pe/wp-includes/js/jquery/jquery.min.js?ver=3.7.1" defer></script>
<script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>
<script data-src="/wp-content/plugins/x/delay.js" type="litespeed/javascript"></script>
<script>var inline = 1;</script>
<img src="data:image/svg+xml;base64,AAAA" data-src="/wp-content/uploads/2026/01/a.webp" alt="">
<img src=/wp-content/uploads/b.jpg alt=b>
<img src="https://cdn.otro.com/c.jpg">
<link rel="stylesheet" href="/wp-content/themes/t/style.css?a=1&amp;b=2">
HTML;
		$assets = AssetCheck::extract( $html, 'https://mujeron.pe/producto/x/', 'mujeron.pe' );
		$this->assertSame(
			[
				[ 'https://mujeron.pe/wp-content/litespeed/css/0f1e70be2c3d4e5f60718293a4b5c6d7.css?ver=1', 'css' ],
				[ 'https://mujeron.pe/wp-content/themes/t/style.css?a=1&b=2', 'css' ],
				[ 'https://mujeron.pe/wp-includes/js/jquery/jquery.min.js?ver=3.7.1', 'js' ],
				[ 'https://mujeron.pe/wp-content/plugins/x/delay.js', 'js' ],
				[ 'https://mujeron.pe/wp-content/uploads/2026/01/a.webp', 'img' ],
				[ 'https://mujeron.pe/wp-content/uploads/b.jpg', 'img' ],
			],
			array_map( static fn( array $a ): array => [ $a['url'], $a['type'] ], $assets ),
			'del mismo dominio, sin repetir, con &amp; decodificado; fuentes, data: y otros dominios fuera'
		);
	}

	public function test_classify_and_probe(): void {
		foreach ( [ 200 => 'ok', 304 => 'ok', 301 => 'ok', 401 => 'blocked', 403 => 'blocked', 404 => 'missing', 410 => 'missing', 500 => 'error', 429 => 'error', 0 => 'error' ] as $code => $kind ) {
			$this->assertSame( $kind, AssetCheck::classify( $code ), (string) $code );
		}
		foreach ( AssetCheck::SIGNATURES as $signature ) {
			$hash = AssetCheck::hashWith( $signature );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $hash );
			$this->assertStringContainsString( $signature, $hash );
			$this->assertSame( 1, preg_match( '/(40dd1d|70bex?)/i', $hash ), 'la firma del 8G coincide con el nombre de prueba' );
		}
		$this->assertSame( 0, preg_match( '/(40dd1d|70bex?)/i', str_repeat( '0', 32 ) ), 'el nombre neutro no' );
		$this->assertTrue( AssetCheck::probeBlocked( 404, [ '70be' => 403, '40dd1d' => 403 ] ) );
		$this->assertTrue( AssetCheck::probeBlocked( 404, [ '70be' => 403, '40dd1d' => 404 ] ) );
		$this->assertFalse( AssetCheck::probeBlocked( 404, [ '70be' => 404, '40dd1d' => 404 ] ) );
		$this->assertFalse( AssetCheck::probeBlocked( 403, [ '70be' => 403, '40dd1d' => 403 ] ), 'si todo da 403 no son las firmas' );
		$this->assertFalse( AssetCheck::probeBlocked( 0, [ '70be' => 403 ] ), 'sin conexión no se concluye nada' );
		$paths = AssetCheck::probePaths( '/wp-content' );
		$this->assertSame( '/wp-content/litespeed/css/%s.css', $paths['litespeed'][1] );
		$this->assertArrayHasKey( 'autoptimize', $paths );
		$this->assertArrayHasKey( 'wp_rocket', $paths );
	}

	public function test_eight_g_detection_and_exception_line(): void {
		$this->assertSame( [ 'found' => false, 'exception' => false ], AssetCheck::eightG( "# BEGIN WordPress\nRewriteEngine On\n" ) );
		$this->assertSame( [ 'found' => true, 'exception' => false ], AssetCheck::eightG( self::EIGHT_G ) );

		$line = AssetCheck::exceptionLine( '/wp-content' );
		$this->assertSame( 'RewriteCond %{REQUEST_URI} !^/wp-content/(litespeed|cache)/.+\.(css|js)$ [NC]', $line );
		$this->assertSame( 'RewriteCond %{REQUEST_URI} !^/tienda/wp-content/(litespeed|cache)/.+\.(css|js)$ [NC]', AssetCheck::exceptionLine( '/tienda/wp-content/' ), 'WordPress en una subcarpeta' );
		$fixed = str_replace( "<IfModule mod_rewrite.c>\n", "<IfModule mod_rewrite.c>\n\t" . $line . "\n", self::EIGHT_G );
		$this->assertSame( [ 'found' => true, 'exception' => true ], AssetCheck::eightG( $fixed ) );
		$this->assertTrue( AssetCheck::eightG( str_replace( $line, 'RewriteCond %{REQUEST_URI} !^/wp-content/litespeed/(css|js)/[a-f0-9]{32}\.(css|js)$ [NC]', $fixed ) )['exception'], 'la línea que usaron en mujeron.pe también cuenta' );

		// Lo que hace el servidor: se bloquea si NO es una excepción Y coincide una firma.
		preg_match( '/!\^(\S+) \[NC\]$/', $line, $m );
		$blocked = static fn( string $uri ): bool => 1 !== preg_match( '#^' . str_replace( '\.(css|js)$', '\.(css|js)$', $m[1] ) . '#i', $uri ) && 1 === preg_match( '/(40dd1d|70bex?)/i', $uri );
		$this->assertFalse( $blocked( '/wp-content/litespeed/css/0f1e70be2c3d4e5f60718293a4b5c6d7.css' ), 'LiteSpeed' );
		$this->assertFalse( $blocked( '/wp-content/litespeed/js/40dd1d2c3d4e5f60718293a4b5c6d7aa.js' ) );
		$this->assertFalse( $blocked( '/wp-content/cache/autoptimize/css/autoptimize_0f1e70be2c3d4e5f60718293a4b5c6d7.css' ), 'Autoptimize' );
		$this->assertFalse( $blocked( '/wp-content/cache/min/1/wp-content/themes/t/style-70be.css' ), 'WP Rocket' );
		$this->assertTrue( $blocked( '/wp-content/plugins/x/70be.php' ), 'fuera de las carpetas de caché, el 8G sigue bloqueando' );
		$this->assertTrue( $blocked( '/wp-content/litespeed/css/70be.php' ), 'y un .php nunca es excepción' );
	}

	public function test_alerts(): void {
		$now = 1800000000;
		$this->assertSame( [], AssetCheck::alerts( null, $now ) );
		$report = [
			'at'       => $now - 3600,
			'failures' => [],
			'firewall' => [ 'blocked' => false ],
		];
		$this->assertSame( [], AssetCheck::alerts( $report, $now ) );

		$report['firewall']['blocked'] = true;
		$report['failures']            = [
			[
				'url'    => 'https://mujeron.pe/wp-content/litespeed/css/0f1e70be.css',
				'type'   => 'css',
				'status' => 403,
				'kind'   => 'blocked',
				'pages'  => [ 'Portada' ],
			],
			[
				'url'    => 'https://mujeron.pe/wp-content/uploads/a.jpg',
				'type'   => 'img',
				'status' => 404,
				'kind'   => 'missing',
				'pages'  => [ 'Producto' ],
			],
		];
		$alerts                        = AssetCheck::alerts( $report, $now );
		$this->assertSame( [ [ 'error', 'asset_firewall' ], [ 'error', 'asset_broken' ] ], array_map( static fn( array $a ): array => [ $a['level'], $a['code'] ], $alerts ) );
		$this->assertStringContainsString( '«70be» o «40dd1d»', $alerts[0]['message'] );
		$this->assertStringContainsString( '2 archivos del propio sitio no cargan', $alerts[1]['message'] );
		$this->assertStringContainsString( '1 bloqueado (403', $alerts[1]['message'] );
		$this->assertStringContainsString( '1 no existe (404)', $alerts[1]['message'] );
		$this->assertStringContainsString( 'CSS o JS', $alerts[1]['message'] );

		// Solo imágenes que faltan: aviso, no error.
		$images = [
			'at'       => $now - 60,
			'failures' => [ $report['failures'][1] ],
			'firewall' => [ 'blocked' => false ],
		];
		$this->assertSame( 'warning', AssetCheck::alerts( $images, $now )[0]['level'] );
		$this->assertStringNotContainsString( 'CSS o JS', AssetCheck::alerts( $images, $now )[0]['message'] );
		$this->assertSame( [], AssetCheck::alerts( [ 'at' => $now - 4 * 86400 ] + $images, $now ), 'un informe viejo ya no avisa' );
	}

	public function test_cloudflare_beacon(): void {
		$injected = "<script defer src='https://static.cloudflareinsights.com/beacon.min.js' data-cf-beacon='{\"token\": \"abc\"}'></script>";
		$this->assertTrue( AssetCheck::hasCloudflareBeacon( '<html><body>x' . $injected . '</body></html>' ) );
		$this->assertTrue( AssetCheck::hasCloudflareBeacon( '<script data-cf-beacon=\'{"token":"x"}\' src="/cdn-cgi/x.js"></script>' ), 'el atributo basta' );
		$this->assertFalse( AssetCheck::hasCloudflareBeacon( '<script src="/wp-content/plugins/x/a.js"></script>' ) );
		$this->assertFalse( AssetCheck::hasCloudflareBeacon( '<p>static.cloudflareinsights.com/beacon.min.js</p>' ), 'un texto que lo menciona no es el script' );

		$now    = 1800000000;
		$report = [
			'at'        => $now - 60,
			'failures'  => [],
			'firewall'  => [ 'blocked' => false ],
			'cf_beacon' => true,
		];
		$alerts = AssetCheck::alerts( $report, $now );
		$this->assertSame( [ [ 'info', 'cf_beacon' ] ], array_map( static fn( array $a ): array => [ $a['level'], $a['code'] ], $alerts ) );
		$this->assertStringContainsString( 'Manage site', $alerts[0]['message'] );
		$this->assertStringContainsString( 'Enable with JS Snippet installation', $alerts[0]['message'] );
		$report['cf_beacon'] = false;
		$this->assertSame( [], AssetCheck::alerts( $report, $now ) );
	}

	public function test_run_finds_the_blocked_litespeed_css(): void {
		// mujeron.pe: el CSS combinado con «70be» en el nombre da 403, una imagen 404 y el resto bien.
		$blockedCss = 'https://mujeron.pe/wp-content/litespeed/css/0f1e70be2c3d4e5f60718293a4b5c6d7.css?ver=a';
		$html       = '<link rel="stylesheet" href="' . $blockedCss . '"><link rel="stylesheet" href="/wp-content/litespeed/css/11112222333344445555666677778888.css"><script src="/wp-content/litespeed/js/aaaabbbbccccddddeeeeffff00001111.js"></script><img src="/wp-content/uploads/falta.jpg">';
		$requests   = [];
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://mujeron.pe' . $path );
		Functions\when( 'content_url' )->justReturn( 'https://mujeron.pe/wp-content' );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( array $r ): int => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => $r['body'] );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'wp_remote_get' )->alias(
			static function ( string $url, array $args ) use ( $html, &$requests ): array {
				$requests[] = [ $url, $args['user-agent'] ];
				$path       = (string) parse_url( $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				$code       = match ( true ) {
					'/' === $path || '/producto/x/' === $path => 200,
					1 === preg_match( '/(40dd1d|70bex?)/i', $path ) => 403, // El 8G.
					str_contains( $path, 'falta' ) || str_contains( $path, '00000000000000000000000000000000' ) || str_contains( $path, 'itb-check' ) => 404,
					default => 200,
				};
				return [
					'code' => $code,
					'body' => 200 === $code && ! str_contains( $path, '.' ) ? $html : '',
				];
			}
		);
		$report = AssetCheck::run(
			[
				[
					'label' => 'Portada',
					'url'   => '/',
				],
				[
					'label' => 'Producto',
					'url'   => '/producto/x/',
				],
			]
		);
		$this->assertSame( 4, $report['checked'], 'cuatro archivos distintos aunque aparezcan en dos páginas y dos dispositivos' );
		$this->assertSame( [ $blockedCss, 'https://mujeron.pe/wp-content/uploads/falta.jpg' ], array_column( $report['failures'], 'url' ), 'primero CSS y JS' );
		$this->assertSame( [ 'blocked', 'missing' ], array_column( $report['failures'], 'kind' ) );
		$this->assertContains( 'Portada (móvil)', $report['failures'][0]['pages'] );
		$this->assertCount( 4, $report['pages'], 'dos páginas en escritorio y móvil' );
		$this->assertStringContainsString( 'Mobile', $requests[1][1], 'la segunda visita es con un móvil' );
		$this->assertTrue( $report['firewall']['blocked'] );
		$this->assertTrue( $report['firewall']['probes'][0]['blocked'], 'LiteSpeed' );
		$this->assertSame( 404, $report['firewall']['probes'][0]['control'] );
		$this->assertFalse( $report['cf_beacon'] );
		$this->assertSame( $report, $this->options[ AssetCheck::OPTION ] );
		$this->assertSame( [ 'asset_firewall', 'asset_broken' ], array_column( AssetCheck::alerts( $report, time() ), 'code' ) );
	}
}
