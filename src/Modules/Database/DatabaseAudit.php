<?php
/**
 * Auditoría de la base de datos (docs/02 módulo 10). Solo lectura: a petición desde el admin y, desde la
 * 0.27.0, una vez por semana en la tarea diaria (de ella salen las alertas de autoload y de restos de
 * infecciones). El resultado se guarda en la opción itb_db_audit (autoload = no).
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\Database;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- consultas de diagnóstico en el admin, a petición.

/**
 * Consultas de auditoría.
 *
 * @phpstan-type Owner array{kind: string, plugin: string}
 * @phpstan-type FullOwner array{kind: string, plugin: string, group: string, delete: bool}
 * @phpstan-type OptionRow array{name: string, autoload: bool, bytes: int}
 * @phpstan-type OrphanRow array{name: string, autoload: bool, bytes: int, group: string, group_name: string, delete: bool}
 * @phpstan-type SpamRow array{option: string, bytes: int, autoload: bool, slugs: list<string>, words: list<string>, redirects: int, url_format: string}
 */
final class DatabaseAudit {

	public const OPTION = 'itb_db_audit';

	/** Autoload a partir del cual se avisa (bytes, ~800 KB). */
	public const AUTOLOAD_WARN = 819200;

	/** Antigüedad a partir de la cual la tarea diaria repite la auditoría. */
	public const REFRESH_DAYS = 7;

	/** Antimalware conocidos: carpeta => nombre. */
	public const SCANNERS = [
		'wordfence'                           => 'Wordfence',
		'sucuri-scanner'                      => 'Sucuri Security',
		'malcare-security'                    => 'MalCare',
		'gotmls'                              => 'Anti-Malware Security',
		'better-wp-security'                  => 'Solid Security',
		'all-in-one-wp-security-and-firewall' => 'All In One WP Security',
		'wp-cerber'                           => 'WP Cerber',
		'defender-security'                   => 'Defender',
	];

	/** Antigüedad a partir de la cual una acción terminada de Action Scheduler sobra. */
	public const AS_DAYS = 30;

	/** Revisiones que se conservan por contenido si no hay ajuste. */
	public const DEFAULT_KEEP = 5;

	/** Opciones del núcleo que nunca se atribuyen a un plugin (nombres exactos y prefijos). */
	public const CORE = [ 'siteurl', 'home', 'blogname', 'active_plugins', 'cron', 'rewrite_rules', 'template', 'stylesheet', 'sidebars_widgets', 'widget_', 'theme_mods_', 'user_roles', '_transient_', '_site_transient_', 'can_compress_scripts', 'recently_activated', 'uninstall_plugins', 'auto_update_' ];

