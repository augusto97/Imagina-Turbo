<?php
/**
 * Perfil de hosting (0.25.0): compartido (cPanel, DirectAdmin, CloudLinux) o VPS/dedicado.
 *
 * En un hosting compartido cambian tres cosas que el plugin daba por hechas:
 * - La carga del servidor es la de todas las cuentas: no sirve para decidir si recalentar.
 * - CloudLinux limita CPU, memoria y procesos por cuenta y responde 508 («Resource Limit Is Reached»).
 * - Las peticiones del sitio a sí mismo (loopback) y WP-Cron pueden estar bloqueados o depender de
 *   las visitas, que con el HTML en Cloudflare casi no llegan a WordPress.
 *
 * La detección es heurística y se puede corregir a mano (ajuste hosting_profile: auto, shared o
 * dedicated). Señales:
 * - cPanel: la instalación cuelga de /home*\/usuario/public_html o hay un ~/.cpanel en la cuenta.
 * - DirectAdmin: /home/usuario/domains/dominio/public_html.
 * - Plesk: /var/www/vhosts/ (no implica compartido: tus servidores Plesk son propios).
 * - CloudLinux: el kernel lleva «lve» en la versión o existe /etc/cloudlinux-release.
 * - Restricciones de PHP: open_basedir, funciones deshabilitadas, memoria y tiempo máximo bajos.
 *
 * Nada de esto corre en el frontend salvo noteCron() en las peticiones a wp-cron.php y la respuesta a la
 * prueba de admin-ajax (ajaxLoopback()), que solo existe en esa acción.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Core\Environment;

use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Modules\CacheCoordinator\Warmer;
use ImaginaTurbo\Support\CloudflareAccess;
use ImaginaTurbo\Support\Jobs;

/**
 * Detección, cron y prueba de loopback.
 *
 * @phpstan-type Facts array{path: string, uname: string, open_basedir: string, disabled: list<string>, cloudlinux_file: bool, cpanel_dir: bool, memory_limit: string, max_execution_time: int}
 * @phpstan-type Detection array{panel: string, cloudlinux: bool, restrictions: list<string>, signals: list<string>, shared: bool}
 * @phpstan-type Check array{id: string, url: string, status: string, code: int, ms: int, message: string}
 */
final class HostingProfile {

	public const PROFILES = [ 'auto', 'shared', 'dedicated' ];

	/**
	 * Última vez que corrió el cron: wp-cron.php (por visita o por la tarea del sistema), «wp cron event run»
	 * de WP-CLI o la cola de Action Scheduler desde la consola.
	 */
	public const CRON_OPTION = 'itb_cron_seen';

	/** Desde cuándo se vigila el cron (para avisar si nunca llega a correr). */
	public const CRON_WATCH_OPTION = 'itb_cron_watch';

	public const LOOPBACK_OPTION = 'itb_loopback_check';

	/** Versión del informe de la prueba: 2 = admin-ajax con la acción y su marca. */
	public const LOOPBACK_VERSION = 3;

	/** Acción de admin-ajax de la prueba de loopback: responde con una marca conocida. */
	public const LOOPBACK_ACTION = 'itb_loopback_test';

	/** Con DISABLE_WP_CRON y sin noticias del cron en este tiempo, la tarea del sistema no corre. */
	public const CRON_STALE = 1800;

	/** Funciones que el plugin usa y que algunos hostings deshabilitan. */
	private const WATCHED_FUNCTIONS = [ 'sys_getloadavg', 'set_time_limit', 'ignore_user_abort', 'exec', 'shell_exec', 'proc_open', 'popen', 'opcache_get_status', 'opcache_invalidate' ];

