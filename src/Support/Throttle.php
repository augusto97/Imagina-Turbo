<?php
/**
 * Contadores de fallos por clave en varias ventanas (0.30.0), sin escribir en la base de datos: APCu, la
 * caché de objetos persistente o, sin ninguna, un archivo con bloqueo en el directorio de datos con un
 * tope de entradas. Cada ventana empieza con el primer fallo y se cierra sola al vencer.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Support;

use ImaginaTurbo\Core\Runtime;
use ImaginaTurbo\Core\Safety\DataFile;

/**
 * Límite de intentos.
 */
final class Throttle {

	/** Entradas del archivo como mucho: un ataque con miles de IPs no lo hace crecer sin fin. */
	public const MAX_ENTRIES = 1000;

	/** Prueba: tiempo fijo (null = time()). */
	public static ?int $now = null;

	/** Prueba: sin memoria compartida aunque la haya. */
	public static bool $fileOnly = false;

	/**
	 * Fallos de la clave en cada ventana.
	 *
	 * @param list<int> $windows Duración de cada ventana en segundos.
	 * @return array<int, int> Ventana => fallos.
	 */
	public static function count( string $scope, string $key, array $windows ): array {
		$out = [];
		if ( self::shared() ) {
			foreach ( $windows as $window ) {
				$out[ $window ] = self::sharedGet( self::id( $scope, $key, $window ) );
			}
			return $out;
		}
		$entry = self::fileRead( $scope )[ self::hash( $key ) ] ?? [];
		foreach ( $windows as $window ) {
			$out[ $window ] = self::live( $entry, $window );
		}
		return $out;
	}

	/**
	 * Suma un fallo en cada ventana y devuelve los totales.
	 *
	 * @param list<int> $windows Duración de cada ventana en segundos.
	 * @return array<int, int> Ventana => fallos.
	 */
	public static function add( string $scope, string $key, array $windows ): array {
		$out = [];
		if ( self::shared() ) {
			foreach ( $windows as $window ) {
				$out[ $window ] = self::sharedInc( self::id( $scope, $key, $window ), $window );
			}
			return $out;
		}
		return self::fileAdd( $scope, self::hash( $key ), $windows );
	}

	private static function now(): int {
		return self::$now ?? time();
	}

	private static function id( string $scope, string $key, int $window ): string {
		return 'itb_th_' . $scope . '_' . $window . '_' . self::hash( $key );
	}

	/** Con prefijo: una clave solo de dígitos se volvería un entero al decodificar el JSON. */
	private static function hash( string $key ): string {
		return 'k' . substr( md5( $key ), 0, 16 );
	}