	/** Tablas del núcleo (sin prefijo). */
	public const CORE_TABLES = [ 'posts', 'postmeta', 'options', 'users', 'usermeta', 'comments', 'commentmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'links', 'actionscheduler_actions', 'actionscheduler_logs', 'actionscheduler_groups', 'actionscheduler_claims' ];

	/** Prefijos de tabla que no se deducen de la carpeta del plugin. */
	public const KNOWN_TABLES = [
		'wf'             => 'wordfence',
		'wc_'            => 'woocommerce',
		'woocommerce_'   => 'woocommerce',
		'e_'             => 'elementor',
		'itb_'           => 'imagina-turbo',
		'litespeed_'     => 'litespeed-cache',
		'ewwwio_'        => 'ewww-image-optimizer',
		'yoast_'         => 'wordpress-seo',
		'rank_math'      => 'seo-by-rank-math',
		'mainwp_'        => 'mainwp-child',
		'simple_history' => 'simple-history',
		'wpforms_'       => 'wpforms-lite',
		'gf_'            => 'gravityforms',
		'redirection_'   => 'redirection',
		'aiowps_'        => 'all-in-one-wp-security-and-firewall',
		'nf3_'           => 'ninja-forms',
	];

	private ?OptionOwners $known = null;

	/**
	 * @param string $matrixFile Matriz de compatibilidad (prefijos de opciones por plugin o tema).
	 */
	public function __construct( private readonly \wpdb $db, private readonly string $matrixFile = '' ) {
	}

	/**
	 * Dueños conocidos de opciones (de la matriz).
	 */
	public function known(): OptionOwners {
		if ( null === $this->known ) {
			$this->known = '' !== $this->matrixFile ? OptionOwners::fromMatrixFile( $this->matrixFile ) : OptionOwners::fromArray( null );
		}
		return $this->known;
	}

	/**
	 * Auditoría completa.
	 *
	 * @param int $keep Revisiones a conservar por contenido.
	 * @return array<string, mixed>
	 */
	public function run( int $keep ): array {
		$plugins = self::plugins();
		$themes  = self::themes();
		$scan    = $this->classifyAll( $plugins, $themes );
		$result  = [
			'generated_at'     => time(),
			'autoload'         => $this->autoload( $plugins, $themes ),
			'inactive_options' => $this->inactiveOptions( $plugins ),
			'orphan_options'   => self::orphanGroups( $scan['orphans'] ),
			'big_unknown'      => $this->bigUnknown( $scan['unknown'] ),
			'security'         => [
				'spam'     => $this->spamWithUrls( $scan['spam'] ),
				'scanners' => self::scanners( $plugins ),
			],
			'transients'       => [
				'expired'      => $this->expiredTransients(),
				'object_cache' => true === wp_using_ext_object_cache(),
			],
			'action_scheduler' => $this->actionScheduler(),
			'revisions'        => $this->revisions( $keep ),
			'orphan_postmeta'  => $this->orphanPostmeta(),
			'hpos'             => $this->hpos(),
			'postmeta_index'   => $this->postmetaIndex(),
			'tables'           => $this->tables( $plugins ),
		];
		update_option( self::OPTION, $result, false );
		return $result;
	}

	/**
	 * Valores de autoload que WordPress carga en cada request.
	 *
	 * @return list<string>
	 */
	public static function autoloadValues(): array {
		return function_exists( 'wp_autoload_values_to_autoload' ) ? array_values( array_map( 'strval', wp_autoload_values_to_autoload() ) ) : [ 'yes' ];
	}

	/**
	 * Plugins instalados: carpeta => [nombre, activo].
	 *
	 * @return array<string, array{name: string, active: bool}>
	 */
	public static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active = (array) get_option( 'active_plugins', [] );
		$out    = [];
		foreach ( get_plugins() as $file => $data ) {
			$folder = str_contains( (string) $file, '/' ) ? strstr( (string) $file, '/', true ) : basename( (string) $file, '.php' );
			if ( false === $folder ) {
				continue;
			}
			$out[ $folder ] = [
				'name'   => (string) ( $data['Name'] ?? $folder ),
				'active' => ( $out[ $folder ]['active'] ?? false ) || in_array( $file, $active, true ),
			];
		}
		return $out;
	}

