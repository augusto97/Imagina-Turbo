<?php
/**
 * Tareas en segundo plano: Action Scheduler si está disponible, WP-Cron como respaldo.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Support;

/**
 * Programación de las tareas recurrentes del plugin.
 */
final class Jobs {

	public const GROUP = 'imagina-turbo';

	public const DAILY_CLEANUP = 'itb_daily_cleanup';

	public const HOURLY_ROLLUP = 'itb_profiler_rollup';

	public const HOURLY_TELEMETRY = 'itb_hub_telemetry';

	public const DAILY_AUDIT = 'itb_daily_audit';

	/** Vaciado de la cola de purga (puntual, tras la ventana de agrupación). */
	public const PURGE_FLUSH = 'itb_purge_flush';

	/** Lote de recalentado (puntual, se reprograma mientras queden URLs). */
	public const WARM = 'itb_warm';

	/** Siembra del recalentado completo desde el sitemap. */
	public const WARM_SEED = 'itb_warm_seed';

	/** Cloudflare: analíticas y deriva de reglas (solo lectura de la zona). */
	public const HOURLY_CLOUDFLARE = 'itb_cf_hourly';

	/** Vigilancia de la carga condicional: fatales y revisión diaria de cada regla. */
	public const HOURLY_FILTER_WATCH = 'itb_filter_watch';

	/** RUM: páginas predichas, imágenes LCP y limpieza. */
	public const DAILY_RUM = 'itb_rum_daily';

	/** Base de datos: retención de respaldos y limpiezas programadas por el usuario. */
	public const DAILY_DB = 'itb_db_daily';

	/** Flota: plantilla del hub y desviaciones. */
	public const DAILY_FLEET = 'itb_fleet_daily';

	/** Recursos del sitio (0.26.0): ¿cargan los CSS, JS e imágenes propios? Puntual: a diario y tras purgar todo. */
	public const ASSET_CHECK = 'itb_asset_check';

	/** Purga completa un minuto después de cambiar ajustes que modifican el HTML (0.27.0). Puntual. */
	public const CONFIG_PURGE = 'itb_config_purge';

	/** Repetir la prueba de loopback (informe de una versión anterior, 0.27.0). Puntual. */
	public const LOOPBACK_CHECK = 'itb_loopback_check';

	/** Verificador externo: avisos de la corrida nocturna (0.20.0). */
	public const DAILY_VERIFIER = 'itb_verifier_daily';

	/**
	 * Tareas recurrentes: hook => intervalo en segundos.
	 *
	 * @return array<string, int>
	 */
	public static function recurring(): array {
		return [
			self::DAILY_CLEANUP       => DAY_IN_SECONDS,
			self::HOURLY_ROLLUP       => HOUR_IN_SECONDS,
			self::HOURLY_TELEMETRY    => HOUR_IN_SECONDS,
			self::DAILY_AUDIT         => DAY_IN_SECONDS,
			self::HOURLY_CLOUDFLARE   => HOUR_IN_SECONDS,
			self::HOURLY_FILTER_WATCH => HOUR_IN_SECONDS,
			self::DAILY_RUM           => DAY_IN_SECONDS,
			self::DAILY_DB            => DAY_IN_SECONDS,
			self::DAILY_FLEET         => DAY_IN_SECONDS,
			self::DAILY_VERIFIER      => DAY_IN_SECONDS,
		];
	}

	/**
	 * Programa las tareas que falten. Solo se llama en admin o al activar (consulta la base).
	 */
	public function schedule(): void {
		$useActionScheduler = self::actionSchedulerReady();
		$offset             = 5 * MINUTE_IN_SECONDS;
		foreach ( self::recurring() as $hook => $interval ) {
			if ( $useActionScheduler ) {
				if ( false === as_has_scheduled_action( $hook, [], self::GROUP ) ) {
					as_schedule_recurring_action( time() + $offset, $interval, $hook, [], self::GROUP );
				}
				// Si antes se usó WP-Cron, se limpia para no ejecutar dos veces.
				wp_clear_scheduled_hook( $hook );
			} elseif ( false === wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + $offset, DAY_IN_SECONDS === $interval ? 'daily' : 'hourly', $hook );
			}
			// Escalonadas: no corren todas en el mismo minuto.
			$offset += 2 * MINUTE_IN_SECONDS;
		}
	}

	/**
	 * Quita las tareas programadas del sitio actual.
	 */
	public function unschedule(): void {
		self::unscheduleAll();
	}

	public static function unscheduleAll(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && self::actionSchedulerReady() ) {
			as_unschedule_all_actions( '', [], self::GROUP );
		}
		foreach ( array_merge( array_keys( self::recurring() ), [ self::PURGE_FLUSH, self::WARM, self::WARM_SEED, self::ASSET_CHECK, self::CONFIG_PURGE, self::LOOPBACK_CHECK ] ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Action Scheduler cargado e inicializado (sus funciones solo se pueden usar tras su init).
	 */
	public static function actionSchedulerReady(): bool {
		return function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_has_scheduled_action' )
			&& class_exists( 'ActionScheduler' )
			&& \ActionScheduler::is_initialized();
	}
}
