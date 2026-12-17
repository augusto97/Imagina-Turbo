<?php
/**
 * 0.30.0: límite de intentos de inicio de sesión y contadores sin base de datos.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Core\Config\ConfigCompiler;
use ImaginaTurbo\Core\Container;
use ImaginaTurbo\Core\Events\EventLog;
use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Core\Safety\DataFile;
use ImaginaTurbo\Modules\Shield\LoginGuard;
use ImaginaTurbo\Modules\Shield\ShieldModule;
use ImaginaTurbo\Repository\EventRepository;
use ImaginaTurbo\Support\Throttle;

require_once __DIR__ . '/Stubs/WpErrors.php';

final class LoginGuardTest extends TestCase {

	/** @var list<array<string, mixed>> */
	private array $events = [];

	/** @var array<mixed> */
	private array $server = [];

	protected function setUp(): void {
		parent::setUp();
		Runtime::$dataDir   = $this->tmp;
		Throttle::$fileOnly = true;
		Throttle::$now      = 1_000_000;
		$this->server       = $_SERVER;
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_lostpassword_url' )->justReturn( 'https://ejemplo.com/wp-login.php?action=lostpassword' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	protected function tearDown(): void {
		$_SERVER            = $this->server;
		Throttle::$fileOnly = false;
		Throttle::$now      = null;
		parent::tearDown();
	}

	public function test_throttle_counts_per_window_and_expires(): void {
		$this->assertSame(
			[
				900   => 1,
				86400 => 1,
			],
			Throttle::add( 'login', '203.0.113.9', [ 900, 86400 ] )
		);
		$this->assertSame(
			[
				900   => 2,
				86400 => 2,
			],
			Throttle::add( 'login', '203.0.113.9', [ 900, 86400 ] )
		);
		$this->assertSame(
			[
				900   => 0,
				86400 => 0,
			],
			Throttle::count( 'login', '198.51.100.1', [ 900, 86400 ] )
		);
		// La ventana corta empieza con el primer fallo y vence sola; la larga sigue contando.
		Throttle::$now += 901;
		$this->assertSame(
			[
				900   => 0,
				86400 => 2,
			],
			Throttle::count( 'login', '203.0.113.9', [ 900, 86400 ] )
		);
		$this->assertSame(
			[
				900   => 1,
				86400 => 3,
			],
			Throttle::add( 'login', '203.0.113.9', [ 900, 86400 ] )
		);
		Throttle::$now += 86400;
		$this->assertSame(
			[
				900   => 0,
				86400 => 0,
			],
			Throttle::count( 'login', '203.0.113.9', [ 900, 86400 ] )
		);
		// Un scope que no es solo letras no escribe nada.
		$this->assertSame( [ 900 => 0 ], Throttle::add( '../x', 'a', [ 900 ] ) );
		$this->assertFileDoesNotExist( $this->tmp . '/throttle-../x.php' );
		// El archivo lleva la guarda (no se ejecuta si alguien lo pide por la web).
		$this->assertStringStartsWith( '<?php', (string) file_get_contents( $this->tmp . '/throttle-login.php' ) );
	}

	public function test_throttle_file_is_capped(): void {
		for ( $i = 0; $i < Throttle::MAX_ENTRIES + 20; $i++ ) {
			Throttle::$now = 1_000_000 + $i;
			Throttle::add( 'cap', 'ip' . $i, [ 86400 ] );
		}
		$data = json_decode( DataFile::strip( (string) file_get_contents( $this->tmp . '/throttle-cap.php' ) ), true );
		$this->assertIsArray( $data );
		$this->assertCount( Throttle::MAX_ENTRIES, $data );
		// Se quedan las más recientes; lo que vence la ventana más larga se borra antes.
		$this->assertSame( [ 86400 => 1 ], Throttle::count( 'cap', 'ip' . ( Throttle::MAX_ENTRIES + 19 ), [ 86400 ] ) );
		$this->assertSame( [ 86400 => 0 ], Throttle::count( 'cap', 'ip0', [ 86400 ] ) );
		Throttle::$now += 86400;
		Throttle::add( 'cap', 'nueva', [ 86400 ] );
		$this->assertCount( 1, (array) json_decode( DataFile::strip( (string) file_get_contents( $this->tmp . '/throttle-cap.php' ) ), true ) );
	}

	public function test_throttle_keeps_longer_windows_of_other_keys(): void {
		Throttle::add( 'mix', 'hora', [ 3600 ] );
		Throttle::$now += 120;
		Throttle::add( 'mix', 'minuto', [ 60 ] );
		$this->assertSame( [ 3600 => 1 ], Throttle::count( 'mix', 'hora', [ 3600 ] ), 'una clave de un minuto no borra la de una hora' );
	}

	public function test_client_key_skips_private_ips_and_groups_ipv6(): void {
		$this->assertSame( '203.0.113.9', LoginGuard::clientKey( [ 'REMOTE_ADDR' => '203.0.113.9' ], [] ) );
		$this->assertSame( '', LoginGuard::clientKey( [ 'REMOTE_ADDR' => '127.0.0.1' ], [] ) );
		$this->assertSame( '', LoginGuard::clientKey( [ 'REMOTE_ADDR' => '10.0.0.4' ], [] ) );
		$this->assertSame( '', LoginGuard::clientKey( [ 'REMOTE_ADDR' => '::1' ], [] ) );
		$this->assertSame( '', LoginGuard::clientKey( [ 'REMOTE_ADDR' => '::ffff:192.168.1.5' ], [] ) );
		$this->assertSame( '', LoginGuard::clientKey( [], [] ) );
		$this->assertSame( '203.0.113.9', LoginGuard::clientKey( [ 'REMOTE_ADDR' => '::ffff:203.0.113.9' ], [] ) );
		$this->assertSame(
			LoginGuard::clientKey( [ 'REMOTE_ADDR' => '2a01:4f8:1:2::1' ], [] ),
			LoginGuard::clientKey( [ 'REMOTE_ADDR' => '2a01:4f8:1:2:ffff::9' ], [] )
		);
		// Detrás de Cloudflare cuenta la IP del visitante, no la del proxy; un encabezado falso no vale.
		$this->assertSame(
			'198.51.100.7',
			LoginGuard::clientKey(
				[
					'REMOTE_ADDR'           => '173.245.48.10',
					'HTTP_CF_CONNECTING_IP' => '198.51.100.7',
				],
				[]
			)
		);
		$this->assertSame(
			'203.0.113.9',
			LoginGuard::clientKey(
				[
					'REMOTE_ADDR'           => '203.0.113.9',
					'HTTP_CF_CONNECTING_IP' => '198.51.100.7',
				],
				[]
			)
		);
	}

	public function test_locks_after_n_failures_without_checking_the_password(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$guard                  = $this->guard( 3 );
		$user                   = new \WP_User();
		$this->assertSame( $user, $guard->beforePassword( $user ) );
		$guard->failed( 'admin', new \WP_Error( 'incorrect_password', 'x' ) );
		$guard->failed( 'admin', new \WP_Error( 'invalid_username', 'x' ) );
		$this->assertSame( [], $this->events );
		$guard->failed( 'admin', new \WP_Error( 'incorrect_password', 'x' ) );
		$this->assertCount( 1, $this->events );
		$this->assertSame( 'login_locked', $this->events[0]['type'] );

		// Otra petición de la misma IP: bloqueada antes del hash y también por el respaldo.
		$next = $this->guard( 3 );
		$this->assertSame( LoginGuard::CODE, $next->beforePassword( $user )->get_error_code() );
		$this->assertSame( LoginGuard::CODE, $next->backstop( $user )->get_error_code() );
		$this->assertSame( LoginGuard::CODE, $next->backstop( new \WP_Error( 'invalid_username', 'x' ) )->get_error_code() );
		$this->assertNull( $next->backstop( null ) );
		$this->assertFalse( $next->applicationPasswords( true ) );
		// Los fallos del propio bloqueo no alargan la espera.
		$next->failed( 'admin', LoginGuard::error() );
		$this->assertSame( 3, Throttle::count( 'login', '203.0.113.9', [ LoginGuard::SHORT ] )[ LoginGuard::SHORT ] );

		// Otra IP sigue igual; pasada la ventana, la misma también.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
		$this->assertSame( $user, $this->guard( 3 )->beforePassword( $user ) );
		$this->assertTrue( $this->guard( 3 )->applicationPasswords( true ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		Throttle::$now         += LoginGuard::SHORT;
		$this->assertSame( $user, $this->guard( 3 )->beforePassword( $user ) );
	}

	public function test_long_window_and_log_once(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 15; $i++ ) {
			Throttle::$now += 301;
			$this->guard( 3 )->failed();
			if ( 0 === $i % 3 ) {
				// Cada tres fallos pasa la ventana corta; la larga (5×3 = 15) acaba bloqueando.
				Throttle::$now += LoginGuard::SHORT;
			}
		}
		$this->assertTrue( LoginGuard::lockedFor( '203.0.113.9', 3 ) );
		$this->assertFalse( LoginGuard::lockedFor( '', 3 ) );
		// Una IP privada nunca se cuenta.
		$_SERVER['REMOTE_ADDR'] = '192.168.0.2';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->guard( 3 )->failed();
		}
		$this->assertSame( $user = new \WP_User(), $this->guard( 3 )->beforePassword( $user ) );
		// Varios bloqueos en 15 minutos: un solo registro.
		$before = count( $this->events );
		foreach ( [ '198.51.100.1', '198.51.100.2' ] as $ip ) {
			$_SERVER['REMOTE_ADDR'] = $ip;
			for ( $i = 0; $i < 3; $i++ ) {
				$this->guard( 3 )->failed();
			}
		}
		$this->assertLessThanOrEqual( $before + 1, count( $this->events ) );
	}

	public function test_generic_errors_keep_codes(): void {
		$url = 'https://ejemplo.com/wp-login.php?action=lostpassword';
		foreach ( LoginGuard::GENERIC_CODES as $code ) {
			$out = LoginGuard::generic( new \WP_Error( $code, 'El usuario <strong>admin</strong> no está registrado.' ), $url );
			$this->assertSame( $code, $out->get_error_code() );
			$this->assertStringNotContainsString( 'admin', $out->get_error_message() );
			$this->assertStringContainsString( $url, $out->get_error_message() );
		}
		$other = new \WP_Error( 'wfls_twofactor_required', 'Código' );
		$this->assertSame( $other, LoginGuard::generic( $other, $url ) );
		$two = new \WP_Error( 'incorrect_password', 'a' );
		$two->add( 'turnstile', 'b' );
		$this->assertSame( $two, LoginGuard::generic( $two, $url ) );
		$this->assertSame( 'x', $this->guard( 3 )->genericErrors( 'x' ) );
	}

	public function test_lost_password_requests_count_and_lock(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 3; $i++ ) {
			$errors = new \WP_Error();
			$this->guard( 3 )->lostPassword( $errors );
			$this->assertFalse( $errors->has_errors() );
		}
		$errors = new \WP_Error();
		$this->guard( 3 )->lostPassword( $errors );
		$this->assertSame( [ LoginGuard::CODE ], $errors->get_error_codes() );
	}

	public function test_lost_password_from_admin_session_is_not_counted(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		for ( $i = 0; $i < 5; $i++ ) {
			$errors = new \WP_Error();
			$this->guard( 3 )->lostPassword( $errors );
			$this->assertFalse( $errors->has_errors() );
		}
		$this->assertSame( 0, Throttle::count( 'login', '203.0.113.9', [ LoginGuard::SHORT ] )[ LoginGuard::SHORT ] );
	}

	public function test_only_requests_that_can_log_in_load_the_guard(): void {
		$this->assertFalse( ShieldModule::authAttempt( [ 'REQUEST_METHOD' => 'GET' ] ) );
		$this->assertFalse( ShieldModule::authAttempt( [] ) );
		$this->assertTrue( ShieldModule::authAttempt( [ 'REQUEST_METHOD' => 'POST' ] ) );
		$this->assertTrue( ShieldModule::authAttempt( [ 'REQUEST_METHOD' => 'put' ] ) );
		$this->assertTrue(
			ShieldModule::authAttempt(
				[
					'REQUEST_METHOD' => 'GET',
					'PHP_AUTH_USER'  => 'a',
				]
			)
		);
		$this->assertTrue(
			ShieldModule::authAttempt(
				[
					'REQUEST_METHOD'     => 'GET',
					'HTTP_AUTHORIZATION' => 'Basic x',
				]
			)
		);
	}

	public function test_pingbacks_are_removed_when_xmlrpc_stays_open(): void {
		$methods = ShieldModule::withoutPingbacks(
			[
				'wp.getUsersBlogs'                 => 'x',
				'pingback.ping'                    => 'x',
				'pingback.extensions.getPingbacks' => 'x',
			]
		);
		$this->assertSame( [ 'wp.getUsersBlogs' => 'x' ], $methods );
		$this->assertSame( 'x', ShieldModule::withoutPingbacks( 'x' ) );
	}

	public function test_other_login_limiters_take_over(): void {
		$this->assertSame( 'Wordfence', ConfigCompiler::loginLimiter( [ 'akismet/akismet.php', 'wordfence/wordfence.php' ] ) );
		$this->assertSame( 'Limit Login Attempts Reloaded', ConfigCompiler::loginLimiter( [ 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php' ] ) );
		$this->assertSame( '', ConfigCompiler::loginLimiter( [ 'woocommerce/woocommerce.php', 'wordfence-login-security/wordfence-login-security.php' ] ) );
	}

	private function guard( int $attempts ): LoginGuard {
		$wpdb            = \Mockery::mock( \wpdb::class );
		$wpdb->prefix    = 'wp_';
		$wpdb->insert_id = 1;
		$wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( string $table, array $row ): int {
				$this->events[] = $row;
				return 1;
			}
		);
		$container = new Container();
		$container->instance( EventLog::class, new EventLog( new EventRepository( $wpdb ) ) );
		return new LoginGuard( $container, $attempts );
	}
}
