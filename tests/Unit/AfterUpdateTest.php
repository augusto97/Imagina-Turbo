<?php
/**
 * Mantenimiento después de una actualización sin visitas al admin (0.34.0).
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Tests\Unit;

use Brain\Monkey\Functions;
use ImaginaTurbo\Core\Config\CompiledConfig;
use ImaginaTurbo\Core\Config\ConfigCompiler;
use ImaginaTurbo\Core\Config\Settings;
use ImaginaTurbo\Core\Config\SitePaths;
use ImaginaTurbo\Core\Container;
use ImaginaTurbo\Core\Environment\Detector;
use ImaginaTurbo\Core\Installer;
use ImaginaTurbo\Core\ModuleCatalog;
use ImaginaTurbo\Core\MuLoaderInstaller;
use ImaginaTurbo\Core\Plugin;
use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Core\Safety\SafeMode;
use ImaginaTurbo\Support\Jobs;

final class AfterUpdateTest extends TestCase {

	/** Llamadas a wp_next_scheduled (Jobs::schedule). */
	private int $jobs = 0;

	/** Compilaciones pedidas para el final del request. */
	private int $compiles = 0;

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		Functions\when( 'get_option' )->alias( static fn( string $name, mixed $default = false ): mixed => Installer::DB_VERSION_OPTION === $name ? Installer::DB_VERSION : $default );
		Functions\when( 'get_role' )->justReturn( null );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_next_scheduled' )->alias(
			function (): int {
				++$this->jobs;
				return 1;
			}
		);
		Functions\when( 'add_action' )->alias(
			function ( string $hook ): bool {
				$this->compiles += 'shutdown' === $hook ? 1 : 0;
				return true;
			}
		);
	}

	/**
	 * Plugin con un contenedor mínimo y la config compilada con la versión indicada.
	 */
	private function plugin( ?string $compiledVersion ): Plugin {
		$dataDir = $this->tmp . '/data';
		mkdir( $dataDir, 0755, true );
		if ( null !== $compiledVersion ) {
			file_put_contents(
				$dataDir . '/config.php',
				ConfigCompiler::render(
					[
						'v'              => CompiledConfig::FORMAT_VERSION,
						'hash'           => 'x',
						'plugin_version' => $compiledVersion,
					],
					$compiledVersion
				)
			);
		}
		$muDir  = $this->tmp . '/mu';
		$loader = new MuLoaderInstaller( self::pluginDir(), $muDir );
		mkdir( $muDir, 0755, true );
		file_put_contents( $loader->target(), $loader->render() );

		$container = new Container();
		$container->set( ConfigCompiler::class, static fn(): ConfigCompiler => new ConfigCompiler( new Settings(), new Detector(), new SitePaths(), new ModuleCatalog(), $dataDir, self::pluginDir() . '/data/compat-matrix-v1.json', ITB_VERSION ) );
		$container->set( MuLoaderInstaller::class, static fn(): MuLoaderInstaller => $loader );
		$container->set( SafeMode::class, static fn(): SafeMode => new SafeMode( $dataDir, self::pluginDir() ) );
		$container->set( Jobs::class, static fn(): Jobs => new Jobs() );

		$plugin = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( Plugin::class, 'container' ) )->setValue( $plugin, $container );
		return $plugin;
	}

	public function test_config_from_another_version_is_brought_up_to_date(): void {
		$this->plugin( '0.0.9' )->afterUpdate();
		$this->assertSame( 1, $this->compiles, 'se compila al final del request' );
		$this->assertGreaterThan( 0, $this->jobs, 'tareas programadas al día' );
	}

	public function test_missing_config_is_compiled(): void {
		$this->plugin( null )->afterUpdate();
		$this->assertSame( 1, $this->compiles );
	}

	public function test_up_to_date_config_does_nothing(): void {
		$this->plugin( ITB_VERSION )->afterUpdate();
		$this->assertSame( 0, $this->compiles );
		$this->assertSame( 0, $this->jobs );
	}

	public function test_safe_mode_and_hidden_plugins_wait(): void {
		$plugin           = $this->plugin( '0.0.9' );
		Runtime::$safeMode = true;
		$plugin->afterUpdate();
		Runtime::$safeMode        = false;
		Runtime::$pluginsFiltered = true;
		$plugin->afterUpdate();
		Runtime::$pluginsFiltered = false;
		Runtime::$experiment      = [
			'id'    => 'x',
			'mode'  => 1,
			'nonce' => 'n',
		];
		$plugin->afterUpdate();
		$this->assertSame( 0, $this->compiles );
		$this->assertSame( 0, $this->jobs );
	}
}
