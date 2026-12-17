<?php
/**
 * Límite de intentos de inicio de sesión (0.30.0, parte del escudo).
 *
 * Cuenta los inicios de sesión fallidos y las solicitudes de contraseña de cada IP (la IPv6 por su /64)
 * y, al llegar al tope, la bloquea durante el resto de la ventana: N fallos en 15 minutos o 5×N en un
 * día. Bloqueada, la contraseña ni se comprueba, así que tampoco cuesta CPU. Cubre wp-login.php, el
 * formulario de WooCommerce, XML-RPC y cualquier plugin que use wp_signon(). Con la IP bloqueada,
 * tampoco se prueban contraseñas de aplicación.
 *
 * Por IP y no por usuario: un tope por usuario dejaría a cualquiera bloquear la cuenta del
 * administrador. Una IP privada o de loopback no se limita (es un proxy delante de WordPress que no
 * pasa la IP real: bloquearla dejaría fuera a todos), ni quien tiene la cookie firmada de
 * administrador.
 *
 * Los errores de usuario inexistente y de contraseña incorrecta llevan el mismo texto, sin el nombre
 * de usuario: el formulario deja de confirmar qué usuarios existen. Los códigos de error no cambian,
 * así que los plugins que los miran siguen igual.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\Shield;

use ImaginaTurbo\Core\Container;
use ImaginaTurbo\Core\Events\EventLog;
use ImaginaTurbo\Core\Safety\AdminBypassCookie;
use ImaginaTurbo\Modules\Rum\RumCollector;
use ImaginaTurbo\Support\Throttle;

/**
 * Ganchos del límite.
 */
final class LoginGuard {

	public const CODE  = 'itb_login_locked';
	public const SHORT = 900;
	public const LONG  = 86400;

	/** Errores que revelan si el usuario existe. */
	public const GENERIC_CODES = [ 'invalid_username', 'invalid_email', 'incorrect_password' ];

	private ?bool $locked = null;

	public function __construct( private readonly Container $container, private readonly int $attempts ) {}

	public function register(): void {
		add_filter( 'wp_authenticate_user', [ $this, 'beforePassword' ], 1 );
		add_filter( 'authenticate', [ $this, 'genericErrors' ], 998 );
		add_filter( 'authenticate', [ $this, 'backstop' ], 999 );
		add_action( 'wp_login_failed', [ $this, 'failed' ], 10, 2 );
		add_action( 'lostpassword_post', [ $this, 'lostPassword' ], 1 );
		add_filter( 'application_password_is_api_request', [ $this, 'applicationPasswords' ], 99 );
	}

