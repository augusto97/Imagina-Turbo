<?php
/**
 * Fases de la Rulesets API que gestiona el plugin.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Cloudflare;

/**
 * Nombres de fase.
 */
final class Phases {

	public const CACHE = 'http_request_cache_settings';

	public const TRANSFORM = 'http_request_transform';

	/** Cabeceras de la petición (Transform Rules de cabeceras, 0.18.0). */
	public const HEADERS = 'http_request_late_transform';

	public const WAF = 'http_request_firewall_custom';

	public const RATELIMIT = 'http_ratelimit';

	/** Compression Rules (0.29.0): Zstandard en Pro, Business y Enterprise. */
	public const COMPRESSION = 'http_response_compression';

	/** Fases que se leen y se guardan en los snapshots. */
	public const MANAGED = [ self::CACHE, self::TRANSFORM, self::HEADERS, self::WAF, self::RATELIMIT, self::COMPRESSION ];

	/**
	 * Fases cuyo permiso es opcional en el token: sin él no se pueden leer, y eso no es un error mientras
	 * el plugin no haya escrito nada en ellas.
	 */
	public const OPTIONAL = [ self::COMPRESSION ];

	public static function label( string $phase ): string {
		return match ( $phase ) {
			self::CACHE     => __( 'Reglas de caché', 'imagina-turbo' ),
			self::TRANSFORM => __( 'Reescritura de URL', 'imagina-turbo' ),
			self::HEADERS   => __( 'Cabeceras de la petición', 'imagina-turbo' ),
			self::WAF       => __( 'Reglas WAF', 'imagina-turbo' ),
			self::RATELIMIT => __( 'Límite de peticiones', 'imagina-turbo' ),
			self::COMPRESSION => __( 'Compresión', 'imagina-turbo' ),
			default         => $phase,
		};
	}

	public static function entrypoint( string $zoneId, string $phase ): string {
		return '/zones/' . rawurlencode( $zoneId ) . '/rulesets/phases/' . rawurlencode( $phase ) . '/entrypoint';
	}
}
