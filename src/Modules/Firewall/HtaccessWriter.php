<?php
/**
 * Reglas del firewall en .htaccess (docs/03, sección 6, capa 3), para Apache/Plesk.
 *
 * Subconjunto de patrones inspirados en el firewall 8G de Jeff Starr (Perishable Press,
 * https://perishablepress.com/8g-firewall/), reescritos y reducidos; no se copia su código.
 *
 * - El bloque va AL PRINCIPIO del archivo: si fuera después del de WordPress, la regla [L] de
 *   WordPress (index.php) terminaría el procesamiento antes de llegar a él.
 * - Antes de escribir se respalda el archivo completo (opción no autoload). Después se piden la
 *   portada, una página de producto y /wp-json/: si alguna no responde 200, se restaura el respaldo.
 * - OpenLiteSpeed solo interpreta las reglas de reescritura del .htaccess y puede necesitar reiniciar
 *   el servidor para leerlas: ahí son opcionales y la protección principal es Cloudflare + CrowdSec.
 * - Webhooks de pasarelas (/wc-api/, ?wc-api= en la portada) quedan fuera de las reglas de query.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\Firewall;

/**
 * Lectura, escritura y autoprueba del bloque.
 */
final class HtaccessWriter {

	public const BEGIN      = '# BEGIN Imagina Turbo Firewall';
	public const END        = '# END Imagina Turbo Firewall';
	public const BACKUP_KEY = 'itb_htaccess_backup';

	/**
	 * @param string                          $file  Ruta del .htaccess.
	 * @param \Closure(string): int           $probe Pide una URL y devuelve el estado HTTP (0 si falla).
	 * @param list<string>                    $urls  URLs de la autoprueba.
	 */
	public function __construct(
		private readonly string $file,
		private readonly \Closure $probe,
		private readonly array $urls,
	) {
	}

	/**
	 * Bloque de reglas (mod_rewrite).
	 */
	public static function block(): string {
		$home  = self::homeRegex();
		$sep   = '([+\s]|%20|%09|%0a|/\*.*?\*/|%2f%2a.*?%2a%2f)+';
		$lines = [
			self::BEGIN,
			'# Patrones inspirados en el firewall 8G de Jeff Starr (perishablepress.com). No editar: Imagina Turbo reescribe este bloque.',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{REQUEST_METHOD} ^(TRACE|TRACK|DEBUG)$ [NC]',
			'RewriteRule .* - [F,L]',
			// Webhooks (0.30.0): la ruta /wc-api/ desde la raíz del sitio y el query ?wc-api= solo en la
			// portada y con valor. Antes /x/wc-api/?q=<script> o ?wc-api=&q=../ se saltaban las reglas de
			// query.
			'RewriteCond %{REQUEST_URI} !^' . $home . '(index\.php/)?wc-api/ [NC]',
			'RewriteCond %{QUERY_STRING} !(^|&)wc-api=[^&] [NC,OR]',
			'RewriteCond %{REQUEST_URI} !^' . $home . '(index\.php)?$ [NC]',
			'RewriteCond %{QUERY_STRING} (\.\./|\.\.%2f|%2e%2e) [NC,OR]',
			// UNION SELECT también con comentarios o tabuladores en medio (0.30.0).
			'RewriteCond %{QUERY_STRING} (base64_(en|de)code|union' . $sep . '(all' . $sep . ')?select) [NC,OR]',
			'RewriteCond %{QUERY_STRING} (<|%3c)script [NC,OR]',
			'RewriteCond %{QUERY_STRING} (^|&)(GLOBALS|_REQUEST)(=|\[|%3d|%5b) [OR]',
			'RewriteCond %{QUERY_STRING} (/etc/passwd|eval\(|eval%28) [NC]',
			'RewriteRule .* - [F,L]',
			'RewriteCond %{REQUEST_URI} (/\.git(/|$)|/\.env|/vendor/phpunit/|phpinfo\.php$|\.(sql|bak)$|/wp-config\.) [NC]',
			'RewriteRule .* - [F,L]',
			// PHP en uploads con cualquier variante (0.30.0): x.php5, x.phps, x.pht, x.php.jpg y x.php/.
			'RewriteRule ^wp-content/uploads/.*\.(php\d?|phtml|pht|phar|phps)(/|\.|$) - [F,NC,L]',
			'RewriteRule ^(readme\.html|license\.txt)$ - [F,NC,L]',
			'</IfModule>',
			self::END,
		];
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Ruta de la portada como expresión regular ("/" o "/tienda/"). Sin WordPress o con caracteres raros
	 * en la ruta, una carpeta cualquiera.
	 */
	public static function homeRegex( ?string $home = null ): string {
		if ( null === $home ) {
			$home = function_exists( 'home_url' ) && function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) : '';
		}
		$home = '/' . trim( $home, '/' ) . '/';
		$home = '//' === $home ? '/' : $home;
		if ( 1 !== preg_match( '#^/([A-Za-z0-9_.-]+/)*$#', $home ) ) {
			return '(/[A-Za-z0-9_-]+)?/';
		}
		return str_replace( '.', '\.', $home );
	}

