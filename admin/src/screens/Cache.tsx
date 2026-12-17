import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Flame, Play, RefreshCw, Search, Square, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { KeyValue, PageHeader } from '@/components/common';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/dialog';
import { Notice, Skeleton } from '@/components/ui/feedback';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { api, ApiError } from '@/lib/api';
import { config } from '@/lib/config';
import { __ } from '@/lib/i18n';
import { useAction } from '@/lib/queries';
import type { CacheSettings, CacheStatus, FragmentPageResult, InspectResult, ServerCacheSettings, ServerTestResult } from '@/lib/types';
import { formatDate } from '@/lib/utils';

const HOUR = 3600;
const DAY = 86400;

const TTL_OPTIONS = [ HOUR, 4 * HOUR, 10 * HOUR, DAY, 3 * DAY, 7 * DAY ];
const SWR_OPTIONS = [ 0, HOUR, DAY, 7 * DAY ];
const SIE_OPTIONS = [ 0, DAY, 3 * DAY, 7 * DAY ];

const ADAPTERS: Record<string, string> = {
	litespeed: 'LiteSpeed Cache',
	'wp-rocket': 'WP Rocket',
	'super-page-cache': 'Super Page Cache',
	none: __( 'Ninguno (solo edge)' ),
};

function duration( seconds: number ): string {
	if ( seconds === 0 ) {
		return __( 'No' );
	}
	if ( seconds % DAY === 0 ) {
		const days = seconds / DAY;
		return `${ days } ${ days === 1 ? __( 'día' ) : __( 'días' ) }`;
	}
	const hours = seconds / HOUR;
	return `${ hours } ${ hours === 1 ? __( 'hora' ) : __( 'horas' ) }`;
}

export function Cache() {
	const client = useQueryClient();
	const { data, isLoading, error, isFetching, refetch } = useQuery( { queryKey: [ 'cache' ], queryFn: () => api<CacheStatus>( 'cache/status' ), refetchInterval: 15_000 } );
	const onDone = ( status: CacheStatus ) => client.setQueryData( [ 'cache' ], status );

	return (
		<>
			<PageHeader
				title={ __( 'Caché' ) }
				description={ __( 'Coordina la caché del servidor con el edge: etiqueta páginas, sincroniza purgas y recalienta lo purgado.' ) }
				actions={
					<Button variant="outline" size="sm" onClick={ () => void refetch() } disabled={ isFetching }>
						<RefreshCw className={ isFetching ? 'itb:animate-spin' : '' } aria-hidden />
						{ __( 'Actualizar' ) }
					</Button>
				}
			/>
			{ error && <Notice level="error">{ error.message }</Notice> }
			{ isLoading && <Skeleton className="itb:h-64" /> }
			{ data && (
				<div className="itb:flex itb:flex-col itb:gap-4">
					{ ! data.enabled && <EnableCard /> }
					<div className="itb:grid itb:gap-4 itb:lg:grid-cols-2">
						<AdapterCard status={ data } />
						<SettingsCard status={ data } onDone={ onDone } />
						<QueueCard status={ data } onDone={ onDone } />
						<PurgeCard status={ data } onDone={ onDone } />
					</div>
					<ServerCacheCard status={ data } onDone={ onDone } />
					<ExclusionsCard status={ data } onDone={ onDone } />
					<FragmentsCard status={ data } onDone={ onDone } />
					{ data.vary_cookies.length > 0 && <VariantsCard status={ data } onDone={ onDone } /> }
					<InspectCard />
				</div>
			) }
		</>
	);
}

function EnableCard() {
	const [ open, setOpen ] = useState( false );
	const client = useQueryClient();
	const action = useAction( () => api( 'modules/cache_coordinator', 'PUT', { enabled: true, confirm: true } ) );
	return (
		<Notice level="warning">
			<div className="itb:flex itb:flex-wrap itb:items-center itb:justify-between itb:gap-3">
				<span>{ __( 'El coordinador de caché está apagado. Es de riesgo moderado: empieza solo sincronizando purgas y recalentando; las cabeceras para el edge se activan después, tras verificar.' ) }</span>
				<Button size="sm" onClick={ () => setOpen( true ) }>
					{ __( 'Activar' ) }
				</Button>
			</div>
			{ action.error && <div className="itb:mt-2">{ action.error.message }</div> }
			<ConfirmDialog
				open={ open }
				onOpenChange={ setOpen }
				title={ __( '¿Activar el coordinador de caché?' ) }
				description={ __( 'Sincronizará las purgas con el plugin de caché, recalentará lo purgado y corregirá los nonces de las páginas cacheadas. No emite cabeceras al edge hasta que lo decidas. Queda registrado y se apaga desde aquí o desde el Panel.' ) }
				confirmLabel={ __( 'Activar' ) }
				pending={ action.isPending }
				onConfirm={ () => action.mutate( undefined, { onSettled: () => setOpen( false ), onSuccess: () => void client.invalidateQueries( { queryKey: [ 'cache' ] } ) } ) }
			/>
		</Notice>
	);
}

