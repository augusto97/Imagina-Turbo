<?php
/**
 * Etapa temprana: se ejecuta desde el loader MU, antes de cargar los plugins.
 *
 * Presupuesto: < 0,3 ms y < 150 KB. Solo carga los archivos estrictamente necesarios
 * (sin autoloader de Composer) y no usa funciones de WordPress ni la base de datos.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Core;

use ImaginaTurbo\Core\Config\CompiledConfig;
use ImaginaTurbo\Core\Request\RequestClassifier;
use ImaginaTurbo\Core\Request\RequestType;
use ImaginaTurbo\Core\Safety\AdminBypassCookie;
use ImaginaTurbo\Core\Safety\DataFile;
use ImaginaTurbo\Modules\Profiler\Collector;
use ImaginaTurbo\Core\Safety\KillSwitch;
use ImaginaTurbo\Core\Safety\SafeMode;

/**
 * Orquesta kill switch, modo seguro, config compilada y clasificación.
 */
final class EarlyLoader {

	/** Igual que AdminBypassCookie::DIAG_NAME (repetido para no cargar esa clase en cada request). */
	public const DIAG_COOKIE = 'itb_diag';

	/** Debe coincidir con SafeMode::FLAG (se repite para no cargar la clase en cada request). */
	public const SAFE_MODE_FLAG = 'safe-mode.php';

	/** Tipos fatales (igual que SafeMode::FATAL_TYPES). */
	private const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	/** Tipos de request donde puede haber reglas de carga condicional (docs/02 módulo 4). */
	public const FILTERABLE = [ RequestType::WcAjax, RequestType::AdminAjax, RequestType::Rest, RequestType::StaticMiss ];

	/** Igual que RumCollector::QUERY. */
	public const RUM_QUERY = 'itb-rum';

	/** Igual que ExperimentCookie::NAME. */
	public const EXPERIMENT_COOKIE = 'itb_exp';

	/** Registro de fatales en requests filtrados (lo lee la vigilancia de reglas). Con guarda (DataFile). */
	public const FILTER_FAULTS = 'filter-faults.php';

	/** Nombre hasta la 0.21.1. */
	public const FILTER_FAULTS_LEGACY = 'filter-faults.log';

	private static bool $shutdownRegistered = false;

	/**
	 * Punto de entrada desde mu-plugins.
	 *
	 * @param string $pluginDir Directorio del plugin principal.
	 */
	public static function bootFromMu( string $pluginDir ): void {
		Runtime::$fromMuLoader = true;
		self::boot( $pluginDir );
	}

	/**
	 * Ejecuta la etapa temprana una sola vez por request.
	 *
	 * @param string $pluginDir Directorio del plugin principal.
	 */
	public static function boot( string $pluginDir ): void {
		if ( Runtime::$earlyRan ) {
			return;
		}
		$startNs   = hrtime( true );
		$startWall = microtime( true );
		$startMem  = memory_get_usage();

		Runtime::$earlyRan  = true;
		Runtime::$pluginDir = rtrim( $pluginDir, '/\\' );
		Runtime::$dataDir   = self::dataDir();

		self::requireFiles( Runtime::$pluginDir );

		$reason = KillSwitch::reason( Runtime::$dataDir, $_COOKIE );
		if ( null !== $reason ) {
			Runtime::$killReason = $reason;
			return;
		}

		if ( ! self::$shutdownRegistered ) {
			self::$shutdownRegistered = true;
			register_shutdown_function( [ self::class, 'onShutdown' ] );
		}

		if ( is_file( Runtime::$dataDir . '/' . self::SAFE_MODE_FLAG ) ) {
			Runtime::$safeMode = true;
			// La guardia temprana del escudo sigue en modo seguro (0.30.0): no depende de nada más, y si no,
			// provocar el modo seguro bastaba para abrir XML-RPC y la enumeración de usuarios.
			$config = CompiledConfig::load( CompiledConfig::path( Runtime::$dataDir, self::blogId(), self::isMultisite() ) );
			if ( null !== $config ) {
				Runtime::$request = ( new RequestClassifier( $config->classifierConfig() ) )->classifyCurrent();
				self::maybeShield( $config );
				Runtime::$request = null;
			}
			return;
		}

		// Antes de cargar la config: ModuleRegistry también lo consulta aunque no haya config compilada.
		Runtime::$optimizationsOff = KillSwitch::optimizationsOff( Runtime::$dataDir );

		$config = CompiledConfig::load( CompiledConfig::path( Runtime::$dataDir, self::blogId(), self::isMultisite() ) );
		if ( null === $config ) {
			// Sin config no se aplica nada en el frontend. El plugin la recompila en admin o cron.
			return;
		}
		Runtime::$config  = $config;
		Runtime::$request = ( new RequestClassifier( $config->classifierConfig() ) )->classifyCurrent();

		// Solo protección (0.29.0): el escudo y los fragmentos del coordinador siguen; el filtro de plugins,
		// el RUM y el perfilador no.
		if ( null !== Runtime::$optimizationsOff ) {
			self::maybeShield( $config );
			self::maybeAjaxFragment( $config );
			return;
		}

		self::maybeRum( $config );
		self::maybeShield( $config );
		self::maybeAjaxFragment( $config );
		self::maybeFilterPlugins( $config, $startNs );
		self::maybeStartProfiler( $config, $startNs, $startMem, $startWall );
	}

