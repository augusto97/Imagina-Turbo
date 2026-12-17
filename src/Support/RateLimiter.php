<?php
/**
 * Límite de tasa para endpoints públicos, sin escribir en la base de datos: APCu o la caché de
 * objetos persistente. Si no hay ninguna, no limita (y el endpoint debe ser barato por sí mismo).
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Support;

use ImaginaTurbo\Modules\Rum\RumCollector;

/**
 * Ventana fija por minuto.
 */
final class RateLimiter {

	/**
	 * ¿Se permite otra petición de esta clave en el minuto actual?
	 */
	public static function allow( string $bucket, string $key, int $perMinute ): bool {
		$id = 'itb_rl_' . $bucket . '_' . md5( $key ) . '_' . intdiv( time(), 60 );
		if ( function_exists( 'apcu_enabled' ) && apcu_enabled() ) {
			apcu_add( $id, 0, 120 );
			$count = apcu_inc( $id );
			return false === $count || $count <= $perMinute;
		}
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $id, 0, 'itb', 120 );
			$count = wp_cache_incr( $id, 1, 'itb' );
			return false === $count || $count <= $perMinute;
		}
		return true;
	}

	/**
	 * Llave del cliente: la IP real detrás de Cloudflare (CF-Connecting-IP solo si la conexión viene de
	 * sus rangos), con la IPv6 agrupada por /64 (0.30.0). Antes era REMOTE_ADDR: detrás de Cloudflare sin
	 * mod_remoteip todos los visitantes compartían unas pocas IPs y un bot frenaba a todos.
	 */
	public static function clientIp(): string {
		$ip = RumCollector::ipBucket( RumCollector::clientIp( $_SERVER ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- se valida con filter_var.
		return '' === $ip ? 'unknown' : $ip;
	}
}