function AdapterCard( { status }: { status: CacheStatus } ) {
	const adapter = status.adapter;
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Caché de origen' ) }</CardTitle>
				<CardDescription>{ __( 'El plugin de caché de página del sitio. Imagina Turbo no cachea páginas: coordina.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<dl className="itb:m-0">
					<KeyValue label={ __( 'Plugin' ) }>{ ADAPTERS[ adapter.id ] ?? adapter.id }</KeyValue>
					<KeyValue label={ __( 'Servidor' ) }>{ adapter.server }</KeyValue>
					<KeyValue label={ __( 'Cabeceras en los aciertos' ) }>
						{ adapter.headers_on_hit ? <Badge tone="green">{ __( 'Sí' ) }</Badge> : <Badge tone="amber">{ __( 'No: purga del edge por URL' ) }</Badge> }
						{ ! adapter.verified && <Badge className="itb:ml-1">{ __( 'Sin verificar en este servidor' ) }</Badge> }
					</KeyValue>
					<KeyValue label={ __( 'HTML en el edge' ) }>{ adapter.id === 'super-page-cache' ? __( 'Lo controla Super Page Cache (su regla de caché y su Cache-Control): Imagina Turbo no envía cabeceras propias al borde y el TTL, SWR y SIE de aquí no se usan' ) : adapter.edge_html ? __( 'Posible' ) : __( 'No (sus aciertos no llevan cabeceras)' ) }</KeyValue>
					<KeyValue label={ __( 'Edge conectado' ) }>{ status.edge.available ? __( 'Sí' ) : status.edge.via === 'super-page-cache' ? __( 'A través de Super Page Cache: purgar aquí purga también Cloudflare' ) : __( 'No: conecta Cloudflare y activa su módulo (pantalla Cloudflare)' ) }</KeyValue>
					<KeyValue label={ __( 'Prefijo de tags' ) }>
						<code className="itb:text-xs">{ status.tags.prefix }-</code>
					</KeyValue>
				</dl>
			</CardContent>
		</Card>
	);
}

function SettingsCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const [ form, setForm ] = useState<CacheSettings>( status.settings );
	const [ confirmHeaders, setConfirmHeaders ] = useState( false );
	const save = useAction( ( vars: Partial<CacheSettings> & { confirm?: boolean } ) => api<CacheStatus>( 'cache/settings', 'PUT', vars ) );

	useEffect( () => setForm( status.settings ), [ status.settings ] );

	const dirty = JSON.stringify( form ) !== JSON.stringify( status.settings );
	const capped = ! form.nonce_refresh && form.edge_ttl > 10 * HOUR;
	const submit = ( confirm = false ) =>
		save.mutate( { ...form, confirm }, { onSuccess: onDone, onSettled: () => setConfirmHeaders( false ) } );

	const onSave = () => {
		if ( form.mode === 'headers' && status.settings.mode !== 'headers' ) {
			setConfirmHeaders( true );
			return;
		}
		submit();
	};

	const select = ( key: 'edge_ttl' | 'swr' | 'sie', options: number[] ) => (
		<Select className="itb:w-32" value={ String( form[ key ] ) } onChange={ ( e ) => setForm( { ...form, [ key ]: Number( e.target.value ) } ) } aria-label={ key }>
			{ ( options.includes( form[ key ] ) ? options : [ ...options, form[ key ] ].sort( ( a, b ) => a - b ) ).map( ( o ) => (
				<option key={ o } value={ o }>
					{ duration( o ) }
				</option>
			) ) }
		</Select>
	);

	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Ajustes' ) }</CardTitle>
				<CardDescription>{ __( 'El edge guarda las páginas anónimas el tiempo indicado; las purgas por tag las renuevan al cambiar el contenido.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				<fieldset className="itb:m-0 itb:flex itb:flex-col itb:gap-2 itb:border-0 itb:p-0">
					<legend className="itb:mb-1 itb:font-medium">{ __( 'Modo' ) }</legend>
					{ ( [
						[ 'sync', __( 'Solo sincronizar purgas' ), __( 'Purga y recalienta junto al plugin de caché. Sin cabeceras para el edge.' ) ],
						[ 'headers', __( 'Emitir cabeceras para el edge' ), __( 'Además, Cloudflare-CDN-Cache-Control y Cache-Tag en las páginas cacheables.' ) ],
					] as const ).map( ( [ value, label, hint ] ) => (
						<label key={ value } className="itb:flex itb:cursor-pointer itb:items-start itb:gap-2">
							<input type="radio" name="itb-mode" className="itb:mt-0.5 itb:shrink-0" checked={ form.mode === value } onChange={ () => setForm( { ...form, mode: value } ) } />
							<span>
								<span className="itb:font-medium">{ label }</span>
								<span className="itb:block itb:text-xs itb:text-zinc-500">{ hint }</span>
							</span>
						</label>
					) ) }
				</fieldset>
				<div className="itb:grid itb:gap-2 itb:sm:grid-cols-3">
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:text-zinc-500">{ __( 'Tiempo en el edge' ) }</span>
						{ select( 'edge_ttl', TTL_OPTIONS ) }
					</label>
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:text-zinc-500">{ __( 'Servir viejo mientras renueva' ) }</span>
						{ select( 'swr', SWR_OPTIONS ) }
					</label>
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:text-zinc-500">{ __( 'Servir viejo si el origen falla' ) }</span>
						{ select( 'sie', SIE_OPTIONS ) }
					</label>
				</div>
				<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<span>
						<span className="itb:font-medium">{ __( 'Refrescar nonces en páginas cacheadas' ) }</span>
						<span className="itb:block itb:text-xs itb:text-zinc-500">{ __( 'Los nonces caducan en 12–24 h. Sin esto, el tiempo en el edge se limita a 10 h.' ) }</span>
					</span>
					<Switch checked={ form.nonce_refresh } onCheckedChange={ ( v ) => setForm( { ...form, nonce_refresh: v } ) } aria-label={ __( 'Refrescar nonces' ) } />
				</label>
				<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<span>
						<span className="itb:font-medium">{ __( 'Recalentar después de purgar' ) }</span>
						<span className="itb:block itb:text-xs itb:text-zinc-500">{ __( 'Una URL a la vez; se pausa si la carga del servidor sube.' ) }</span>
					</span>
					<Switch checked={ form.warm } onCheckedChange={ ( v ) => setForm( { ...form, warm: v } ) } aria-label={ __( 'Recalentar' ) } />
				</label>
				{ capped && <Notice level="warning">{ __( 'Sin refresco de nonces el edge guardará como máximo 10 h.' ) }</Notice> }
				<div>
					<Button size="sm" disabled={ ! dirty || save.isPending } onClick={ onSave }>
						{ save.isPending ? __( 'Guardando…' ) : __( 'Guardar' ) }
					</Button>
				</div>
				{ save.error && <Notice level="error">{ save.error.message }</Notice> }
			</CardContent>
			<ConfirmDialog
				open={ confirmHeaders }
				onOpenChange={ setConfirmHeaders }
				title={ __( '¿Emitir cabeceras para el edge?' ) }
				description={ __( 'Cloudflare podrá guardar las páginas anónimas el tiempo indicado. Confirma que revisaste con «Probar una URL» que carrito, checkout y cuenta salen con no-store y que las páginas cacheables no envían cookies. Queda registrado; para revertir, vuelve a «Solo sincronizar purgas».' ) }
				confirmLabel={ __( 'Emitir cabeceras' ) }
				pending={ save.isPending }
				onConfirm={ () => submit( true ) }
			/>
		</Card>
	);
}

function QueueCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const warm = useAction( ( action: 'seed' | 'stop' ) => api<CacheStatus>( 'cache/warm', 'POST', { action } ) );
	const w = status.warmer;
	const last = status.last;
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Purgas y recalentado' ) }</CardTitle>
				<CardDescription>{ __( 'El origen se purga al instante; el edge y el recalentado, en lotes cada 30 segundos.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<dl className="itb:m-0 itb:mb-3">
					<KeyValue label={ __( 'Pendiente' ) }>
						{ status.queue.all ? __( 'Purga completa' ) : `${ status.queue.tags } ${ __( 'tags' ) } · ${ status.queue.urls } URLs` }
					</KeyValue>
					<KeyValue label={ __( 'Última sincronización' ) }>
						{ typeof last.at === 'number' && last.at > 0 ? `${ formatDate( last.at, config.locale ) } · ${ last.all ? __( 'todo' ) : `${ last.tags ?? 0 } ${ __( 'tags' ) }, ${ last.urls ?? 0 } URLs` }` : '—' }
					</KeyValue>
					<KeyValue label={ __( 'En cola para recalentar' ) }>{ status.queue.warm }</KeyValue>
					<KeyValue label={ __( 'Recalentadas' ) }>
						{ w.warmed } { w.errors > 0 && <Badge tone="amber">{ `${ w.errors } ${ __( 'con error' ) }` }</Badge> } { w.avg_ms > 0 && <span className="itb:text-zinc-500">· { w.avg_ms } ms</span> } { w.mobile && <span className="itb:text-zinc-500">· { __( 'escritorio y móvil' ) }</span> } { ( w.replayed ?? 0 ) > 0 && <span className="itb:text-zinc-500" title={ __( 'La página creó una cookie de variación (por ejemplo, la tienda): se volvió a pedir con esa cookie para que la caché guarde su copia.' ) }>· { `${ w.replayed } ${ __( 'repetidas con cookies de variación' ) }` }</span> }
					</KeyValue>
					{ w.paused_at > 0 && (
						<KeyValue label={ __( 'Pausado por carga' ) }>
							{ formatDate( w.paused_at, config.locale ) } · { w.load.toFixed( 2 ) }
						</KeyValue>
					) }
				</dl>
				<div className="itb:flex itb:flex-wrap itb:gap-2">
					<Button size="sm" variant="outline" disabled={ ! status.enabled || warm.isPending } onClick={ () => warm.mutate( 'seed', { onSuccess: onDone } ) }>
						<Flame aria-hidden />
						{ __( 'Recalentar todo el sitio' ) }
					</Button>
					<Button size="sm" variant="ghost" disabled={ status.queue.warm === 0 || warm.isPending } onClick={ () => warm.mutate( 'stop', { onSuccess: onDone } ) }>
						<Square aria-hidden />
						{ __( 'Detener' ) }
					</Button>
				</div>
				{ status.sitemaps.length > 0 && <p className="itb:mt-2 itb:text-xs itb:text-zinc-500">{ `${ __( 'Sitemap' ) }: ${ status.sitemaps.join( ', ' ) }` }</p> }
				{ warm.error && <Notice level="error" className="itb:mt-3">{ warm.error.message }</Notice> }
			</CardContent>
		</Card>
	);
}

function PurgeCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const [ type, setType ] = useState<'url' | 'tag' | 'all'>( 'url' );
	const [ value, setValue ] = useState( '' );
	const [ confirmAll, setConfirmAll ] = useState( false );
	const purge = useAction( ( vars: { type: string; value: string; confirm?: boolean } ) => api<CacheStatus>( 'cache/purge', 'POST', vars ) );
	const run = () => {
		if ( type === 'all' ) {
			setConfirmAll( true );
			return;
		}
		purge.mutate( { type, value }, { onSuccess: onDone } );
	};
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Purga manual' ) }</CardTitle>
				<CardDescription>{ __( 'Purga el plugin de caché y, si está conectado, el edge. Lo purgado se recalienta. También desde la barra de WordPress: «Turbo → Purgar esta página» o «Purgar toda la caché».' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<div className="itb:flex itb:flex-wrap itb:gap-2">
					<Select className="itb:w-28" value={ type } onChange={ ( e ) => setType( e.target.value as 'url' | 'tag' | 'all' ) } aria-label={ __( 'Tipo de purga' ) }>
						<option value="url">URL</option>
						<option value="tag">Tag</option>
						<option value="all">{ __( 'Todo' ) }</option>
					</Select>
					{ type !== 'all' && (
						<Input
							className="itb:min-w-0 itb:flex-1"
							value={ value }
							onChange={ ( e ) => setValue( e.target.value ) }
							placeholder={ type === 'url' ? config.adminUrl.replace( /wp-admin\/?$/, '' ) + '…' : 'p-123, t-45, home, shop' }
							aria-label={ __( 'Qué purgar' ) }
						/>
					) }
					<Button size="sm" className="itb:h-9" variant={ type === 'all' ? 'destructive' : 'default' } disabled={ ( type === 'tag' && ! status.enabled ) || purge.isPending || ( type !== 'all' && value.trim() === '' ) } onClick={ run }>
						<Trash2 aria-hidden />
						{ __( 'Purgar' ) }
					</Button>
				</div>
				{ purge.isSuccess && <Notice level="success" className="itb:mt-3">{ __( 'Purgado. El recalentado sigue en segundo plano.' ) }</Notice> }
				{ purge.error && <Notice level="error" className="itb:mt-3">{ purge.error.message }</Notice> }
			</CardContent>
			<ConfirmDialog
				open={ confirmAll }
				onOpenChange={ setConfirmAll }
				title={ __( '¿Purgar toda la caché?' ) }
				description={ __( 'Todas las páginas se vuelven a generar en PHP hasta que el recalentado las llene de nuevo. En un sitio con tráfico, la carga del servidor sube durante unos minutos.' ) }
				confirmLabel={ __( 'Purgar todo' ) }
				destructive
				pending={ purge.isPending }
				onConfirm={ () => purge.mutate( { type: 'all', value: '', confirm: true }, { onSuccess: onDone, onSettled: () => setConfirmAll( false ) } ) }
			/>
		</Card>
	);
}

const VARNISH_VIA: Record<string, string> = { 'proxy-cache-purge': 'Proxy Cache Purge', breeze: 'Breeze', direct: __( 'Imagina Turbo, directo' ) };

/**
 * Varnish y nginx delante de WordPress (0.24.0): se purgan junto con el plugin de caché y Cloudflare.
 */
function ServerCacheCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const server = status.server_cache;
	const [ form, setForm ] = useState<ServerCacheSettings>( server.settings );
	const [ test, setTest ] = useState<ServerTestResult | null>( null );
	useEffect( () => setForm( server.settings ), [ server.settings ] );
	const dirty = JSON.stringify( form ) !== JSON.stringify( server.settings );
	const save = useAction( () => api<CacheStatus>( 'cache/settings', 'PUT', { server: form } ) );
	const detect = useAction( () => api<CacheStatus>( 'cache/server/detect', 'POST' ) );
	const probe = useAction( () => api<ServerTestResult>( 'cache/server/test', 'POST', { address: form.varnish_address } ) );
	const d = server.detect;
	const varnishNote =
		form.varnish === 'off'
			? __( 'No se coordina.' )
			: form.varnish === 'direct'
			? __( 'Imagina Turbo envía PURGE a esta dirección (VCL compatible con Proxy Cache Purge: PURGE y X-Purge-Method).' )
			: server.resolved.varnish
			? `${ __( 'Se coordina con' ) } ${ VARNISH_VIA[ server.resolved.varnish ] }.`
			: __( 'Sin Proxy Cache Purge ni Breeze activos: no se coordina. Instala el plugin que recomiende tu hosting o usa el modo directo.' );
	const nginxNote =
		form.nginx === 'off'
			? __( 'No se coordina.' )
			: server.resolved.nginx
			? __( 'Se coordina con Nginx Helper.' )
			: __( 'Sin Nginx Helper activo: no se coordina. Para purgar la caché de nginx desde WordPress, instala y configura Nginx Helper (rtCamp).' );
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Caché del servidor (Varnish y nginx)' ) }</CardTitle>
				<CardDescription>{ __( 'Si delante de WordPress hay Varnish o la caché de nginx, Imagina Turbo la purga junto con el plugin de caché, antes que Cloudflare, y le dice qué páginas no guardar (carrito, exclusiones).' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-4 itb:text-[13px]">
				<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-3">
					<Button size="sm" variant="outline" disabled={ detect.isPending } onClick={ () => detect.mutate( undefined, { onSuccess: onDone } ) }>
						<Search aria-hidden />
						{ detect.isPending ? __( 'Revisando…' ) : __( 'Detectar' ) }
					</Button>
					<span className="itb:text-zinc-600">
						{ ! d && __( 'Revisa las cabeceras de la portada para ver qué caché responde delante de PHP.' ) }
						{ d && d.error && `${ __( 'No se pudo revisar:' ) } ${ d.error }` }
						{ d && ! d.error && ( d.varnish || d.nginx ) && `${ __( 'Detectado:' ) } ${ [ d.varnish ? 'Varnish' : '', d.nginx ? __( 'caché de nginx' ) : '' ].filter( Boolean ).join( ' + ' ) } (${ formatDate( d.at, config.locale ) })` }
						{ d && ! d.error && ! d.varnish && ! d.nginx && `${ __( 'No se ve Varnish ni caché de nginx delante de PHP' ) } (${ formatDate( d.at, config.locale ) }).` }
					</span>
				</div>
				{ d && Object.keys( d.headers ).length > 0 && (
					<details className="itb:text-xs">
						<summary className="itb:cursor-pointer itb:text-zinc-600">{ __( 'Cabeceras de la portada' ) }</summary>
						<dl className="itb:m-0 itb:mt-1">
							{ Object.entries( d.headers ).map( ( [ k, v ] ) => (
								<KeyValue key={ k } label={ k }>
									<code className="itb:text-xs">{ v }</code>
								</KeyValue>
							) ) }
						</dl>
					</details>
				) }
				<div className="itb:grid itb:gap-4 itb:md:grid-cols-2">
					<div className="itb:flex itb:min-w-0 itb:flex-col itb:gap-2">
						<label className="itb:flex itb:flex-col itb:gap-1">
							<span className="itb:font-medium">Varnish</span>
							<Select value={ form.varnish } onChange={ ( e ) => setForm( { ...form, varnish: e.target.value as ServerCacheSettings[ 'varnish' ] } ) }>
								<option value="auto">{ __( 'Automático (con Proxy Cache Purge o Breeze)' ) }</option>
								<option value="direct">{ __( 'Directo (Imagina Turbo envía PURGE)' ) }</option>
								<option value="off">{ __( 'No coordinar' ) }</option>
							</Select>
						</label>
						<span className="itb:text-xs itb:text-zinc-500">{ varnishNote }</span>
						{ form.varnish === 'direct' && (
							<div className="itb:flex itb:flex-col itb:gap-1">
								<span className="itb:text-xs itb:font-medium">{ __( 'Dirección de Varnish (IP y puerto)' ) }</span>
								<div className="itb:flex itb:gap-2">
									<Input value={ form.varnish_address } onChange={ ( e ) => setForm( { ...form, varnish_address: e.target.value } ) } placeholder="127.0.0.1:6081" aria-label={ __( 'Dirección de Varnish' ) } />
									<Button size="sm" className="itb:h-9" variant="outline" disabled={ probe.isPending || form.varnish_address.trim() === '' } onClick={ () => probe.mutate( undefined, { onSuccess: setTest } ) }>
										{ probe.isPending ? __( 'Probando…' ) : __( 'Probar' ) }
									</Button>
								</div>
								<span className="itb:text-xs itb:text-zinc-500">{ __( 'La prueba purga solo la portada. Las peticiones van directo al servidor, sin pasar por Cloudflare.' ) }</span>
								{ test && <Notice level={ test.ok ? 'success' : 'warning' }>{ `${ test.message }${ test.status ? ` (HTTP ${ test.status })` : '' }` }</Notice> }
								{ probe.error && <Notice level="error">{ probe.error.message }</Notice> }
							</div>
						) }
					</div>
					<div className="itb:flex itb:min-w-0 itb:flex-col itb:gap-2">
						<label className="itb:flex itb:flex-col itb:gap-1">
							<span className="itb:font-medium">{ __( 'Caché de nginx (FastCGI o Redis)' ) }</span>
							<Select value={ form.nginx } onChange={ ( e ) => setForm( { ...form, nginx: e.target.value as ServerCacheSettings[ 'nginx' ] } ) }>
								<option value="auto">{ __( 'Automático (con Nginx Helper)' ) }</option>
								<option value="off">{ __( 'No coordinar' ) }</option>
							</Select>
						</label>
						<span className="itb:text-xs itb:text-zinc-500">{ nginxNote }</span>
					</div>
				</div>
				{ server.warnings.map( ( w ) => (
					<Notice key={ w } level="warning">
						{ w }
					</Notice>
				) ) }
				<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-3">
					<Button size="sm" disabled={ ! dirty || save.isPending } onClick={ () => save.mutate( undefined, { onSuccess: onDone } ) }>
						{ save.isPending ? __( 'Guardando…' ) : __( 'Guardar' ) }
					</Button>
					{ dirty && <span className="itb:text-xs itb:text-amber-700">{ __( 'Hay cambios sin guardar.' ) }</span> }
					{ ! status.enabled && <span className="itb:text-xs itb:text-zinc-500">{ __( 'Las purgas automáticas necesitan el coordinador de caché activo; la purga manual funciona igual.' ) }</span> }
				</div>
				{ ( save.error || detect.error ) && <Notice level="error">{ ( save.error ?? detect.error )?.message }</Notice> }
			</CardContent>
		</Card>
	);
}

const TTL_NAMES: Record<number, string> = { 86400: __( '1 día' ), 604800: __( '7 días' ), 2592000: __( '30 días' ), 31536000: __( '1 año' ) };

const listOf = ( text: string ): string[] =>
	text
		.split( /[\n,]+/ )
		.map( ( l ) => l.trim() )
		.filter( Boolean );

/**
 * Exclusiones manuales (0.23.0): rutas y cookies que nunca se cachean y cuánto guarda el edge los estáticos.
 */
function ExclusionsCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const custom = status.settings.custom;
	const [ paths, setPaths ] = useState( custom.bypass_paths.join( '\n' ) );
	const [ cookies, setCookies ] = useState( custom.bypass_cookies.join( '\n' ) );
	const [ ttl, setTtl ] = useState( custom.static_ttl );
	useEffect( () => {
		setPaths( custom.bypass_paths.join( '\n' ) );
		setCookies( custom.bypass_cookies.join( '\n' ) );
		setTtl( custom.static_ttl );
	}, [ custom ] );
	const next = { bypass_paths: listOf( paths ), bypass_cookies: listOf( cookies ), static_ttl: ttl };
	const dirty = JSON.stringify( next ) !== JSON.stringify( custom );
	const save = useAction( () => api<CacheStatus>( 'cache/settings', 'PUT', { custom: next } ) );
	const adapter = status.adapter.id === 'litespeed' ? 'LiteSpeed Cache → Caché → Excluir («Do Not Cache Cookies»)' : status.adapter.id === 'wp-rocket' ? 'WP Rocket → Reglas avanzadas («Never Cache Cookies»)' : '';
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Exclusiones' ) }</CardTitle>
				<CardDescription>{ __( 'Páginas que nunca se guardan en caché, ni en el servidor ni en Cloudflare, y cuánto tiempo guarda Cloudflare los archivos estáticos.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:grid itb:gap-4 itb:text-[13px] itb:md:grid-cols-3">
				<label className="itb:flex itb:min-w-0 itb:flex-col itb:gap-1">
					<span className="itb:font-medium">{ __( 'Rutas (una por línea)' ) }</span>
					<Textarea className="itb:min-h-24 itb:font-mono itb:text-xs" value={ paths } onChange={ ( e ) => setPaths( e.target.value ) } placeholder={ '/cotizador\n/precios-mayoristas' } />
					<span className="itb:text-xs itb:text-zinc-500">{ `${ __( 'Tal como se ven en la URL; incluye todo lo que hay debajo. Al guardar se purgan. Máximo' ) } ${ status.custom_options.max_paths }.` }</span>
				</label>
				<label className="itb:flex itb:min-w-0 itb:flex-col itb:gap-1">
					<span className="itb:font-medium">{ __( 'Cookies (una por línea)' ) }</span>
					<Textarea className="itb:min-h-24 itb:font-mono itb:text-xs" value={ cookies } onChange={ ( e ) => setCookies( e.target.value ) } placeholder="mi_plugin_sesion" />
					<span className="itb:text-xs itb:text-zinc-500">
						{ `${ __( 'Quien tenga una cookie que empiece así no recibe páginas de Cloudflare ni guarda la suya. Máximo' ) } ${ status.custom_options.max_cookies }.` }
						{ adapter && ` ${ __( 'Agrégala también en' ) } ${ adapter }: ${ __( 'el servidor puede tener una copia guardada de antes.' ) }` }
					</span>
				</label>
				<label className="itb:flex itb:min-w-0 itb:flex-col itb:gap-1">
					<span className="itb:font-medium">{ __( 'Estáticos en Cloudflare' ) }</span>
					<Select value={ ttl } onChange={ ( e ) => setTtl( Number( e.target.value ) ) }>
						{ status.custom_options.static_ttls.map( ( t ) => (
							<option key={ t } value={ t }>
								{ `${ TTL_NAMES[ t ] ?? `${ t } s` }${ t === 2592000 ? ` (${ __( 'recomendado' ) })` : '' }` }
							</option>
						) ) }
					</Select>
					<span className="itb:text-xs itb:text-zinc-500">{ __( 'CSS, JS, imágenes y fuentes. Se aplica en la pantalla Cloudflare (regla «Caché de assets estáticos»).' ) }</span>
				</label>
				<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-3 itb:md:col-span-3">
					<Button size="sm" disabled={ ! dirty || save.isPending } onClick={ () => save.mutate( undefined, { onSuccess: onDone } ) }>
						{ save.isPending ? __( 'Guardando…' ) : __( 'Guardar exclusiones' ) }
					</Button>
					{ dirty && <span className="itb:text-xs itb:text-amber-700">{ __( 'Hay cambios sin guardar.' ) }</span> }
					{ ! status.enabled && <span className="itb:text-xs itb:text-zinc-500">{ __( 'Las exclusiones funcionan con el coordinador de caché activo.' ) }</span> }
				</div>
				{ save.error && <Notice level="error" className="itb:md:col-span-3">{ save.error.message }</Notice> }
			</CardContent>
		</Card>
	);
}

const fragmentResult = ( r: FragmentPageResult[ 'result' ] ): { tone: 'green' | 'amber' | 'red' | 'neutral'; label: string } =>
	( {
		ok: { tone: 'green' as const, label: __( 'Igual' ) },
		no_menus: { tone: 'neutral' as const, label: __( 'Sin menús' ) },
		partial: { tone: 'amber' as const, label: __( 'Incompleta' ) },
		different: { tone: 'red' as const, label: __( 'Distinta' ) },
		no_stats: { tone: 'amber' as const, label: __( 'Sin datos' ) },
		error: { tone: 'red' as const, label: __( 'Error' ) },
	} )[ r ];

function FragmentsCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const [ confirm, setConfirm ] = useState( false );
	const save = useAction( ( vars: { fragments: boolean; confirm?: boolean } ) => api<CacheStatus>( 'cache/settings', 'PUT', vars ) );
	const verify = useAction( () => api<CacheStatus>( 'cache/fragments/verify', 'POST' ) );
	const last = status.fragments.verify;
	const toggle = ( on: boolean, withConfirm = false ) =>
		save.mutate( { fragments: on, confirm: withConfirm }, {
			onSuccess: onDone,
			onError: ( e ) => {
				if ( e instanceof ApiError && e.status === 428 ) {
					setConfirm( true );
				}
			},
			onSettled: () => withConfirm && setConfirm( false ),
		} );
	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:gap-2">
					<CardTitle>{ __( 'Caché de fragmentos' ) }</CardTitle>
					<Badge tone="amber">{ __( 'Moderado' ) }</Badge>
				</div>
				<CardDescription>
					{ __( 'Para las páginas que el plugin de caché no guarda (carrito, cuenta, visitantes con sesión, la primera visita tras una purga): los menús no se vuelven a renderizar en cada página, y lo que su render encolaba (CSS y JS de Elementor y del tema) se vuelve a encolar. Las respuestas AJAX de solo render del tema (megamenús y carruseles de WoodMart) se sirven antes de cargar los plugins. Cualquier cambio de contenido, menús, stock o tema las invalida. Necesita caché de objetos persistente.' ) }
				</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				{ ! status.fragments.available && <Notice level="warning">{ __( 'El sitio no tiene caché de objetos persistente (Redis o Memcached): la caché de fragmentos no haría nada.' ) }</Notice> }
				{ ! status.enabled && <Notice level="info">{ __( 'Activa primero el coordinador de caché.' ) }</Notice> }
				<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<span>
						<span className="itb:font-medium">{ __( 'Activar la caché de fragmentos' ) }</span>
						<span className="itb:block itb:text-xs itb:text-zinc-500">
							{ status.fragments.ajax.length > 0 ? `${ __( 'AJAX del tema:' ) } ${ status.fragments.ajax.join( ', ' ) }` : __( 'Sin acciones AJAX conocidas para este tema: solo menús.' ) }
						</span>
					</span>
					<Switch checked={ status.settings.fragments } disabled={ save.isPending || ! status.enabled || ! status.fragments.available } onCheckedChange={ ( v ) => toggle( v ) } aria-label={ __( 'Activar la caché de fragmentos' ) } />
				</label>
				<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-2">
					<Button size="sm" variant="outline" disabled={ verify.isPending || ! status.enabled || ! status.fragments.available } onClick={ () => verify.mutate( undefined, { onSuccess: onDone } ) }>
						<RefreshCw className={ verify.isPending ? 'itb:animate-spin' : '' } aria-hidden />
						{ verify.isPending ? __( 'Verificando… (unos segundos por página)' ) : __( 'Verificar' ) }
					</Button>
					<span className="itb:text-xs itb:text-zinc-500">{ __( 'Pide cada página de muestra renderizada de cero y desde la caché de fragmentos, como visitante anónimo, y las compara.' ) }</span>
				</div>
				{ last && (
					<div className="itb:flex itb:flex-col itb:gap-2">
						<Notice level={ last.pass ? 'success' : 'warning' }>
							{ last.pass ? __( 'Verificación aprobada: las páginas son iguales con y sin la caché de fragmentos.' ) : last.error || __( 'La verificación no pasó: revisa las páginas marcadas.' ) }
							{ ` (${ formatDate( last.at, config.locale ) })` }
						</Notice>
						{ last.pages.map( ( p ) => {
							const r = fragmentResult( p.result );
							return (
								<div key={ p.path } className="itb:flex itb:flex-wrap itb:items-center itb:justify-between itb:gap-2 itb:rounded-md itb:border itb:border-zinc-200 itb:px-3 itb:py-2">
									<span className="itb:min-w-0">
										<span className="itb:font-mono itb:text-xs">{ p.path }</span>
										<span className="itb:block itb:text-xs itb:text-zinc-500">
											{ `${ p.stores } ${ __( 'menús guardados' ) } · ${ p.hits } ${ __( 'servidos desde la caché' ) }` }
											{ p.diff ? ` · ${ p.diff }` : '' }
										</span>
									</span>
									<Badge tone={ r.tone }>{ r.label }</Badge>
								</div>
							);
						} ) }
					</div>
				) }
				{ save.error && ! ( save.error instanceof ApiError && save.error.status === 428 ) && <Notice level="error">{ save.error.message }</Notice> }
				{ verify.error && <Notice level="error">{ verify.error.message }</Notice> }
			</CardContent>
			<ConfirmDialog
				open={ confirm }
				onOpenChange={ setConfirm }
				title={ __( '¿Activar sin verificación?' ) }
				description={ __( 'No hay una verificación aprobada en los últimos 7 días. Revisa los menús, el carrito y la cuenta después de activarla; se apaga desde aquí mismo.' ) }
				confirmLabel={ __( 'Activar' ) }
				pending={ save.isPending }
				onConfirm={ () => toggle( true, true ) }
			/>
		</Card>
	);
}

