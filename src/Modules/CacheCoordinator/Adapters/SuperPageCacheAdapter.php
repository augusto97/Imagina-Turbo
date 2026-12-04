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
 * No entiende tags: las purgas por tag se traducen a URLs.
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
