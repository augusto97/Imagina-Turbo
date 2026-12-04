<?php
/**
 * Dueños conocidos de opciones (0.27.0): prefijos de wp_options por plugin o tema, de la sección
 * option_owners de la matriz de compatibilidad. Sirven para encontrar las opciones que dejaron plugins
 * y temas que ya no están instalados (la atribución por carpeta solo ve los instalados).
 *
 * Una opción es huérfana si coincide con un prefijo (o un nombre exacto) de una entrada cuyo plugin o
 * tema no está instalado, ni ninguno de su familia (carpetas que empiezan igual: woocommerce-…,
 * jupiter-child…), y el prefijo no coincide con la carpeta de algo instalado. Las de prefijos ambiguos
 * (edd_, fs_, perfmatters…) nunca lo son.
 *
 * También detecta restos de infecciones conocidas: client_data_run guarda un JSON con páginas de spam
 * (casino, apuestas, farmacia…), redirecciones y el formato de sus URLs.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\Database;

use ImaginaTurbo\Compat\Matrix;
use ImaginaTurbo\Compat\MatrixException;

/**
 * Clasificación de opciones por dueño conocido.
 *
 * @phpstan-type Entry array{id: string, name: string, plugins: list<string>, themes: list<string>, prefixes: list<string>, names: list<string>, delete: bool, note: string}
 * @phpstan-type Verdict array{kind: string, id: string, name: string, delete: bool}
 * @phpstan-type Spam array{slugs: list<string>, words: list<string>, redirects: int, url_format: string}
 */
final class OptionOwners {

	/** Opciones grandes sin dueño que se listan con una vista previa (bytes). */
	public const BIG_UNKNOWN = 20480;

	/** Grupo de los restos de infecciones. */
	public const INFECTION = 'infection';

	/** Nombres del payload conocido (y sus compañeras). */
	public const SPAM_NAMES = [ 'client_data_run', 'client_data_fail', 'client_date_update' ];

	/** Palabras de spam en slugs y artículos (sin tildes, en minúsculas). */
	public const SPAM_WORDS = [ 'casino', 'apuesta', 'betting', 'sportsbook', 'slot', 'poker', 'ruleta', 'roulette', 'gambling', 'jackpot', 'viagra', 'cialis', 'levitra', 'kamagra', 'tramadol', 'pharmacy', 'farmacia', 'pills', 'pastillas', 'payday', 'prestamo', 'porn', 'escort', 'xxx' ];

	/**
	 * @param list<Entry>  $entries   Entradas.
	 * @param list<string> $ambiguous Prefijos que nunca se atribuyen.
	 */
	private function __construct( private readonly array $entries, private readonly array $ambiguous ) {
	}

	/**
	 * Desde la sección option_owners. Tolerante: lo que no tenga la forma esperada se ignora.
	 */
	public static function fromArray( mixed $section ): self {
		$entries   = [];
		$ambiguous = [];
		if ( is_array( $section ) ) {
			$ambiguous = self::strings( $section['ambiguous'] ?? [] );
			foreach ( is_array( $section['entries'] ?? null ) ? $section['entries'] : [] as $raw ) {
				if ( ! is_array( $raw ) || ! is_string( $raw['id'] ?? null ) || '' === $raw['id'] ) {
					continue;
				}
				$prefixes = array_values( array_filter( self::strings( $raw['prefixes'] ?? [] ), static fn( string $p ): bool => strlen( $p ) >= 3 ) );
				$names    = self::strings( $raw['names'] ?? [] );
				if ( [] === $prefixes && [] === $names ) {
					continue;
				}
				$entries[] = [
					'id'       => $raw['id'],
					'name'     => is_string( $raw['name'] ?? null ) ? $raw['name'] : $raw['id'],
					'plugins'  => self::strings( $raw['plugins'] ?? [] ),
					'themes'   => self::strings( $raw['themes'] ?? [] ),
					'prefixes' => $prefixes,
					'names'    => $names,
					'delete'   => false !== ( $raw['delete'] ?? true ),
					'note'     => is_string( $raw['note'] ?? null ) ? $raw['note'] : '',
				];
			}
		}
		return new self( $entries, $ambiguous );
	}

