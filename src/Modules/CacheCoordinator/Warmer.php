<?php
/**
 * Recalentado: vuelve a pedir las páginas purgadas (y, tras purgar todo, las del sitemap) para que
 * la próxima visita encuentre la caché llena.
 *
 * Una URL a la vez, en lotes cortos de Action Scheduler; se pausa si la carga del servidor supera
 * núcleos × 0,7. Respeta las exclusiones de precarga de la matriz (trampas de crawler, enlaces que
 * no son páginas) y nunca pide carrito, checkout, cuenta, login ni URLs con acciones.
 *
 * Límites del hosting (0.25.0): un 508 (CloudLinux: «Resource Limit Is Reached»), un 503 o un 429 de
 * la propia página detienen el lote y lo pausan (15 minutos; 30 en compartido) en vez de seguir
 * empujando. En un hosting compartido la carga del servidor es la de todas las cuentas y no se mira:
 * lotes de 3 URLs, separados 30 s, y una página que tarde más de 3 s ya pausa el recalentado.
 *
 * Copia móvil (0.28.0): si la caché guarda aparte la versión móvil (LiteSpeed Cache «Cache Mobile»,
 * WP Rocket «Caché separada para móviles»), cada URL se pide también como un teléfono Android, que
 * ambos reconocen («Mobile» y «Android» para LiteSpeed; teléfono y no tableta para WP Rocket). El
 * lote baja a la mitad de URLs: el servidor recibe las mismas peticiones por lote que antes.
 *
 * Cookies de variación (0.33.0): si la página crea o cambia una (una tienda por sucursal que asigna la
 * tienda en la primera visita), el plugin de caché no guarda esa respuesta (0.32.0). El recalentado la
 * vuelve a pedir una vez, como un navegador, con las cookies que la página creó (menos las de sesión y
 * carrito), y sigue enviándolas en el resto del lote. Así queda la copia de ese valor, con tags y
 * refresco de nonces. Sin cookies de variación en el sitio, todo sigue como antes.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\CacheCoordinator;

use ImaginaTurbo\Repository\PurgeQueueRepository;
use ImaginaTurbo\Support\Jobs;

/**
 * Recalentado por lotes.
 */
final class Warmer {

	public const STATE_OPTION = 'itb_warm_state';

	public const USER_AGENT = 'ImaginaTurbo-Warmer/1.0';

	/** Teléfono Android con la marca propia al final (para reconocerlo en los registros). */
	public const MOBILE_USER_AGENT = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 ' . self::USER_AGENT;

	public const BATCH = 10;

	public const MAX_SEED = 500;

	/** Fracción de los núcleos por encima de la cual se pausa. */
	public const LOAD_FACTOR = 0.7;

	/**
	 * Una página que tarda más que esto en recalentarse indica que el servidor ya está ocupado
	 * (procesos PHP agotados no suben la carga de CPU): se pausa un minuto en vez de sumar peticiones.
	 */
	public const SLOW_MS = 5000;

	/** Hosting compartido: lote, umbral de lentitud y espera entre lotes. */
	public const SHARED_BATCH = 3;

	public const SHARED_SLOW_MS = 3000;

	public const SHARED_GAP = 30;

	/** Respuestas con las que el servidor dice que no puede más: se pausa. */
	public const LIMIT_CODES = [ 429, 503, 508 ];

	public const LIMIT_PAUSE = 900;

	/** Parámetros que nunca se recalientan (acciones, no páginas). */
	private const BAD_QUERY = [ 'add-to-cart', 'remove_item', '_wpnonce', 'action', 'wc-ajax', 'preview', 's', 'replytocom' ];

	/**
	 * @param list<string> $patterns  Exclusiones de precarga de la matriz (expresiones regulares).
	 * @param list<string> $paths     Rutas que nunca se piden (carrito, checkout, cuenta, login).
	 * @param list<string> $sitemaps  Sitemaps de la matriz para el plugin SEO activo.
	 * @param list<string> $vary      Prefijos de las cookies de variación (0.33.0).
	 * @param list<string> $skip      Prefijos de las cookies que nunca se envían (sesión, carrito).
	 */
	public function __construct(
		private readonly PurgeQueueRepository $queue,
		private readonly array $patterns,
		private readonly array $paths,
		private readonly array $sitemaps,
		private readonly bool $shared = false,
		private readonly bool $mobile = false,
		private readonly array $vary = [],
		private readonly array $skip = [],
	) {
	}

	/**
	 * Agrega URLs al recalentado.
	 *
	 * @param list<string> $urls URLs absolutas.
	 */
	public function enqueue( array $urls ): int {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$ok   = array_values( array_filter( $urls, fn( string $url ): bool => ! self::excluded( $url, $host, $this->patterns, $this->paths ) ) );
		if ( [] === $ok ) {
			return 0;
		}
		$added = $this->queue->add( PurgeQueueRepository::KIND_WARM, $ok );
		self::schedule( Jobs::WARM, 3 );
		return $added;
	}

