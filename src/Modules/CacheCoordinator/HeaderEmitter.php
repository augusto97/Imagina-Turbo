<?php
/**
 * Cabeceras para el edge en el frontend.
 *
 * Se decide en template_redirect: la consulta principal ya existe (los tags dependen de ella) y la
 * plantilla aún no empezó a escribir. Sin output buffering (regla 2).
 *
 * - Cacheable: `Cloudflare-CDN-Cache-Control: max-age=…, stale-while-revalidate=…, stale-if-error=…`
 *   y `Cache-Tag`. Cloudflare quita las dos antes de responder al visitante.
 * - No cacheable: `Cloudflare-CDN-Cache-Control: no-store`. Solo afecta al edge: el Cache-Control
 *   del sitio no cambia y el navegador conserva el bfcache.
 *
 * Lo que cambie durante el render (DONOTCACHEPAGE, un Set-Cookie) se revisa en shutdown: ver lateCheck().
 *
 * 0.14.1: mientras se genera una página cacheable se anotan los productos que muestra en listados,
 * carruseles y relacionados (acción the_post, que también dispara setup_postdata) y en shutdown se
 * agregan como tags l-ID. Así, cuando un producto se agota o cambia de precio, se purgan también las
 * páginas que lo muestran (PurgeMap); una venta normal ya no las toca.
 *
 * 0.31.0: dos veredictos. El del servidor (cookies de sesión y de carrito) decide los tags, los
 * productos listados, el refresco de nonces y la revisión final. El del edge es ese mismo y, además,
 * que el visitante no tenga una cookie de variación (moneda, tienda, idioma): solo decide las cabeceras
 * para Cloudflare. Antes una cookie de variación también dejaba sin tags ni refresco de nonces la copia
 * que el plugin de caché del servidor sí guarda (separada por esa cookie si el plugin la registra).
 *
 * 0.32.0: una respuesta que crea, cambia o borra una cookie de variación tampoco la guarda el plugin de
 * caché del servidor. LiteSpeed la guardaba como la copia del valor nuevo (la primera visita de una tienda
 * por sucursal recibe la tienda en el mismo HTML), pero sin tags ni refresco de nonces, porque para
 * nosotros una respuesta con Set-Cookie no es cacheable. Esa copia la crea la siguiente visita, que ya
 * trae la cookie.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\CacheCoordinator;

use ImaginaTurbo\Core\Request\RequestContext;
use ImaginaTurbo\Modules\CacheCoordinator\Adapters\CacheAdapter;

/**
 * Emisión por request.
 */
final class HeaderEmitter {

	public const HEADER = 'Cloudflare-CDN-Cache-Control';

	/** Cabecera que una Transform Rule de Cloudflare arma con las cookies de variación (0.18.0). */
	public const VARY_HEADER = 'X-Itb-Variant';

	/** Productos anotados como máximo por página (la cabecera Cache-Tag tiene límite). */
	public const MAX_LISTED = 100;

	/** @var array{cacheable: bool, reason: string, ttl: int}|null Veredicto del servidor. */
	private ?array $verdict = null;

	/** @var array{cacheable: bool, reason: string, ttl: int}|null Veredicto del edge (0.31.0). */
	private ?array $edge = null;

	/** @var list<string> Tags emitidos en template_redirect. */
	private array $tagsSent = [];

	/** @var array<int, true> Productos que la página muestra fuera de su contenido principal. */
	private array $listed = [];

	/** El plugin de caché ya recibió no-cache por una cookie de variación (0.32.0). */
	private bool $varyBlocked = false;

