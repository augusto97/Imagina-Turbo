<?php
/**
 * Purga la caché cuando cambia un ajuste o un módulo que modifica el HTML (0.27.0).
 *
 * En imaginalaweb.com la caché de Cloudflare siguió sirviendo durante días una portada de antes de
 * configurar Imagina Turbo: sin los cargadores del RUM ni de la navegación instantánea, que nunca
 * llegaban a los visitantes. Al guardar un ajuste que cambia el HTML (RUM, navegación instantánea,
 * pistas, ajustes rápidos, carga de scripts, estilos tardíos, WooCommerce, Zaraz) o encender o apagar
 * uno de esos módulos, se programa una purga completa un minuto después: varios cambios seguidos
 * terminan en una sola purga. Las reglas de assets ya purgan al activarse (AssetsController).
 *
 * Se compara el valor guardado antes y después (update_option_itb_settings), no la configuración
 * compilada: esa incluye datos que se recalculan solos cada día (páginas predichas) y purgaría sin
 * motivo.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\CacheCoordinator;

use ImaginaTurbo\Core\Config\Settings;
use ImaginaTurbo\Support\Jobs;

/**
 * Vigilancia de los ajustes que cambian el HTML.
 */
final class HtmlSettingsWatch {

	/** Ajustes que cambian el HTML que se guarda en caché. */
	public const KEYS = [
		'tweaks',
		'rum_rate',
		'spec_mode',
		'spec_eagerness',
		'spec_predictive',
		'spec_fallback',
		'view_transitions',
		'hints_lcp',
		'hints_fonts',
		'hints_facades',
		'fonts_manual',
		'late_styles',
		'lazy_render',
		'lazy_elements',
		'lazy_documents',
		'script_defer',
		'script_defer_exclude',
		'script_delay',
		'script_delay_timeout',
		'delay_js_scope',
		'lsdelay_timeout',
		'cache_nonce_refresh',
		'cache_fragments',
		'woo_count_selectors',
		'woo_total_selectors',
		'woo_recently_viewed',
		'zaraz_takeover',
	];

	/** Módulos que imprimen algo en el HTML o lo quitan. */
	public const MODULES = [ 'rum', 'speculation', 'frontend_hints', 'asset_manager', 'script_loading', 'tweaks', 'woo_cart', 'cloudflare' ];

	/** Transient con lo que cambió (para el registro de la purga). */
	public const PENDING = 'itb_html_settings_changed';

	public static function register(): void {
		add_action( 'update_option_' . Settings::OPTION, [ self::class, 'onUpdate' ], 10, 2 );
	}

	/**
	 * @param mixed $old Valor anterior.
	 * @param mixed $new Valor nuevo.
	 */
	public static function onUpdate( mixed $old, mixed $new ): void {
		self::queue( self::changed( $old, $new ) );
	}

	/**
	 * Programa la purga completa en un minuto y anota qué cambió (se acumula si ya había una pendiente).
	 *
	 * @param list<string> $changed Ajustes o módulos que cambiaron.
	 */
	public static function queue( array $changed ): void {
		if ( [] === $changed ) {
			return;
		}
		$pending = get_transient( self::PENDING );
		set_transient( self::PENDING, array_values( array_unique( array_merge( is_array( $pending ) ? $pending : [], $changed ) ) ), HOUR_IN_SECONDS );
		Warmer::schedule( Jobs::CONFIG_PURGE, 60 );
	}

	/**
	 * Qué ajustes y módulos del HTML cambiaron (función pura).
	 *
	 * @return list<string>
	 */
	public static function changed( mixed $old, mixed $new ): array {
		$old = is_array( $old ) ? $old : [];
		$new = is_array( $new ) ? $new : [];
		$out = [];
		foreach ( self::KEYS as $key ) {
			if ( ( $old[ $key ] ?? null ) != ( $new[ $key ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- arreglos con el mismo contenido en otro orden de claves son iguales.
				$out[] = $key;
			}
		}
		$oldModules = is_array( $old['modules'] ?? null ) ? $old['modules'] : [];
		$newModules = is_array( $new['modules'] ?? null ) ? $new['modules'] : [];
		foreach ( self::MODULES as $module ) {
			if ( (bool) ( $oldModules[ $module ] ?? false ) !== (bool) ( $newModules[ $module ] ?? false ) ) {
				$out[] = 'module:' . $module;
			}
		}
		return $out;
	}
}