	/**
	 * Decide con lo que se observó del servidor (función pura).
	 *
	 * @param Facts $facts Hechos.
	 * @return Detection
	 */
	public static function evaluate( array $facts ): array {
		$path    = $facts['path'];
		$signals = [];
		$panel   = '';
		if ( 1 === preg_match( '#^/home\d*/[^/]+/public_html(/|$)#', $path ) || $facts['cpanel_dir'] ) {
			$panel     = 'cpanel';
			$signals[] = __( 'Estructura de cuenta de cPanel', 'imagina-turbo' );
		} elseif ( 1 === preg_match( '#^/home\d*/[^/]+/domains/[^/]+/public_html(/|$)#', $path ) ) {
			$panel     = 'directadmin';
			$signals[] = __( 'Estructura de cuenta de DirectAdmin', 'imagina-turbo' );
		} elseif ( str_starts_with( $path, '/var/www/vhosts/' ) ) {
			$panel     = 'plesk';
			$signals[] = __( 'Estructura de Plesk', 'imagina-turbo' );
		}
		$cloudlinux = str_contains( strtolower( $facts['uname'] ), 'lve' ) || $facts['cloudlinux_file'];
		if ( $cloudlinux ) {
			$signals[] = __( 'CloudLinux (límites de recursos por cuenta)', 'imagina-turbo' );
		}

		$restrictions = [];
		if ( '' !== trim( $facts['open_basedir'] ) ) {
			$restrictions[] = __( 'open_basedir limita los archivos que PHP puede leer', 'imagina-turbo' );
		}
		$disabled = array_values( array_intersect( self::WATCHED_FUNCTIONS, $facts['disabled'] ) );
		if ( [] !== $disabled ) {
			/* translators: %s: funciones. */
			$restrictions[] = sprintf( __( 'Funciones deshabilitadas: %s', 'imagina-turbo' ), implode( ', ', $disabled ) );
		}
		$memory = self::bytes( $facts['memory_limit'] );
		if ( $memory > 0 && $memory < 256 * 1024 * 1024 ) {
			/* translators: %s: límite de memoria de PHP. */
			$restrictions[] = sprintf( __( 'Memoria de PHP baja (%s; se recomiendan 256 MB o más)', 'imagina-turbo' ), $facts['memory_limit'] );
		}
		if ( $facts['max_execution_time'] > 0 && $facts['max_execution_time'] < 60 ) {
			/* translators: %d: segundos. */
			$restrictions[] = sprintf( __( 'Tiempo máximo de PHP corto (%d s)', 'imagina-turbo' ), $facts['max_execution_time'] );
		}

		return [
			'panel'        => $panel,
			'cloudlinux'   => $cloudlinux,
			'restrictions' => $restrictions,
			'signals'      => $signals,
			'shared'       => $cloudlinux || in_array( $panel, [ 'cpanel', 'directadmin' ], true ),
		];
	}