	/**
	 * Carpetas de los temas instalados, en minúsculas (padres e hijos).
	 *
	 * @return list<string>
	 */
	public static function themes(): array {
		$out = [];
		foreach ( function_exists( 'wp_get_themes' ) ? array_keys( wp_get_themes() ) : [] as $folder ) {
			$out[] = strtolower( (string) $folder );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Dueño de una opción con los dueños conocidos de la matriz (0.27.0): además de núcleo, plugin activo
	 * e inactivo, «theme» (de un tema instalado), «installed» (de un plugin o tema conocido que está
	 * instalado), «ambiguous» (prefijo compartido, nunca se toca), «orphan» (de algo que ya no está
	 * instalado) y «unknown».
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @param list<string>                                     $themes  Carpetas de temas instalados.
	 * @return FullOwner
	 */
	public static function fullOwner( string $option, array $plugins, array $themes, OptionOwners $known ): array {
		$base = self::owner( $option, $plugins );
		$out  = static fn( string $kind, string $plugin = '', string $group = '', bool $delete = false ): array => [
			'kind'   => $kind,
			'plugin' => $plugin,
			'group'  => $group,
			'delete' => $delete,
		];
		if ( 'unknown' !== $base['kind'] ) {
			return $out( $base['kind'], $base['plugin'] );
		}
		$name    = strtolower( $option );
		$folders = array_map( 'strtolower', array_map( 'strval', array_keys( $plugins ) ) );
		$verdict = $known->classify( $name, $folders, $themes );
		if ( 'ambiguous' === $verdict['kind'] ) {
			return $out( 'ambiguous' );
		}
		foreach ( $themes as $theme ) {
			foreach ( self::prefixes( $theme ) as $prefix ) {
				if ( $name === $prefix || str_starts_with( $name, $prefix . '_' ) || str_starts_with( $name, $prefix . '-' ) ) {
					return $out( 'theme', $theme );
				}
			}
		}
		return match ( $verdict['kind'] ) {
			'installed' => $out( 'installed', $verdict['name'] ),
			'orphan'    => $out( 'orphan', $verdict['name'], $verdict['id'], $verdict['delete'] ),
			default     => $out( 'unknown' ),
		};
	}

	/**
	 * Todas las opciones (sin transients) con su dueño: las huérfanas, las sin dueño y los restos de
	 * infecciones conocidas. Una sola consulta de nombres y tamaños; la clasificación es en PHP.
	 *
	 * @param array<string, array{name: string, active: bool}>|null $plugins Plugins instalados.
	 * @param list<string>|null                                     $themes  Temas instalados.
	 * @return array{orphans: list<OrphanRow>, unknown: list<OptionRow>, spam: list<SpamRow>}
	 */
	public function classifyAll( ?array $plugins = null, ?array $themes = null ): array {
		$plugins = $plugins ?? self::plugins();
		$themes  = $themes ?? self::themes();
		$known   = $this->known();
		$values  = self::autoloadValues();
		$sql     = $this->db->prepare( 'SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM %i WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 100000', $this->db->options, $this->db->esc_like( '_transient_' ) . '%', $this->db->esc_like( '_site_transient_' ) . '%' );
		$rows    = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
		$spam    = $this->spamScan( $values );
		$infect  = array_column( $spam, 'option' );
		$orphans = [];
		$unknown = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$name = (string) $row['option_name'];
			$item = [
				'name'     => $name,
				'autoload' => in_array( (string) $row['autoload'], $values, true ),
				'bytes'    => (int) $row['bytes'],
			];
			// El payload y sus compañeras (client_data_fail, client_date_update) van juntos.
			if ( in_array( $name, $infect, true ) || ( [] !== $spam && in_array( strtolower( $name ), OptionOwners::SPAM_NAMES, true ) ) ) {
				$orphans[] = $item + [
					'group'      => OptionOwners::INFECTION,
					'group_name' => __( 'Resto de una infección (spam)', 'imagina-turbo' ),
					'delete'     => true,
				];
				continue;
			}
			$owner = self::fullOwner( $name, $plugins, $themes, $known );
			if ( 'orphan' === $owner['kind'] ) {
				$orphans[] = $item + [
					'group'      => $owner['group'],
					'group_name' => $owner['plugin'],
					'delete'     => $owner['delete'],
				];
			} elseif ( 'unknown' === $owner['kind'] ) {
				$unknown[] = $item;
			}
		}
		return [
			'orphans' => $orphans,
			'unknown' => $unknown,
			'spam'    => $spam,
		];
	}

	/**
	 * Huérfanas agrupadas por plugin o tema de origen, de la que más pesa a la que menos (función pura).
	 *
	 * @param list<OrphanRow> $rows Opciones huérfanas.
	 * @return array{count: int, bytes: int, autoload_count: int, autoload_bytes: int, groups: list<array{id: string, name: string, type: string, count: int, bytes: int, autoload_count: int, autoload_bytes: int, delete: bool, examples: list<string>}>}
	 */
	public static function orphanGroups( array $rows ): array {
		$groups = [];
		$totals = [
			'count'          => 0,
			'bytes'          => 0,
			'autoload_count' => 0,
			'autoload_bytes' => 0,
		];
		foreach ( $rows as $row ) {
			$id = $row['group'];
			if ( ! isset( $groups[ $id ] ) ) {
				$groups[ $id ] = [
					'id'             => $id,
					'name'           => $row['group_name'],
					'type'           => OptionOwners::INFECTION === $id ? 'infection' : ( str_starts_with( $id, 'theme:' ) ? 'theme' : 'plugin' ),
					'count'          => 0,
					'bytes'          => 0,
					'autoload_count' => 0,
					'autoload_bytes' => 0,
					'delete'         => true,
					'examples'       => [],
				];
			}
			$group           = $groups[ $id ];
			$group['count'] += 1;
			$group['bytes'] += $row['bytes'];
			if ( ! $row['delete'] ) {
				$group['delete'] = false;
			}
			if ( $row['autoload'] ) {
				$group['autoload_count']  += 1;
				$group['autoload_bytes']  += $row['bytes'];
				$totals['autoload_count'] += 1;
				$totals['autoload_bytes'] += $row['bytes'];
			}
			if ( count( $group['examples'] ) < 5 ) {
				$group['examples'][] = $row['name'];
			}
			$groups[ $id ]    = $group;
			$totals['count'] += 1;
			$totals['bytes'] += $row['bytes'];
		}
		$groups = array_values( $groups );
		usort( $groups, static fn( array $a, array $b ): int => [ 'infection' === $b['type'], $b['bytes'] ] <=> [ 'infection' === $a['type'], $a['bytes'] ] );
		return $totals + [ 'groups' => $groups ];
	}

	/**
	 * Opciones grandes con autoload y sin dueño identificable, con el inicio del valor para decidir.
	 *
	 * @param list<OptionRow> $unknown Opciones sin dueño.
	 * @return list<array{name: string, bytes: int, preview: string}>
	 */
	private function bigUnknown( array $unknown ): array {
		$big = array_values( array_filter( $unknown, static fn( array $r ): bool => $r['autoload'] && $r['bytes'] >= OptionOwners::BIG_UNKNOWN ) );
		usort( $big, static fn( array $a, array $b ): int => $b['bytes'] <=> $a['bytes'] );
		$out = [];
		foreach ( array_slice( $big, 0, 20 ) as $row ) {
			$sql   = $this->db->prepare( 'SELECT LEFT(option_value, 600) FROM %i WHERE option_name = %s', $this->db->options, $row['name'] );
			$out[] = [
				'name'    => $row['name'],
				'bytes'   => $row['bytes'],
				'preview' => OptionOwners::preview( null === $sql ? '' : (string) $this->db->get_var( $sql ) ),
			];
		}
		return $out;
	}

	/**
	 * Payloads de spam: los nombres conocidos y cualquier opción con la misma forma (pages + url_format).
	 *
	 * @param list<string> $values Valores de autoload activos.
	 * @return list<SpamRow>
	 */
	private function spamScan( array $values ): array {
		$names = OptionOwners::SPAM_NAMES;
		$marks = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$sql   = $this->db->prepare( "SELECT option_name, autoload, LENGTH(option_value) AS bytes, LEFT(option_value, 262144) AS v FROM %i WHERE option_name IN ({$marks}) OR ( option_value LIKE %s AND option_value LIKE %s ) LIMIT 20", $this->db->options, ...array_merge( $names, [ '%' . $this->db->esc_like( 'url_format' ) . '%', '%' . $this->db->esc_like( '"pages"' ) . '%' ] ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- marcadores generados.
		$rows  = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
		$out   = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$spam = OptionOwners::spamPayload( (string) $row['option_name'], (string) $row['v'] );
			if ( null !== $spam ) {
				$out[] = [
					'option'   => (string) $row['option_name'],
					'bytes'    => (int) $row['bytes'],
					'autoload' => in_array( (string) $row['autoload'], $values, true ),
				] + $spam;
			}
		}
		return $out;
	}

	/**
	 * Comprueba si las páginas de spam responden en este sitio (las 3 primeras de cada payload).
	 *
	 * @param list<SpamRow> $spam Payloads.
	 * @return list<array<string, mixed>>
	 */
	private function spamWithUrls( array $spam ): array {
		$out = [];
		foreach ( $spam as $item ) {
			$urls = [];
			foreach ( OptionOwners::spamUrls( $item['slugs'], $item['url_format'], home_url( '/' ) ) as $url ) {
				$response = wp_remote_get(
					$url,
					[
						'timeout'     => 5,
						'redirection' => 0,
						'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro del core para loopback.
					]
				);
				$urls[]   = [
					'url'  => $url,
					'code' => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
				];
			}
			$out[] = $item + [ 'urls' => $urls ];
		}
		return $out;
	}

	/**
	 * Antimalware activos.
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @return list<string>
	 */
	public static function scanners( array $plugins ): array {
		$out = [];
		foreach ( self::SCANNERS as $folder => $name ) {
			if ( true === ( $plugins[ $folder ]['active'] ?? false ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Alertas de la última auditoría (función pura): resto de una infección y autoload pesado.
	 *
	 * @param array<string, mixed>|null $audit Auditoría guardada.
	 * @return list<array{level: string, code: string, message: string}>
	 */
	public static function alerts( ?array $audit, int $now ): array {
		if ( null === $audit || (int) ( $audit['generated_at'] ?? 0 ) < $now - 30 * DAY_IN_SECONDS ) {
			return [];
		}
		$alerts   = [];
		$security = is_array( $audit['security'] ?? null ) ? $audit['security'] : [];
		$scanners = array_values( array_filter( is_array( $security['scanners'] ?? null ) ? $security['scanners'] : [], 'is_string' ) );
		foreach ( is_array( $security['spam'] ?? null ) ? $security['spam'] : [] as $spam ) {
			if ( ! is_array( $spam ) ) {
				continue;
			}
			$codes  = array_map( static fn( $u ): int => is_array( $u ) ? (int) ( $u['code'] ?? 0 ) : 0, is_array( $spam['urls'] ?? null ) ? $spam['urls'] : [] );
			$served = in_array( 200, $codes, true );
			$words  = array_slice( array_values( array_filter( is_array( $spam['words'] ?? null ) ? $spam['words'] : [], 'is_string' ) ), 0, 4 );
			$scan   = [] !== $scanners
				/* translators: %s: antimalware instalados. */
				? sprintf( __( 'Haz un análisis completo con %s', 'imagina-turbo' ), implode( ' o ', $scanners ) )
				: __( 'Haz un análisis completo con un antimalware (Wordfence, Sucuri o MalCare)', 'imagina-turbo' );
			$alerts[] = [
				'level'   => $served ? 'error' : 'warning',
				'code'    => 'spam_payload',
				'message' => sprintf(
					/* translators: 1: opción, 2: páginas, 3: palabras, 4: redirecciones, 5: estado de las URLs, 6: análisis. */
					__( 'Resto de una infección en la base de datos: la opción %1$s guarda %2$d páginas de spam%3$s y %4$d redirecciones. %5$s %6$s y, cuando termine, bórrala en Base de datos → Opciones huérfanas (queda un respaldo).', 'imagina-turbo' ),
					(string) ( $spam['option'] ?? '' ),
					count( is_array( $spam['slugs'] ?? null ) ? $spam['slugs'] : [] ),
					[] !== $words ? ' (' . implode( ', ', $words ) . ')' : '',
					(int) ( $spam['redirects'] ?? 0 ),
					[] === $codes
						? __( 'No se pudo comprobar si esas páginas se publican.', 'imagina-turbo' )
						: ( $served
							? __( 'Al menos una de sus direcciones responde 200: puede que se esté publicando. Ábrela en una ventana privada.', 'imagina-turbo' )
							: __( 'Sus direcciones dan 404: no se está publicando, pero se carga en cada request.', 'imagina-turbo' ) ),
					$scan
				),
			];
		}
		$autoload = is_array( $audit['autoload'] ?? null ) ? $audit['autoload'] : [];
		$bytes    = (int) ( $autoload['bytes'] ?? 0 );
		if ( $bytes > self::AUTOLOAD_WARN ) {
			$orphans  = is_array( $audit['orphan_options'] ?? null ) ? $audit['orphan_options'] : [];
			$recover  = (int) ( $orphans['autoload_bytes'] ?? 0 );
			$alerts[] = [
				'level'   => 'warning',
				'code'    => 'autoload',
				'message' => sprintf(
					/* translators: 1: tamaño, 2: opciones, 3: lo recuperable. */
					__( 'El autoload pesa %1$s (%2$s opciones) y WordPress lo lee entero en cada request: por encima de ~800 KB se nota en el tiempo de respuesta. %3$s', 'imagina-turbo' ),
					size_format( $bytes, 1 ),
					number_format_i18n( (int) ( $autoload['count'] ?? 0 ) ),
					$recover > 0
						? sprintf(
							/* translators: 1: tamaño, 2: opciones. */
							__( 'Quitando del autoload solo lo de plugins y temas que ya no están instalados se recuperarían %1$s (%2$s opciones): Base de datos → Opciones huérfanas.', 'imagina-turbo' ),
							size_format( $recover, 1 ),
							number_format_i18n( (int) ( $orphans['autoload_count'] ?? 0 ) )
						)
						: __( 'Revisa las opciones más pesadas en Base de datos → Autoload.', 'imagina-turbo' )
				),
			];
		}
		return $alerts;
	}

	/**
	 * Prefijos de opción de una carpeta de plugin (mi-plugin → mi-plugin, mi_plugin).
	 *
	 * @return list<string>
	 */
	public static function prefixes( string $folder ): array {
		$folder = strtolower( $folder );
		$folder = (string) preg_replace( '/-(lite|free|pro|premium)$/', '', $folder );
		if ( strlen( $folder ) < 4 ) {
			return [];
		}
		return array_values( array_unique( [ $folder, str_replace( '-', '_', $folder ) ] ) );
	}

	/**
	 * A quién pertenece una opción: núcleo, plugin activo, plugin inactivo o desconocido. Si coincide
	 * con un plugin activo y uno inactivo a la vez, se trata como activo (nunca se toca).
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @return Owner
	 */
	public static function owner( string $option, array $plugins ): array {
		$name = strtolower( $option );
		// {prefijo}user_roles: los roles del sitio.
		if ( str_ends_with( $name, '_user_roles' ) ) {
			return [
				'kind'   => 'core',
				'plugin' => '',
			];
		}
		foreach ( self::CORE as $core ) {
			if ( $name === $core || ( str_ends_with( $core, '_' ) && str_starts_with( $name, $core ) ) ) {
				return [
					'kind'   => 'core',
					'plugin' => '',
				];
			}
		}
		$inactive = '';
		foreach ( $plugins as $folder => $plugin ) {
			foreach ( self::prefixes( (string) $folder ) as $prefix ) {
				if ( $name === $prefix || str_starts_with( $name, $prefix . '_' ) || str_starts_with( $name, $prefix . '-' ) ) {
					if ( $plugin['active'] ) {
						return [
							'kind'   => 'active',
							'plugin' => (string) $folder,
						];
					}
					$inactive = (string) $folder;
				}
			}
		}
		return '' !== $inactive ? [
			'kind'   => 'inactive',
			'plugin' => $inactive,
		] : [
			'kind'   => 'unknown',
			'plugin' => '',
		];
	}

	/**
	 * A quién pertenece una tabla (nombre sin el prefijo de la instalación). "removed": un plugin conocido
	 * que ya no está instalado (sus tablas quedaron al desinstalarlo).
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @return Owner
	 */
	public static function tableOwner( string $table, array $plugins ): array {
		$name = strtolower( $table );
		if ( in_array( $name, self::CORE_TABLES, true ) ) {
			return [
				'kind'   => 'core',
				'plugin' => '',
			];
		}
		foreach ( self::KNOWN_TABLES as $prefix => $folder ) {
			if ( str_starts_with( $name, $prefix ) ) {
				if ( ! isset( $plugins[ $folder ] ) ) {
					return [
						'kind'   => 'removed',
						'plugin' => $folder,
					];
				}
				return [
					'kind'   => $plugins[ $folder ]['active'] ? 'active' : 'inactive',
					'plugin' => $folder,
				];
			}
		}
		$owner = self::owner( $name, $plugins );
		return 'core' === $owner['kind'] ? [
			'kind'   => 'unknown',
			'plugin' => '',
		] : $owner;
	}

	/**
	 * Tamaño del autoload y las 20 opciones más pesadas.
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @param list<string>                                     $themes  Temas instalados.
	 * @return array{count: int, bytes: int, top: list<array{name: string, bytes: int, owner: string, plugin: string}>}
	 */
	private function autoload( array $plugins, array $themes ): array {
		$values = self::autoloadValues();
		$in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$sql    = $this->db->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM %i WHERE autoload IN ({$in})", $this->db->options, ...$values ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- marcadores generados.
		$total  = null === $sql ? null : $this->db->get_row( $sql, ARRAY_A );
		$sql    = $this->db->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM %i WHERE autoload IN ({$in}) ORDER BY bytes DESC LIMIT 20", $this->db->options, ...$values ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- marcadores generados.
		$rows   = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
		$top    = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$owner = self::fullOwner( (string) $row['option_name'], $plugins, $themes, $this->known() );
			$top[] = [
				'name'   => (string) $row['option_name'],
				'bytes'  => (int) $row['bytes'],
				'owner'  => $owner['kind'],
				'plugin' => $owner['plugin'],
			];
		}
		return [
			'count' => is_array( $total ) ? (int) $total['n'] : 0,
			'bytes' => is_array( $total ) ? (int) $total['bytes'] : 0,
			'top'   => $top,
		];
	}

	/**
	 * Opciones de plugins instalados pero inactivos (las de autoload primero).
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @return array{count: int, bytes: int, autoloaded: int, items: list<array{name: string, bytes: int, autoload: bool, plugin: string}>}
	 */
	private function inactiveOptions( array $plugins ): array {
		$values = self::autoloadValues();
		$items  = [];
		$count  = 0;
		$bytes  = 0;
		$auto   = 0;
		foreach ( $plugins as $folder => $plugin ) {
			if ( $plugin['active'] ) {
				continue;
			}
			foreach ( self::prefixes( (string) $folder ) as $prefix ) {
				$sql  = $this->db->prepare( 'SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM %i WHERE option_name LIKE %s LIMIT 500', $this->db->options, $this->db->esc_like( $prefix ) . '%' );
				$rows = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
				foreach ( is_array( $rows ) ? $rows : [] as $row ) {
					$name = (string) $row['option_name'];
					if ( isset( $items[ $name ] ) || 'inactive' !== self::owner( $name, $plugins )['kind'] ) {
						continue;
					}
					$autoload       = in_array( (string) $row['autoload'], $values, true );
					$items[ $name ] = [
						'name'     => $name,
						'bytes'    => (int) $row['bytes'],
						'autoload' => $autoload,
						'plugin'   => (string) $folder,
					];
					++$count;
					$bytes += (int) $row['bytes'];
					$auto  += $autoload ? 1 : 0;
				}
			}
		}
		$items = array_values( $items );
		usort( $items, static fn( array $a, array $b ): int => [ $b['autoload'], $b['bytes'] ] <=> [ $a['autoload'], $a['bytes'] ] );
		return [
			'count'      => $count,
			'bytes'      => $bytes,
			'autoloaded' => $auto,
			'items'      => array_slice( $items, 0, 100 ),
		];
	}

	public function expiredTransients(): int {
		$sql = $this->db->prepare(
			'SELECT COUNT(*) FROM %i WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_value < %d',
			$this->db->options,
			$this->db->esc_like( '_transient_timeout_' ) . '%',
			$this->db->esc_like( '_site_transient_timeout_' ) . '%',
			time()
		);
		return null === $sql ? 0 : (int) $this->db->get_var( $sql );
	}

	/**
	 * Tablas de Action Scheduler (si existen).
	 */
	public function asTable( string $name ): ?string {
		$table = $this->db->prefix . 'actionscheduler_' . $name;
		$sql   = $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) );
		return null !== $sql && $table === $this->db->get_var( $sql ) ? $table : null;
	}

	/**
	 * @return array{available: bool, old: int, complete: int, failed: int, canceled: int, pending: int, total: int, logs: int}
	 */
	private function actionScheduler(): array {
		$actions = $this->asTable( 'actions' );
		$empty   = [
			'available' => false,
			'old'       => 0,
			'complete'  => 0,
			'failed'    => 0,
			'canceled'  => 0,
			'pending'   => 0,
			'total'     => 0,
			'logs'      => 0,
		];
		if ( null === $actions ) {
			return $empty;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::AS_DAYS * DAY_IN_SECONDS );
		$sql    = $this->db->prepare( 'SELECT status, COUNT(*) AS n, SUM(GREATEST(scheduled_date_gmt, last_attempt_gmt) < %s) AS old FROM %i GROUP BY status', $cutoff, $actions );
		$rows   = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
		$out    = array_merge( $empty, [ 'available' => true ] );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$status        = (string) $row['status'];
			$out['total'] += (int) $row['n'];
			if ( in_array( $status, [ 'complete', 'failed', 'canceled' ], true ) ) {
				$out[ $status ] = (int) $row['old'];
				$out['old']    += (int) $row['old'];
			} elseif ( 'pending' === $status ) {
				$out['pending'] = (int) $row['n'];
			}
		}
		$logs = $this->asTable( 'logs' );
		if ( null !== $logs ) {
			$sql         = $this->db->prepare( 'SELECT COUNT(*) FROM %i', $logs );
			$out['logs'] = null === $sql ? 0 : (int) $this->db->get_var( $sql );
		}
		return $out;
	}

	/**
	 * @return array{total: int, excess: int, posts: int, keep: int, wp_limit: int}
	 */
	private function revisions( int $keep ): array {
		$sql   = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $this->db->posts, 'revision' );
		$total = null === $sql ? 0 : (int) $this->db->get_var( $sql );
		$sql   = $this->db->prepare( 'SELECT COUNT(*) AS posts, COALESCE(SUM(n - %d), 0) AS excess FROM ( SELECT COUNT(*) AS n FROM %i WHERE post_type = %s GROUP BY post_parent HAVING n > %d ) t', $keep, $this->db->posts, 'revision', $keep );
		$row   = null === $sql ? null : $this->db->get_row( $sql, ARRAY_A );
		return [
			'total'    => $total,
			'excess'   => is_array( $row ) ? (int) $row['excess'] : 0,
			'posts'    => is_array( $row ) ? (int) $row['posts'] : 0,
			'keep'     => $keep,
			// Lo que dice wp-config.php (WP_POST_REVISIONS): -1 = sin límite.
			'wp_limit' => self::wpLimit(),
		];
	}

	/**
	 * WP_POST_REVISIONS: true o ausente = sin límite (-1), false = 0.
	 */
	public static function wpLimit(): int {
		if ( ! defined( 'WP_POST_REVISIONS' ) ) {
			return -1;
		}
		$value = constant( 'WP_POST_REVISIONS' );
		return true === $value ? -1 : max( -1, (int) $value );
	}

	private function orphanPostmeta(): int {
		$sql = $this->db->prepare( 'SELECT COUNT(*) FROM %i m LEFT JOIN %i p ON p.ID = m.post_id WHERE p.ID IS NULL', $this->db->postmeta, $this->db->posts );
		return null === $sql ? 0 : (int) $this->db->get_var( $sql );
	}

	/**
	 * Estado de HPOS de WooCommerce.
	 *
	 * @return array{woo: bool, enabled: bool, sync: bool, posts_orders: int, recommendation: string, incompatible?: list<string>}
	 */
	private function hpos(): array {
		$woo = class_exists( 'WooCommerce' );
		if ( ! $woo ) {
			return [
				'woo'            => false,
				'enabled'        => false,
				'sync'           => false,
				'posts_orders'   => 0,
				'recommendation' => '',
			];
		}
		$enabled = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
		$sync    = 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		$sql     = $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $this->db->posts, 'shop_order' );
		$orders  = null === $sql ? 0 : (int) $this->db->get_var( $sql );
		$advice  = '';
		if ( ! $enabled ) {
			$advice = __( 'Los pedidos se guardan en wp_posts. Activa HPOS (WooCommerce → Ajustes → Avanzado → Funciones) tras comprobar la compatibilidad de tus extensiones.', 'imagina-turbo' );
		} elseif ( $sync ) {
			$advice = __( 'HPOS activo con sincronización: cada pedido se escribe dos veces. Desactiva la sincronización cuando confirmes que ningún plugin lee los pedidos de wp_posts.', 'imagina-turbo' );
		}
		return [
			'woo'            => true,
			'enabled'        => $enabled,
			'sync'           => $sync,
			'posts_orders'   => $orders,
			'recommendation' => $advice,
			'incompatible'   => self::hposIncompatible(),
		];
	}

