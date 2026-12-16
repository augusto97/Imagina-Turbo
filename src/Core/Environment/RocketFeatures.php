<?php
/**
 * Funciones de WP Rocket que se solapan con las de Imagina Turbo (0.28.0).
 *
 * Verificado en el código de WP Rocket 3.24.4 (2026-12-16):
 * - Imagen LCP ("above the fold", inc/Engine/Media/AboveTheFold/Context/Context.php): activa salvo sin
 *   licencia (opción wp_rocket_no_licence) o con el filtro rocket_above_the_fold_optimization en false.
 *   Precarga la imagen que midió su servicio con fetchpriority="high" (data-rocket-preload).
 * - Precarga de fuentes (Media → «Preload fonts», clave auto_preload_fonts de wp_rocket_settings,
 *   apagada por defecto; inc/Engine/Media/PreloadFonts/Context/Context.php).
 * - Lazy Render (inc/Engine/Optimization/LazyRenderContent/Context/Context.php): activo salvo sin
 *   licencia o con el filtro rocket_lrc_optimization en false. Marca secciones con data-wpr-lazyrender
 *   y content-visibility:auto, lo mismo que el renderizado diferido y los elementos diferidos de aquí.
 * - Precarga de enlaces (Preload → «Enable link preloading», clave preload_links, 0 por defecto en el
 *   código): su propio script al pasar el ratón; con Speculation Rules sobra.
 *
 * Las opciones de WP Rocket son autoload: leerlas en el frontend no consulta la base de datos.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Core\Environment;

/**
 * Lectura de los ajustes de WP Rocket.
 */
final class RocketFeatures {

	public static function active(): bool {
		return defined( 'WP_ROCKET_VERSION' );
	}

	/**
	 * Optimiza la imagen LCP: la precarga de Imagina Turbo se aparta.
	 */
	public static function aboveTheFold(): bool {
		return self::active() && self::licensed() && (bool) apply_filters( 'rocket_above_the_fold_optimization', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WP Rocket.
	}

	/**
	 * Precarga las fuentes del primer render: la de Imagina Turbo (la del RUM) se aparta.
	 */
	public static function fontPreload(): bool {
		return self::active() && self::licensed() && ! empty( self::settings()['auto_preload_fonts'] );
	}

	/**
	 * Lazy Render (content-visibility en las secciones de abajo).
	 */
	public static function lazyRender(): bool {
		return self::active() && self::licensed() && (bool) apply_filters( 'rocket_lrc_optimization', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WP Rocket.
	}

	/**
	 * Precarga de enlaces al pasar el ratón.
	 */
	public static function preloadLinks(): bool {
		return self::active() && ! empty( self::settings()['preload_links'] );
	}

	/**
	 * Para el admin.
	 *
	 * @return array{active: bool, lcp: bool, fonts: bool, lazy_render: bool, preload_links: bool}
	 */
	public static function state(): array {
		return [
			'active'        => self::active(),
			'lcp'           => self::aboveTheFold(),
			'fonts'         => self::fontPreload(),
			'lazy_render'   => self::lazyRender(),
			'preload_links' => self::preloadLinks(),
		];
	}

	private static function licensed(): bool {
		return ! get_option( 'wp_rocket_no_licence' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function settings(): array {
		$settings = get_option( 'wp_rocket_settings' );
		return is_array( $settings ) ? $settings : [];
	}
}