	/**
	 * Lo que se ve del servidor real (admin y compilación).
	 *
	 * @return Facts
	 */
	public static function facts(): array {
		$path     = defined( 'ABSPATH' ) ? (string) ABSPATH : '';
		$basedir  = (string) ini_get( 'open_basedir' );
		$disabled = array_values( array_filter( array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) ) ) );
		$home     = 1 === preg_match( '#^(/home\d*/[^/]+)/#', $path, $m ) ? $m[1] : '';
		return [
			'path'               => $path,
			'uname'              => function_exists( 'php_uname' ) && ! in_array( 'php_uname', $disabled, true ) ? (string) php_uname( 'r' ) : '',
			'open_basedir'       => $basedir,
			'disabled'           => $disabled,
			// Con open_basedir, mirar fuera de lo permitido avisa: solo se mira si está permitido.
			'cloudlinux_file'    => self::allowed( '/etc/cloudlinux-release', $basedir ) && @is_file( '/etc/cloudlinux-release' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- archivo del sistema, puede no ser accesible.
			'cpanel_dir'         => '' !== $home && self::allowed( $home . '/.cpanel', $basedir ) && @is_dir( $home . '/.cpanel' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- idem.
			'memory_limit'       => (string) ini_get( 'memory_limit' ),
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
		];
	}

	/**
	 * @return Detection
	 */
	public static function detect(): array {
		return self::evaluate( self::facts() );
	}

	/**
	 * Perfil que se aplica: el elegido, o el detectado en automático.
	 */
	public static function effective( string $setting, bool $detectedShared ): string {
		return match ( $setting ) {
			'shared'    => 'shared',
			'dedicated' => 'dedicated',
			default     => $detectedShared ? 'shared' : 'dedicated',
		};
	}

	/**
	 * Para la config compilada.
	 *
	 * @return array{shared: bool, panel: string}
	 */
	public static function compile( string $setting ): array {
		$detected = self::detect();
		return [
			'shared' => 'shared' === self::effective( $setting, $detected['shared'] ),
			'panel'  => $detected['panel'],
		];
	}

	/**
	 * Perfil compartido según la config compilada (recalentado, en cron).
	 */
	public static function compiledShared(): bool {
		$hosting = Runtime::$config?->get( 'hosting', [] );
		return is_array( $hosting ) && true === ( $hosting['shared'] ?? false );
	}

	/**
	 * Cada vez que corre el cron se anota la hora (como mucho cada 5 minutos: una lectura y, a veces, una
	 * escritura). Se llama en wp-cron.php y desde la consola (watchCli()).
	 */
	public static function noteCron(): void {
		$last = (int) get_option( self::CRON_OPTION, 0 );
		if ( time() - $last >= 300 ) {
			update_option( self::CRON_OPTION, time(), false );
		}
	}

	/**
	 * El cron del sistema también puede correr con WP-CLI (`wp cron event run --due-now`), que ejecuta los
	 * eventos sin pasar por wp-cron.php: sin esto, la alerta decía que el cron estaba parado en sitios donde
	 * corre cada 5 minutos. Se registra solo en las peticiones de la consola.
	 *
	 * - WP-CLI dispara `before_invoke:cron event run` antes de ese comando (WP_CLI\Dispatcher\Subcommand).
	 * - La cola de Action Scheduler (`action_scheduler_before_process_queue`) cubre `wp action-scheduler run`,
	 *   que ejecuta las tareas del plugin aunque no pase por WP-Cron. Su ejecutor asíncrono por admin-ajax no
	 *   cuenta: depende de que alguien navegue por el admin y escondería una tarea del sistema parada.
	 */
	public static function watchCli(): void {
		$addHook = [ 'WP_CLI', 'add_hook' ];
		if ( is_callable( $addHook ) ) {
			call_user_func( $addHook, 'before_invoke:cron event run', [ self::class, 'noteCron' ] );
		}
		add_action( 'action_scheduler_before_process_queue', [ self::class, 'noteCron' ] );
	}

	/**
	 * Comandos para la tarea del sistema: por HTTP, con PHP (sin pasar por la red ni por Cloudflare) y con
	 * WP-CLI. Cualquiera de los tres cuenta como cron que corre.
	 *
	 * @return array{http: string, php: string, wp_cli: string}
	 */
	public static function cronCommands( string $siteUrl, string $abspath ): array {
		$cron = rtrim( $siteUrl, '/' ) . '/wp-cron.php?doing_wp_cron';
		$dir  = rtrim( $abspath, '/' );
		return [
			'http'   => '*/5 * * * * curl -fsS ' . $cron . ' >/dev/null 2>&1',
			'php'    => '*/5 * * * * cd ' . $dir . ' && php -q wp-cron.php >/dev/null 2>&1',
			'wp_cli' => '*/5 * * * * cd ' . $dir . ' && wp cron event run --due-now --quiet >/dev/null 2>&1',
		];
	}

	/**
	 * Dónde se crea la tarea en cada panel.
	 */
	public static function cronSteps( string $panel ): string {
		return match ( $panel ) {
			'cpanel'      => __( 'cPanel → Avanzado → Trabajos de cron (Cron Jobs) → «Una vez cada cinco minutos» → pega el comando → Agregar.', 'imagina-turbo' ),
			'directadmin' => __( 'DirectAdmin → Funciones avanzadas → Trabajos de cron → cada 5 minutos (*/5) → pega el comando.', 'imagina-turbo' ),
			'plesk'       => __( 'Plesk → el dominio → Tareas programadas → Añadir tarea → «Recuperar una URL» con la dirección de wp-cron.php, cada 5 minutos.', 'imagina-turbo' ),
			default       => __( 'En el panel del hosting, sección de tareas programadas o cron: una tarea cada 5 minutos con el comando.', 'imagina-turbo' ),
		};
	}

	/**
	 * Alertas del cron (función pura).
	 *
	 * @return list<array{level: string, code: string, message: string}>
	 */
	public static function cronAlerts( bool $edgeHtml, bool $cronDisabled, int $lastCron, int $watchSince, int $now, string $panel ): array {
		if ( ! $cronDisabled && $edgeHtml ) {
			return [
				[
					'level'   => 'warning',
					'code'    => 'cron_visits',
					'message' => __( 'Cloudflare sirve el HTML, así que casi ninguna visita llega a WordPress y WP-Cron, que corre con las visitas, se atrasa: purgas, recalentado y tareas programadas llegan tarde. Crea una tarea del sistema cada 5 minutos (comando en Ajustes rápidos → Cron del sistema) y después define DISABLE_WP_CRON en wp-config.php.', 'imagina-turbo' ) . ' ' . self::cronSteps( $panel ),
				],
			];
		}
		$silentSince = $lastCron > 0 ? $lastCron : $watchSince;
		if ( $cronDisabled && $silentSince > 0 && $now - $silentSince > self::CRON_STALE ) {
			$minutes = (int) floor( ( $now - $silentSince ) / 60 );
			return [
				[
					'level'   => 'error',
					'code'    => 'cron_stalled',
					'message' => sprintf(
						/* translators: %d: minutos. */
						__( 'WP-Cron está desactivado (DISABLE_WP_CRON) y el cron no corre desde hace %d minutos: ni wp-cron.php ni «wp cron event run» de WP-CLI. La tarea del sistema no está corriendo: purgas, recalentado y tareas programadas están detenidos. Revisa la tarea en el panel del hosting (comandos con PHP, WP-CLI o curl en Ajustes rápidos → Cron del sistema).', 'imagina-turbo' ),
						$minutes
					) . ' ' . self::cronSteps( $panel ),
				],
			];
		}
		return [];
	}

	/**
	 * Clasifica la respuesta de una petición del sitio a sí mismo (función pura).
	 *
	 * La prueba de admin-ajax pide la acción del plugin, que responde 200 con $token (ajaxLoopback()). Un
	 * 200 sin la marca es otra cosa contestando por WordPress (página de bloqueo, de mantenimiento o una
	 * caché). Un 400 con «0» o vacío es admin-ajax sin manejador para la acción (versiones anteriores, sin
	 * la acción): WordPress respondió igual. Requests descarta un cuerpo «0» (`! empty( $body )`), así que
	 * llega vacío.
	 *
	 * Redirecciones (0.27.0): a Cloudflare Access (status access), a otro dominio o con/sin www
	 * (redirect_host) o a otra página del mismo dominio (redirect). Las que van a la misma ruta del mismo
	 * dominio (http → https) las sigue loopback() antes de llegar aquí.
	 *
	 * @param array<string, string> $headers   Cabeceras en minúsculas.
	 * @param string                $token     Marca que debe traer la respuesta de admin-ajax ('' = no se comprueba).
	 * @param string                $requested URL pedida (para comparar con a dónde redirige).
	 * @return array{status: string, message: string}
	 */
	public static function classify( string $id, int $code, array $headers, string $body, string $error, string $token = '', string $requested = '' ): array {
		$location   = self::absoluteLocation( $headers['location'] ?? '', $requested );
		$redirect   = $code >= 300 && $code < 400;
		$otherHost  = $redirect && '' !== $requested && '' !== $location && strtolower( (string) parse_url( $location, PHP_URL_HOST ) ) !== strtolower( (string) parse_url( $requested, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- función pura.
		$cloudflare = isset( $headers['cf-ray'] ) || str_contains( strtolower( $headers['server'] ?? '' ), 'cloudflare' );
		// admin-ajax sin manejador responde 400 con «0»; la REST puede negarse a anónimos con su propio JSON: WordPress respondió.
		$wordpress = ( 'ajax' === $id && 400 === $code && in_array( trim( $body ), [ '', '0' ], true ) ) || ( 'rest' === $id && in_array( $code, [ 401, 403 ], true ) && str_contains( $body, '"code"' ) );
		$foreign   = 'ajax' === $id && '' !== $token && $code >= 200 && $code < 300 && ! str_contains( $body, $token );
		$timeout   = 0 === $code && 1 === preg_match( '/timed out|time-?out|cURL error 28/i', $error );
		return match ( true ) {
			$timeout => [
				'status'  => 'timeout',
				/* translators: %s: error de la conexión. */
				'message' => sprintf( __( 'El servidor no recibe respuesta de su propio dominio en 10 segundos (%s).', 'imagina-turbo' ), $error ),
			],
			0 === $code => [
				'status'  => 'connection',
				/* translators: %s: error de la conexión. */
				'message' => sprintf( __( 'El servidor no consigue conectarse a su propio dominio (%s).', 'imagina-turbo' ), '' !== $error ? $error : __( 'sin respuesta', 'imagina-turbo' ) ),
			],
			$foreign => [
				'status'  => 'unexpected',
				'message' => __( 'Responde, pero no contesta WordPress (una página de bloqueo, de mantenimiento o una caché delante).', 'imagina-turbo' ),
			],
			( $code >= 200 && $code < 300 ) || $wordpress => [
				'status'  => 'ok',
				'message' => __( 'Responde.', 'imagina-turbo' ),
			],
			$redirect && CloudflareAccess::isAccessUrl( $location ) => [
				'status'  => 'access',
				'message' => __( 'Cloudflare Access protege esta dirección y manda al login a quien no ha iniciado sesión en Access, también al propio servidor.', 'imagina-turbo' ),
			],
			$otherHost => [
				'status'  => 'redirect_host',
				/* translators: 1: dominio pedido, 2: dominio al que redirige. */
				'message' => sprintf( __( 'Redirige a otro dominio: de %1$s a %2$s.', 'imagina-turbo' ), (string) parse_url( $requested, PHP_URL_HOST ), (string) parse_url( $location, PHP_URL_HOST ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- función pura.
			],
			$redirect => [
				'status'  => 'redirect',
				/* translators: %s: destino de la redirección. */
				'message' => sprintf( __( 'Redirige a otra página: %s.', 'imagina-turbo' ), '' !== $location ? $location : '—' ),
			],
			401 === $code => [
				'status'  => 'auth',
				'message' => __( 'Pide usuario y contraseña (protección de directorio del hosting).', 'imagina-turbo' ),
			],
			508 === $code => [
				'status'  => 'limit',
				'message' => __( 'El hosting está al límite de recursos de la cuenta (508, CloudLinux).', 'imagina-turbo' ),
			],
			// Un desafío de Cloudflare lleva cf-mitigated: challenge (documentado). Un 403 que pasó por Cloudflare
			// puede venir del hosting o de una regla de la zona: no se culpa a ninguno sin esa marca.
			'challenge' === strtolower( $headers['cf-mitigated'] ?? '' ) => [
				'status'  => 'cloudflare',
				'message' => __( 'Cloudflare desafía al propio servidor (Bot Fight Mode o una regla de la zona).', 'imagina-turbo' ),
			],
			403 === $code => [
				'status'  => 'forbidden',
				'message' => $cloudflare
					? __( 'Respuesta 403: lo bloquea el firewall del hosting (ModSecurity u otro) o una regla de Cloudflare.', 'imagina-turbo' )
					: __( 'Respuesta 403: lo bloquea el firewall del hosting (ModSecurity u otro).', 'imagina-turbo' ),
			],
			429 === $code || 503 === $code => [
				'status'  => 'busy',
				/* translators: %d: código HTTP. */
				'message' => sprintf( __( 'El servidor rechaza peticiones por exceso de uso (%d).', 'imagina-turbo' ), $code ),
			],
			default => [
				'status'  => 'error',
				/* translators: %d: código HTTP. */
				'message' => sprintf( __( 'Error del servidor (%d).', 'imagina-turbo' ), $code ),
			],
		};
	}

	/**
	 * Funciones que dependen de cada prueba.
	 *
	 * @return array<string, string>
	 */
	public static function affects(): array {
		return [
			'home' => __( 'Recalentado, auditoría de caché, verificación de fragmentos, prueba de las reglas del .htaccess, inspector de assets, detección de la caché del servidor y medición de páginas del conector.', 'imagina-turbo' ),
			'rest' => __( 'Experimentos de carga condicional en rutas REST.', 'imagina-turbo' ),
			'ajax' => __( 'Experimentos de carga condicional en admin-ajax y wc-ajax.', 'imagina-turbo' ),
			'cron' => __( 'WP-Cron no puede lanzarse solo con las visitas: purgas, recalentado y tareas programadas dependen de una tarea del sistema con PHP.', 'imagina-turbo' ),
		];
	}

	/**
	 * Qué pedir o hacer según el fallo.
	 */
	public static function advice( string $status, string $serverIp, string $host = '' ): string {
		$ip   = '' !== $serverIp ? $serverIp : __( 'la del servidor', 'imagina-turbo' );
		$host = '' !== $host ? $host : __( 'tu-dominio', 'imagina-turbo' );
		return match ( $status ) {
			/* translators: %s: IP. */
			'connection' => sprintf( __( 'Pide al hosting que el servidor pueda conectarse a su propio dominio (loopback; IP %s). Mientras tanto, usa la tarea del sistema con PHP para WP-Cron.', 'imagina-turbo' ), $ip ),
			/* translators: %s: IP. */
			'forbidden'  => sprintf( __( 'Pide al hosting que excluya la IP del servidor (%s) de ModSecurity o de su firewall para este dominio. Si el sitio está en Cloudflare, revisa también el registro de eventos de seguridad de la zona.', 'imagina-turbo' ), $ip ),
			/* translators: %s: IP. */
			'cloudflare' => sprintf( __( 'En Cloudflare, revisa Bot Fight Mode y las reglas de la zona para que dejen pasar al servidor (IP %s). Las excepciones del Firewall de Imagina Turbo solo cubren sus propias reglas.', 'imagina-turbo' ), $ip ),
			/* translators: %s: IP. */
			'timeout'    => sprintf( __( 'La conexión se queda colgada: casi siempre es un firewall del servidor o del hosting que descarta (en vez de rechazar) las peticiones del servidor a su propio dominio, o PHP sin procesos libres. Pide al hosting que permita las conexiones de la IP %s a su propio dominio (puertos 80 y 443) y revisa si PHP-FPM está saturado.', 'imagina-turbo' ), $ip ),
			'error'      => __( 'El servidor respondió con un error. Revisa el registro de errores de PHP o del servidor a la hora de la prueba (en Plesk: Sitios web y dominios → Registros).', 'imagina-turbo' ),
			'auth'       => __( 'Quita la protección con contraseña del directorio o pide al hosting que la excluya para el propio servidor.', 'imagina-turbo' ),
			'limit', 'busy' => __( 'El plan está al límite de recursos. Las tareas de Imagina Turbo se pausan solas cuando pasa; si se repite, el plan se queda corto para el tráfico del sitio.', 'imagina-turbo' ),
			/* translators: %s: dominio. */
			'access'     => sprintf( __( 'Si quieres que el propio servidor (y los visitantes) puedan usarlo: en Cloudflare Zero Trust → Access → Aplicaciones, crea una aplicación para %1$s/wp-admin/admin-ajax.php (y, si hace falta, %1$s/wp-admin/admin-post.php) con una política «Bypass» para «Everyone». El resto de /wp-admin sigue protegido.', 'imagina-turbo' ), $host ),
			'redirect_host' => __( 'La dirección del sitio (Ajustes → Generales) no coincide con el dominio que responde (con o sin www, u otro dominio): corrige la dirección o la redirección del servidor para que coincidan.', 'imagina-turbo' ),
			'redirect'   => __( 'Redirige a otra página del mismo sitio: suele ser un modo mantenimiento, un plugin de seguridad o una regla del servidor. Revisa quién hace esa redirección.', 'imagina-turbo' ),
			'unexpected' => __( 'Abre /wp-admin/admin-ajax.php?action=itb_loopback_test en una ventana privada: debe mostrar {"success":true,…}. Si aparece otra cosa, un plugin de seguridad o de mantenimiento, el hosting o una caché lo intercepta.', 'imagina-turbo' ),
			default      => '',
		};
	}

	/**
	 * Marca que devuelve la acción de la prueba: no revela nada (HMAC de un texto fijo con las sales del
	 * sitio) y solo la produce este WordPress.
	 */
	public static function loopbackToken(): string {
		return substr( hash_hmac( 'sha256', 'itb-loopback', wp_salt( 'nonce' ) ), 0, 16 );
	}

	/**
	 * Respuesta de admin-ajax a la prueba (con y sin sesión): 200 con la marca. Sin un manejador,
	 * admin-ajax responde 400 con «0» y la prueba no podía distinguirlo de un bloqueo.
	 */
	public static function ajaxLoopback(): void {
		wp_send_json_success( [ 'token' => self::loopbackToken() ] );
	}

	/**
	 * Prueba las peticiones del sitio a sí mismo como visitante y guarda el resultado.
	 *
	 * @return array{version: int, at: int, ok: bool, server_ip: string, checks: list<Check>}
	 */
	public static function loopback(): array {
		$checks   = [
			'home' => [ 'GET', home_url( '/?itb_loopback=' . wp_rand( 1000, 999999 ) ), [] ],
			'rest' => [ 'GET', rest_url(), [] ],
			'ajax' => [ 'POST', admin_url( 'admin-ajax.php' ), [ 'action' => self::LOOPBACK_ACTION ] ],
			'cron' => [ 'GET', site_url( 'wp-cron.php?doing_wp_cron=' . sprintf( '%.22F', microtime( true ) ) ), [] ],
		];
		$out      = [];
		$homeAjax = null;
		foreach ( $checks as $id => [ $method, $url, $body ] ) {
			$start    = microtime( true );
			$response = self::request( $method, $url, $body );
			$followed = 0;
			// Una redirección a la misma ruta del mismo dominio (http → https) se sigue una vez y se juzga
			// por la respuesta final.
			$location = self::absoluteLocation( $response['headers']['location'] ?? '', $url );
			if ( $response['code'] >= 300 && $response['code'] < 400 && self::sameTarget( $url, $location ) ) {
				$followed = $response['code'];
				$response = self::request( $method, $location, $body );
				$url      = $location;
			}
			if ( 'home' === $id && 200 === $response['code'] ) {
				// ¿El HTML público usa admin-ajax o admin-post? Si no, que Access los proteja no afecta a los visitantes.
				$homeAjax = str_contains( $response['body'], 'admin-ajax.php' ) || str_contains( $response['body'], 'admin-post.php' );
			}
			$result = self::classify( $id, $response['code'], $response['headers'], substr( $response['body'], 0, 2000 ), $response['error'], 'ajax' === $id ? self::loopbackToken() : '', $url );
			$out[]  = [
				'id'       => $id,
				'url'      => strtok( $url, '?' ) ?: $url,
				'status'   => $result['status'],
				'code'     => $response['code'],
				'ms'       => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'message'  => $result['message'],
				'location' => substr( (string) strtok( self::absoluteLocation( $response['headers']['location'] ?? '', $url ), '?' ), 0, 200 ),
				'followed' => $followed,
				'impact'   => '',
			];
		}
		foreach ( $out as $i => $check ) {
			if ( 'ajax' === $check['id'] && 'access' === $check['status'] && null !== $homeAjax ) {
				$out[ $i ]['impact'] = $homeAjax ? 'visitors' : 'internal';
			}
		}
		$serverIp = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
		$report   = [
			'version'   => self::LOOPBACK_VERSION,
			'at'        => time(),
			'ok'        => [] === array_filter( $out, static fn( array $c ): bool => 'ok' !== $c['status'] && 'internal' !== $c['impact'] ),
			'server_ip' => false !== filter_var( $serverIp, FILTER_VALIDATE_IP ) ? $serverIp : '',
			'checks'    => $out,
		];
		update_option( self::LOOPBACK_OPTION, $report, false );
		return $report;
	}

	/**
	 * Último resultado de la prueba.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function lastLoopback(): ?array {
		$value = get_option( self::LOOPBACK_OPTION, null );
		if ( ! is_array( $value ) ) {
			return null;
		}
		// Informes de versiones anteriores (0.25.x y 0.26.0): admin-ajax sin manejador, redirecciones sin
		// seguir, sin Cloudflare Access. No avisan; la prueba se repite sola enseguida.
		if ( (int) ( $value['version'] ?? 0 ) < self::LOOPBACK_VERSION ) {
			$value['outdated'] = true;
			if ( function_exists( 'as_schedule_single_action' ) || function_exists( 'wp_schedule_single_event' ) ) {
				Warmer::schedule( Jobs::LOOPBACK_CHECK, 60 );
			}
			return $value;
		}
		return self::withCronImpact( $value, defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, (int) get_option( self::CRON_OPTION, 0 ), time() );
	}

	/**
	 * Con DISABLE_WP_CRON y la tarea del sistema al día, que wp-cron.php no responda por loopback no
	 * importa: el cron no depende de eso (función pura).
	 *
	 * @param array<string, mixed> $report Informe.
	 * @return array<string, mixed>
	 */
	public static function withCronImpact( array $report, bool $cronDisabled, int $lastCron, int $now ): array {
		if ( ! $cronDisabled || $lastCron <= 0 || $now - $lastCron > self::CRON_STALE || ! is_array( $report['checks'] ?? null ) ) {
			return $report;
		}
		$failing = false;
		foreach ( $report['checks'] as $i => $check ) {
			if ( ! is_array( $check ) ) {
				continue;
			}
			if ( 'cron' === ( $check['id'] ?? '' ) && 'ok' !== ( $check['status'] ?? 'ok' ) ) {
				$report['checks'][ $i ]['impact']  = 'none';
				$report['checks'][ $i ]['message'] = (string) ( $check['message'] ?? '' ) . ' ' . sprintf(
					/* translators: %d: minutos. */
					__( 'No importa: el cron lo ejecuta la tarea del sistema (corrió hace %d min).', 'imagina-turbo' ),
					max( 0, intdiv( $now - $lastCron, 60 ) )
				);
			}
			$check = $report['checks'][ $i ];
			if ( 'ok' !== ( $check['status'] ?? 'ok' ) && ! in_array( $check['impact'] ?? '', [ 'none', 'internal' ], true ) ) {
				$failing = true;
			}
		}
		$report['ok'] = ! $failing;
		return $report;
	}

	/**
	 * Petición del sitio a sí mismo como visitante.
	 *
	 * @param array<string, string> $body Cuerpo (POST).
	 * @return array{code: int, headers: array<string, string>, body: string, error: string}
	 */
	private static function request( string $method, string $url, array $body ): array {
		$response = wp_remote_request(
			$url,
			[
				'method'      => $method,
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => Warmer::USER_AGENT,
				'body'        => $body,
				'cookies'     => [],
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core para loopback.
			]
		);
		if ( is_wp_error( $response ) ) {
			return [
				'code'    => 0,
				'headers' => [],
				'body'    => '',
				'error'   => substr( sanitize_text_field( $response->get_error_message() ), 0, 200 ),
			];
		}
		$headers = [];
		foreach ( [ 'server', 'cf-ray', 'cf-mitigated', 'location' ] as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			$value = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			if ( '' !== $value ) {
				$headers[ $name ] = substr( sanitize_text_field( $value ), 0, 500 );
			}
		}
		return [
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'error'   => '',
		];
	}

	/**
	 * Location absoluta (una relativa se resuelve con la URL pedida).
	 */
	public static function absoluteLocation( string $location, string $requested ): string {
		$location = trim( $location );
		if ( '' === $location || 1 === preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$scheme = (string) parse_url( $requested, PHP_URL_SCHEME ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- función pura.
		$host   = (string) parse_url( $requested, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- función pura.
		if ( '' === $scheme || '' === $host ) {
			return $location;
		}
		return str_starts_with( $location, '//' ) ? $scheme . ':' . $location : $scheme . '://' . $host . '/' . ltrim( $location, '/' );
	}

	/**
	 * La redirección lleva a la misma ruta del mismo dominio (solo cambia el esquema o la consulta).
	 */
	public static function sameTarget( string $requested, string $location ): bool {
		if ( '' === $location || $requested === $location ) {
			return false;
		}
		$host = static fn( string $u ): string => strtolower( (string) parse_url( $u, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- función pura.
		$path = static fn( string $u ): string => (string) parse_url( $u, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- función pura.
		return '' !== $host( $requested ) && $host( $requested ) === $host( $location ) && $path( $requested ) === $path( $location );
	}

	/**
	 * Alertas del perfil: cron, prueba de loopback fallida (últimos 7 días) y recalentado frenado por el
	 * hosting (últimas 24 h).
	 *
	 * @param bool                $edgeHtml El HTML se guarda en Cloudflare (coordinador en modo cabeceras).
	 * @param array<string, mixed> $warmer  Estado del recalentado.
	 * @return list<array{level: string, code: string, message: string}>
	 */
	public static function alerts( bool $edgeHtml, array $warmer ): array {
		$watch = (int) get_option( self::CRON_WATCH_OPTION, 0 );
		if ( 0 === $watch ) {
			$watch = time();
			update_option( self::CRON_WATCH_OPTION, $watch, false );
		}
		$panel  = self::detect()['panel'];
		$alerts = self::cronAlerts( $edgeHtml, defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, (int) get_option( self::CRON_OPTION, 0 ), $watch, time(), $panel );

		$loopback = self::lastLoopback();
		$alert    = null !== $loopback && (int) ( $loopback['at'] ?? 0 ) > time() - 7 * DAY_IN_SECONDS ? self::loopbackAlert( $loopback ) : null;
		if ( null !== $alert ) {
			$alerts[] = $alert;
		}

		$limitedAt = (int) ( $warmer['limited_at'] ?? 0 );
		if ( $limitedAt > time() - DAY_IN_SECONDS ) {
			$alerts[] = [
				'level'   => 'info',
				'code'    => 'warm_limited',
				/* translators: %d: código HTTP. */
				'message' => sprintf( __( 'El hosting frenó el recalentado (HTTP %d): se pausó y se reanuda solo. Si se repite, el plan está al límite de recursos.', 'imagina-turbo' ), (int) ( $warmer['limited_code'] ?? 0 ) ),
			];
		}
		return $alerts;
	}

	/**
	 * Alerta del último informe (función pura): solo por lo que importa. Lo que no se usa (WP-Cron con
	 * la tarea del sistema) no avisa; lo que no afecta a los visitantes (admin-ajax detrás de Cloudflare
	 * Access sin que el HTML público lo use) avisa como información.
	 *
	 * @param array<string, mixed> $report Informe.
	 * @return array{level: string, code: string, message: string}|null
	 */
	public static function loopbackAlert( array $report ): ?array {
		if ( true === ( $report['outdated'] ?? false ) ) {
			return null;
		}
		$failed   = [];
		$internal = true;
		foreach ( is_array( $report['checks'] ?? null ) ? $report['checks'] : [] as $check ) {
			if ( ! is_array( $check ) || 'ok' === ( $check['status'] ?? 'ok' ) || 'none' === ( $check['impact'] ?? '' ) ) {
				continue;
			}
			$failed[] = (string) ( $check['id'] ?? '' );
			$internal = $internal && 'internal' === ( $check['impact'] ?? '' );
		}
		if ( [] === $failed ) {
			return null;
		}
		return $internal ? [
			'level'   => 'info',
			'code'    => 'loopback',
			/* translators: %s: pruebas. */
			'message' => sprintf( __( 'Cloudflare Access protege %s para quien no ha iniciado sesión, también para el propio servidor. A los visitantes no les afecta (el HTML público no lo usa); solo los experimentos de carga condicional en admin-ajax quedan sin probar. Detalle en Diagnóstico → Hosting.', 'imagina-turbo' ), implode( ', ', $failed ) ),
		] : [
			'level'   => 'warning',
			'code'    => 'loopback',
			/* translators: %s: pruebas fallidas. */
			'message' => sprintf( __( 'El sitio no puede llamarse a sí mismo (%s): algunas funciones quedan limitadas. Detalle y qué hacer en Diagnóstico → Hosting.', 'imagina-turbo' ), implode( ', ', $failed ) ),
		];
	}

	/**
	 * La ruta está dentro de open_basedir (o no hay open_basedir).
	 */
	private static function allowed( string $path, string $basedir ): bool {
		if ( '' === trim( $basedir ) ) {
			return true;
		}
		foreach ( explode( PATH_SEPARATOR, $basedir ) as $dir ) {
			$dir = trim( $dir );
			if ( '' !== $dir && str_starts_with( $path, rtrim( $dir, '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * «256M» → bytes (-1 = sin límite → 0).
	 */
	private static function bytes( string $value ): int {
		$value = trim( $value );
		if ( '' === $value || '-1' === $value ) {
			return 0;
		}
		$unit   = strtolower( substr( $value, -1 ) );
		$number = (int) $value;
		return match ( $unit ) {
			'g' => $number * 1024 * 1024 * 1024,
			'm' => $number * 1024 * 1024,
			'k' => $number * 1024,
			default => $number,
		};
	}
}