	/**
	 * Recalentado completo: URLs del sitemap (el del plugin SEO o el del núcleo).
	 */
	public function seed(): int {
		$urls = [ home_url( '/' ) ];
		foreach ( array_merge( $this->sitemaps, [ '/wp-sitemap.xml' ] ) as $path ) {
			$found = $this->fromSitemap( home_url( $path ), 2 );
			if ( [] !== $found ) {
				$urls = array_merge( $urls, $found );
				break;
			}
		}
		$added = $this->enqueue( array_slice( array_values( array_unique( $urls ) ), 0, self::MAX_SEED ) );
		$this->saveState( [ 'seeded_at' => time() ] );
		return $added;
	}

	/**
	 * Un lote. Devuelve cuántas URLs pidió.
	 */
	public function run( ?float $load = null, ?int $cores = null ): int {
		$load  = $this->shared ? null : ( $load ?? self::load() );
		$cores = $cores ?? self::cores();
		if ( null !== $load && self::overloaded( $load, $cores ) ) {
			$this->saveState(
				[
					'paused_at' => time(),
					'load'      => $load,
				]
			);
			self::schedule( Jobs::WARM, 60 );
			return 0;
		}

		$agents   = $this->mobile ? [ self::USER_AGENT, self::MOBILE_USER_AGENT ] : [ self::USER_AGENT ];
		$rows     = $this->queue->drain( [ PurgeQueueRepository::KIND_WARM ], self::batch( $this->shared, count( $agents ) ) );
		$done     = 0;
		$errors   = 0;
		$ms       = 0.0;
		$requests = 0;
		$slow     = false;
		$limited  = 0;
		$replayed = 0;
		// Cookies que se envían, por agente (escritorio y móvil): vacías hasta que una página crea una cookie
		// de variación, y solo durante este lote.
		$jars = array_fill( 0, count( $agents ), [] );
		foreach ( $rows as $row ) {
			$failed = false;
			foreach ( $agents as $i => $agent ) {
				$tries = 0;
				do {
					$start    = microtime( true );
					$response = wp_remote_get(
						$row['item'],
						[
							'timeout'            => 15,
							'redirection'        => 0,
							'reject_unsafe_urls' => true,
							'user-agent'         => $agent,
							'cookies'            => $jars[ $i ],
							'headers'            => [ 'Accept' => 'text/html' ],
							'sslverify'          => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core para loopback.
						]
					);
					$took     = ( microtime( true ) - $start ) * 1000;
					$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
					// El servidor dice que no puede más: esta URL vuelve a la cola con el resto.
					if ( in_array( $code, self::LIMIT_CODES, true ) ) {
						$limited = $code;
						break 3;
					}
					$ms += $took;
					++$requests;
					$failed = $failed || $code < 200 || $code >= 400;
					if ( self::slow( $took, $this->shared ) ) {
						$slow = true;
						// Si falta la copia móvil, la URL vuelve a la cola completa.
						if ( count( $agents ) - 1 === $i ) {
							++$done;
							$errors += $failed ? 1 : 0;
						}
						break 3;
					}
					// La página creó una cookie de variación: se repite una vez con las cookies que creó.
					$again = false;
					if ( 200 === $code && 1 === ++$tries && [] !== $this->vary && ! is_wp_error( $response ) ) {
						[ $jars[ $i ], $again ] = self::replayCookies( $jars[ $i ], self::setCookies( $response ), $this->vary, $this->skip );
						$replayed              += $again ? 1 : 0;
					}
				} while ( $again );
			}
			++$done;
			$errors += $failed ? 1 : 0;
		}
		if ( 0 !== $limited ) {
			$this->queue->add( PurgeQueueRepository::KIND_WARM, array_column( array_slice( $rows, $done ), 'item' ) );
			$state = $this->state();
			$this->saveState(
				[
					'last_run'     => time(),
					'warmed'       => $state['warmed'] + $done,
					'errors'       => $state['errors'] + $errors,
					'replayed'     => $state['replayed'] + $replayed,
					'paused_at'    => time(),
					'limited_at'   => time(),
					'limited_code' => $limited,
				]
			);
			self::schedule( Jobs::WARM, $this->shared ? 2 * self::LIMIT_PAUSE : self::LIMIT_PAUSE );
			return $done;
		}
		if ( $slow ) {
			// Lo que quedó del lote vuelve a la cola.
			$this->queue->add( PurgeQueueRepository::KIND_WARM, array_column( array_slice( $rows, $done ), 'item' ) );
			$state = $this->state();
			$this->saveState(
				[
					'last_run'  => time(),
					'warmed'    => $state['warmed'] + $done,
					'errors'    => $state['errors'] + $errors,
					'replayed'  => $state['replayed'] + $replayed,
					'avg_ms'    => (int) round( $ms / $requests ),
					'paused_at' => time(),
				]
			);
			self::schedule( Jobs::WARM, 60 );
			return $done;
		}

		$state = $this->state();
		$this->saveState(
			[
				'last_run'  => time(),
				'warmed'    => $state['warmed'] + $done,
				'errors'    => $state['errors'] + $errors,
				'replayed'  => $state['replayed'] + $replayed,
				'avg_ms'    => $requests > 0 ? (int) round( $ms / $requests ) : $state['avg_ms'],
				'paused_at' => 0,
			]
		);
		if ( $this->queue->counts()[ PurgeQueueRepository::KIND_WARM ] > 0 ) {
			self::schedule( Jobs::WARM, $this->shared ? self::SHARED_GAP : 2 );
		}
		return $done;
	}