	/**
	 * Plugins activos que declaran no ser compatibles con HPOS (FeaturesUtil, API pública de WooCommerce
	 * desde la 7.x). Con alguno activo, WooCommerce no deja activar HPOS.
	 *
	 * @return list<string>
	 */
	public static function hposIncompatible(): array {
		$callback = [ 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil', 'get_compatible_plugins_for_feature' ];
		if ( ! is_callable( $callback ) ) {
			return [];
		}
		try {
			$info = call_user_func( $callback, 'custom_order_tables' );
		} catch ( \Throwable ) {
			return [];
		}
		$files = is_array( $info ) && is_array( $info['incompatible'] ?? null ) ? $info['incompatible'] : [];
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active    = (array) get_option( 'active_plugins', [] );
		$installed = get_plugins();
		$names     = [];
		foreach ( $files as $file ) {
			if ( is_string( $file ) && in_array( $file, $active, true ) ) {
				$names[] = (string) ( $installed[ $file ]['Name'] ?? $file );
			}
		}
		return $names;
	}

	/**
	 * Índices de wp_postmeta (solo recomendación, nunca se cambian).
	 *
	 * @return array{rows: int, indexes: list<string>, recommendation: string}
	 */
	private function postmetaIndex(): array {
		$sql     = $this->db->prepare( 'SHOW INDEX FROM %i', $this->db->postmeta );
		$rows    = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
		$indexes = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$indexes[ (string) $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}
		$names = [];
		$combo = false;
		foreach ( $indexes as $name => $columns ) {
			ksort( $columns );
			$columns = array_values( $columns );
			$names[] = $name . ' (' . implode( ', ', $columns ) . ')';
			if ( 'post_id' === ( $columns[0] ?? '' ) && 'meta_key' === ( $columns[1] ?? '' ) ) {
				$combo = true;
			}
		}
		$sql    = $this->db->prepare( 'SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->db->postmeta );
		$count  = null === $sql ? 0 : (int) $this->db->get_var( $sql );
		$advice = '';
		if ( ! $combo && $count > 200000 ) {
			$advice = sprintf(
				/* translators: %s: tabla */
				__( 'Con tantas filas, un índice compuesto acelera las lecturas de metadatos: ALTER TABLE %s ADD INDEX post_id_meta_key (post_id, meta_key(191)). Hazlo con un respaldo y fuera de horas de tráfico.', 'imagina-turbo' ),
				$this->db->postmeta
			);
		}
		return [
			'rows'           => $count,
			'indexes'        => $names,
			'recommendation' => $advice,
		];
	}

	/**
	 * Las 25 tablas más grandes de esta instalación, con su dueño. Las de plugins inactivos o
	 * desinstalados no frenan el sitio (nadie las consulta), pero ocupan espacio y alargan las copias.
	 *
	 * @param array<string, array{name: string, active: bool}> $plugins Plugins instalados.
	 * @return list<array{name: string, rows: int, bytes: int, owner: string, plugin: string}>
	 */
	private function tables( array $plugins ): array {
		$sql  = $this->db->prepare( 'SELECT TABLE_NAME AS name, TABLE_ROWS AS n, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY bytes DESC LIMIT 25', $this->db->esc_like( $this->db->prefix ) . '%' );
		$rows = null === $sql ? [] : $this->db->get_results( $sql, ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$owner = self::tableOwner( substr( (string) $row['name'], strlen( $this->db->prefix ) ), $plugins );
			$out[] = [
				'name'   => (string) $row['name'],
				'rows'   => (int) $row['n'],
				'bytes'  => (int) $row['bytes'],
				'owner'  => $owner['kind'],
				'plugin' => $owner['plugin'],
			];
		}
		return $out;
	}
}