	/**
	 * @param array{mode: string, edge_ttl: int, swr: int, sie: int, nonce_refresh: bool, edge_html: bool, bypass_paths: list<string>, edge_variants?: bool, custom_paths?: list<string>, custom_cookies?: list<string>} $settings Ajustes compilados.
	 * @param list<string>                                                                               $bypassCookies Prefijos de cookies que impiden la caché (sesión, carrito, exclusiones).
	 * @param callable(): void                                                                           $onCacheable   Se llama si la respuesta es cacheable (refresco de nonces).
	 * @param list<string>                                                                               $cartCookies   Prefijos de cookies de carrito: esa respuesta tampoco la guarda el plugin de caché.
	 * @param list<string>                                                                               $varyCookies   Prefijos de cookies de variación que impiden guardar en el edge (0.31.0).
	 * @param list<string>                                                                               $setVaryCookies Prefijos de todas las cookies de variación: si la respuesta crea una, el plugin de caché no la guarda (0.32.0).
	 * @param (\Closure(): (list<string>|null))|null                                                     $prepared      Cabeceras preparadas, o null si ya salieron. Solo para las pruebas: por defecto, headers_list().
	 */
	public function __construct(
		private readonly array $settings,
		private readonly array $bypassCookies,
		private readonly TagBuilder $tags,
		private readonly CacheAdapter $adapter,
		private readonly RequestContext $request,
		private readonly mixed $onCacheable = null,
		private readonly array $cartCookies = [],
		private readonly array $varyCookies = [],
		private readonly array $setVaryCookies = [],
		private readonly ?\Closure $prepared = null,
	) {
	}

	public function register(): void {
		// Provisional: si algo termina el request antes de decidir (una redirección en template_redirect,
		// como la de geolocalización de WooCommerce o redirect_canonical), sale con no-store para el edge.
		add_action( 'template_redirect', [ $this, 'provisional' ], -10000 );
		add_action( 'template_redirect', [ $this, 'emit' ], 99999 );
		// La pantalla de login (también la de WPS Hide Login) termina antes de template_redirect.
		add_action( 'login_init', [ $this, 'emit' ], 99999 );
		add_action( 'shutdown', [ $this, 'lateCheck' ], 0 );
	}

	/**
	 * @return array{cacheable: bool, reason: string, ttl: int}|null
	 */
	public function verdict(): ?array {
		return $this->verdict;
	}

	/**
	 * @return array{cacheable: bool, reason: string, ttl: int}|null
	 */
	public function edgeVerdict(): ?array {
		return $this->edge;
	}

	/**
	 * Veredicto del edge: el del servidor y, además, sin cookies de variación. El plugin de caché del
	 * servidor separa sus copias por esas cookies (si el plugin que las pone se lo pide); el edge no, salvo
	 * con variantes, y las de nombre exacto ya llegan quitadas de la lista.
	 *
	 * @param array{cacheable: bool, reason: string, ttl: int} $server  Veredicto del servidor.
	 * @param list<string>                                     $cookies Nombres de las cookies del request.
	 * @param list<string>                                     $vary    Prefijos de cookies de variación.
	 * @return array{cacheable: bool, reason: string, ttl: int}
	 */
	public static function edgeDecision( array $server, array $cookies, array $vary ): array {
		if ( ! $server['cacheable'] || ! self::hasCookie( $cookies, $vary ) ) {
			return $server;
		}
		return [
			'cacheable' => false,
			'reason'    => 'vary_cookie',
			'ttl'       => 0,
		];
	}

	/**
	 * Cabeceras para Cloudflare según el veredicto del edge.
	 *
	 * @param array{cacheable: bool, reason: string, ttl: int} $edge Veredicto del edge.
	 * @param list<string>                                     $tags Tags de la página.
	 * @return list<string>
	 */
	public static function edgeHeaders( array $edge, array $tags, int $swr, int $sie ): array {
		$lines = [ self::HEADER . ': ' . Cacheability::edgeHeader( $edge['cacheable'], $edge['ttl'], $swr, $sie ) ];
		if ( ! $edge['cacheable'] ) {
			return $lines;
		}
		if ( [] !== $tags ) {
			$lines[] = 'Cache-Tag: ' . implode( ',', $tags );
		}
		// Toda copia que guarda el edge lleva la variante en su llave (0.18.0). Siempre, no solo con las
		// variantes activas: así ninguna copia queda guardada sin ella si se activan después.
		$lines[] = 'Vary: ' . self::VARY_HEADER;
		return $lines;
	}