	/**
	 * Detiene el recalentado (vacía lo pendiente).
	 */
	public function stop(): int {
		if ( function_exists( 'as_unschedule_all_actions' ) && Jobs::actionSchedulerReady() ) {
			as_unschedule_all_actions( Jobs::WARM, [], Jobs::GROUP );
		}
		return $this->queue->clear( PurgeQueueRepository::KIND_WARM );
	}

	/**
	 * @return array{last_run: int, warmed: int, errors: int, replayed: int, avg_ms: int, paused_at: int, load: float, seeded_at: int, limited_at: int, limited_code: int, shared: bool, mobile: bool}
	 */
	public function state(): array {
		$stored = get_option( self::STATE_OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];
		return [
			'last_run'     => (int) ( $stored['last_run'] ?? 0 ),
			'warmed'       => (int) ( $stored['warmed'] ?? 0 ),
			'errors'       => (int) ( $stored['errors'] ?? 0 ),
			'replayed'     => (int) ( $stored['replayed'] ?? 0 ),
			'avg_ms'       => (int) ( $stored['avg_ms'] ?? 0 ),
			'paused_at'    => (int) ( $stored['paused_at'] ?? 0 ),
			'load'         => (float) ( $stored['load'] ?? 0 ),
			'seeded_at'    => (int) ( $stored['seeded_at'] ?? 0 ),
			'limited_at'   => (int) ( $stored['limited_at'] ?? 0 ),
			'limited_code' => (int) ( $stored['limited_code'] ?? 0 ),
			'shared'       => $this->shared,
			'mobile'       => $this->mobile,
		];
	}