function VariantsCard( { status, onDone }: { status: CacheStatus; onDone: ( s: CacheStatus ) => void } ) {
	const save = useAction( ( vars: { edge_variants: boolean } ) => api<CacheStatus>( 'cache/settings', 'PUT', vars ) );
	const exact = status.vary_cookies.filter( ( c ) => /^[A-Za-z0-9_\-.]{2,80}$/.test( c ) );
	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:gap-2">
					<CardTitle>{ __( 'Variantes por cookie en el edge' ) }</CardTitle>
					<Badge tone="amber">{ __( 'Moderado' ) }</Badge>
				</div>
				<CardDescription>
					{ __( 'Los plugins activos declaran cookies que cambian la página (moneda, idioma, tienda o el aviso de cookies aceptado). Hoy, quien las tiene no recibe el HTML desde el edge: lo pide al servidor, donde el plugin de caché le da su propia copia. Con esta opción, Cloudflare guarda una copia por cada combinación de valores (una Transform Rule escribe la cabecera X-Itb-Variant y la regla del HTML la usa en la llave). Gratis en todos los planes, sin Worker. Al cambiarla se purga todo.' ) }
				</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				<p className="itb:font-mono itb:text-xs">{ status.vary_cookies.join( ', ' ) }</p>
				{ exact.length < status.vary_cookies.length && <Notice level="info">{ __( 'Las cookies con nombre variable (terminan en *) siguen impidiendo la caché en el edge: una regla de Cloudflare no puede leerlas.' ) }</Notice> }
				<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<span>
						<span className="itb:font-medium">{ __( 'Guardar variantes en el edge' ) }</span>
						<span className="itb:block itb:text-xs itb:text-zinc-500">{ __( 'Después aplica en Cloudflare el plan: la regla «Variantes por cookie en el edge» y la del HTML actualizada. Necesita el modo «Emitir cabeceras para el edge».' ) }</span>
					</span>
					<Switch checked={ status.settings.edge_variants } disabled={ save.isPending || ! status.enabled || exact.length === 0 } onCheckedChange={ ( v ) => save.mutate( { edge_variants: v }, { onSuccess: onDone } ) } aria-label={ __( 'Guardar variantes en el edge' ) } />
				</label>
				{ status.settings.edge_variants && status.settings.mode !== 'headers' && <Notice level="warning">{ __( 'Sin el modo «Emitir cabeceras para el edge» no hay caché del HTML en Cloudflare y las variantes no se usan.' ) }</Notice> }
				{ save.error && <Notice level="error">{ save.error.message }</Notice> }
			</CardContent>
		</Card>
	);
}

