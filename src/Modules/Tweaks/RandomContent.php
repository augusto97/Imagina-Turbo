<?php
/**
 * Contenido aleatorio de WordPress 7.2 (0.28.0).
 *
 * WordPress 7.2 responde /random/ (y /random/category/x/, y ?random en cualquier archivo) con una
 * redirección a una entrada al azar: una consulta sin caché por visita, fácil de pedir en bucle.
 * El ajuste rápido "random_content" lo apaga con el filtro wp_enable_random_content_redirect, que
 * el núcleo consulta al generar las reglas de reescritura, al registrar la variable y al redirigir.
 *
 * Las reglas guardadas solo cambian al regenerarse: cuando el estado efectivo cambia (ajuste, módulo,
 * actualización del plugin o desactivación) se borra la opción rewrite_rules y el siguiente request
 * las vuelve a generar. EarlyFilter no oculta plugins en ese request, así que las reglas salen
 * completas.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\Tweaks;

/**
 * Apagado del contenido aleatorio y regeneración de las reglas.
 */
final class RandomContent {

	public const FILTER = 'wp_enable_random_content_redirect';

	/**
	 * Si una configuración compilada lo apaga: el módulo de ajustes rápidos encendido y el ajuste activo.
	 *
	 * @param array<string, mixed> $config Configuración compilada.
	 */
	public static function off( array $config ): bool {
		$modules = is_array( $config['modules'] ?? null ) ? $config['modules'] : [];
		$tweaks  = is_array( $config['tweaks'] ?? null ) ? $config['tweaks'] : [];
		$on      = is_array( $tweaks['on'] ?? null ) ? $tweaks['on'] : [];
		return true === ( $modules['tweaks'] ?? false ) && true === ( $on['random_content'] ?? false );
	}

	/**
	 * Tras cambiar la configuración: si el estado cambió, ajusta el filtro en este request (por si algo
	 * regenera las reglas antes de que termine) y borra las reglas guardadas.
	 *
	 * @param array<string, mixed>|null $before Configuración anterior (null si no había).
	 * @param array<string, mixed>      $after  Configuración nueva.
	 * @return bool Si se regeneran las reglas.
	 */
	public static function sync( ?array $before, array $after ): bool {
		$off = self::off( $after );
		if ( null !== $before && self::off( $before ) === $off ) {
			return false;
		}
		if ( $off ) {
			add_filter( self::FILTER, '__return_false' );
		} else {
			remove_filter( self::FILTER, '__return_false' );
		}
		// Antes de WordPress 7.2 no hay reglas de contenido aleatorio que cambiar.
		if ( ! function_exists( 'wp_is_random_content_redirect_enabled' ) ) {
			return false;
		}
		delete_option( 'rewrite_rules' );
		return true;
	}
}
