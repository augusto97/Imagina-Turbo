<?php
/**
 * Super Page Cache (wp-cloudflare-page-cache, gratis y Pro). Verificado en su código (5.3.11):
 *
 * - Purga: `do_action( 'swcfpc_purge_cache' )` sin argumentos (o con una lista vacía) vacía todo y
 *   `do_action( 'swcfpc_purge_cache', $urls )` solo esas URLs, sin pasar por su cola
 *   (Cache_Invalidation_Hooks::purge_cache_programmatically). La acción se registra en todos los
 *   contextos (admin, REST, cron): su Loader crea Cache_Invalidation_Hooks siempre.
 * - Sus propias purgas avisan con `swcfpc_purge_all` y `swcfpc_purge_urls` ($urls).
 * - No guardar una respuesta: el filtro `swcfpc_cache_bypass` (Bypass_Resolver::can_i_bypass_cache),
 *   que evalúa en template_redirect con prioridad máxima.
 * - Es quien manda en Cloudflare: su regla de caché y `Cache-Control: s-maxage=…` deciden qué guarda
 *   el borde. Por eso con este adaptador no se emiten cabeceras propias del borde (edge_html = false):
 *   competirían con las suyas.
 *
 * Las purgas por tag se traducen a URLs. Con la Pro 5.3+ y sus Cache Tags activas, además, cada
 * entrada se avisa con `do_action( 'spc_purge_post_tags', $post_id, [] )`: es la señal que su propio
 * código dispara al cambiar una entrada (Cache_Invalidation_Hooks::dispatch_post_tag_purge, verificado
 * en la 5.4.0) y la Pro la traduce a sus tags (`spc:post:12`…) y purga en Cloudflare cada página que
 * mostró esa entrada (archivos, portada, widgets), que una lista de URLs no alcanza. Sin la Pro o con
 * las Cache Tags apagadas nadie escucha la acción y no se dispara.
 *
 * @package ImaginaTurbo
 */

declare(strict_types=1);

namespace ImaginaTurbo\Modules\CacheCoordinator\Adapters;

use ImaginaTurbo\Modules\CacheCoordinator\PurgeRequest;
use ImaginaTurbo\Modules\CacheCoordinator\UrlResolver;

/**
 * Adaptador de Super Page Cache.
 */
final class SuperPageCacheAdapter implements CacheAdapter {

	public const PURGE_HOOK = 'swcfpc_purge_cache';

	/** Señal de purga por tags de una entrada (la escucha la Pro con Cache Tags activas). */
	public const POST_TAGS_HOOK = 'spc_purge_post_tags';

	/** Entradas avisadas por purga como mucho (cada una es una purga por tags de la Pro). */
	public const MAX_POST_TAGS = 50;

	private bool $listening = false;

	public function id(): string {
		return 'super-page-cache';
	}

	public function addResponseTags( array $tags ): void {
	}

	public function noCache( string $reason ): void {
		add_filter( 'swcfpc_cache_bypass', '__return_true' );
	}

	public function purge( PurgeRequest $request, array $tags ): void {
		if ( ! has_action( self::PURGE_HOOK ) ) {
			return;
		}
		if ( $request->all ) {
			do_action( 'swcfpc_purge_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- API pública de Super Page Cache.
			return;
		}
		$urls = self::urls( array_merge( $request->urls, [] !== $request->tags ? UrlResolver::forTags( $request->tags ) : [] ) );
		if ( [] !== $urls ) {
			do_action( 'swcfpc_purge_cache', $urls ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- API pública de Super Page Cache.
		}
		if ( has_action( self::POST_TAGS_HOOK ) ) {
			foreach ( self::postIds( $request->tags ) as $id ) {
				do_action( 'spc_purge_post_tags', $id, [] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- señal de Super Page Cache.
			}
		}
	}

	/**
	 * IDs de las entradas de los tags `p-123` (sin repetir, como mucho MAX_POST_TAGS).
	 *
	 * @param list<string> $tags Tags sin prefijo.
	 * @return list<int>
	 */
	public static function postIds( array $tags ): array {
		$ids = [];
		foreach ( $tags as $tag ) {
			if ( 1 === preg_match( '/^p-(\d+)$/', $tag, $m ) && (int) $m[1] > 0 ) {
				$ids[ (int) $m[1] ] = true;
			}
		}
		return array_slice( array_keys( $ids ), 0, self::MAX_POST_TAGS );
	}

	public function listen( callable $onPurge ): void {
		if ( $this->listening ) {
			return;
		}
		$this->listening = true;
		add_action(
			'swcfpc_purge_all',
			static function () use ( $onPurge ): void {
				$onPurge( PurgeRequest::all( 'super-page-cache' ) );
			}
		);
		add_action(
			'swcfpc_purge_urls',
			static function ( $urls ) use ( $onPurge ): void {
				$list = self::urls( is_array( $urls ) ? $urls : [] );
				if ( [] !== $list ) {
					$onPurge( new PurgeRequest( [], $list, false, 'super-page-cache' ) );
				}
			}
		);
	}

	public function hasDeferredPurge(): bool {
		return false;
	}

	public function headersOnHit(): bool {
		return false;
	}

	/**
	 * URLs http(s) sin repetir.
	 *
	 * @param array<mixed> $urls URLs.
	 * @return list<string>
	 */
	private static function urls( array $urls ): array {
		$out = [];
		foreach ( $urls as $url ) {
			if ( is_string( $url ) && str_starts_with( $url, 'http' ) ) {
				$out[ $url ] = true;
			}
		}
		return array_keys( $out );
	}
}