function InspectCard() {
	const [ url, setUrl ] = useState( config.adminUrl.replace( /wp-admin\/?$/, '' ) );
	const inspect = useAction( ( target: string ) => api<InspectResult>( 'cache/inspect', 'POST', { url: target } ) );
	const r = inspect.data;
	const edge = r?.headers[ 'cloudflare-cdn-cache-control' ];
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Probar una URL' ) }</CardTitle>
				<CardDescription>{ __( 'Pide la URL como visitante anónimo desde el propio servidor y muestra las cabeceras de caché que salen del origen.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<form
					className="itb:flex itb:flex-wrap itb:gap-2"
					onSubmit={ ( e ) => {
						e.preventDefault();
						inspect.mutate( url );
					} }
				>
					<Input className="itb:min-w-0 itb:flex-1" value={ url } onChange={ ( e ) => setUrl( e.target.value ) } aria-label="URL" />
					<Button type="submit" size="sm" className="itb:h-9" variant="outline" disabled={ inspect.isPending }>
						<Search aria-hidden />
						{ inspect.isPending ? __( 'Probando…' ) : __( 'Probar' ) }
					</Button>
				</form>
				{ inspect.error && <Notice level="error" className="itb:mt-3">{ inspect.error instanceof ApiError ? inspect.error.message : String( inspect.error ) }</Notice> }
				{ r && (
					<div className="itb:mt-3 itb:flex itb:flex-col itb:gap-2">
						<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-2 itb:text-[13px]">
							<Badge>{ r.status }</Badge>
							{ edge === undefined ? (
								<Badge>{ __( 'Sin cabecera para el edge' ) }</Badge>
							) : edge.includes( 'no-store' ) ? (
								<Badge tone="amber">{ __( 'El edge no la guarda' ) }</Badge>
							) : (
								<Badge tone="green">{ __( 'El edge la puede guardar' ) }</Badge>
							) }
							{ r.cookies.length > 0 && <Badge tone="red">{ `Set-Cookie: ${ r.cookies.join( ', ' ) }` }</Badge> }
						</div>
						<dl className="itb:m-0">
							{ Object.entries( r.headers ).map( ( [ name, value ] ) => (
								<KeyValue key={ name } label={ name }>
									<code className="itb:text-xs itb:break-all">{ value }</code>
								</KeyValue>
							) ) }
						</dl>
						<p className="itb:m-0 itb:text-xs itb:text-zinc-500">
							<Play className="itb:inline itb:size-3" aria-hidden /> { __( 'Cloudflare quita Cache-Tag y Cloudflare-CDN-Cache-Control antes de responder al visitante: aquí se ven porque la petición va directa al origen.' ) }
						</p>
					</div>
				) }
			</CardContent>
		</Card>
	);
}