	/**
	 * Desde la matriz incluida en el plugin (solo en el admin y en tareas).
	 */
	public static function fromMatrixFile( string $file ): self {
		try {
			return self::fromArray( Matrix::fromFile( $file )->optionOwners() );
		} catch ( MatrixException ) {
			return self::fromArray( null );
		}
	}

	/**
	 * @return list<Entry>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * A qué entrada conocida pertenece una opción (función pura).
	 *
	 * kind: orphan (su plugin o tema no está instalado), installed, ambiguous (nunca se toca) o none.
	 *
	 * @param list<string> $plugins Carpetas de plugins instalados, en minúsculas.
	 * @param list<string> $themes  Carpetas de temas instalados, en minúsculas.
	 * @return Verdict
	 */
	public function classify( string $option, array $plugins, array $themes ): array {
		$name = strtolower( $option );
		foreach ( $this->entries as $entry ) {
			if ( in_array( $name, $entry['names'], true ) ) {
				return $this->verdict( $entry, '', $plugins, $themes );
			}
		}
		foreach ( $this->ambiguous as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return [
					'kind'   => 'ambiguous',
					'id'     => '',
					'name'   => '',
					'delete' => false,
				];
			}
		}
		$best   = null;
		$prefix = '';
		foreach ( $this->entries as $entry ) {
			foreach ( $entry['prefixes'] as $candidate ) {
				if ( strlen( $candidate ) > strlen( $prefix ) && str_starts_with( $name, $candidate ) ) {
					$best   = $entry;
					$prefix = $candidate;
				}
			}
		}
		if ( null === $best ) {
			return [
				'kind'   => 'none',
				'id'     => '',
				'name'   => '',
				'delete' => false,
			];
		}
		return $this->verdict( $best, $prefix, $plugins, $themes );
	}

	/**
	 * @param Entry        $entry   Entrada.
	 * @param list<string> $plugins Carpetas de plugins.
	 * @param list<string> $themes  Carpetas de temas.
	 * @return Verdict
	 */
	private function verdict( array $entry, string $prefix, array $plugins, array $themes ): array {
		$kind = match ( true ) {
			self::installed( $entry, $plugins, $themes ) => 'installed',
			'' !== $prefix && self::collides( $prefix, $plugins, $themes ) => 'ambiguous',
			default => 'orphan',
		};
		return [
			'kind'   => $kind,
			'id'     => $entry['id'],
			'name'   => $entry['name'],
			'delete' => 'orphan' === $kind && $entry['delete'],
		];
	}

	/**
	 * El plugin o el tema (o alguno de su familia) está instalado.
	 *
	 * @param Entry        $entry   Entrada.
	 * @param list<string> $plugins Carpetas de plugins.
	 * @param list<string> $themes  Carpetas de temas.
	 */
	public static function installed( array $entry, array $plugins, array $themes ): bool {
		foreach ( $entry['plugins'] as $dir ) {
			foreach ( $plugins as $folder ) {
				if ( $folder === $dir || str_starts_with( $folder, $dir . '-' ) || str_starts_with( $folder, $dir . '_' ) ) {
					return true;
				}
			}
		}
		foreach ( $entry['themes'] as $dir ) {
			foreach ( $themes as $folder ) {
				if ( str_starts_with( $folder, $dir ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * El prefijo coincide con la carpeta de algo instalado (mk_ con un plugin mk-algo): no se atribuye.
	 *
	 * @param list<string> $plugins Carpetas de plugins.
	 * @param list<string> $themes  Carpetas de temas.
	 */
	public static function collides( string $prefix, array $plugins, array $themes ): bool {
		$stem = rtrim( str_replace( '-', '_', $prefix ), '_.' );
		if ( strlen( $stem ) < 2 ) {
			return true;
		}
		foreach ( array_merge( $plugins, $themes ) as $folder ) {
			$folder = str_replace( '-', '_', $folder );
			if ( $folder === $stem || str_starts_with( $folder, $stem . '_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * ¿El valor es un payload de spam? (función pura). client_data_run guarda un JSON con stat, pages
	 * (slug y artículo), redirects y url_format. Con otro nombre se exige la misma forma y palabras de
	 * spam en los slugs o los artículos.
	 *
	 * @return Spam|null
	 */
	public static function spamPayload( string $name, string $value ): ?array {
		$data = json_decode( $value, true );
		if ( ! is_array( $data ) && str_starts_with( $value, 'a:' ) ) {
			$data = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- sin clases; un valor truncado falla y se ignora.
		}
		if ( ! is_array( $data ) || ! is_array( $data['pages'] ?? null ) ) {
			return null;
		}
		$slugs = [];
		$text  = '';
		foreach ( $data['pages'] as $key => $page ) {
			$slug = is_array( $page ) && is_scalar( $page['slug'] ?? null ) ? (string) $page['slug'] : ( is_string( $key ) ? $key : ( is_string( $page ) ? $page : '' ) );
			if ( '' !== $slug && count( $slugs ) < 10 ) {
				$slugs[] = substr( sanitize_title( $slug ), 0, 120 );
			}
			$article = is_array( $page ) ? ( $page['article'] ?? $page['title'] ?? '' ) : '';
			$text   .= ' ' . $slug . ' ' . ( is_scalar( $article ) ? substr( (string) $article, 0, 2000 ) : '' );
		}
		$words = self::spamWords( $text );
		$shape = array_key_exists( 'url_format', $data ) || array_key_exists( 'redirects', $data );
		$known = in_array( strtolower( $name ), self::SPAM_NAMES, true );
		if ( ! ( $known && ( $shape || [] !== $words ) ) && ! ( $shape && [] !== $words ) ) {
			return null;
		}
		return [
			'slugs'      => array_values( array_filter( $slugs ) ),
			'words'      => $words,
			'redirects'  => is_array( $data['redirects'] ?? null ) ? count( $data['redirects'] ) : 0,
			'url_format' => is_string( $data['url_format'] ?? null ) ? substr( $data['url_format'], 0, 200 ) : '',
		];
	}

	/**
	 * Palabras de spam presentes en un texto.
	 *
	 * @return list<string>
	 */
	public static function spamWords( string $text ): array {
		$text  = strtolower( remove_accents( $text ) );
		$found = [];
		foreach ( self::SPAM_WORDS as $word ) {
			if ( 1 === preg_match( '/(?<![a-z])' . preg_quote( $word, '/' ) . '/', $text ) ) {
				$found[] = $word;
			}
		}
		return $found;
	}

	/**
	 * URLs de las páginas de spam en este sitio (las 3 primeras), con el formato del payload si trae un
	 * marcador ({slug}, %slug%, [slug] o %s); si no, /slug/.
	 *
	 * @param list<string> $slugs Slugs.
	 * @return list<string>
	 */
	public static function spamUrls( array $slugs, string $format, string $home ): array {
		$home = rtrim( $home, '/' );
		$out  = [];
		foreach ( array_slice( $slugs, 0, 3 ) as $slug ) {
			$path = '/' . $slug . '/';
			foreach ( [ '{slug}', '%slug%', '[slug]', '%s' ] as $mark ) {
				if ( '' !== $format && str_contains( $format, $mark ) ) {
					$path = str_replace( $mark, rawurlencode( $slug ), $format );
					break;
				}
			}
			$out[] = 1 === preg_match( '#^https?://#i', $path ) ? $path : $home . '/' . ltrim( $path, '/' );
		}
		return $out;
	}

	/**
	 * Inicio del valor para decidir a mano: sin caracteres de control y con lo que parezca un token o una
	 * clave tapado (32 o más letras y números seguidos con algún dígito; los nombres con guiones bajos,
	 * que son los que dicen de quién es, se dejan).
	 */
	public static function preview( string $value, int $length = 160 ): string {
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', substr( $value, 0, 4 * $length ) );
		$value = (string) preg_replace_callback( '/[A-Za-z0-9+\/=-]{32,}/', static fn( array $m ): string => 1 === preg_match( '/\d/', $m[0] ) ? '[…]' : $m[0], $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}

	/**
	 * @return list<string>
	 */
	private static function strings( mixed $list ): array {
		$out = [];
		foreach ( is_array( $list ) ? $list : [] as $item ) {
			if ( is_string( $item ) && '' !== trim( $item ) ) {
				$out[] = strtolower( trim( $item ) );
			}
		}
		return array_values( array_unique( $out ) );
	}
}