	/**
	 * Contenido con el bloque al principio (y sin copias anteriores).
	 */
	public static function withBlock( string $content ): string {
		$rest = ltrim( self::withoutBlock( $content ), "\n" );
		return self::block() . ( '' === $rest ? '' : "\n" . $rest );
	}

	/**
	 * Contenido sin el bloque.
	 */
	public static function withoutBlock( string $content ): string {
		$pattern = '/' . preg_quote( self::BEGIN, '/' ) . '.*?' . preg_quote( self::END, '/' ) . "\\n?\\n?/s";
		return (string) preg_replace( $pattern, '', $content );
	}

	/**
	 * Quita el bloque de un archivo sin autoprueba (al desactivar el plugin: quitar solo reglas
	 * propias no puede romper el sitio). Devuelve true si había bloque y se quitó.
	 */
	public static function stripFile( string $file ): bool {
		if ( ! is_file( $file ) ) {
			return false;
		}
		$content = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local.
		if ( false === $content || ! self::hasBlock( $content ) ) {
			return false;
		}
		return false !== file_put_contents( $file, self::withoutBlock( $content ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- escritura con bloqueo; WP_Filesystem puede pedir credenciales FTP.
	}

	public static function hasBlock( string $content ): bool {
		return str_contains( $content, self::BEGIN ) && str_contains( $content, self::END );
	}

	/**
	 * Outdated (0.30.0): el archivo tiene el bloque de una versión anterior; aplicar lo reescribe.
	 *
	 * @return array{exists: bool, writable: bool, active: bool, outdated: bool, backup_at: int}
	 */
	public function status(): array {
		$exists  = is_file( $this->file );
		$content = $exists ? (string) file_get_contents( $this->file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local.
		$backup  = get_option( self::BACKUP_KEY, null );
		return [
			'exists'    => $exists,
			'writable'  => $exists ? wp_is_writable( $this->file ) : wp_is_writable( dirname( $this->file ) ),
			'active'    => self::hasBlock( $content ),
			'outdated'  => self::hasBlock( $content ) && ! str_contains( $content, self::block() ),
			'backup_at' => is_array( $backup ) && is_int( $backup['at'] ?? null ) ? $backup['at'] : 0,
		];
	}

	/**
	 * Escribe el bloque, prueba y restaura si algo dejó de responder.
	 *
	 * @return array{ok: bool, error: string, checks: list<array{url: string, status: int}>, restored: bool}
	 */
	public function apply(): array {
		return $this->change( true );
	}

	/**
	 * Quita el bloque (también con autoprueba).
	 *
	 * @return array{ok: bool, error: string, checks: list<array{url: string, status: int}>, restored: bool}
	 */
	public function remove(): array {
		return $this->change( false );
	}

	/**
	 * @return array{ok: bool, error: string, checks: list<array{url: string, status: int}>, restored: bool}
	 */
	private function change( bool $add ): array {
		$exists   = is_file( $this->file );
		$original = $exists ? file_get_contents( $this->file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local.
		if ( false === $original ) {
			return self::result( false, __( 'No se pudo leer el .htaccess.', 'imagina-turbo' ) );
		}
		$next = $add ? self::withBlock( $original ) : self::withoutBlock( $original );
		if ( $next === $original ) {
			return self::result( true, '' );
		}
		update_option(
			self::BACKUP_KEY,
			[
				'at'      => time(),
				'exists'  => $exists,
				'content' => $original,
			],
			false
		);
		if ( ! $this->write( $next ) ) {
			return self::result( false, __( 'No se pudo escribir el .htaccess (permisos).', 'imagina-turbo' ) );
		}
		$checks = [];
		foreach ( $this->urls as $url ) {
			$status   = ( $this->probe )( $url );
			$checks[] = [
				'url'    => $url,
				'status' => $status,
			];
			if ( 200 !== $status ) {
				$this->restore();
				return [
					'ok'       => false,
					'error'    => sprintf(
						/* translators: 1: URL, 2: estado HTTP. */
						__( '%1$s respondió %2$d después del cambio: se restauró el .htaccess anterior.', 'imagina-turbo' ),
						$url,
						$status
					),
					'checks'   => $checks,
					'restored' => true,
				];
			}
		}
		return [
			'ok'       => true,
			'error'    => '',
			'checks'   => $checks,
			'restored' => false,
		];
	}

	/**
	 * Vuelve al respaldo.
	 */
	public function restore(): bool {
		$backup = get_option( self::BACKUP_KEY, null );
		if ( ! is_array( $backup ) || ! is_string( $backup['content'] ?? null ) ) {
			return false;
		}
		if ( false === ( $backup['exists'] ?? true ) && '' === $backup['content'] ) {
			wp_delete_file( $this->file );
			return ! is_file( $this->file );
		}
		return $this->write( $backup['content'] );
	}

	private function write( string $content ): bool {
		return false !== file_put_contents( $this->file, $content, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- escritura atómica con bloqueo; WP_Filesystem puede pedir credenciales FTP.
	}

	/**
	 * @return array{ok: bool, error: string, checks: list<array{url: string, status: int}>, restored: bool}
	 */
	private static function result( bool $ok, string $error ): array {
		return [
			'ok'       => $ok,
			'error'    => $error,
			'checks'   => [],
			'restored' => false,
		];
	}
}