	/**
	 * La URL no se recalienta.
	 *
	 * @param list<string> $patterns Exclusiones de la matriz.
	 * @param list<string> $paths    Rutas prohibidas.
	 */
	public static function excluded( string $url, string $host, array $patterns, array $paths ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( $host ) ) {
			return true;
		}
		$path = isset( $parts['path'] ) ? strtolower( $parts['path'] ) : '/';
		if ( str_contains( $path, '/wp-admin' ) || str_contains( $path, 'wp-login.php' ) || 1 === preg_match( '/\.(pdf|zip|jpe?g|png|gif|webp|avif|svg|mp4|mp3|xml|txt|css|js)$/', $path ) ) {
			return true;
		}
		foreach ( $paths as $blocked ) {
			$blocked = rtrim( strtolower( $blocked ), '/' );
			if ( '' !== $blocked && ( rtrim( $path, '/' ) === $blocked || str_starts_with( $path, $blocked . '/' ) ) ) {
				return true;
			}
		}
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			foreach ( self::BAD_QUERY as $name ) {
				if ( array_key_exists( $name, $query ) ) {
					return true;
				}
			}
		}
		foreach ( $patterns as $pattern ) {
			$regex = '#' . str_replace( '#', '\#', $pattern ) . '#i';
			if ( 1 === @preg_match( $regex, $url ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- patrones de terceros: uno inválido no debe romper el recalentado.
				return true;
			}
		}
		return false;
	}

	/**
	 * Cookies para repetir una petición del recalentado (0.33.0).
	 *
	 * Si la respuesta crea, cambia o borra una cookie de variación, devuelve las cookies que enviaría un
	 * navegador después (las que había más las que la página creó, menos las de sesión y carrito) y true:
	 * hay que repetir. Si no, las mismas cookies y false. Los valores van tal como los envió el servidor.
	 *
	 * @param array<array-key, string> $jar    Cookies enviadas.
	 * @param list<string>             $values Valores de las cabeceras Set-Cookie de la respuesta.
	 * @param list<string>             $vary   Prefijos de las cookies de variación.
	 * @param list<string>             $skip   Prefijos de las cookies que no se envían.
	 * @return array{0: array<array-key, string>, 1: bool}
	 */
	public static function replayCookies( array $jar, array $values, array $vary, array $skip ): array {
		$next    = $jar;
		$changed = false;
		foreach ( HeaderEmitter::parseSetCookies( $values ) as [ $name, $value ] ) {
			if ( HeaderEmitter::hasCookie( [ $name ], $skip ) ) {
				continue;
			}
			$before = $jar[ $name ] ?? null;
			if ( null === $value ) {
				unset( $next[ $name ] );
			} else {
				$next[ $name ] = $value;
			}
			if ( $before !== $value && HeaderEmitter::hasCookie( [ $name ], $vary ) ) {
				$changed = true;
			}
		}
		return $changed ? [ $next, true ] : [ $jar, false ];
	}

	/**
	 * Valores de las cabeceras Set-Cookie de una respuesta.
	 *
	 * @param array<string, mixed> $response Respuesta de wp_remote_get().
	 * @return list<string>
	 */
	private static function setCookies( array $response ): array {
		$header = wp_remote_retrieve_header( $response, 'set-cookie' );
		$lines  = is_array( $header ) ? $header : [ $header ];
		return array_values( array_filter( array_map( 'strval', $lines ), static fn( string $line ): bool => '' !== $line ) );
	}

	/**
	 * URLs por lote: con la copia móvil, la mitad (las peticiones por lote no cambian).
	 */
	public static function batch( bool $shared, int $agents = 1 ): int {
		return max( 1, intdiv( $shared ? self::SHARED_BATCH : self::BATCH, max( 1, $agents ) ) );
	}

	public static function slow( float $ms, bool $shared = false ): bool {
		return $ms > ( $shared ? self::SHARED_SLOW_MS : self::SLOW_MS );
	}

	public static function overloaded( ?float $load, int $cores ): bool {
		return null !== $load && $load > max( 1, $cores ) * self::LOAD_FACTOR;
	}

	/**
	 * URLs de un sitemap (sigue índices hasta $depth niveles).
	 *
	 * @return list<string>
	 */
	public static function parseSitemap( string $xml ): array {
		if ( ! preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)\s*(?:\]\]>)?\s*</loc>#i', $xml, $m ) ) {
			return [];
		}
		return array_values( array_unique( array_map( static fn( string $u ): string => html_entity_decode( $u, ENT_QUOTES | ENT_XML1 ), $m[1] ) ) );
	}

	/**
	 * @return list<string>
	 */
	private function fromSitemap( string $url, int $depth ): array {
		$response = wp_remote_get(
			$url,
			[
				'timeout'            => 15,
				'redirection'        => 2,
				'reject_unsafe_urls' => true,
				'user-agent'         => self::USER_AGENT,
				'sslverify'          => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core para loopback.
			]
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return [];
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$locs = self::parseSitemap( $body );
		if ( ! str_contains( $body, '<sitemapindex' ) ) {
			return $locs;
		}
		if ( $depth <= 1 ) {
			return [];
		}
		$urls = [];
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		foreach ( array_slice( $locs, 0, 20 ) as $child ) {
			// Solo sitemaps del propio sitio: un índice que apunte fuera no hace pedir nada a otro servidor.
			if ( strtolower( (string) wp_parse_url( $child, PHP_URL_HOST ) ) !== $host ) {
				continue;
			}
			$urls = array_merge( $urls, $this->fromSitemap( $child, $depth - 1 ) );
			if ( count( $urls ) >= self::MAX_SEED ) {
				break;
			}
		}
		return $urls;
	}

	/**
	 * @param array<string, int|float> $changes Cambios.
	 */
	private function saveState( array $changes ): void {
		update_option( self::STATE_OPTION, array_merge( $this->state(), $changes ), false );
	}

	public static function schedule( string $hook, int $delay ): void {
		if ( Jobs::actionSchedulerReady() ) {
			if ( false === as_has_scheduled_action( $hook, [], Jobs::GROUP ) ) {
				as_schedule_single_action( time() + $delay, $hook, [], Jobs::GROUP );
			}
		} elseif ( false === wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time() + $delay, $hook );
		}
	}

	private static function load(): ?float {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return null;
		}
		$load = sys_getloadavg();
		return is_array( $load ) ? (float) $load[0] : null;
	}

	private static function cores(): int {
		$info = @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo del sistema, puede no existir.
		if ( is_string( $info ) ) {
			$n = substr_count( $info, "\nprocessor" ) + ( str_starts_with( $info, 'processor' ) ? 1 : 0 );
			if ( $n > 0 ) {
				return $n;
			}
		}
		return 1;
	}
}
