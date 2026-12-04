<?php
/**
 * 0.27.0: opciones de plugins y temas desinstalados (tabla de prefijos de la matriz), opciones grandes
 * sin dueño, restos de infecciones (client_data_run) y alerta de autoload.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Compat\Matrix;
use ImaginaTurbo\Modules\Database\DatabaseActions;
use ImaginaTurbo\Modules\Database\DatabaseAudit;
use ImaginaTurbo\Modules\Database\OptionOwners;

final class OrphanOptionsTest extends TestCase {

	private static ?OptionOwners $known = null;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_title' )->alias( static fn( string $s ): string => trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' ) );
		Functions\when( 'remove_accents' )->alias( static fn( string $s ): string => strtr( $s, 'áéíóúñÁÉÍÓÚÑ', 'aeiounAEIOUN' ) );
		Functions\when( 'size_format' )->alias( static fn( $bytes ): string => round( (int) $bytes / 1024 ) . ' KB' );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ): string => (string) $n );
	}

	private static function known(): OptionOwners {
		return self::$known ??= OptionOwners::fromMatrixFile( self::pluginDir() . '/data/compat-matrix-v1.json' );
	}

	public function test_matrix_ships_the_option_owners_table(): void {
		$matrix = Matrix::fromFile( self::pluginDir() . '/data/compat-matrix-v1.json' );
		$this->assertSame( '1.2.0', $matrix->version() );
		$section = $matrix->optionOwners();
		$this->assertContains( 'edd_', $section['ambiguous'] );
		$this->assertContains( 'perfmatters', $section['ambiguous'], 'Imagina Turbo importa sus ajustes: nunca se atribuyen' );
		$ids = array_column( self::known()->entries(), 'id' );
		foreach ( [ 'theme:jupiter', 'plugin:gotmls', 'plugin:wp-asset-clean-up', 'plugin:plugin-detective', 'plugin:booster-for-woocommerce', 'plugin:option-tree', 'plugin:accelerated-mobile-pages', 'plugin:duplicator', 'plugin:wordpress-seo', 'plugin:omgf', 'plugin:wp-reset', 'plugin:learndash', 'plugin:revslider', 'plugin:layerslider', 'plugin:swift-performance', 'plugin:super-socializer', 'plugin:jetpack', 'plugin:woocommerce', 'plugin:cqpim' ] as $id ) {
			$this->assertContains( $id, $ids, "la evidencia de imaginalaweb.com incluye {$id}" );
		}
		foreach ( self::known()->entries() as $entry ) {
			foreach ( $entry['prefixes'] as $prefix ) {
				$this->assertGreaterThanOrEqual( 3, strlen( $prefix ), "{$entry['id']}: prefijo demasiado corto" );
			}
		}
	}

	public function test_classify_orphans_installed_families_and_ambiguous(): void {
		$known = self::known();
		// Nada instalado de los restos de la evidencia.
		$plugins = [ 'imagina-turbo', 'wp-cloudflare-page-cache', 'elementor' ];
		$themes  = [ 'hello-elementor' ];
		$kind    = static fn( string $o, array $p = [], array $t = [] ): string => $known->classify( $o, [] === $p ? $plugins : $p, [] === $t ? $themes : $t )['kind'];

		foreach ( [ 'jupiter_options_revision_12', 'mk_global_settings', 'gotmls_scan_log', 'wpassetcleanup_settings', 'pdt_scan', 'wcj_currency', 'wpseo_titles', 'yst_ga', 'omgf_settings', 'wp_reset_options', 'learndash_settings', 'revslider-global-settings', 'layerslider_db_version', 'swift_performance_options', 'the_champ_login', 'jetpack_options', 'woocommerce_version', 'wc_admin_notes', 'cqpim_settings', 'redux_builder_amp', 'duplicator_pro_settings' ] as $option ) {
			$this->assertSame( 'orphan', $kind( $option ), $option );
		}
		$this->assertSame( 'theme:jupiter', $known->classify( 'mk_global_settings', $plugins, $themes )['id'] );
		$this->assertSame( 'plugin:gotmls', $known->classify( 'GOTMLS_scan_log', $plugins, $themes )['id'] );
		$this->assertTrue( $known->classify( 'gotmls_scan_log', $plugins, $themes )['delete'] );
		$this->assertFalse( $known->classify( 'option_tree_settings', $plugins, $themes )['delete'], 'option_tree: solo autoload (la traen temas)' );
		$this->assertFalse( $known->classify( 'jetpack_options', $plugins, $themes )['delete'], 'jetpack: solo autoload' );

		// Instalado (activo o no) o de su familia: nunca huérfano.
		$this->assertSame( 'installed', $kind( 'woocommerce_version', [ 'woocommerce' ] ) );
		$this->assertSame( 'installed', $kind( 'wc_admin_notes', [ 'woocommerce-payments' ] ), 'la familia (woocommerce-…) cuenta como instalado' );
		$this->assertSame( 'installed', $kind( 'jupiter_options', [ 'imagina-turbo' ], [ 'jupiter-child' ] ), 'el tema hijo cuenta' );
		$this->assertSame( 'installed', $kind( 'wpseo_titles', [ 'wordpress-seo-premium' ] ) );

		// Prefijo compartido o que coincide con la carpeta de algo instalado.
		$this->assertSame( 'ambiguous', $kind( 'edd_sl_abc_license' ) );
		$this->assertSame( 'ambiguous', $kind( 'perfmatters_options' ) );
		$this->assertSame( 'ambiguous', $kind( 'fs_accounts' ) );
		$this->assertSame( 'ambiguous', $kind( 'client_settings' ), 'client_ lo usan otros: solo el payload conocido' );
		$this->assertSame( 'installed', $kind( 'mk_global_settings', [ 'mk-shortcodes' ] ), 'mk-… es de la familia de Jupiter' );
		$this->assertSame( 'ambiguous', $kind( 'pdt_scan', [ 'pdt-tools' ] ), 'pdt_ con otro plugin pdt-… instalado' );
		$this->assertSame( 'orphan', $kind( 'redux_builder_amp' ), 'el nombre exacto gana al prefijo ambiguo redux' );
		$this->assertSame( 'none', $kind( 'blogdescription' ) );
		$this->assertSame( 'none', $kind( 'e3d5414072f6eff914832a310ccbd95d' ) );

		$this->assertTrue( OptionOwners::collides( 'pdt_', [ 'pdt-tools' ], [] ) );
		$this->assertTrue( OptionOwners::collides( 'x_', [], [] ), 'un prefijo de una letra nunca se atribuye' );
		$this->assertFalse( OptionOwners::collides( 'gotmls_', [ 'wordfence' ], [ 'astra' ] ) );
	}

	public function test_full_owner_never_marks_core_installed_or_ambiguous_as_orphan(): void {
		$known   = self::known();
		$plugins = [
			'wordfence'     => [
				'name'   => 'Wordfence',
				'active' => true,
			],
			'revslider'     => [
				'name'   => 'Slider Revolution',
				'active' => false,
			],
			'imagina-turbo' => [
				'name'   => 'Imagina Turbo',
				'active' => true,
			],
		];
		$themes  = [ 'astra' ];
		$owner   = static fn( string $o ): array => DatabaseAudit::fullOwner( $o, $plugins, $themes, $known );

		$this->assertSame( 'core', $owner( 'cron' )['kind'] );
		$this->assertSame( 'core', $owner( 'widget_text' )['kind'] );
		$this->assertSame( 'active', $owner( 'wordfence_version' )['kind'] );
		$this->assertSame( 'inactive', $owner( 'revslider-global-settings' )['kind'], 'instalado e inactivo: lo atribuye la carpeta' );
		$this->assertSame( 'theme', $owner( 'astra-settings' )['kind'] );
		$this->assertSame( 'ambiguous', $owner( 'edd_license_key' )['kind'] );
		$this->assertSame( 'ambiguous', $owner( 'itb_settings' )['kind'], 'las propias: prefijo reservado, nunca se tocan' );
		$this->assertSame( 'unknown', $owner( 'e3d5414072f6eff914832a310ccbd95d' )['kind'] );

		$orphan = $owner( 'GOTMLS_scan_log' );
		$this->assertSame( 'orphan', $orphan['kind'] );
		$this->assertSame( 'plugin:gotmls', $orphan['group'] );
		$this->assertTrue( $orphan['delete'] );

		$this->assertTrue( DatabaseActions::autoloadAllowed( 'orphan', 10 ) );
		$this->assertTrue( DatabaseActions::autoloadAllowed( 'inactive', 10 ) );
		$this->assertTrue( DatabaseActions::autoloadAllowed( 'unknown', OptionOwners::BIG_UNKNOWN ) );
		$this->assertFalse( DatabaseActions::autoloadAllowed( 'unknown', OptionOwners::BIG_UNKNOWN - 1 ), 'sin dueño y pequeña: no' );
		foreach ( [ 'core', 'active', 'theme', 'installed', 'ambiguous' ] as $kind ) {
			$this->assertFalse( DatabaseActions::autoloadAllowed( $kind, 10 * OptionOwners::BIG_UNKNOWN ), $kind );
		}
	}

	public function test_orphan_groups_sum_and_sort_by_weight(): void {
		$row    = static fn( string $name, int $bytes, bool $auto, string $group, string $label, bool $delete = true ): array => [
			'name'       => $name,
			'autoload'   => $auto,
			'bytes'      => $bytes,
			'group'      => $group,
			'group_name' => $label,
			'delete'     => $delete,
		];
		$result = DatabaseAudit::orphanGroups(
			[
				$row( 'mk_a', 1000, true, 'theme:jupiter', 'Jupiter' ),
				$row( 'mk_b', 500, false, 'theme:jupiter', 'Jupiter' ),
				$row( 'gotmls_a', 5000, true, 'plugin:gotmls', 'Anti-Malware' ),
				$row( 'option_tree', 300, true, 'plugin:option-tree', 'OptionTree', false ),
				$row( 'client_data_run', 200, true, OptionOwners::INFECTION, 'Infección' ),
			]
		);
		$this->assertSame( 5, $result['count'] );
		$this->assertSame( 7000, $result['bytes'] );
		$this->assertSame( 4, $result['autoload_count'] );
		$this->assertSame( 6500, $result['autoload_bytes'] );
		$this->assertSame( [ OptionOwners::INFECTION, 'plugin:gotmls', 'theme:jupiter', 'plugin:option-tree' ], array_column( $result['groups'], 'id' ), 'la infección primero; después por peso' );
		$jupiter = $result['groups'][2];
		$this->assertSame( 'theme', $jupiter['type'] );
		$this->assertSame( 2, $jupiter['count'] );
		$this->assertSame( 1500, $jupiter['bytes'] );
		$this->assertSame( 1, $jupiter['autoload_count'] );
		$this->assertSame( 1000, $jupiter['autoload_bytes'] );
		$this->assertSame( [ 'mk_a', 'mk_b' ], $jupiter['examples'] );
		$this->assertTrue( $jupiter['delete'] );
		$this->assertFalse( $result['groups'][3]['delete'], 'grupo solo autoload' );
		$this->assertSame( 'infection', $result['groups'][0]['type'] );
		$this->assertSame( 0, DatabaseAudit::orphanGroups( [] )['count'] );
	}

	public function test_spam_payload_detection(): void {
		$payload = (string) json_encode(
			[
				'stat'       => [ 'ok' => 3 ],
				'pages'      => [
					[
						'slug'    => 'mejores-casinos-online-colombia',
						'article' => '<p>Las mejores apuestas deportivas y bonos de casino…</p>',
					],
					[
						'slug'    => 'comprar-viagra-sin-receta',
						'article' => 'Farmacia online',
					],
				],
				'redirects'  => [ 'a' => 'https://spam.example/1', 'b' => 'https://spam.example/2' ],
				'url_format' => '/{slug}.html',
			]
		);
		$spam = OptionOwners::spamPayload( 'client_data_run', $payload );
		$this->assertNotNull( $spam );
		$this->assertSame( [ 'mejores-casinos-online-colombia', 'comprar-viagra-sin-receta' ], $spam['slugs'] );
		$this->assertContains( 'casino', $spam['words'] );
		$this->assertContains( 'apuesta', $spam['words'] );
		$this->assertContains( 'viagra', $spam['words'] );
		$this->assertContains( 'farmacia', $spam['words'] );
		$this->assertSame( 2, $spam['redirects'] );
		$this->assertSame( '/{slug}.html', $spam['url_format'] );

		$this->assertNotNull( OptionOwners::spamPayload( 'otro_nombre', $payload ), 'misma forma y palabras de spam con otro nombre' );
		$this->assertNotNull( OptionOwners::spamPayload( 'client_data_run', serialize( json_decode( $payload, true ) ) ), 'también serializado' );

		$clean = (string) json_encode(
			[
				'pages'      => [ [ 'slug' => 'quienes-somos', 'article' => 'Diseño web en Manizales' ] ],
				'url_format' => '/{slug}/',
			]
		);
		$this->assertNull( OptionOwners::spamPayload( 'mi_constructor_paginas', $clean ), 'forma parecida sin palabras de spam: no' );
		$this->assertNull( OptionOwners::spamPayload( 'client_data_run', '{"foo":1}' ), 'sin pages: no' );
		$this->assertNull( OptionOwners::spamPayload( 'client_data_run', 'texto' ) );
		$this->assertSame( [], OptionOwners::spamWords( 'caterpillars y escaparate' ), 'solo palabras que empiezan así' );
		$this->assertSame( [ 'slot', 'pastillas' ], OptionOwners::spamWords( 'Slots gratis y pastillas' ) );

		$this->assertSame(
			[ 'https://imaginalaweb.com/mejores-casinos-online-colombia.html', 'https://imaginalaweb.com/comprar-viagra-sin-receta.html' ],
			OptionOwners::spamUrls( $spam['slugs'], $spam['url_format'], 'https://imaginalaweb.com/' )
		);
		$this->assertSame( [ 'https://imaginalaweb.com/a/', 'https://imaginalaweb.com/b/', 'https://imaginalaweb.com/c/' ], OptionOwners::spamUrls( [ 'a', 'b', 'c', 'd' ], '', 'https://imaginalaweb.com' ), 'sin formato: /slug/, como mucho 3' );
		$this->assertSame( [ 'https://otro.example/?p=a' ], OptionOwners::spamUrls( [ 'a' ], 'https://otro.example/?p=%s', 'https://imaginalaweb.com' ) );
	}

	public function test_preview_masks_tokens_but_keeps_names(): void {
		$value   = "a:2:{s:7:\"api_key\";s:40:\"Zx9Q7mN2pL4kR8vT1wY6bH3jF5dS0aGcE2uI7oPq\";s:5:\"owner\";s:35:\"wpassetcleanup_global_data_settings\";}\x00\x01";
		$preview = OptionOwners::preview( $value );
		$this->assertStringNotContainsString( 'Zx9Q7mN2pL4kR8vT1wY6bH3jF5dS0aGcE2uI7oPq', $preview );
		$this->assertStringContainsString( '[…]', $preview );
		$this->assertStringContainsString( 'wpassetcleanup_global_data_settings', $preview, 'los nombres con guiones bajos dicen de quién es' );
		$this->assertStringNotContainsString( "\x00", $preview );
		$this->assertSame( 10, mb_strlen( OptionOwners::preview( str_repeat( 'á', 100 ), 10 ) ) );
	}

	public function test_alerts_for_spam_and_heavy_autoload(): void {
		$now   = 1_800_000_000;
		$audit = [
			'generated_at'   => $now - 3600,
			'autoload'       => [
				'count' => 4070,
				'bytes' => 1_700_000,
			],
			'orphan_options' => [
				'autoload_count' => 2885,
				'autoload_bytes' => 935_000,
			],
			'security'       => [
				'scanners' => [ 'Wordfence' ],
				'spam'     => [
					[
						'option'    => 'client_data_run',
						'slugs'     => [ 'a', 'b' ],
						'words'     => [ 'casino' ],
						'redirects' => 4,
						'urls'      => [
							[
								'url'  => 'https://x/a/',
								'code' => 404,
							],
						],
					],
				],
			],
		];
		$alerts = DatabaseAudit::alerts( $audit, $now );
		$codes  = array_column( $alerts, 'level', 'code' );
		$this->assertSame( 'warning', $codes['spam_payload'], '404: resto, no publicado' );
		$this->assertSame( 'warning', $codes['autoload'] );
		$spam = $alerts[0]['message'];
		$this->assertStringContainsString( 'client_data_run', $spam );
		$this->assertStringContainsString( 'Wordfence', $spam );
		$this->assertStringContainsString( '404', $spam );
		$auto = $alerts[1]['message'];
		$this->assertStringContainsString( '1660 KB', $auto );
		$this->assertStringContainsString( '913 KB', $auto, 'lo que se recuperaría quitando solo lo huérfano' );
		$this->assertStringContainsString( '2885', $auto );

		$audit['security']['spam'][0]['urls'][0]['code'] = 200;
		$this->assertSame( 'error', array_column( DatabaseAudit::alerts( $audit, $now ), 'level', 'code' )['spam_payload'], 'una URL publicada sube a error' );

		$audit['autoload']['bytes'] = 419_000;
		$this->assertArrayNotHasKey( 'autoload', array_column( DatabaseAudit::alerts( $audit, $now ), 'level', 'code' ), 'por debajo de ~800 KB no avisa' );

		$this->assertSame( [], DatabaseAudit::alerts( $audit, $now + 31 * DAY_IN_SECONDS ), 'una auditoría de hace más de 30 días no avisa' );
		$this->assertSame( [], DatabaseAudit::alerts( null, $now ) );
		$this->assertSame( [], DatabaseAudit::alerts( [ 'generated_at' => $now ], $now ), 'auditoría vieja sin las secciones nuevas' );
	}
}
