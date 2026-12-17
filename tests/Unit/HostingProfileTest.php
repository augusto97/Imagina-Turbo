<?php
/**
 * 0.25.0: perfil de hosting compartido (detección, cron, loopback) y recalentado ante los límites.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Core\Environment\HostingProfile;
use ImaginaTurbo\Modules\CacheCoordinator\Warmer;
use ImaginaTurbo\Repository\PurgeQueueRepository;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

final class HostingProfileTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = [];

	/** @var list<array{id: int, kind: string, item: string}> */
	private array $queue = [];

	private int $nextId = 1;

	/** @var list<int> */
	private array $scheduled = [];

	protected function setUp(): void {
		parent::setUp();
		$this->options   = [];
		$this->queue     = [];
		$this->scheduled = [];
		Functions\when( 'get_option' )->alias( fn( string $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( int $at ): bool {
				$this->scheduled[] = $at - time();
				return true;
			}
		);
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( array $r ): int => (int) $r['response']['code'] );
	}

	/**
	 * @param array<string, mixed> $over Cambios.
	 * @return array{path: string, uname: string, open_basedir: string, disabled: list<string>, cloudlinux_file: bool, cpanel_dir: bool, memory_limit: string, max_execution_time: int}
	 */
	private static function facts( array $over = [] ): array {
		return array_merge(
			[
				'path'               => '/srv/www/sitio/',
				'uname'              => '6.1.0-13-amd64',
				'open_basedir'       => '',
				'disabled'           => [],
				'cloudlinux_file'    => false,
				'cpanel_dir'         => false,
				'memory_limit'       => '512M',
				'max_execution_time' => 0,
			],
			$over
		);
	}

	public function test_detection(): void {
		$vps = HostingProfile::evaluate( self::facts() );
		$this->assertFalse( $vps['shared'] );
		$this->assertSame( [ '', [], [] ], [ $vps['panel'], $vps['signals'], $vps['restrictions'] ] );

		$cpanel = HostingProfile::evaluate( self::facts( [ 'path' => '/home2/tienda/public_html/' ] ) );
		$this->assertSame( 'cpanel', $cpanel['panel'] );
		$this->assertTrue( $cpanel['shared'] );
		$this->assertTrue(
			HostingProfile::evaluate(
				self::facts(
					[
						'path'       => '/home/tienda/otra.com/',
						'cpanel_dir' => true,
					]
				)
			)['shared'],
			'dominio adicional fuera de public_html'
		);
		$this->assertSame( 'directadmin', HostingProfile::evaluate( self::facts( [ 'path' => '/home/user/domains/x.com/public_html/' ] ) )['panel'] );

		// Plesk, Cloudways y ServerAvatar no son compartidos por la ruta.
		$plesk = HostingProfile::evaluate( self::facts( [ 'path' => '/var/www/vhosts/x.com/httpdocs/' ] ) );
		$this->assertSame( [ 'plesk', false ], [ $plesk['panel'], $plesk['shared'] ] );
		$this->assertFalse( HostingProfile::evaluate( self::facts( [ 'path' => '/home/master/applications/abc/public_html/' ] ) )['shared'] );
		$this->assertFalse( HostingProfile::evaluate( self::facts( [ 'path' => '/home/sitio/apps/tienda/public_html/' ] ) )['shared'] );

		$lve = HostingProfile::evaluate( self::facts( [ 'uname' => '4.18.0-477.27.1.lve.el8.x86_64' ] ) );
		$this->assertTrue( $lve['cloudlinux'] && $lve['shared'] );
		$this->assertTrue( HostingProfile::evaluate( self::facts( [ 'cloudlinux_file' => true ] ) )['cloudlinux'] );

		$limits = HostingProfile::evaluate(
			self::facts(
				[
					'open_basedir'       => '/home/x:/tmp',
					'disabled'           => [ 'exec', 'sys_getloadavg', 'mail' ],
					'memory_limit'       => '128M',
					'max_execution_time' => 30,
				]
			)
		);
		$this->assertCount( 4, $limits['restrictions'] );
		$this->assertStringContainsString( 'sys_getloadavg, exec', $limits['restrictions'][1] );
		$this->assertStringNotContainsString( 'mail', $limits['restrictions'][1], 'solo las que usa el plugin' );
		$this->assertFalse( $limits['shared'], 'las restricciones solas no hacen compartido un servidor' );
		$this->assertCount( 0, HostingProfile::evaluate( self::facts( [ 'memory_limit' => '-1' ] ) )['restrictions'] );
		$this->assertCount( 0, HostingProfile::evaluate( self::facts( [ 'memory_limit' => '1G' ] ) )['restrictions'] );

		$this->assertSame( 'shared', HostingProfile::effective( 'auto', true ) );
		$this->assertSame( 'dedicated', HostingProfile::effective( 'auto', false ) );
		$this->assertSame( 'dedicated', HostingProfile::effective( 'dedicated', true ), 'el ajuste manual manda' );
		$this->assertSame( 'shared', HostingProfile::effective( 'shared', false ) );
	}

	public function test_cron_commands_and_alerts(): void {
		$cmd = HostingProfile::cronCommands( 'https://tienda.com/', '/home/t/public_html/' );
		$this->assertSame( '*/5 * * * * curl -fsS https://tienda.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1', $cmd['http'] );
		$this->assertSame( '*/5 * * * * cd /home/t/public_html && php -q wp-cron.php >/dev/null 2>&1', $cmd['php'] );
		$this->assertSame( '*/5 * * * * cd /home/t/public_html && wp cron event run --due-now --quiet >/dev/null 2>&1', $cmd['wp_cli'] );
		$this->assertStringContainsString( 'Trabajos de cron', HostingProfile::cronSteps( 'cpanel' ) );

		$now = 100000;
		$this->assertSame( [], HostingProfile::cronAlerts( false, false, 0, $now, $now, '' ), 'sin HTML en el edge, WP-Cron con visitas basta' );
		$visits = HostingProfile::cronAlerts( true, false, 0, $now, $now, 'cpanel' );
		$this->assertSame( 'cron_visits', $visits[0]['code'] );
		$this->assertStringContainsString( 'cPanel', $visits[0]['message'] );

		$this->assertSame( [], HostingProfile::cronAlerts( true, true, $now - 600, $now - 9000, $now, '' ), 'la tarea del sistema corre' );
		$stalled = HostingProfile::cronAlerts( false, true, $now - 2400, $now - 9000, $now, '' );
		$this->assertSame( [ 'error', 'cron_stalled' ], [ $stalled[0]['level'], $stalled[0]['code'] ] );
		$this->assertStringContainsString( '40 minutos', $stalled[0]['message'] );
		$this->assertStringContainsString( 'WP-CLI', $stalled[0]['message'], 'el aviso nombra también la variante con WP-CLI' );
		$this->assertSame( 'cron_stalled', HostingProfile::cronAlerts( false, true, 0, $now - 7200, $now, '' )[0]['code'], 'nunca se vio correr desde que se vigila' );
		$this->assertSame( [], HostingProfile::cronAlerts( false, true, 0, $now - 600, $now, '' ), 'se vigila desde hace poco' );
	}

	public function test_loopback_classification(): void {
		$s = static fn( string $id, int $code, array $headers = [], string $body = '', string $error = '' ): string => HostingProfile::classify( $id, $code, $headers, $body, $error )['status'];
		$this->assertSame( 'ok', $s( 'home', 200 ) );
		$this->assertSame( 'ok', $s( 'ajax', 400, [], '0' ), 'admin-ajax sin acción: WordPress respondió' );
		$this->assertSame( 'ok', $s( 'ajax', 400, [], '' ), 'Requests descarta el cuerpo «0»: llega vacío' );
		$this->assertSame( 'error', $s( 'ajax', 400, [], '<html>Bad Request</html>' ), 'un 400 con otra página no es admin-ajax' );
		$this->assertSame( 'error', $s( 'home', 400 ) );
		$this->assertSame( 'ok', $s( 'rest', 401, [], '{"code":"rest_cannot_access"}' ), 'la REST cerrada a anónimos también es WordPress' );
		$this->assertSame( 'auth', $s( 'home', 401 ) );
		$this->assertSame( 'connection', $s( 'home', 0, [], '', 'cURL error 7' ) );
		$this->assertStringContainsString( 'cURL error 7', HostingProfile::classify( 'home', 0, [], '', 'cURL error 7' )['message'] );
		$this->assertSame( 'redirect', $s( 'home', 301, [ 'location' => 'https://www.x.com/' ] ) );
		$this->assertSame( 'limit', $s( 'home', 508 ) );
		$this->assertSame( 'busy', $s( 'home', 503 ) );
		$this->assertSame( 'busy', $s( 'home', 429 ) );
		$this->assertSame( 'forbidden', $s( 'home', 403 ) );
		$this->assertSame( 'forbidden', $s( 'home', 403, [ 'cf-ray' => 'x' ] ), 'un 403 que pasó por Cloudflare no se le atribuye sin cf-mitigated' );
		$this->assertStringContainsString( 'Cloudflare', HostingProfile::classify( 'home', 403, [ 'cf-ray' => 'x' ], '', '' )['message'] );
		$this->assertSame(
			'cloudflare',
			$s(
				'home',
				403,
				[
					'cf-ray'       => 'x',
					'cf-mitigated' => 'challenge',
				]
			)
		);
		$this->assertSame( 'error', $s( 'home', 500 ) );

		// admin-ajax con la acción de la prueba: 200 con la marca.
		$t = static fn( int $code, string $body, string $token = 'a1b2c3d4e5f60718' ): string => HostingProfile::classify( 'ajax', $code, [], $body, '', $token )['status'];
		$this->assertSame( 'ok', $t( 200, '{"success":true,"data":{"token":"a1b2c3d4e5f60718"}}' ) );
		$this->assertSame( 'ok', $t( 200, "<b>Notice</b>: algo\n{\"success\":true,\"data\":{\"token\":\"a1b2c3d4e5f60718\"}}" ), 'avisos de PHP antes del JSON no lo invalidan' );
		$this->assertSame( 'unexpected', $t( 200, '<html>Sitio en mantenimiento</html>' ), 'un 200 sin la marca no es WordPress' );
		$this->assertSame( 'unexpected', $t( 200, '{"success":true,"data":{"token":"otra"}}' ) );
		$this->assertSame( 'ok', $t( 400, '' ), 'versiones anteriores sin la acción: 400 vacío' );
		$this->assertSame( 'ok', $t( 400, '0' ), 'versiones anteriores sin la acción: 400 «0»' );
		$this->assertSame( 'forbidden', $t( 403, '' ) );
		$this->assertSame( 'ok', HostingProfile::classify( 'home', 200, [], '<html>', '', 'a1b2c3d4e5f60718' )['status'], 'la marca solo se exige a admin-ajax' );

		foreach ( [ 'connection', 'forbidden', 'cloudflare', 'auth', 'limit', 'busy', 'redirect', 'unexpected' ] as $status ) {
			$this->assertNotSame( '', HostingProfile::advice( $status, '203.0.113.5' ), $status );
		}
		$this->assertStringContainsString( '203.0.113.5', HostingProfile::advice( 'forbidden', '203.0.113.5' ) );
		$this->assertSame( [ 'home', 'rest', 'ajax', 'cron' ], array_keys( HostingProfile::affects() ) );
	}

	public function test_cron_heartbeat_via_wp_cli(): void {
		require_once dirname( __DIR__ ) . '/fixtures/wp-cli-stub.php';
		\WP_CLI::$hooks = [];
		$now            = time();
		$this->options[ HostingProfile::CRON_WATCH_OPTION ] = $now - 9000;

		// Con DISABLE_WP_CRON y un cron del sistema por WP-CLI, wp-cron.php nunca se pide: antes, error rojo.
		$this->assertSame( 'cron_stalled', HostingProfile::cronAlerts( false, true, 0, $now - 9000, $now, '' )[0]['code'] );

		HostingProfile::watchCli();
		$this->assertArrayHasKey( 'before_invoke:cron event run', \WP_CLI::$hooks );
		$this->assertNotFalse( has_action( 'action_scheduler_before_process_queue', [ HostingProfile::class, 'noteCron' ] ), 'también la cola de Action Scheduler desde la consola' );

		// «wp cron event run --due-now --quiet» desde la tarea del sistema.
		\WP_CLI::do_hook( 'before_invoke:cron event run', 'cron event run' );
		$seen = (int) ( $this->options[ HostingProfile::CRON_OPTION ] ?? 0 );
		$this->assertEqualsWithDelta( $now, $seen, 2 );
		$this->assertSame( [], HostingProfile::cronAlerts( false, true, $seen, $now - 9000, $now, '' ), 'la alerta desaparece' );
		$this->assertSame( [], HostingProfile::cronAlerts( false, true, $seen, $now - 9000, $now + 25 * 60, '' ), 'sigue bien entre dos ejecuciones' );

		// Como mucho una escritura cada 5 minutos.
		$this->options[ HostingProfile::CRON_OPTION ] = $now - 100;
		\WP_CLI::do_hook( 'before_invoke:cron event run', 'cron event run' );
		$this->assertSame( $now - 100, $this->options[ HostingProfile::CRON_OPTION ] );

		// Otros comandos de WP-CLI no cuentan.
		$this->options[ HostingProfile::CRON_OPTION ] = $now - 3600;
		\WP_CLI::do_hook( 'before_invoke:cache flush', 'cache flush' );
		$this->assertSame( $now - 3600, $this->options[ HostingProfile::CRON_OPTION ] );
	}

	public function test_loopback_ajax_answers_with_the_token(): void {
		Functions\when( 'wp_salt' )->justReturn( 'sal-de-prueba' );
		$token = HostingProfile::loopbackToken();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $token );
		$this->assertSame( $token, HostingProfile::loopbackToken(), 'estable entre peticiones' );
		Functions\when( 'wp_salt' )->justReturn( 'otra-sal' );
		$this->assertNotSame( $token, HostingProfile::loopbackToken(), 'depende de las sales del sitio' );
		Functions\when( 'wp_salt' )->justReturn( 'sal-de-prueba' );

		// Lo que responde admin-ajax con la acción (wp_send_json_success).
		$sent = '';
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data ) use ( &$sent ): void {
				$sent = (string) json_encode(
					[
						'success' => true,
						'data'    => $data,
					]
				);
			}
		);
		HostingProfile::ajaxLoopback();
		$this->assertStringContainsString( $token, $sent );

		// La prueba completa en un sitio sano: las cuatro peticiones bien y sin alerta.
		$ajax = [
			'code' => 200,
			'body' => $sent,
		];
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://t.com' . $path );
		Functions\when( 'site_url' )->alias( static fn( string $path = '' ): string => 'https://t.com/' . ltrim( $path, '/' ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://t.com/wp-admin/' . $path );
		Functions\when( 'rest_url' )->justReturn( 'https://t.com/wp-json/' );
		Functions\when( 'wp_rand' )->justReturn( 1234 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => (string) ( $r['body'] ?? '' ) );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		$posted = [];
		Functions\when( 'wp_remote_request' )->alias(
			static function ( string $url, array $args ) use ( &$ajax, &$posted ): array {
				if ( str_contains( $url, 'admin-ajax.php' ) ) {
					$posted = $args['body'];
					return [
						'response' => [ 'code' => $ajax['code'] ],
						'body'     => $ajax['body'],
					];
				}
				return [
					'response' => [ 'code' => 200 ],
					'body'     => str_contains( $url, 'wp-json' ) ? '{"name":"t"}' : '',
				];
			}
		);
		$report = HostingProfile::loopback();
		$this->assertSame( [ 'action' => HostingProfile::LOOPBACK_ACTION ], $posted );
		$this->assertTrue( $report['ok'] );
		$this->assertSame( [ 'ok', 'ok', 'ok', 'ok' ], array_column( $report['checks'], 'status' ) );
		$this->assertNotContains( 'loopback', array_column( HostingProfile::alerts( false, [] ), 'code' ) );

		// Sin la acción (como antes): 400 y el «0» que Requests deja vacío. WordPress respondió igual.
		$ajax   = [
			'code' => 400,
			'body' => '',
		];
		$report = HostingProfile::loopback();
		$this->assertTrue( $report['ok'] );
		$this->assertNotContains( 'loopback', array_column( HostingProfile::alerts( false, [] ), 'code' ) );

		$this->assertSame( HostingProfile::LOOPBACK_VERSION, $report['version'] );

		// Un informe guardado por 0.25.0 (admin-ajax 400 marcado como error) no sigue avisando; otro fallo sí.
		$old = static fn( array $extra = [] ): array => [
			'at'        => time() - 3600,
			'ok'        => false,
			'server_ip' => '',
			'checks'    => array_merge(
				[
					[
						'id'      => 'home',
						'status'  => 'ok',
						'code'    => 200,
						'message' => 'Responde.',
					],
					[
						'id'      => 'ajax',
						'status'  => 'error',
						'code'    => 400,
						'message' => 'Error del servidor (400).',
					],
				],
				$extra
			),
		];
		// Los informes de versiones anteriores (sin seguir redirecciones ni conocer Cloudflare Access) no
		// avisan: quedan como desactualizados y la prueba se repite sola en un minuto.
		$this->options[ HostingProfile::LOOPBACK_OPTION ] = $old(
			[
				[
					'id'      => 'rest',
					'status'  => 'forbidden',
					'code'    => 403,
					'message' => 'Respuesta 403.',
				],
			]
		);
		$this->scheduled                                  = [];
		$this->assertTrue( HostingProfile::lastLoopback()['outdated'] ?? false );
		$this->assertNotContains( 'loopback', array_column( HostingProfile::alerts( false, [] ), 'code' ) );
		$this->assertContains( 60, $this->scheduled );
		$this->options[ HostingProfile::LOOPBACK_OPTION ] = [ 'version' => 2 ] + $old();
		$this->assertTrue( HostingProfile::lastLoopback()['outdated'] ?? false, 'la 0.26.0 tampoco' );

		// Otra cosa contesta por WordPress: sí avisa.
		$ajax   = [
			'code' => 200,
			'body' => '<html>Sitio en mantenimiento</html>',
		];
		$report = HostingProfile::loopback();
		$this->assertFalse( $report['ok'] );
		$this->assertSame( 'unexpected', $report['checks'][2]['status'] );
		$this->assertContains( 'loopback', array_column( HostingProfile::alerts( false, [] ), 'code' ) );
	}

	public function test_loopback_redirects_access_and_system_cron(): void {
		$c = static fn( string $id, int $code, string $location, string $requested ): array => HostingProfile::classify( $id, $code, [ 'location' => $location ], '', '', '', $requested );

		// Cloudflare Access: al login del equipo (o a /cdn-cgi/access/ del propio dominio).
		$access = $c( 'ajax', 302, 'https://imaginaweb.cloudflareaccess.com/cdn-cgi/access/login/imaginalaweb.com?kid=x', 'https://imaginalaweb.com/wp-admin/admin-ajax.php' );
		$this->assertSame( 'access', $access['status'] );
		$this->assertStringContainsString( 'Cloudflare Access', $access['message'] );
		$this->assertSame( 'access', $c( 'ajax', 302, '/cdn-cgi/access/login/imaginalaweb.com', 'https://imaginalaweb.com/wp-admin/admin-ajax.php' )['status'] );
		$this->assertStringContainsString( 'imaginalaweb.com/wp-admin/admin-ajax.php', HostingProfile::advice( 'access', '', 'imaginalaweb.com' ) );
		$this->assertStringContainsString( 'Bypass', HostingProfile::advice( 'access', '', 'imaginalaweb.com' ) );

		// Otro dominio (www) frente a otra página del mismo.
		$host = $c( 'home', 301, 'https://www.imaginalaweb.com/', 'https://imaginalaweb.com/' );
		$this->assertSame( 'redirect_host', $host['status'] );
		$this->assertStringContainsString( 'de imaginalaweb.com a www.imaginalaweb.com', $host['message'] );
		$this->assertSame( 'redirect', $c( 'home', 302, '/mantenimiento/', 'https://imaginalaweb.com/' )['status'] );
		$this->assertStringContainsString( 'https://imaginalaweb.com/mantenimiento/', $c( 'home', 302, '/mantenimiento/', 'https://imaginalaweb.com/' )['message'], 'la dirección relativa se muestra entera' );

		// Tiempo agotado: su propia causa y su propio consejo.
		$this->assertSame( 'timeout', HostingProfile::classify( 'home', 0, [], '', 'cURL error 28: Operation timed out after 10001 milliseconds' )['status'] );
		$this->assertSame( 'connection', HostingProfile::classify( 'home', 0, [], '', 'cURL error 7: Failed to connect' )['status'] );
		foreach ( [ 'timeout', 'access', 'redirect_host', 'error' ] as $status ) {
			$this->assertNotSame( '', HostingProfile::advice( $status, '203.0.113.5', 'imaginalaweb.com' ), $status );
		}
		$this->assertStringNotContainsString( 'Ajustes → Generales', HostingProfile::advice( 'redirect', '' ), 'una redirección a otra página no es la dirección del sitio' );

		// Redirecciones que se siguen: misma ruta y mismo dominio.
		$this->assertTrue( HostingProfile::sameTarget( 'http://imaginalaweb.com/wp-json/', 'https://imaginalaweb.com/wp-json/' ) );
		$this->assertTrue( HostingProfile::sameTarget( 'https://imaginalaweb.com/?itb_loopback=1', 'https://IMAGINALAWEB.com/' ), 'la consulta y las mayúsculas del dominio no cuentan' );
		$this->assertFalse( HostingProfile::sameTarget( 'https://imaginalaweb.com/', 'https://www.imaginalaweb.com/' ) );
		$this->assertFalse( HostingProfile::sameTarget( 'https://imaginalaweb.com/', 'https://imaginalaweb.com/mantenimiento/' ) );
		$this->assertFalse( HostingProfile::sameTarget( 'https://imaginalaweb.com/', 'https://imaginalaweb.com/' ), 'a sí misma: no se sigue' );
		$this->assertSame( 'https://t.com/a/', HostingProfile::absoluteLocation( '/a/', 'https://t.com/x' ) );
		$this->assertSame( 'https://otro.com/a', HostingProfile::absoluteLocation( '//otro.com/a', 'https://t.com/x' ) );

		// La prueba completa en el sitio de Plesk: la dirección es http y el servidor manda a https (se
		// sigue), admin-ajax está detrás de Cloudflare Access y el HTML público no lo usa.
		Functions\when( 'wp_salt' )->justReturn( 'sal' );
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'http://imaginalaweb.com' . $path );
		Functions\when( 'site_url' )->alias( static fn( string $path = '' ): string => 'http://imaginalaweb.com/' . ltrim( $path, '/' ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://imaginalaweb.com/wp-admin/' . $path );
		Functions\when( 'rest_url' )->justReturn( 'http://imaginalaweb.com/wp-json/' );
		Functions\when( 'wp_rand' )->justReturn( 1234 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ): string => (string) ( $r['body'] ?? '' ) );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( array $r, string $name ): string => (string) ( $r['headers'][ $name ] ?? '' ) );
		$homeBody = '<html><script src="/wp-includes/js/jquery.js"></script></html>';
		$requests = [];
		Functions\when( 'wp_remote_request' )->alias(
			static function ( string $url ) use ( &$requests, &$homeBody ): array {
				$requests[] = $url;
				if ( str_starts_with( $url, 'http://' ) ) {
					return [
						'response' => [ 'code' => 301 ],
						'headers'  => [ 'location' => 'https://' . substr( $url, 7 ) ],
					];
				}
				if ( str_contains( $url, 'admin-ajax.php' ) ) {
					return [
						'response' => [ 'code' => 302 ],
						'headers'  => [ 'location' => 'https://imaginaweb.cloudflareaccess.com/cdn-cgi/access/login/imaginalaweb.com?kid=1&redirect_url=%2Fwp-admin%2Fadmin-ajax.php' ],
					];
				}
				if ( str_contains( $url, 'wp-cron.php' ) ) {
					return [
						'response' => [ 'code' => 302 ],
						'headers'  => [ 'location' => 'https://imaginaweb.cloudflareaccess.com/cdn-cgi/access/login/x' ],
					];
				}
				return [
					'response' => [ 'code' => 200 ],
					'body'     => str_contains( $url, 'wp-json' ) ? '{"name":"t"}' : $homeBody,
				];
			}
		);
		$report = HostingProfile::loopback();
		$this->assertSame( 3, $report['version'] );
		$this->assertSame( [ 'ok', 'ok', 'access', 'access' ], array_column( $report['checks'], 'status' ) );
		$this->assertSame( [ 301, 301, 0, 301 ], array_column( $report['checks'], 'followed' ) );
		$this->assertSame( 'https://imaginalaweb.com/', $report['checks'][0]['url'], 'se muestra la dirección que respondió' );
		$this->assertSame( 'https://imaginalaweb.com/wp-admin/admin-ajax.php', $report['checks'][2]['url'], 'la URL pedida, sin la consulta' );
		$this->assertStringStartsWith( 'https://imaginaweb.cloudflareaccess.com/cdn-cgi/access/login/imaginalaweb.com', $report['checks'][2]['location'] );
		$this->assertStringNotContainsString( '?', $report['checks'][2]['location'] );
		$this->assertSame( 'internal', $report['checks'][2]['impact'], 'el HTML público no usa admin-ajax' );
		$this->assertFalse( $report['ok'], 'wp-cron detrás de Access sí cuenta mientras el cron dependa de él' );
		$this->assertContains( 'http://imaginalaweb.com/wp-json/', $requests );
		$this->assertContains( 'https://imaginalaweb.com/wp-json/', $requests );

		// Sin DISABLE_WP_CRON el cron depende de wp-cron.php: avisa.
		$alert = HostingProfile::loopbackAlert( HostingProfile::lastLoopback() ?? [] );
		$this->assertSame( 'warning', $alert['level'] ?? '' );
		$this->assertStringContainsString( 'ajax, cron', $alert['message'] ?? '' );

		// Con la tarea del sistema corriendo hace 5 minutos: wp-cron.php no se usa y solo queda admin-ajax,
		// que no afecta a los visitantes: información, no aviso.
		$now      = time();
		$withCron = HostingProfile::withCronImpact( HostingProfile::lastLoopback() ?? [], true, $now - 300, $now );
		$this->assertSame( 'none', $withCron['checks'][3]['impact'] );
		$this->assertStringContainsString( 'hace 5 min', $withCron['checks'][3]['message'] );
		$this->assertTrue( $withCron['ok'] );
		$alert = HostingProfile::loopbackAlert( $withCron );
		$this->assertSame( 'info', $alert['level'] ?? '' );
		$this->assertStringContainsString( 'A los visitantes no les afecta', $alert['message'] ?? '' );
		$this->assertStringNotContainsString( 'cron', $alert['message'] ?? '' );
		$this->assertSame( 'warning', HostingProfile::loopbackAlert( HostingProfile::withCronImpact( HostingProfile::lastLoopback() ?? [], true, $now - 7200, $now ) )['level'] ?? '', 'la tarea del sistema lleva dos horas sin correr' );
		$this->assertSame( 'warning', HostingProfile::loopbackAlert( HostingProfile::withCronImpact( HostingProfile::lastLoopback() ?? [], false, $now - 300, $now ) )['level'] ?? '', 'sin DISABLE_WP_CRON' );

		// Si el HTML público usa admin-ajax, Access sí afecta a los visitantes.
		$homeBody = '<html><script>var ajaxurl="https://imaginalaweb.com/wp-admin/admin-ajax.php";</script></html>';
		$report   = HostingProfile::loopback();
		$this->assertSame( 'visitors', $report['checks'][2]['impact'] );
		$this->assertSame( 'warning', HostingProfile::loopbackAlert( HostingProfile::withCronImpact( $report, true, $now - 300, $now ) )['level'] ?? '' );

		$this->assertNull( HostingProfile::loopbackAlert( [ 'outdated' => true ] + $report ) );
	}

	/**
	 * Cola en memoria con la forma del repositorio real.
	 */
	private function repository(): PurgeQueueRepository {
		$wpdb         = \Mockery::mock( \wpdb::class );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, ...$args ): string => (string) wp_json_encode( [ $sql, is_array( $args[0] ?? null ) ? $args[0] : $args ] ) );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( string $prepared ): array {
				[ $sql, $args ] = json_decode( $prepared, true );
				if ( str_contains( $sql, 'COUNT' ) ) {
					$counts = [];
					foreach ( $this->queue as $row ) {
						$counts[ $row['kind'] ] = ( $counts[ $row['kind'] ] ?? 0 ) + 1;
					}
					return array_map(
						static fn( string $k, int $n ): array => [
							'kind' => $k,
							'n'    => $n,
						],
						array_keys( $counts ),
						$counts
					);
				}
				$limit = (int) end( $args );
				$kinds = array_slice( $args, 1, -1 );
				$rows  = array_values( array_filter( $this->queue, static fn( array $r ): bool => in_array( $r['kind'], $kinds, true ) ) );
				return array_slice( $rows, 0, $limit );
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( string $prepared ): int {
				[ $sql, $args ] = json_decode( $prepared, true );
				if ( str_starts_with( $sql, 'DELETE' ) ) {
					$ids         = array_slice( $args, 1 );
					$this->queue = array_values( array_filter( $this->queue, static fn( array $r ): bool => ! in_array( $r['id'], $ids, true ) ) );
					return count( $ids );
				}
				$added = 0;
				for ( $i = 1; $i < count( $args ); $i += 4 ) {
					$this->queue[] = [
						'id'   => $this->nextId++,
						'kind' => $args[ $i ],
						'item' => $args[ $i + 2 ],
					];
					++$added;
				}
				return $added;
			}
		);
		return new PurgeQueueRepository( $wpdb );
	}

	/**
	 * @param list<int> $codes Códigos de respuesta, en orden.
	 */
	private function respond( array $codes ): void {
		Functions\when( 'wp_remote_get' )->alias(
			static function () use ( &$codes ): array {
				return [ 'response' => [ 'code' => (int) array_shift( $codes ) ] ];
			}
		);
	}

	public function test_warmer_pauses_when_the_host_limits(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$repo = $this->repository();
		$repo->add( PurgeQueueRepository::KIND_WARM, [ 'https://t.com/a/', 'https://t.com/b/', 'https://t.com/c/' ] );
		$this->respond( [ 200, 508, 200 ] );
		$warmer = new Warmer( $repo, [], [], [] );
		$this->assertSame( 1, $warmer->run( 0.1, 4 ) );
		$this->assertSame( [ 'https://t.com/b/', 'https://t.com/c/' ], array_column( $this->queue, 'item' ), 'lo que no se pidió vuelve a la cola' );
		$state = $warmer->state();
		$this->assertSame( 508, $state['limited_code'] );
		$this->assertGreaterThan( 0, $state['limited_at'] );
		$this->assertEqualsWithDelta( Warmer::LIMIT_PAUSE, $this->scheduled[0], 2, 'pausa de 15 minutos' );

		// Compartido: la carga del servidor no se mira, lotes de 3, separados 30 s, y el doble de pausa.
		$this->queue     = [];
		$this->scheduled = [];
		$repo->add( PurgeQueueRepository::KIND_WARM, array_map( static fn( int $i ): string => 'https://t.com/p-' . $i . '/', range( 1, 5 ) ) );
		$this->respond( [ 200, 200, 200 ] );
		$shared = new Warmer( $repo, [], [], [], true );
		$this->assertSame( 3, $shared->run( 99.0, 1 ), 'una carga alta de todo el servidor no lo frena' );
		$this->assertCount( 2, $this->queue );
		$this->assertEqualsWithDelta( Warmer::SHARED_GAP, $this->scheduled[0], 2 );
		$this->assertTrue( $shared->state()['shared'] );

		$this->scheduled = [];
		$this->respond( [ 503 ] );
		$this->assertSame( 0, $shared->run() );
		$this->assertEqualsWithDelta( 2 * Warmer::LIMIT_PAUSE, $this->scheduled[0], 2 );
		$this->assertSame( 503, $shared->state()['limited_code'] );

		// En un VPS la carga sigue mandando.
		$this->scheduled = [];
		$this->assertSame( 0, ( new Warmer( $repo, [], [], [] ) )->run( 99.0, 2 ) );
		$this->assertTrue( Warmer::slow( 3500.0, true ), 'en compartido, 3 s ya es lento' );
		$this->assertFalse( Warmer::slow( 3500.0 ) );
	}

	public function test_warmer_also_warms_the_mobile_copy(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$repo = $this->repository();
		$repo->add( PurgeQueueRepository::KIND_WARM, array_map( static fn( int $i ): string => 'https://t.com/m-' . $i . '/', range( 1, 7 ) ) );
		$agents = [];
		Functions\when( 'wp_remote_get' )->alias(
			static function ( string $url, array $args ) use ( &$agents ): array {
				$agents[] = [ $url, $args['user-agent'] ];
				return [ 'response' => [ 'code' => 200 ] ];
			}
		);
		$warmer = new Warmer( $repo, [], [], [], false, true );
		$this->assertSame( 5, $warmer->run( 0.1, 4 ), 'la mitad de URLs por lote: las mismas peticiones' );
		$this->assertCount( 10, $agents );
		$this->assertSame( [ 'https://t.com/m-1/', Warmer::USER_AGENT ], $agents[0] );
		$this->assertSame( [ 'https://t.com/m-1/', Warmer::MOBILE_USER_AGENT ], $agents[1] );
		$this->assertTrue( $warmer->state()['mobile'] );
		// LiteSpeed Cache (reglas por defecto) y WP Rocket lo ven como teléfono.
		foreach ( [ 'Mobile', 'Android' ] as $token ) {
			$this->assertStringContainsString( $token, Warmer::MOBILE_USER_AGENT );
		}
		$this->assertStringNotContainsString( 'Tablet', Warmer::MOBILE_USER_AGENT );
		$this->assertStringEndsWith( Warmer::USER_AGENT, Warmer::MOBILE_USER_AGENT );

		$this->assertSame( 1, Warmer::batch( true, 2 ), 'compartido: una URL (dos peticiones) por lote' );
		$this->assertSame( Warmer::SHARED_BATCH, Warmer::batch( true ) );
		$this->assertSame( Warmer::BATCH, Warmer::batch( false ) );

		// El límite del hosting en la copia móvil: la URL vuelve a la cola entera, con las siguientes.
		$this->queue = [];
		$repo->add( PurgeQueueRepository::KIND_WARM, [ 'https://t.com/s-1/', 'https://t.com/s-2/' ] );
		$this->respond( [ 200, 508 ] );
		$this->assertSame( 0, $warmer->run( 0.1, 4 ) );
		$this->assertSame( [ 'https://t.com/s-1/', 'https://t.com/s-2/' ], array_column( $this->queue, 'item' ) );
		$this->assertSame( 508, $warmer->state()['limited_code'] );
	}

	public function test_warmer_replays_with_the_store_cookie(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( array $r, string $name ): mixed => $r['headers'][ $name ] ?? '' );
		$repo = $this->repository();
		$repo->add( PurgeQueueRepository::KIND_WARM, [ 'https://t.com/a/', 'https://t.com/b/', 'https://t.com/c/' ] );
		$sent = [];
		Functions\when( 'wp_remote_get' )->alias(
			static function ( string $url, array $args ) use ( &$sent ): array {
				$sent[] = [ $url, $args['cookies'] ];
				// Como Total Sucursales y Multi Locations: sin tienda, la página la asigna con Set-Cookie.
				$set = isset( $args['cookies']['wcmlim_selected_location_termid'] ) ? [] : [
					'ts_tienda=548; path=/',
					'wcmlim_selected_location=15; Max-Age=2592000; path=/',
					'wcmlim_selected_location_termid=548; Max-Age=2592000; path=/',
					'wp_woocommerce_session_abc=1%7C%7C2; path=/; HttpOnly',
					'_fbp=fb.1.2.3; path=/',
				];
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'set-cookie' => $set ],
				];
			}
		);
		$warmer = new Warmer( $repo, [], [], [], false, false, [ 'wcmlim_selected_location', 'wcmlim_selected_location_termid', 'ts_estado' ], [ 'wp_woocommerce_session_', 'woocommerce_items_in_cart' ] );
		$this->assertSame( 3, $warmer->run( 0.1, 4 ) );

		$jar = [
			'ts_tienda'                       => '548',
			'wcmlim_selected_location'        => '15',
			'wcmlim_selected_location_termid' => '548',
			'_fbp'                            => 'fb.1.2.3',
		];
		$this->assertSame(
			[
				[ 'https://t.com/a/', [] ],
				[ 'https://t.com/a/', $jar ],
				[ 'https://t.com/b/', $jar ],
				[ 'https://t.com/c/', $jar ],
			],
			$sent,
			'una petición repetida para la primera URL; el resto ya va con la tienda, sin la sesión de WooCommerce'
		);
		$state = $warmer->state();
		$this->assertSame( 1, $state['replayed'] );
		$this->assertSame( 3, $state['warmed'] );
		$this->assertSame( 0, $state['errors'] );
	}

	public function test_warmer_without_vary_cookies_sends_none(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$repo = $this->repository();
		$repo->add( PurgeQueueRepository::KIND_WARM, [ 'https://t.com/a/', 'https://t.com/b/' ] );
		$sent = [];
		Functions\when( 'wp_remote_get' )->alias(
			static function ( string $url, array $args ) use ( &$sent ): array {
				$sent[] = $args['cookies'];
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'set-cookie' => [ 'pll_language=es; path=/' ] ],
				];
			}
		);
		$this->assertSame( 2, ( new Warmer( $repo, [], [], [] ) )->run( 0.1, 4 ) );
		$this->assertSame( [ [], [] ], $sent, 'sin cookies de variación en la matriz, como antes (ni siquiera lee las cabeceras)' );
	}

	public function test_warmer_replays_once_and_not_on_errors(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( array $r, string $name ): mixed => $r['headers'][ $name ] ?? '' );
		$repo = $this->repository();
		$repo->add( PurgeQueueRepository::KIND_WARM, [ 'https://t.com/a/', 'https://t.com/b/' ] );
		$sent  = [];
		$value = 0;
		Functions\when( 'wp_remote_get' )->alias(
			static function ( string $url, array $args ) use ( &$sent, &$value ): array {
				$sent[] = $url;
				// /a/ cambia la cookie en cada respuesta; /b/ responde 404 con la cookie.
				return [
					'response' => [ 'code' => str_ends_with( $url, '/b/' ) ? 404 : 200 ],
					'headers'  => [ 'set-cookie' => 'pll_language=v' . ( ++$value ) ],
				];
			}
		);
		$warmer = new Warmer( $repo, [], [], [], false, false, [ 'pll_' ] );
		$this->assertSame( 2, $warmer->run( 0.1, 4 ) );
		$this->assertSame( [ 'https://t.com/a/', 'https://t.com/a/', 'https://t.com/b/' ], $sent, 'como mucho una repetición por URL, y solo si respondió 200' );
		$this->assertSame( 1, $warmer->state()['replayed'] );
		$this->assertSame( 1, $warmer->state()['errors'] );
	}

	public function test_replay_cookies(): void {
		$vary = [ 'wcmlim_selected_location', 'pll_' ];
		$skip = [ 'wp_woocommerce_session_' ];

		[ $jar, $again ] = Warmer::replayCookies( [], [ 'pll_language=es; path=/', 'other=1' ], $vary, $skip );
		$this->assertTrue( $again );
		$this->assertSame(
			[
				'pll_language' => 'es',
				'other'        => '1',
			],
			$jar
		);

		$this->assertSame( [ $jar, false ], Warmer::replayCookies( $jar, [ 'pll_language=es' ], $vary, $skip ), 'el mismo valor no repite' );
		$this->assertSame( [ $jar, false ], Warmer::replayCookies( $jar, [ 'other=2' ], $vary, $skip ), 'otra cookie sola no repite ni cambia lo enviado' );
		$this->assertSame( [ $jar, false ], Warmer::replayCookies( $jar, [ 'wp_woocommerce_session_x=1', 'pll_x=deleted; Max-Age=0' ], $vary, $skip ), 'sesión, o borrar una que no tiene' );

		[ $next, $again ] = Warmer::replayCookies( $jar, [ 'pll_language=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0' ], $vary, $skip );
		$this->assertTrue( $again, 'borrar una cookie de variación también cambia la copia' );
		$this->assertSame( [ 'other' => '1' ], $next );

		[ $next ] = Warmer::replayCookies( [], [ 'pll_language=a%20b' ], $vary, $skip );
		$this->assertSame( [ 'pll_language' => 'a%20b' ], $next, 'el valor va tal como lo envió el servidor, como un navegador' );
	}
}