	/**
	 * Beacon de RUM al endpoint local (POST /?itb-rum=1): se guarda y se responde antes de cargar plugins.
	 */
	private static function maybeRum( CompiledConfig $config ): void {
		$request = Runtime::$request;
		if ( null === $request || 'POST' !== $request->method || ! isset( $_GET[ self::RUM_QUERY ] ) || ! $config->moduleEnabled( 'rum' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- beacon anónimo; se valida el origen.
			return;
		}
		require_once Runtime::$pluginDir . '/src/Modules/Rum/RumCollector.php';
		\ImaginaTurbo\Modules\Rum\RumCollector::handle();
	}

	/**
	 * Respuestas AJAX de solo render desde la caché de objetos (0.17.0). Cuesta una comparación salvo en
	 * admin-ajax.php con una acción de la lista.
	 */
	private static function maybeAjaxFragment( CompiledConfig $config ): void {
		$request = Runtime::$request;
		if ( null === $request || RequestType::AdminAjax !== $request->type || '' === $request->endpoint ) {
			return;
		}
		$fragments = $config->get( 'fragments', [] );
		$actions   = is_array( $fragments ) && is_array( $fragments['ajax'] ?? null ) ? $fragments['ajax'] : [];
		if ( ! in_array( $request->endpoint, $actions, true ) ) {
			return;
		}
		$vary = $config->get( 'vary_cookies', [] );
		require_once Runtime::$pluginDir . '/src/Modules/CacheCoordinator/AjaxFragments.php';
		\ImaginaTurbo\Modules\CacheCoordinator\AjaxFragments::maybeServe(
			array_values( array_filter( $actions, 'is_string' ) ),
			is_array( $vary ) ? array_values( array_filter( $vary, 'is_string' ) ) : [],
			$_POST + $_GET, // phpcs:ignore WordPress.Security.NonceVerification -- solo forman la llave; un pedido con nonce no se guarda.
			$_COOKIE
		);
	}

	/**
	 * Carga condicional de plugins. En el camino normal cuesta un isset sobre la config: los archivos
	 * solo se cargan si hay una regla para este endpoint o una cookie de experimento.
	 */
	private static function maybeFilterPlugins( CompiledConfig $config, int $startNs ): void {
		$request = Runtime::$request;
		if ( null === $request || ! $config->moduleEnabled( 'plugin_filter' ) || ! in_array( $request->type, self::FILTERABLE, true ) ) {
			return;
		}
		// Con sesión iniciada no se filtra: el editor y el admin usan REST y admin-ajax.
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( is_string( $name ) && str_starts_with( $name, 'wordpress_logged_in_' ) ) {
				return;
			}
		}
		$key     = $request->ruleKey();
		$remove  = null;
		$methods = false;
		$probe   = null;
		if ( isset( $_COOKIE[ self::EXPERIMENT_COOKIE ] ) ) {
			$experiments = $config->get( 'experiments', [] );
			if ( is_array( $experiments ) && [] !== $experiments ) {
				require_once Runtime::$pluginDir . '/src/Modules/PluginFilter/ExperimentCookie.php';
				$secret = \ImaginaTurbo\Modules\PluginFilter\ExperimentCookie::key();
				$cookie = null === $secret ? null : \ImaginaTurbo\Modules\PluginFilter\ExperimentCookie::validate( $_COOKIE[ self::EXPERIMENT_COOKIE ], $secret, time() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- se valida con HMAC.
				$entry  = null === $cookie ? null : ( $experiments[ $cookie['id'] ] ?? null );
				if ( null !== $cookie && is_array( $entry ) && ( $entry['k'] ?? '' ) === $key && is_array( $entry['p'] ?? null ) ) {
					Runtime::$experiment = $cookie;
					$probe               = $cookie;
					$remove              = 1 === $cookie['mode'] ? $entry['p'] : [];
				}
			}
		}
		if ( null === $probe ) {
			$filter = $config->get( 'filter', [] );
			$rule   = is_array( $filter ) ? ( $filter[ $key ] ?? null ) : null;
			if ( ! is_array( $rule ) || ! is_array( $rule['p'] ?? null ) ) {
				return;
			}
			$methods = true === ( $rule['w'] ?? false );
			if ( ! $methods && ! in_array( $request->method, [ 'GET', 'HEAD' ], true ) ) {
				return;
			}
			// Un login, registro, cambio de contraseña, pedido o comentario nunca va con plugins quitados
			// (0.21.2), aunque la regla valga para todos los métodos: WooCommerce y el core procesan esos
			// formularios en cualquier petición.
			if ( ! in_array( $request->method, [ 'GET', 'HEAD' ], true ) && self::sensitivePost( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- solo se miran los nombres.
				return;
			}
			// Ni con parámetros que WooCommerce procesa en cualquier petición antes de wc-ajax (0.30.0): un
			// webhook (?wc-api=), añadir o quitar del carrito, pagar un pedido o cerrar sesión con la regla
			// de otro endpoint se saltaba los plugins que validan (mínimos, límites, antifraude).
			if ( self::sideEffectParams( $_GET ) || self::sideEffectParams( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- solo se miran los nombres.
				return;
			}
			// Una regla que ya dio un fatal deja de aplicarse en el acto (0.30.0), sin esperar al siguiente
			// request de admin o cron que la desactiva: así no se acumulan fatales hasta el modo seguro.
			if ( is_file( Runtime::$dataDir . '/' . self::FILTER_FAULTS ) && self::faulted( $key ) ) {
				return;
			}
			$remove             = $rule['p'];
			Runtime::$filterKey = $key;
		}
		require_once Runtime::$pluginDir . '/src/Modules/PluginFilter/EarlyFilter.php';
		\ImaginaTurbo\Modules\PluginFilter\EarlyFilter::install( array_values( array_filter( (array) $remove, 'is_string' ) ), null === $probe );
		if ( null !== $probe ) {
			require_once Runtime::$pluginDir . '/src/Modules/PluginFilter/ExperimentProbe.php';
			\ImaginaTurbo\Modules\PluginFilter\ExperimentProbe::start( $probe, Runtime::$dataDir, $startNs, \Closure::fromCallable( [ \ImaginaTurbo\Modules\PluginFilter\EarlyFilter::class, 'hidden' ] ) );
		}
	}

	/**
	 * Guardia del escudo. El archivo solo se carga si el request es candidato (asset inexistente,
	 * XML-RPC, ?author=, ruta de usuarios de la REST): en una página normal cuesta unas comparaciones.
	 */
	private static function maybeShield( CompiledConfig $config ): void {
		$request = Runtime::$request;
		if ( null === $request || ! $config->moduleEnabled( 'shield' ) ) {
			return;
		}
		$type      = $request->type;
		$candidate = RequestType::StaticMiss === $type
			|| RequestType::XmlRpc === $type
			|| ( in_array( $type, [ RequestType::FrontendHtml, RequestType::WcAjax, RequestType::Other ], true ) && ( isset( $_GET['author'] ) || isset( $_POST['author'] ) ) ) // phpcs:ignore WordPress.Security.NonceVerification -- solo se comprueba si existe.
			|| ( RequestType::FrontendHtml === $type && self::facetCandidate( $config ) )
			|| ( in_array( $type, [ RequestType::Rest, RequestType::WcAjax, RequestType::FrontendHtml ], true ) && ( str_contains( $request->path, '/users' ) || isset( $_GET['rest_route'] ) || isset( $_POST['rest_route'] ) ) ) // phpcs:ignore WordPress.Security.NonceVerification -- solo se comprueba si existe.
			|| isset( $_SERVER['HTTP_SEC_PURPOSE'] ) || isset( $_SERVER['HTTP_PURPOSE'] );
		if ( ! $candidate ) {
			return;
		}
		$shield = $config->get( 'shield' );
		if ( ! is_array( $shield ) ) {
			return;
		}
		require_once Runtime::$pluginDir . '/src/Modules/Shield/EarlyGuard.php';
		$rest     = $config->get( 'rest_prefix', 'wp-json' );
		$response = \ImaginaTurbo\Modules\Shield\EarlyGuard::decide( $type, $request->path, is_string( $rest ) ? $rest : 'wp-json', $shield, $_GET, $_COOKIE, $_SERVER, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- solo lectura para decidir un bloqueo.
		if ( null !== $response ) {
			\ImaginaTurbo\Modules\Shield\EarlyGuard::respond( $response );
		}
	}

	/** Campos de formularios sensibles: copia de RulePolicy::SENSITIVE_POST (aquí no hay autoloader). */
	public const SENSITIVE_POST = [ 'log', 'pwd', 'username', 'password', 'user_login', 'user_email', 'pass1', 'login', 'register', 'woocommerce-login-nonce', 'woocommerce-register-nonce', 'woocommerce-lost-password-nonce', 'woocommerce-reset-password-nonce', 'woocommerce-process-checkout-nonce', 'woocommerce_checkout_place_order', 'comment_post_ID' ];

	/**
	 * El POST lleva campos de login, registro, contraseña, pedido o comentario.
	 *
	 * @param array<mixed> $post $_POST.
	 */
	public static function sensitivePost( array $post ): bool {
		foreach ( self::SENSITIVE_POST as $field ) {
			if ( isset( $post[ $field ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * La clave tiene un fatal pendiente en filter-faults.php.
	 */
	private static function faulted( string $key ): bool {
		if ( ! class_exists( DataFile::class, false ) ) {
			require_once Runtime::$pluginDir . '/src/Core/Safety/DataFile.php';
		}
		foreach ( DataFile::lines( Runtime::$dataDir . '/' . self::FILTER_FAULTS ) as $row ) {
			if ( is_array( $row ) && ( $row['k'] ?? null ) === $key ) {
				return true;
			}
		}
		return false;
	}

	/** Parámetros con efectos que WooCommerce o el core atienden en cualquier petición (0.30.0). */
	public const SIDE_EFFECT_PARAMS = [ 'wc-api', 'add-to-cart', 'remove_item', 'undo_item', 'pay_for_order', 'customer-logout', 'order_again' ];

	/**
	 * La petición lleva alguno de esos parámetros.
	 *
	 * @param array<mixed> $params $_GET o $_POST.
	 */
	public static function sideEffectParams( array $params ): bool {
		foreach ( self::SIDE_EFFECT_PARAMS as $name ) {
			if ( isset( $params[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Crawler con algo de filtros, orden o vista en el query (0.21.0): solo entonces se carga la guardia.
	 */
	private static function facetCandidate( CompiledConfig $config ): bool {
		$query = $_SERVER['QUERY_STRING'] ?? '';
		if ( ! is_string( $query ) || '' === $query || ! isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return false;
		}
		$shield = $config->get( 'shield' );
		return is_array( $shield ) && true === ( $shield['facets'] ?? false ) && 1 === preg_match( '/filter|_price=|stock_status=|orderby=|per_page=|per_row=|shop_view=/', $query );
	}

	/**
	 * Decide si este request entra en la muestra del perfilador. El camino normal (no muestreado)
	 * cuesta un número aleatorio y un par de comparaciones; el recolector solo se carga si toca.
	 */
	private static function maybeStartProfiler( CompiledConfig $config, int $startNs, int $startMem, float $startWall ): void {
		$request = Runtime::$request;
		if ( null === $request || RequestType::Cli === $request->type || ! $config->moduleEnabled( 'profiler' ) ) {
			return;
		}
		$profiler = $config->get( 'profiler' );
		if ( ! is_array( $profiler ) ) {
			return;
		}

		$source = null;
		if ( isset( $_COOKIE[ self::DIAG_COOKIE ] ) ) {
			if ( ! class_exists( AdminBypassCookie::class, false ) ) {
				require_once Runtime::$pluginDir . '/src/Core/Safety/AdminBypassCookie.php';
			}
			if ( AdminBypassCookie::isValidRequest( $_COOKIE, null, self::DIAG_COOKIE ) ) {
				$source = 2; // Collector::SOURCE_DIAG (la clase aún no está cargada).
				// Solo en el request de diagnóstico de un administrador: registrar las consultas.
				if ( ! defined( 'SAVEQUERIES' ) ) {
					define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- constante del core.
				}
			}
		}
		if ( null === $source && is_int( $profiler['intensive_until'] ?? null ) && $profiler['intensive_until'] > time() ) {
			$source = 1;
		}
		if ( null === $source ) {
			$rate = is_float( $profiler['rate'] ?? null ) || is_int( $profiler['rate'] ?? null ) ? (float) $profiler['rate'] : 0.0;
			if ( $rate <= 0.0 || mt_rand( 1, 1000000 ) > (int) round( $rate * 1000000 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- muestreo estadístico, no seguridad; wp_rand() aún no existe aquí.
				return;
			}
			$source = 0;
		}

		$extra = [];
		if ( RequestType::AdminAjax === $request->type && '' !== $request->endpoint ) {
			$extra = [ 'wp_ajax_' . $request->endpoint, 'wp_ajax_nopriv_' . $request->endpoint ];
		} elseif ( RequestType::WcAjax === $request->type && '' !== $request->endpoint ) {
			$extra = [ 'wc_ajax_' . $request->endpoint ];
		}

		require_once Runtime::$pluginDir . '/src/Modules/Profiler/Collector.php';
		Collector::start( $source, $startNs, $startMem, $startWall, $extra, Runtime::$dataDir . '/profiler-symbols.php', $config->hash() );
	}

	/**
	 * Shutdown: cuenta fatales atribuibles y desarma el loader si el plugin principal no arrancó.
	 */
	public static function onShutdown(): void {
		$error = error_get_last();
		if ( null !== $error && 0 !== ( $error['type'] & self::FATAL_TYPES ) ) {
			if ( ! class_exists( SafeMode::class, false ) ) {
				require_once Runtime::$pluginDir . '/src/Core/Safety/SafeMode.php';
			}
			( new SafeMode( Runtime::$dataDir, Runtime::$pluginDir ) )->handleShutdown( Runtime::$pluginsFiltered );
			// La regla que estaba activa se desactiva en el siguiente request de admin o cron. Solo por el
			// error de un plugin que falta: otro fatal provocado a propósito no debe apagar reglas.
			if ( '' !== Runtime::$filterKey && Runtime::$pluginsFiltered && '' !== Runtime::$dataDir && SafeMode::missingSymbol( $error ) ) {
				$message = strtok( (string) $error['message'], "\n" );
				DataFile::append(
					Runtime::$dataDir . '/' . self::FILTER_FAULTS,
					[
						'k' => Runtime::$filterKey,
						't' => time(),
						'm' => substr( str_replace( defined( 'ABSPATH' ) ? (string) ABSPATH : "\0", '', false === $message ? '' : $message ), 0, 200 ),
					]
				);
			}
		}

		self::disarmIfMainDidNotBoot();
	}

	/**
	 * Si en un request de admin el loader corrió pero el plugin principal no arrancó (licencia inválida,
	 * PHP antiguo, desactivado sin pasar por el hook), se borra la config compilada: así el loader deja de
	 * aplicar nada hasta que el plugin vuelva a arrancar y la recompile.
	 */
	private static function disarmIfMainDidNotBoot(): void {
		if ( Runtime::$mainBooted || ! Runtime::$fromMuLoader || null === Runtime::$config ) {
			return;
		}
		if ( ! function_exists( 'is_admin' ) || ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		if ( ! function_exists( 'did_action' ) || 0 === did_action( 'plugins_loaded' ) ) {
			return;
		}
		$file = CompiledConfig::path( Runtime::$dataDir, self::blogId(), self::isMultisite() );
		if ( is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- sin WordPress garantizado en shutdown.
		}
	}

	/**
	 * wp-content/imagina-turbo (o ITB_DATA_DIR si se define, útil en pruebas).
	 */
	public static function dataDir(): string {
		if ( defined( 'ITB_DATA_DIR' ) && is_string( constant( 'ITB_DATA_DIR' ) ) ) {
			return rtrim( (string) constant( 'ITB_DATA_DIR' ), '/\\' );
		}
		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/imagina-turbo' : '';
	}

	/**
	 * Id del sitio actual (multisite). En los MU-plugins ya está definido.
	 */
	public static function blogId(): int {
		$id = $GLOBALS['blog_id'] ?? 1;
		return is_numeric( $id ) ? max( 1, (int) $id ) : 1;
	}

	public static function isMultisite(): bool {
		return function_exists( 'is_multisite' ) ? is_multisite() : ( defined( 'MULTISITE' ) && (bool) constant( 'MULTISITE' ) );
	}

	/**
	 * Carga explícita del código de la etapa temprana (más barato que el autoloader).
	 */
	private static function requireFiles( string $pluginDir ): void {
		$src = $pluginDir . '/src/Core/';
		require_once $src . 'Safety/KillSwitch.php';
		require_once $src . 'Config/CompiledConfig.php';
		require_once $src . 'Request/RequestType.php';
		require_once $src . 'Request/RequestContext.php';
		require_once $src . 'Request/RequestClassifier.php';
	}
}