	private static function shared(): bool {
		if ( self::$fileOnly ) {
			return false;
		}
		return ( function_exists( 'apcu_enabled' ) && apcu_enabled() ) || ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() );
	}

	private static function sharedGet( string $id ): int {
		if ( function_exists( 'apcu_enabled' ) && apcu_enabled() ) {
			$value = apcu_fetch( $id );
			return is_int( $value ) ? $value : 0;
		}
		$value = wp_cache_get( $id, 'itb_throttle' );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * La expiración se fija al crear la clave y el incremento no la renueva: la ventana empieza con el
	 * primer fallo.
	 */
	private static function sharedInc( string $id, int $window ): int {
		if ( function_exists( 'apcu_enabled' ) && apcu_enabled() ) {
			apcu_add( $id, 0, $window );
			$count = apcu_inc( $id );
			return is_int( $count ) ? $count : 0;
		}
		wp_cache_add( $id, 0, 'itb_throttle', $window );
		$count = wp_cache_incr( $id, 1, 'itb_throttle' );
		return is_int( $count ) ? $count : 0;
	}

	/**
	 * Fallos vigentes de una entrada del archivo en una ventana.
	 *
	 * @param array<mixed> $entry Ventana => [inicio, fallos].
	 */
	private static function live( array $entry, int $window ): int {
		$slot = $entry[ (string) $window ] ?? null;
		if ( ! is_array( $slot ) || ! is_int( $slot[0] ?? null ) || ! is_int( $slot[1] ?? null ) ) {
			return 0;
		}
		return self::now() - $slot[0] < $window ? $slot[1] : 0;
	}

	private static function file( string $scope ): string {
		$dir = Runtime::$dataDir;
		return '' === $dir || ! is_dir( $dir ) || 1 !== preg_match( '/^[a-z]{1,20}$/', $scope ) ? '' : $dir . '/throttle-' . $scope . '.php';
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function fileRead( string $scope ): array {
		$file = self::file( $scope );
		if ( '' === $file || ! is_file( $file ) ) {
			return [];
		}
		self::requireDataFile();
		$handle = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- lectura con bloqueo compartido.
		if ( false === $handle ) {
			return [];
		}
		$data = [];
		if ( flock( $handle, LOCK_SH ) ) {
			$decoded = json_decode( DataFile::strip( (string) stream_get_contents( $handle ) ), true );
			$data    = is_array( $decoded ) ? $decoded : [];
			flock( $handle, LOCK_UN );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem.
		return $data;
	}

	/**
	 * @param list<int> $windows Ventanas.
	 * @return array<int, int>
	 */
	private static function fileAdd( string $scope, string $hash, array $windows ): array {
		$out  = array_fill_keys( $windows, 0 );
		$file = self::file( $scope );
		if ( '' === $file ) {
			return $out;
		}
		self::requireDataFile();
		$handle = fopen( $file, 'c+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- contador con bloqueo.
		if ( false === $handle ) {
			return $out;
		}
		if ( flock( $handle, LOCK_EX ) ) {
			$decoded = json_decode( DataFile::strip( (string) stream_get_contents( $handle ) ), true );
			$data    = self::prune( is_array( $decoded ) ? $decoded : [] );
			$entry   = is_array( $data[ $hash ] ?? null ) ? $data[ $hash ] : [];
			$now     = self::now();
			foreach ( $windows as $window ) {
				$count                     = self::live( $entry, $window );
				$start                     = $count > 0 && is_array( $entry[ (string) $window ] ?? null ) ? (int) $entry[ (string) $window ][0] : $now;
				$entry[ (string) $window ] = [ $start, $count + 1 ];
				$out[ $window ]            = $count + 1;
			}
			$entry['t']    = $now;
			$data[ $hash ] = $entry;
			if ( count( $data ) > self::MAX_ENTRIES ) {
				uasort( $data, static fn( mixed $a, mixed $b ): int => ( is_array( $a ) ? (int) ( $a['t'] ?? 0 ) : 0 ) <=> ( is_array( $b ) ? (int) ( $b['t'] ?? 0 ) : 0 ) );
				$data = array_slice( $data, -self::MAX_ENTRIES, null, true );
			}
			ftruncate( $handle, 0 );
			rewind( $handle );
			fwrite( $handle, DataFile::encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- idem.
			flock( $handle, LOCK_UN );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem.
		return $out;
	}

	/**
	 * Quita las entradas sin actividad en la más larga de sus propias ventanas (en un mismo archivo
	 * conviven claves de un minuto y de una hora).
	 *
	 * @param array<mixed> $data Entradas.
	 * @return array<string, mixed>
	 */
	private static function prune( array $data ): array {
		$now = self::now();
		$out = [];
		foreach ( $data as $hash => $entry ) {
			if ( ! is_string( $hash ) || ! is_array( $entry ) || ! is_int( $entry['t'] ?? null ) ) {
				continue;
			}
			$longest = 0;
			foreach ( array_keys( $entry ) as $window ) {
				$longest = max( $longest, (int) $window );
			}
			if ( $now - $entry['t'] < $longest ) {
				$out[ $hash ] = $entry;
			}
		}
		return $out;
	}

	private static function requireDataFile(): void {
		if ( ! class_exists( DataFile::class, false ) ) {
			require_once dirname( __DIR__ ) . '/Core/Safety/DataFile.php';
		}
	}
}