	/**
	 * Llave de la IP del cliente, o '' si no se limita (sin IP, privada, de loopback o con la cookie de
	 * administrador).
	 *
	 * @param array<mixed> $server  $_SERVER.
	 * @param array<mixed> $cookies $_COOKIE.
	 */
	public static function clientKey( array $server, array $cookies ): string {
		$ip     = RumCollector::clientIp( $server );
		$bucket = RumCollector::ipBucket( $ip );
		// La IPv4 que llega como ::ffff:a.b.c.d se revisa ya convertida.
		$plain = false !== filter_var( $bucket, FILTER_VALIDATE_IP ) ? $bucket : $ip;
		if ( '' === $ip || false === filter_var( $plain, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return '';
		}
		return AdminBypassCookie::isValidRequest( $cookies ) ? '' : $bucket;
	}

	/**
	 * ¿La IP llegó al tope en alguna de las dos ventanas?
	 */
	public static function lockedFor( string $key, int $attempts ): bool {
		if ( '' === $key ) {
			return false;
		}
		$counts = Throttle::count( 'login', $key, [ self::SHORT, self::LONG ] );
		return ( $counts[ self::SHORT ] ?? 0 ) >= $attempts || ( $counts[ self::LONG ] ?? 0 ) >= $attempts * 5;
	}

	private function key(): string {
		return self::clientKey( $_SERVER, $_COOKIE ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- la IP se valida con filter_var; la cookie la valida su firma.
	}

	private function locked(): bool {
		$this->locked ??= self::lockedFor( $this->key(), $this->attempts );
		return $this->locked;
	}

	public static function error(): \WP_Error {
		return new \WP_Error( self::CODE, __( '<strong>Error:</strong> demasiados intentos fallidos desde tu conexión. Espera unos minutos y vuelve a intentarlo.', 'imagina-turbo' ) );
	}

	/**
	 * Antes de comprobar la contraseña (usuario o email y contraseña): bloqueada, ni se calcula el hash.
	 *
	 * @param mixed $user Usuario o error.
	 * @return mixed
	 */
	public function beforePassword( mixed $user ): mixed {
		return $user instanceof \WP_User && $this->locked() ? self::error() : $user;
	}

	/**
	 * Respaldo para los demás caminos de autenticación (contraseñas de aplicación en XML-RPC, plugins de
	 * acceso): con la IP bloqueada, ni un acierto entra.
	 *
	 * @param mixed $user Usuario, error o null.
	 * @return mixed
	 */
	public function backstop( mixed $user ): mixed {
		if ( null === $user || ( $user instanceof \WP_Error && self::CODE === $user->get_error_code() ) ) {
			return $user;
		}
		return $this->locked() ? self::error() : $user;
	}

	/**
	 * Mismo texto para usuario inexistente y contraseña incorrecta.
	 *
	 * @param mixed $user Usuario, error o null.
	 * @return mixed
	 */
	public function genericErrors( mixed $user ): mixed {
		return $user instanceof \WP_Error ? self::generic( $user, wp_lostpassword_url() ) : $user;
	}

	/**
	 * Cambia el texto de un error de credenciales por uno que no dice si el usuario existe.
	 */
	public static function generic( \WP_Error $error, string $lostUrl ): \WP_Error {
		$codes = $error->get_error_codes();
		$code  = $error->get_error_code();
		if ( 1 !== count( $codes ) || ! in_array( $code, self::GENERIC_CODES, true ) ) {
			return $error;
		}
		return new \WP_Error(
			$code,
			sprintf(
				/* translators: %s: URL para recuperar la contraseña. */
				__( '<strong>Error:</strong> el usuario o la contraseña no son correctos. <a href="%s">¿Olvidaste tu contraseña?</a>', 'imagina-turbo' ),
				esc_url( $lostUrl )
			),
			$error->get_error_data( (string) $code )
		);
	}

	/**
	 * Cuenta el fallo (no los del propio bloqueo, que solo alargarían la espera).
	 *
	 * @param mixed $username Usuario.
	 * @param mixed $error    Error.
	 */
	public function failed( mixed $username = '', mixed $error = null ): void {
		if ( $error instanceof \WP_Error && self::CODE === $error->get_error_code() ) {
			return;
		}
		$this->hit();
	}

	/**
	 * Cada solicitud de contraseña cuenta como un intento: sin tope, un bot manda cientos de correos.
	 *
	 * @param mixed $errors Errores del formulario.
	 */
	public function lostPassword( mixed $errors ): void {
		// Con sesión es un administrador enviando el enlace desde Usuarios, no un bot.
		if ( ! $errors instanceof \WP_Error || is_user_logged_in() ) {
			return;
		}
		if ( $this->locked() ) {
			$errors->add( self::CODE, self::error()->get_error_message() );
			return;
		}
		$this->hit();
	}

	/**
	 * Con la IP bloqueada, la petición no intenta autenticarse con una contraseña de aplicación (sigue
	 * como visitante).
	 *
	 * @param mixed $isApi Petición de API.
	 * @return mixed
	 */
	public function applicationPasswords( mixed $isApi ): mixed {
		return true === $isApi && $this->locked() ? false : $isApi;
	}

	private function hit(): void {
		$key = $this->key();
		if ( '' === $key ) {
			return;
		}
		$counts       = Throttle::add( 'login', $key, [ self::SHORT, self::LONG ] );
		$short        = $counts[ self::SHORT ] ?? 0;
		$long         = $counts[ self::LONG ] ?? 0;
		$this->locked = $short >= $this->attempts || $long >= $this->attempts * 5;
		if ( $short !== $this->attempts && $long !== $this->attempts * 5 ) {
			return;
		}
		// Un registro cada 15 minutos como mucho: un ataque desde miles de IPs no llena el registro.
		if ( ( Throttle::add( 'loginlog', 'all', [ self::SHORT ] )[ self::SHORT ] ?? 0 ) > 1 ) {
			return;
		}
		$this->container->get( EventLog::class )->warning(
			'shield',
			'login_locked',
			__( 'Una IP quedó bloqueada por intentos fallidos de inicio de sesión.', 'imagina-turbo' ),
			[
				'ip'       => $key,
				'attempts' => $short >= $this->attempts ? $short : $long,
				'window'   => $short >= $this->attempts ? '15m' : '24h',
			]
		);
	}
}