	/**
	 * La página está en una exclusión manual: una ruta o una cookie elegidas en el admin.
	 */
	private function customExclusion( string $reason ): bool {
		$paths   = $this->settings['custom_paths'] ?? [];
		$cookies = $this->settings['custom_cookies'] ?? [];
		if ( 'bypass_path' === $reason && [] !== $paths ) {
			return Cacheability::pathBypassed( $this->request->path, '', $paths );
		}
		return 'cookie' === $reason && [] !== $cookies && self::hasCookie( array_map( 'strval', array_keys( $_COOKIE ) ), $cookies );
	}

	public function provisional(): void {
		if ( 'headers' === $this->settings['mode'] && $this->settings['edge_html'] && ! headers_sent() ) {
			header( self::HEADER . ': no-store', true );
		}
	}

	public function emit(): void {
		$cookies       = array_map( 'strval', array_keys( $_COOKIE ) );
		$headers       = $this->prepared() ?? headers_list();
		$verdict       = Cacheability::decide(
			$this->settings,
			[
				'type'              => $this->request->type,
				'method'            => $this->request->method,
				'logged_in'         => is_user_logged_in(),
				'cookies'           => $cookies,
				'bypass_cookies'    => $this->bypassCookies,
				'status'            => self::status(),
				'headers'           => $headers,
				'preview'           => is_preview(),
				'search'            => is_search(),
				'password_required' => is_singular() && post_password_required(),
				'do_not_cache'      => defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE,
				'bypass_path'       => [] !== $this->settings['bypass_paths'] && Cacheability::pathBypassed( $this->request->path, isset( $_SERVER['QUERY_STRING'] ) ? strtolower( (string) $_SERVER['QUERY_STRING'] ) : '', $this->settings['bypass_paths'] ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- solo se compara con patrones.
			]
		);
		$edge          = self::edgeDecision( $verdict, $cookies, $this->varyCookies );
		$this->verdict = $verdict;
		$this->edge    = $edge;

		// Quien tiene carrito puede leer de la caché, pero su página (con su mini-carrito) no se guarda
		// en ningún nivel: LSCache, con sus valores por defecto, la guardaría como pública.
		if ( ! $verdict['cacheable'] && 'cookie' === $verdict['reason'] && self::hasCookie( $cookies, $this->cartCookies ) ) {
			$this->adapter->noCache( 'cart' );
			ServerCaches::noCache();
		}
		// Exclusiones manuales (0.23.0): tampoco se guardan en el plugin de caché del servidor.
		if ( ! $verdict['cacheable'] && $this->customExclusion( $verdict['reason'] ) ) {
			$this->adapter->noCache( 'excluded' );
			ServerCaches::noCache();
		}
		// La respuesta crea una cookie de variación antes de la plantilla (0.32.0). Si el veredicto es
		// cacheable, no hay Set-Cookie: no hace falta mirar.
		if ( ! $verdict['cacheable'] ) {
			$this->blockVaryCookie( $headers );
		}

		$tags           = $verdict['cacheable'] ? $this->tags->tags( TagBuilder::namesForCurrentQuery() ) : [];
		$this->tagsSent = $tags;
		if ( $verdict['cacheable'] ) {
			add_action( 'the_post', [ $this, 'noteListed' ] );
		}
		// LSCache recibe nuestros tags aunque no emitamos cabeceras al edge: así purgar por tag también
		// purga la caché del servidor.
		$this->adapter->addResponseTags( $tags );
		// Los nonces caducan también en la caché del servidor (OpenLiteSpeed no tiene ESI para evitarlo).
		if ( $verdict['cacheable'] && is_callable( $this->onCacheable ) ) {
			( $this->onCacheable )();
		}

		if ( 'headers' !== $this->settings['mode'] || ! $this->settings['edge_html'] || headers_sent() ) {
			return;
		}
		foreach ( self::edgeHeaders( $edge, $tags, $this->settings['swr'], $this->settings['sie'] ) as $line ) {
			// Vary se suma a la del sitio (Accept-Encoding, la de los plugins); las demás se reemplazan.
			header( $line, ! str_starts_with( $line, 'Vary:' ) );
		}
	}

	/**
	 * Revisión final: DONOTCACHEPAGE, un Set-Cookie o un Cache-Control privado añadidos durante el
	 * render. Solo se puede corregir mientras las cabeceras no hayan salido (LSCache retiene la salida
	 * en su buffer; sin él ya salieron, y entonces Cloudflare tampoco guarda una respuesta con
	 * Set-Cookie porque la regla respeta al origen).
	 */
	public function lateCheck(): void {
		if ( null === $this->verdict || ( ! $this->verdict['cacheable'] && ( $this->varyBlocked || [] === $this->setVaryCookies ) ) ) {
			return;
		}
		$headers = $this->prepared();
		if ( null === $headers ) {
			return;
		}
		if ( ! $this->verdict['cacheable'] ) {
			// Una cookie de variación creada durante el render (0.32.0). En una respuesta cacheable la cubre
			// el Set-Cookie de abajo, que ya manda no-cache al plugin de caché con cualquier cookie.
			$this->blockVaryCookie( $headers );
			return;
		}
		$reason = self::lateReason( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, $headers );
		if ( null === $reason ) {
			$this->addListedTags();
			return;
		}
		$this->verdict = [
			'cacheable' => false,
			'reason'    => $reason,
			'ttl'       => 0,
		];
		$this->edge    = $this->verdict;
		$this->adapter->noCache( $reason );
		if ( 'headers' === $this->settings['mode'] && $this->settings['edge_html'] ) {
			header( self::HEADER . ': no-store', true );
			header_remove( 'Cache-Tag' );
		}
	}

	/**
	 * Cabeceras preparadas, o null si ya salieron (entonces ya no se pueden corregir).
	 *
	 * @return list<string>|null
	 */
	private function prepared(): ?array {
		if ( null !== $this->prepared ) {
			return ( $this->prepared )();
		}
		return headers_sent() ? null : headers_list();
	}

	/**
	 * Si la respuesta crea, cambia o borra una cookie de variación, el plugin de caché del servidor no la
	 * guarda (0.32.0). Una sola vez por request.
	 *
	 * @param list<string> $headers Cabeceras preparadas.
	 */
	private function blockVaryCookie( array $headers ): void {
		if ( $this->varyBlocked || [] === $this->setVaryCookies ) {
			return;
		}
		$name = self::changedVaryCookie( $headers, $_COOKIE, $this->setVaryCookies );
		if ( null === $name ) {
			return;
		}
		$this->varyBlocked = true;
		$this->adapter->noCache( 'vary_cookie_set: ' . $name );
		ServerCaches::noCache();
	}

	/**
	 * Primera cookie de variación que la respuesta crea, cambia o borra, o null (0.32.0).
	 *
	 * Volver a enviar el valor que el visitante ya tiene (un plugin que renueva la caducidad) no cuenta:
	 * esa respuesta es la misma copia que ya le corresponde.
	 *
	 * @param list<string>            $headers Cabeceras preparadas.
	 * @param array<array-key, mixed> $cookies Cookies del request ($_COOKIE).
	 * @param list<string>            $vary    Prefijos de las cookies de variación.
	 */
	public static function changedVaryCookie( array $headers, array $cookies, array $vary ): ?string {
		if ( [] === $vary ) {
			return null;
		}
		$values = [];
		foreach ( $headers as $header ) {
			if ( str_starts_with( strtolower( $header ), 'set-cookie:' ) ) {
				$values[] = substr( $header, strlen( 'set-cookie:' ) );
			}
		}
		foreach ( self::parseSetCookies( $values ) as [ $name, $value ] ) {
			if ( ! self::hasCookie( [ $name ], $vary ) ) {
				continue;
			}
			// PHP cambia puntos y espacios del nombre por guiones bajos en $_COOKIE.
			$current = $cookies[ $name ] ?? $cookies[ strtr( $name, '. ', '__' ) ] ?? null;
			$current = is_scalar( $current ) ? (string) $current : null;
			$same    = null === $value ? null === $current : ( $value === $current || urldecode( $value ) === $current );
			if ( ! $same ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Cookies que dejan unas cabeceras Set-Cookie: nombre y valor tal como lo envía el servidor, o null si
	 * la borra. Si una cookie se envía dos veces, vale la última.
	 *
	 * @param list<string> $values Valores de Set-Cookie, sin el nombre de la cabecera.
	 * @return list<array{0: string, 1: string|null}>
	 */
	public static function parseSetCookies( array $values ): array {
		// La llave lleva un prefijo para que un nombre numérico no se convierta en entero.
		$final = [];
		foreach ( $values as $line ) {
			$attributes = explode( ';', trim( $line ) );
			$pair       = explode( '=', (string) array_shift( $attributes ), 2 );
			$name       = trim( $pair[0] );
			if ( '' !== $name ) {
				$final[ 'c' . $name ] = [ $name, self::expired( $attributes ) ? null : trim( $pair[1] ?? '' ) ];
			}
		}
		return array_values( $final );
	}

	/**
	 * La cookie se borra: Max-Age de 0 o menos (manda sobre Expires) o Expires en el pasado.
	 *
	 * @param list<string> $attributes Atributos de la cabecera Set-Cookie, sin el par nombre=valor.
	 */
	private static function expired( array $attributes ): bool {
		$expires = null;
		foreach ( $attributes as $attribute ) {
			$pair = explode( '=', trim( $attribute ), 2 );
			$key  = strtolower( trim( $pair[0] ) );
			$val  = trim( $pair[1] ?? '' );
			if ( 'max-age' === $key && 1 === preg_match( '/^-?\d+$/', $val ) ) {
				return (int) $val <= 0;
			}
			if ( 'expires' === $key ) {
				$expires = $val;
			}
		}
		if ( null === $expires ) {
			return false;
		}
		$time = strtotime( $expires );
		return false !== $time && $time <= time();
	}

	/**
	 * @param mixed $post Entrada que se prepara en un bucle.
	 */
	public function noteListed( mixed $post ): void {
		if ( $post instanceof \WP_Post && 'product' === $post->post_type && count( $this->listed ) < self::MAX_LISTED && get_queried_object_id() !== $post->ID ) {
			$this->listed[ $post->ID ] = true;
		}
	}

	/**
	 * Agrega los tags l-ID de los productos anotados (LSCache los recibe aunque no haya edge).
	 */
	private function addListedTags(): void {
		$listed = $this->tags->tags( self::listedNames( array_keys( $this->listed ) ) );
		if ( [] === $listed ) {
			return;
		}
		$this->adapter->addResponseTags( $listed );
		if ( 'headers' === $this->settings['mode'] && $this->settings['edge_html'] && true === ( $this->edge['cacheable'] ?? false ) ) {
			header( 'Cache-Tag: ' . implode( ',', array_values( array_unique( array_merge( $this->tagsSent, $listed ) ) ) ), true );
		}
	}

	/**
	 * @param array<int> $ids Productos.
	 * @return list<string>
	 */
	public static function listedNames( array $ids ): array {
		$names = [];
		foreach ( array_slice( $ids, 0, self::MAX_LISTED ) as $id ) {
			if ( (int) $id > 0 ) {
				$names[] = 'l-' . (int) $id;
			}
		}
		return $names;
	}

	/**
	 * Motivo por el que una respuesta que parecía cacheable deja de serlo al final, o null.
	 *
	 * @param list<string> $headers Cabeceras ya preparadas.
	 */
	public static function lateReason( bool $doNotCache, array $headers ): ?string {
		if ( $doNotCache ) {
			return 'donotcachepage';
		}
		foreach ( $headers as $header ) {
			$lower = strtolower( $header );
			if ( str_starts_with( $lower, 'set-cookie:' ) && ! Cacheability::regenCookie( $header ) ) {
				return 'set_cookie';
			}
			if ( str_starts_with( $lower, 'cache-control:' ) && 1 === preg_match( '/\b(private|no-store)\b/', $lower ) ) {
				return 'private';
			}
		}
		return null;
	}

	/**
	 * @param list<string> $cookies  Nombres de las cookies del request.
	 * @param list<string> $prefixes Prefijos.
	 */
	public static function hasCookie( array $cookies, array $prefixes ): bool {
		foreach ( $cookies as $cookie ) {
			foreach ( $prefixes as $prefix ) {
				if ( '' !== $prefix && str_starts_with( $cookie, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function status(): int {
		$code = http_response_code();
		return is_int( $code ) ? $code : 200;
	}
}
