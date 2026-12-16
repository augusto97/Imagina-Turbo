import { useQuery, useQueryClient } from '@tanstack/react-query';
import { RefreshCw, Sparkles } from 'lucide-react';
import { useEffect, useState } from 'react';
import { KeyValue, PageHeader } from '@/components/common';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/dialog';
import { Notice, Skeleton } from '@/components/ui/feedback';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { ApiError, api } from '@/lib/api';
import { config } from '@/lib/config';
import { __ } from '@/lib/i18n';
import { useAction } from '@/lib/queries';
import type { BudgetMetric, Budgets, LazyDocument, LazyRenderRule, NavigationSettings, NavigationStatus, RumInsightsData, RumReportData, RumVitals } from '@/lib/types';
import { formatDate } from '@/lib/utils';

const ms = ( v: number | null ) => ( v === null ? '—' : v >= 1000 ? `${ ( v / 1000 ).toFixed( 2 ) } s` : `${ v } ms` );
const pct = ( v: number | null ) => ( v === null ? '—' : `${ v } %` );

// Umbrales "bueno" de Core Web Vitals (web.dev): LCP 2,5 s, INP 200 ms, CLS 0,1.
const tone = ( v: number | null, good: number, poor: number ): 'neutral' | 'green' | 'amber' | 'red' => ( v === null ? 'neutral' : v <= good ? 'green' : v <= poor ? 'amber' : 'red' );

// Tiempos de Chrome 143+ (escritorio) y de 2025–2026 (móvil); otros navegadores usan el respaldo.
const EAGERNESS_HELP_TEXT = (): Record<NavigationSettings[ 'spec_eagerness' ], string> => ( {
	conservative: __( 'Chrome precarga al pulsar o tocar el enlace.' ),
	moderate: __( 'Escritorio: tras 200 ms con el cursor encima. Móvil: los enlaces en pantalla, 500 ms después de dejar de desplazarse.' ),
	eager: __( 'Escritorio: tras 10 ms con el cursor encima. Móvil: 50 ms después de que el enlace aparece en pantalla. Precarga más páginas que nadie abre.' ),
} );

export function Navigation() {
	const { data, isLoading, error, isFetching, refetch } = useQuery( { queryKey: [ 'navigation' ], queryFn: () => api<NavigationStatus>( 'navigation/status' ) } );
	return (
		<>
			<PageHeader
				title={ __( 'Navegación' ) }
				description={ __( 'Speculation Rules (prefetch y, si lo activas, prerender), prefetch predictivo desde el RUM, bfcache, View Transitions y la imagen LCP de cada plantilla. Métricas de visitantes reales, muestreadas y sin datos personales.' ) }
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
					{ ! data.permalink && <Notice level="warning">{ __( 'Sin enlaces permanentes, WordPress no especula ninguna navegación.' ) }</Notice> }
					{ data.prefetch_probe === 'refused' && data.settings.spec_mode === 'prefetch' && (
						<Notice level="warning">
							{ __( 'Cloudflare rechaza las precargas (responde 503 a las peticiones con Sec-Purpose: prefetch): Speed Brain está activo y el HTML no se guarda en el edge. Así ninguna navegación sale precargada. Desactiva Speed Brain en Cloudflare → Velocidad → Optimización → Contenido, activa la caché de HTML en Cloudflare, o cambia el modo a prerender (Cloudflare sí lo deja pasar).' ) }
						</Notice>
					) }
					<div className="itb:grid itb:gap-4 itb:lg:grid-cols-2 itb:*:min-w-0">
						<SettingsCard status={ data } />
						<SummaryCard report={ data.report } status={ data } />
					</div>
					<LazyRenderCard status={ data } />
					<LazyElementsCard status={ data } />
					<BudgetsCard status={ data } />
					<VitalsCard report={ data.report } />
					<TtfbCard report={ data.report } />
					<BrowsersCard report={ data.report } />
					<div className="itb:grid itb:gap-4 itb:lg:grid-cols-2 itb:*:min-w-0">
						<InsightsCard insights={ data.insights } report={ data.report } />
						<BfcacheCard status={ data } />
					</div>
				</div>
			) }
		</>
	);
}

function Toggle( { label, help, checked, onChange }: { label: string; help: string; checked: boolean; onChange: ( v: boolean ) => void } ) {
	return (
		<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
			<span>
				<span className="itb:font-medium">{ label }</span>
				<span className="itb:block itb:text-xs itb:text-zinc-500">{ help }</span>
			</span>
			<Switch checked={ checked } onCheckedChange={ onChange } aria-label={ label } />
		</label>
	);
}

function SettingsCard( { status }: { status: NavigationStatus } ) {
	const client = useQueryClient();
	const [ values, setValues ] = useState<NavigationSettings>( status.settings );
	const [ confirm, setConfirm ] = useState( false );
	useEffect( () => setValues( status.settings ), [ status ] );
	const save = useAction( ( withConfirm: boolean ) => api<NavigationStatus>( 'navigation/settings', 'PUT', { ...values, confirm: withConfirm } ) );
	const set = <K extends keyof NavigationSettings>( key: K, value: NavigationSettings[ K ] ) => setValues( { ...values, [ key ]: value } );
	const [ fontsText, setFontsText ] = useState( ( status.settings.fonts_manual ?? [] ).join( '\n' ) );
	const submit = ( withConfirm: boolean ) =>
		save.mutate( withConfirm, {
			onSuccess: ( s ) => client.setQueryData( [ 'navigation' ], s ),
			onError: ( e ) => {
				if ( e instanceof ApiError && e.status === 428 ) {
					setConfirm( true );
				}
			},
			onSettled: () => withConfirm && setConfirm( false ),
		} );
	const off = Object.entries( status.modules ).filter( ( [ , m ] ) => ! m.enabled );
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Ajustes' ) }</CardTitle>
				<CardDescription>{ status.core_api ? __( 'Usa la API de Speculation Rules del core de WordPress.' ) : __( 'WordPress anterior a 6.8: Imagina Turbo imprime las reglas.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				{ off.length > 0 && <Notice level="info">{ `${ __( 'Módulos apagados:' ) } ${ off.map( ( [ id, m ] ) => ( m.forced_off ? `${ id } (${ m.forced_off })` : id ) ).join( ', ' ) }` }</Notice> }
				{ status.rocket?.preload_links && status.modules.speculation.enabled && <Notice level="info">{ __( 'WP Rocket también precarga enlaces con su propio script: desactiva WP Rocket → Preload → «Enable link preloading». Speculation Rules lo hace sin script.' ) }</Notice> }
				<div className="itb:grid itb:gap-3 itb:sm:grid-cols-2">
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:font-medium">{ __( 'Modo' ) }</span>
						<Select value={ values.spec_mode } onChange={ ( e ) => set( 'spec_mode', e.target.value as NavigationSettings[ 'spec_mode' ] ) }>
							<option value="prefetch">{ __( 'Prefetch (seguro)' ) }</option>
							<option value="prerender">{ __( 'Prerender (moderado)' ) }</option>
						</Select>
					</label>
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:font-medium">{ __( 'Anticipación' ) }</span>
						<Select value={ values.spec_eagerness } onChange={ ( e ) => set( 'spec_eagerness', e.target.value as NavigationSettings[ 'spec_eagerness' ] ) }>
							<option value="conservative">{ __( 'Al pulsar (conservadora)' ) }</option>
							<option value="moderate">{ __( 'Al pasar el cursor (moderada)' ) }</option>
							<option value="eager">{ __( 'Al rozar el enlace (alta)' ) }</option>
						</Select>
						<span className="itb:text-xs itb:text-zinc-500">{ EAGERNESS_HELP_TEXT()[ values.spec_eagerness ] }</span>
					</label>
				</div>
				<Toggle label={ __( 'Prefetch predictivo' ) } help={ __( 'Precarga las 2–4 páginas que los visitantes abren después desde cada plantilla (RUM, recalculado cada día).' ) } checked={ values.spec_predictive } onChange={ ( v ) => set( 'spec_predictive', v ) } />
				<Toggle label={ __( 'Respaldo para Safari y Firefox' ) } help={ __( 'Script de 1,4 KB que precarga al tocar o pulsar, solo en navegadores sin Speculation Rules.' ) } checked={ values.spec_fallback } onChange={ ( v ) => set( 'spec_fallback', v ) } />
				<Toggle label={ __( 'View Transitions' ) } help={ __( 'Transición suave entre páginas del mismo sitio (Chrome y Safari recientes). Cambia cómo se ve la navegación: revísala.' ) } checked={ values.view_transitions } onChange={ ( v ) => set( 'view_transitions', v ) } />
				<Toggle label={ __( 'Prioridad de la imagen LCP' ) } help={ __( 'La imagen principal (la que mide el RUM, la del producto y los primeros productos de un listado) se descarga desde el HTML, sin esperar al lazy load ni a la reescritura de WebP por JavaScript.' ) } checked={ values.hints_lcp } onChange={ ( v ) => set( 'hints_lcp', v ) } />
				{ status.rocket?.lcp && values.hints_lcp && <Notice level="info">{ __( 'WP Rocket optimiza la imagen LCP (above the fold): la precarga la pone él y la de Imagina Turbo se aparta, para no bajar dos archivos. La imagen sigue sin lazy load y con prioridad alta.' ) }</Notice> }
				<Toggle label={ __( 'Precarga de fuentes' ) } help={ __( 'Precarga las fuentes del propio sitio que el RUM ve pedir en el primer render de cada plantilla (hasta 2). Llegan antes y el texto no salta al cambiar de fuente. Las de Google Fonts no: actívalas en local en el tema o el constructor.' ) } checked={ values.hints_fonts } onChange={ ( v ) => set( 'hints_fonts', v ) } />
				{ status.rocket?.fonts && values.hints_fonts && <Notice level="info">{ __( '«Preload fonts» de WP Rocket está activo: las fuentes del primer render las precarga él. Imagina Turbo solo precarga las que escribas abajo.' ) }</Notice> }
				<label className="itb:flex itb:flex-col itb:gap-1">
					<span className="itb:font-medium">{ __( 'Fuentes a precargar en todo el sitio' ) }</span>
					<span className="itb:text-xs itb:text-zinc-500">{ __( 'Hasta 3, una por línea: URL o ruta de un archivo de fuente del propio sitio (woff2, woff, ttf u otf). Úsalo para la fuente del texto principal y la de íconos sin esperar al RUM; van antes que las que decide el RUM.' ) }</span>
					<Textarea
						rows={ 3 }
						value={ fontsText }
						placeholder="/wp-content/uploads/woodmart/google-fonts/fonts/worksans-….woff2"
						onChange={ ( e ) => {
							setFontsText( e.target.value );
							set( 'fonts_manual', e.target.value.split( /\n/ ).map( ( l ) => l.trim() ).filter( Boolean ) );
						} }
					/>
				</label>
				<Toggle label={ __( 'Fachadas de YouTube y Vimeo' ) } help={ __( 'Miniatura y botón; el reproductor se carga al tocar. No se aplica a reproductores controlados por otro script.' ) } checked={ values.hints_facades } onChange={ ( v ) => set( 'hints_facades', v ) } />
				<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<span>
						<span className="itb:font-medium">{ __( 'Muestra del RUM' ) }</span>
						<span className="itb:block itb:text-xs itb:text-zinc-500">{ status.hub_rum ? __( 'Los beacons van al hub.' ) : __( 'Los beacons van a un endpoint local que no carga plugins.' ) }</span>
					</span>
					<span className="itb:flex itb:items-center itb:gap-1">
						<Input className="itb:h-8 itb:w-20" type="number" min={ 0 } max={ 100 } step={ 1 } value={ Math.round( values.rum_rate * 100 ) } onChange={ ( e ) => set( 'rum_rate', Math.max( 0, Math.min( 100, Number( e.target.value ) || 0 ) ) / 100 ) } aria-label={ __( 'Muestra del RUM (%)' ) } />
						<span>%</span>
					</span>
				</label>
				<div>
					<Button size="sm" disabled={ save.isPending } onClick={ () => submit( false ) }>
						{ save.isPending ? __( 'Guardando…' ) : __( 'Guardar' ) }
					</Button>
				</div>
				{ save.isSuccess && <Notice level="success">{ __( 'Ajustes guardados.' ) }</Notice> }
				{ save.error && ! ( save.error instanceof ApiError && save.error.status === 428 ) && <Notice level="error">{ save.error.message }</Notice> }
			</CardContent>
			<ConfirmDialog
				open={ confirm }
				onOpenChange={ ( open ) => {
					setConfirm( open );
					// Cancelar deja el modo como estaba guardado.
					if ( ! open && ! save.isPending ) {
						setValues( ( v ) => ( { ...v, spec_mode: status.settings.spec_mode } ) );
					}
				} }
				title={ __( '¿Activar el prerender?' ) }
				description={ __( 'El navegador carga y ejecuta las páginas antes de que el visitante las abra: la analítica y los píxeles pueden contar visitas que no ocurrieron, y algunos scripts de terceros no lo esperan. Imagina Turbo espera a la activación en sus propios scripts. Revisa la analítica unos días después.' ) }
				confirmLabel={ __( 'Activar' ) }
				pending={ save.isPending }
				onConfirm={ () => submit( true ) }
			/>
		</Card>
	);
}

function LazyRenderCard( { status }: { status: NavigationStatus } ) {
	const client = useQueryClient();
	const saved = status.settings.lazy_render;
	const [ rules, setRules ] = useState<LazyRenderRule[]>( saved );
	const [ draft, setDraft ] = useState( { selector: '', templates: '', height: 600 } );
	useEffect( () => setRules( status.settings.lazy_render ), [ status ] );
	const save = useAction( ( next: LazyRenderRule[] ) => api<NavigationStatus>( 'navigation/settings', 'PUT', { lazy_render: next } ) );
	const persist = ( next: LazyRenderRule[] ) => save.mutate( next, { onSuccess: ( s ) => client.setQueryData( [ 'navigation' ], s ) } );
	const missing = status.lazy_presets.filter( ( p ) => ! rules.some( ( r ) => r.selector === p.selector ) );
	const add = () => {
		const templates = draft.templates.split( ',' ).map( ( t ) => t.trim() ).filter( Boolean );
		persist( [ ...rules, { selector: draft.selector.trim(), templates, height: draft.height } ] );
		setDraft( { selector: '', templates: '', height: 600 } );
	};
	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:gap-2">
					<CardTitle>{ __( 'Renderizado diferido' ) }</CardTitle>
					<Badge tone="amber">{ __( 'Moderado' ) }</Badge>
				</div>
				<CardDescription>
					{ __( 'content-visibility: el navegador no maqueta ni pinta estas secciones hasta que el visitante se acerca. Menos trabajo al cargar y al interactuar en páginas largas. Úsalo solo en secciones que empiezan fuera de pantalla y revisa la página: la barra de desplazamiento puede ajustarse al llegar.' ) }
				</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				{ status.rocket?.lazy_render && <Notice level="warning">{ __( 'El Lazy Render de WP Rocket está activo y hace lo mismo (content-visibility en las secciones de abajo). Juntos, la altura reservada puede no coincidir y la página salta al hacer scroll: usa solo uno.' ) }</Notice> }
				{ rules.length === 0 && <Notice level="info">{ __( 'Sin reglas: no se agrega nada a las páginas.' ) }</Notice> }
				{ rules.map( ( rule ) => (
					<div key={ rule.selector } className="itb:flex itb:flex-wrap itb:items-center itb:justify-between itb:gap-2 itb:rounded-md itb:border itb:border-zinc-200 itb:px-3 itb:py-2">
						<span className="itb:min-w-0">
							<span className="itb:font-mono itb:text-xs">{ rule.selector }</span>
							<span className="itb:block itb:text-xs itb:text-zinc-500">
								{ rule.templates.length ? rule.templates.join( ', ' ) : __( 'Todas las plantillas' ) } · { rule.height } px
							</span>
						</span>
						<Button variant="outline" size="sm" disabled={ save.isPending } onClick={ () => persist( rules.filter( ( r ) => r.selector !== rule.selector ) ) }>
							{ __( 'Quitar' ) }
						</Button>
					</div>
				) ) }
				{ missing.length > 0 && (
					<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-2">
						<Button size="sm" variant="outline" disabled={ save.isPending } onClick={ () => persist( [ ...rules, ...missing ] ) }>
							<Sparkles aria-hidden />
							{ `${ __( 'Agregar las sugeridas para' ) } ${ status.theme }` }
						</Button>
						<span className="itb:text-xs itb:text-zinc-500">{ missing.map( ( m ) => m.selector ).join( ' · ' ) }</span>
					</div>
				) }
				<div className="itb:grid itb:gap-2 itb:sm:grid-cols-[1fr_1fr_6rem_auto] itb:sm:items-end">
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:font-medium">{ __( 'Selector CSS' ) }</span>
						<Input value={ draft.selector } placeholder=".site-footer" onChange={ ( e ) => setDraft( { ...draft, selector: e.target.value } ) } />
					</label>
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:font-medium">{ __( 'Plantillas (vacío = todas)' ) }</span>
						<Input value={ draft.templates } placeholder="tax:product_cat, single:product" onChange={ ( e ) => setDraft( { ...draft, templates: e.target.value } ) } />
					</label>
					<label className="itb:flex itb:flex-col itb:gap-1">
						<span className="itb:text-xs itb:font-medium">{ __( 'Alto (px)' ) }</span>
						<Input type="number" min={ 50 } max={ 3000 } value={ draft.height } onChange={ ( e ) => setDraft( { ...draft, height: Number( e.target.value ) || 600 } ) } />
					</label>
					<Button size="sm" className="itb:h-9" disabled={ save.isPending || draft.selector.trim() === '' } onClick={ add }>
						{ __( 'Agregar' ) }
					</Button>
				</div>
				{ save.error && <Notice level="error">{ save.error.message }</Notice> }
			</CardContent>
		</Card>
	);
}

const whereLabel = ( where: string ) => ( { menu: __( 'Menú' ), header: __( 'Cabecera' ), footer: __( 'Pie' ), content: __( 'Contenido' ) } )[ where ] ?? where;

function LazyElementsCard( { status }: { status: NavigationStatus } ) {
	const client = useQueryClient();
	const [ docs, setDocs ] = useState<LazyDocument[]>( status.settings.lazy_documents );
	const [ confirm, setConfirm ] = useState( false );
	useEffect( () => setDocs( status.settings.lazy_documents ), [ status ] );
	const save = useAction( ( body: Record<string, unknown> ) => api<NavigationStatus>( 'navigation/settings', 'PUT', body ) );
	const scan = useAction( () => api<NavigationStatus>( 'navigation/lazy-documents/scan', 'POST' ) );
	const done = { onSuccess: ( s: NavigationStatus ) => client.setQueryData( [ 'navigation' ], s ) };
	const toggle = ( on: boolean, withConfirm = false ) =>
		save.mutate( { lazy_elements: on, confirm: withConfirm }, {
			...done,
			onError: ( e ) => {
				if ( e instanceof ApiError && e.status === 428 ) {
					setConfirm( true );
				}
			},
			onSettled: () => withConfirm && setConfirm( false ),
		} );
	const detected = status.lazy_detected?.docs ?? [];
	const savedOnly = docs.filter( ( d ) => ! detected.some( ( x ) => x.id === d.id ) );
	const modeOf = ( id: number ) => docs.find( ( d ) => d.id === id );
	const setMode = ( id: number, mode: '' | 'v' | 'i', height?: number ) => {
		const rest = docs.filter( ( d ) => d.id !== id );
		setDocs( mode === '' ? rest : [ ...rest, { id, mode, height: height ?? modeOf( id )?.height ?? ( mode === 'v' ? 400 : 0 ) } ] );
	};
	const suggested = detected.filter( ( d ) => d.suggest !== '' && ! modeOf( d.id ) );
	const dirty = JSON.stringify( [ ...docs ].sort( ( a, b ) => a.id - b.id ) ) !== JSON.stringify( [ ...status.settings.lazy_documents ].sort( ( a, b ) => a.id - b.id ) );
	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:gap-2">
					<CardTitle>{ __( 'Elementos diferidos (Elementor)' ) }</CardTitle>
					<Badge tone="amber">{ __( 'Moderado' ) }</Badge>
				</div>
				<CardDescription>
					{ __( 'Las partes que no se ven al cargar (megamenús, pie, carruseles de abajo) se envían dentro de un <template>: el navegador no las convierte en DOM ni descarga sus imágenes hasta que hacen falta. Menos DOM, menos estilo y maquetación, menos imágenes al cargar. Hasta que se muestran no las ven otros scripts, la búsqueda del navegador (Ctrl+F) ni Google: úsalo en contenido sin valor para SEO o repetido en otra parte.' ) }
				</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				{ ! status.elementor && <Notice level="info">{ __( 'Elementor no está activo: no hay nada que diferir.' ) }</Notice> }
				{ status.rocket?.lazy_render && status.settings.lazy_elements && <Notice level="warning">{ __( 'El Lazy Render de WP Rocket también difiere las secciones de abajo. Revisa que no se apliquen los dos a la misma sección: la altura reservada puede no coincidir y la página salta al hacer scroll.' ) }</Notice> }
				<Toggle
					label={ __( 'Activar elementos diferidos' ) }
					help={ __( 'También en Elementor, por elemento: clase CSS itb-lazy (al acercarse a la pantalla), itb-lazy-interaction (en la primera interacción, para desplegables) e itb-lazy-h600 para reservar 600 px de alto mientras tanto.' ) }
					checked={ status.settings.lazy_elements }
					onChange={ ( v ) => toggle( v ) }
				/>
				<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-2">
					<Button size="sm" variant="outline" disabled={ scan.isPending || ! status.elementor } onClick={ () => scan.mutate( undefined, done ) }>
						<RefreshCw className={ scan.isPending ? 'itb:animate-spin' : '' } aria-hidden />
						{ scan.isPending ? __( 'Detectando…' ) : __( 'Detectar documentos' ) }
					</Button>
					{ status.lazy_detected && <span className="itb:text-xs itb:text-zinc-500">{ `${ __( 'Última detección:' ) } ${ formatDate( status.lazy_detected.generated_at, config.locale ) }` }</span> }
					{ suggested.length > 0 && (
						<Button size="sm" variant="outline" onClick={ () => setDocs( [ ...docs, ...suggested.map( ( d ) => ( { id: d.id, mode: d.suggest as 'v' | 'i', height: d.suggest === 'v' ? 400 : 0 } ) ) ] ) }>
							<Sparkles aria-hidden />
							{ __( 'Usar las sugerencias' ) }
						</Button>
					) }
				</div>
				{ ( status.lazy_detected?.errors ?? [] ).map( ( e ) => (
					<Notice key={ e } level="warning">{ e }</Notice>
				) ) }
				{ detected.length > 0 && (
					<div className="itb:overflow-x-auto">
						<table className="itb:w-full itb:text-left itb:text-xs">
							<thead className="itb:text-zinc-500">
								<tr>
									<th className="itb:py-1 itb:pr-2 itb:font-medium">{ __( 'Documento' ) }</th>
									<th className="itb:py-1 itb:pr-2 itb:font-medium">{ __( 'Dónde' ) }</th>
									<th className="itb:py-1 itb:pr-2 itb:font-medium">{ __( 'Tamaño' ) }</th>
									<th className="itb:py-1 itb:pr-2 itb:font-medium">{ __( 'Etiquetas' ) }</th>
									<th className="itb:py-1 itb:pr-2 itb:font-medium">{ __( 'Imágenes' ) }</th>
									<th className="itb:py-1 itb:pr-2 itb:font-medium">{ __( 'Diferir' ) }</th>
									<th className="itb:py-1 itb:font-medium">{ __( 'Alto reservado' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ detected.map( ( d ) => {
									const current = modeOf( d.id );
									return (
										<tr key={ d.id } className="itb:border-t itb:border-zinc-100">
											<td className="itb:py-1.5 itb:pr-2">
												<span className="itb:font-medium">{ d.title || `#${ d.id }` }</span>
												<span className="itb:block itb:text-zinc-500">{ `#${ d.id } · ${ d.type } · ${ d.pages } ${ __( 'pág.' ) }` }</span>
											</td>
											<td className="itb:py-1.5 itb:pr-2">{ whereLabel( d.where ) }</td>
											<td className="itb:py-1.5 itb:pr-2 itb:tabular-nums">{ `${ Math.round( d.bytes / 1024 ) } KB` }</td>
											<td className="itb:py-1.5 itb:pr-2 itb:tabular-nums">{ d.tags }</td>
											<td className="itb:py-1.5 itb:pr-2 itb:tabular-nums">{ d.imgs }</td>
											<td className="itb:py-1.5 itb:pr-2">
												<Select className="itb:h-8" value={ current?.mode ?? '' } onChange={ ( e ) => setMode( d.id, e.target.value as '' | 'v' | 'i' ) } aria-label={ __( 'Diferir' ) }>
													<option value="">{ __( 'No' ) }</option>
													<option value="v">{ __( 'Al acercarse' ) }</option>
													<option value="i">{ __( 'Al interactuar' ) }</option>
												</Select>
												{ d.suggest !== '' && ! current && <span className="itb:block itb:text-zinc-500">{ d.suggest === 'i' ? __( 'Sugerido: al interactuar' ) : __( 'Sugerido: al acercarse' ) }</span> }
											</td>
											<td className="itb:py-1.5">
												<Input className="itb:h-8 itb:w-20" type="number" min={ 0 } max={ 3000 } disabled={ ! current } value={ current?.height ?? 0 } onChange={ ( e ) => current && setMode( d.id, current.mode, Math.max( 0, Math.min( 3000, Number( e.target.value ) || 0 ) ) ) } aria-label={ __( 'Alto reservado (px)' ) } />
											</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>
					</div>
				) }
				{ savedOnly.length > 0 && (
					<p className="itb:text-xs itb:text-zinc-500">
						{ `${ __( 'También diferidos (no aparecieron en la última detección):' ) } ${ savedOnly.map( ( d ) => `#${ d.id }` ).join( ', ' ) }` }{ ' ' }
						<button type="button" className="itb:underline" onClick={ () => setDocs( docs.filter( ( d ) => detected.some( ( x ) => x.id === d.id ) ) ) }>
							{ __( 'Quitar' ) }
						</button>
					</p>
				) }
				<div>
					<Button size="sm" disabled={ save.isPending || ! dirty } onClick={ () => save.mutate( { lazy_documents: docs }, done ) }>
						{ save.isPending ? __( 'Guardando…' ) : __( 'Guardar documentos' ) }
					</Button>
				</div>
				{ ! status.settings.lazy_elements && docs.length > 0 && <Notice level="info">{ __( 'Los documentos elegidos se difieren cuando actives la opción.' ) }</Notice> }
				{ ( save.error && ! ( save.error instanceof ApiError && save.error.status === 428 ) ) && <Notice level="error">{ save.error.message }</Notice> }
				{ scan.error && <Notice level="error">{ scan.error.message }</Notice> }
			</CardContent>
			<ConfirmDialog
				open={ confirm }
				onOpenChange={ setConfirm }
				title={ __( '¿Activar los elementos diferidos?' ) }
				description={ __( 'Lo diferido llega al DOM al acercarse o con la primera interacción. Hasta entonces no lo ven otros scripts, la búsqueda del navegador ni Google. Revisa los menús y las páginas después de activarlo.' ) }
				confirmLabel={ __( 'Activar' ) }
				pending={ save.isPending }
				onConfirm={ () => toggle( true, true ) }
			/>
		</Card>
	);
}

function SummaryCard( { report, status }: { report: RumReportData; status: NavigationStatus } ) {
	const n = report.navigation;
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Navegación (7 días, RUM)' ) }</CardTitle>
				<CardDescription>{ __( 'Objetivo: más del 30 % de las navegaciones servidas por prerender o prefetch en Chrome.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:text-[13px]">
				{ ! status.modules.rum.enabled && <Notice level="info">{ __( 'El RUM está apagado: sin datos de visitantes.' ) }</Notice> }
				<dl className="itb:m-0">
					<KeyValue label={ __( 'Navegaciones medidas' ) }>{ n.navigations.toLocaleString( config.locale ) }</KeyValue>
					<KeyValue label={ __( 'Servidas especuladas' ) }>
						<Badge tone={ n.speculated_pct === null ? 'neutral' : n.speculated_pct >= 30 ? 'green' : 'amber' }>{ pct( n.speculated_pct ) }</Badge>
					</KeyValue>
					<KeyValue label={ __( 'Prerender · prefetch' ) }>{ `${ n.prerendered } · ${ n.prefetched }` }</KeyValue>
					<KeyValue label={ __( 'Vuelta atrás desde bfcache' ) }>{ pct( n.bfcache_pct ) }</KeyValue>
					<KeyValue label={ __( 'Recargas' ) }>{ n.reloads }</KeyValue>
				</dl>
			</CardContent>
		</Card>
	);
}

const BUDGET_METRICS: { id: BudgetMetric; label: string; unit: string; step: number }[] = [
	{ id: 'lcp', label: 'LCP', unit: 'ms', step: 100 },
	{ id: 'inp', label: 'INP', unit: 'ms', step: 10 },
	{ id: 'cls', label: 'CLS', unit: '', step: 0.01 },
	{ id: 'ttfb', label: 'TTFB', unit: 'ms', step: 50 },
	{ id: 'req', label: __( 'Peticiones' ), unit: '', step: 5 },
	{ id: 'js', label: 'JS', unit: 'KB', step: 10 },
	{ id: 'css', label: 'CSS', unit: 'KB', step: 10 },
	{ id: 'kb', label: __( 'Peso total' ), unit: 'KB', step: 100 },
];

const budgetValue = ( metric: BudgetMetric, v: number | null | undefined ) => {
	if ( v === null || v === undefined ) {
		return '—';
	}
	if ( metric === 'lcp' || metric === 'inp' || metric === 'ttfb' ) {
		return ms( v );
	}
	if ( metric === 'cls' ) {
		return v.toFixed( 3 );
	}
	return metric === 'req' ? String( v ) : `${ v } KB`;
};

function BudgetsCard( { status }: { status: NavigationStatus } ) {
	const client = useQueryClient();
	const [ values, setValues ] = useState<Budgets>( status.budgets.values );
	useEffect( () => setValues( status.budgets.values ), [ status ] );
	const done = { onSuccess: ( s: NavigationStatus ) => client.setQueryData( [ 'navigation' ], s ) };
	const save = useAction( ( budgets: Budgets ) => api<NavigationStatus>( 'navigation/budgets', 'PUT', { budgets } ) );
	const check = useAction( () => api<NavigationStatus>( 'navigation/budgets/check', 'POST' ) );
	const state = status.budgets.state;
	const site = ( device: 'm' | 'd' ): RumVitals | undefined => ( state.site.length > 0 ? state.site : status.report.site ?? [] ).find( ( v ) => v.device === device );
	const dirty = JSON.stringify( values ) !== JSON.stringify( status.budgets.values );
	const byTemplate = state.breaches.filter( ( b ) => b.template !== '*' );
	const cell = ( metric: BudgetMetric, device: 'm' | 'd' ) => {
		const v = site( device )?.[ metric ];
		const budget = status.budgets.values[ metric ];
		const t: 'neutral' | 'green' | 'red' = v === null || v === undefined || budget <= 0 ? 'neutral' : v > budget ? 'red' : 'green';
		return <Badge tone={ t }>{ budgetValue( metric, v ) }</Badge>;
	};
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Presupuestos de rendimiento' ) }</CardTitle>
				<CardDescription>
					{ __( 'Límites para el p75 de visitantes reales (7 días): Core Web Vitals, TTFB y el peso de la carga hasta el evento load (peticiones y KB de JS, CSS y total, sin contar la caché del navegador). Cada día se comparan y el registro avisa de lo que pasa a estar por encima o vuelve a estar dentro; el hub recibe el resultado. 0 = sin vigilar. De otros dominios, los KB solo cuentan si lo permiten (Timing-Allow-Origin).' ) }
				</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				<div className="itb:overflow-x-auto">
					<table className="itb:w-full itb:border-collapse">
						<thead>
							<tr className="itb:text-left itb:text-xs itb:text-zinc-500">
								<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Métrica' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Presupuesto' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Móvil (p75)' ) }</th>
								<th className="itb:py-1 itb:text-right itb:font-medium">{ __( 'Escritorio (p75)' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ BUDGET_METRICS.map( ( m ) => (
								<tr key={ m.id } className="itb:border-t itb:border-zinc-100">
									<td className="itb:py-1.5 itb:pr-3 itb:font-medium">{ m.label }</td>
									<td className="itb:py-1.5 itb:pr-3">
										<div className="itb:flex itb:items-center itb:gap-1.5">
											<Input
												type="number"
												min={ 0 }
												step={ m.step }
												className="itb:h-8 itb:w-24"
												value={ values[ m.id ] }
												aria-label={ `${ __( 'Presupuesto' ) } ${ m.label }` }
												onChange={ ( e ) => setValues( { ...values, [ m.id ]: Number( e.target.value ) || 0 } ) }
											/>
											{ m.unit && <span className="itb:text-xs itb:text-zinc-500">{ m.unit }</span> }
										</div>
									</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right">{ cell( m.id, 'm' ) }</td>
									<td className="itb:py-1.5 itb:text-right">{ cell( m.id, 'd' ) }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
				<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-2">
					<Button size="sm" disabled={ ! dirty || save.isPending } onClick={ () => save.mutate( values, done ) }>
						{ save.isPending ? __( 'Guardando…' ) : __( 'Guardar presupuestos' ) }
					</Button>
					<Button size="sm" variant="outline" disabled={ dirty } onClick={ () => setValues( status.budgets.defaults ) }>
						{ __( 'Valores recomendados' ) }
					</Button>
					<Button size="sm" variant="outline" disabled={ check.isPending } onClick={ () => check.mutate( undefined, done ) }>
						<RefreshCw className={ check.isPending ? 'itb:animate-spin' : '' } aria-hidden />
						{ __( 'Comprobar ahora' ) }
					</Button>
					{ state.checked_at > 0 && <span className="itb:text-xs itb:text-zinc-500">{ `${ __( 'Última comprobación:' ) } ${ formatDate( state.checked_at, config.locale ) }` }</span> }
				</div>
				{ ( save.error || check.error ) && <Notice level="error">{ ( save.error ?? check.error )?.message }</Notice> }
				{ state.checked_at > 0 && byTemplate.length === 0 && state.breaches.length === 0 && <Notice level="success">{ __( 'Todo dentro del presupuesto (en las plantillas con al menos 20 visitas medidas).' ) }</Notice> }
				{ byTemplate.length > 0 && (
					<div className="itb:overflow-x-auto">
						<p className="itb:m-0 itb:mb-1 itb:text-xs itb:text-zinc-500">{ __( 'Plantillas por encima del presupuesto' ) }</p>
						<table className="itb:w-full itb:border-collapse">
							<tbody>
								{ byTemplate.slice( 0, 30 ).map( ( b ) => (
									<tr key={ b.template + b.device + b.metric } className="itb:border-t itb:border-zinc-100">
										<td className="itb:py-1.5 itb:pr-3">
											<code className="itb:text-xs">{ b.template }</code>
										</td>
										<td className="itb:py-1.5 itb:pr-3">{ b.device === 'm' ? __( 'Móvil' ) : __( 'Escritorio' ) }</td>
										<td className="itb:py-1.5 itb:pr-3 itb:font-medium">{ BUDGET_METRICS.find( ( m ) => m.id === b.metric )?.label ?? b.metric }</td>
										<td className="itb:py-1.5 itb:text-right">
											<Badge tone="red">{ budgetValue( b.metric, b.value ) }</Badge>
											<span className="itb:ml-1 itb:text-xs itb:text-zinc-500">{ `/ ${ budgetValue( b.metric, b.budget ) }` }</span>
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				) }
			</CardContent>
		</Card>
	);
}

function VitalsCard( { report }: { report: RumReportData } ) {
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Core Web Vitals por plantilla (p75, 7 días)' ) }</CardTitle>
				<CardDescription>{ __( 'Se muestra el p75 con al menos 10 muestras. Verde: LCP ≤ 2,5 s, INP ≤ 200 ms, CLS ≤ 0,1. Peticiones, JS y peso de la carga desde la 0.19.0.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:overflow-x-auto itb:text-[13px]">
				{ report.vitals.length === 0 ? (
					<p className="itb:m-0 itb:text-zinc-500">{ __( 'Todavía no hay datos.' ) }</p>
				) : (
					<table className="itb:w-full itb:border-collapse">
						<thead>
							<tr className="itb:text-left itb:text-xs itb:text-zinc-500">
								<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Plantilla' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Disp.' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Visitas' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">LCP</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">INP</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">CLS</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">TTFB</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Pet.' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">JS</th>
								<th className="itb:py-1 itb:text-right itb:font-medium">{ __( 'Peso' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ report.vitals.slice( 0, 20 ).map( ( v ) => (
								<tr key={ v.template + v.device } className="itb:border-t itb:border-zinc-100">
									<td className="itb:py-1.5 itb:pr-3">
										<code className="itb:text-xs">{ v.template }</code>
									</td>
									<td className="itb:py-1.5 itb:pr-3">{ v.device === 'm' ? __( 'Móvil' ) : __( 'Escritorio' ) }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ v.n }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right">
										<Badge tone={ tone( v.lcp, 2500, 4000 ) }>{ ms( v.lcp ) }</Badge>
									</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right">
										<Badge tone={ tone( v.inp, 200, 500 ) }>{ ms( v.inp ) }</Badge>
									</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right">
										<Badge tone={ tone( v.cls, 0.1, 0.25 ) }>{ v.cls === null ? '—' : v.cls.toFixed( 3 ) }</Badge>
									</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ ms( v.ttfb ) }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ budgetValue( 'req', v.req ) }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ budgetValue( 'js', v.js ) }</td>
									<td className="itb:py-1.5 itb:text-right itb:tabular-nums">{ budgetValue( 'kb', v.kb ) }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
			</CardContent>
		</Card>
	);
}

function TtfbCard( { report }: { report: RumReportData } ) {
	const rows = report.ttfb ?? [];
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'De dónde sale el TTFB (p75, 7 días)' ) }</CardTitle>
				<CardDescription>{ __( 'Conexión: redirecciones, DNS, TCP y TLS en la red del visitante (la acorta un nodo cercano). Espera: lo que tarda en llegar el primer byte después de pedir la página, con copia guardada o generada para esa visita (lo acortan más aciertos de caché y un servidor rápido).' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:overflow-x-auto itb:text-[13px]">
				{ rows.length === 0 ? (
					<p className="itb:m-0 itb:text-zinc-500">{ __( 'Todavía no hay datos (se miden desde la 0.14.0).' ) }</p>
				) : (
					<table className="itb:w-full itb:border-collapse">
						<thead>
							<tr className="itb:text-left itb:text-xs itb:text-zinc-500">
								<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Disp.' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">TTFB</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Conexión' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Espera con copia' ) }</th>
								<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Espera sin copia' ) }</th>
								<th className="itb:py-1 itb:text-right itb:font-medium">{ __( 'Visitas con copia' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( r ) => (
								<tr key={ r.device } className="itb:border-t itb:border-zinc-100">
									<td className="itb:py-1.5 itb:pr-3">{ r.device === 'm' ? __( 'Móvil' ) : __( 'Escritorio' ) }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right">
										<Badge tone={ tone( r.ttfb, 800, 1800 ) }>{ ms( r.ttfb ) }</Badge>
									</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ ms( r.conn ) }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ ms( r.wait_cached ) }</td>
									<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ ms( r.wait_generated ) }</td>
									<td className="itb:py-1.5 itb:text-right">
										<Badge tone={ r.cached_pct === null ? 'neutral' : r.cached_pct >= 90 ? 'green' : 'amber' }>{ pct( r.cached_pct ) }</Badge>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) }
			</CardContent>
		</Card>
	);
}

const ENGINE_LABEL: Record<string, string> = { c: 'Chromium (Chrome, Edge, Samsung)', s: 'WebKit (Safari y todo iOS)', f: 'Gecko (Firefox)' };

function culpritLabel( value: string ): string {
	if ( value.startsWith( 'p:' ) ) {
		return `${ __( 'Plugin' ) } ${ value.slice( 2 ) }`;
	}
	if ( value.startsWith( 't:' ) ) {
		return `${ __( 'Tema' ) } ${ value.slice( 2 ) }`;
	}
	if ( value === 'core' ) {
		return __( 'WordPress (núcleo)' );
	}
	if ( value === 'site' ) {
		return __( 'El propio sitio (código en línea u otro archivo)' );
	}
	return value.startsWith( 'h:' ) ? value.slice( 2 ) : value;
}

function BrowsersCard( { report }: { report: RumReportData } ) {
	const engines = report.engines ?? [];
	const causes = report.inp_causes ?? [];
	return (
		<div className="itb:grid itb:gap-4 itb:lg:grid-cols-2 itb:*:min-w-0">
			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Por navegador (p75, 7 días)' ) }</CardTitle>
					<CardDescription>{ __( 'Google (CrUX) solo cuenta Chrome. Safari 26.2 y Firefox 144 ya miden LCP e INP: aquí se ve lo que viven los visitantes de iPhone. Con versiones anteriores la visita cuenta pero sin LCP ni INP.' ) }</CardDescription>
				</CardHeader>
				<CardContent className="itb:overflow-x-auto itb:text-[13px]">
					{ engines.length === 0 ? (
						<p className="itb:m-0 itb:text-zinc-500">{ __( 'Todavía no hay datos (se miden desde la 0.28.0).' ) }</p>
					) : (
						<table className="itb:w-full itb:border-collapse">
							<thead>
								<tr className="itb:text-left itb:text-xs itb:text-zinc-500">
									<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Motor' ) }</th>
									<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">{ __( 'Visitas' ) }</th>
									<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">LCP</th>
									<th className="itb:py-1 itb:text-right itb:font-medium">INP</th>
								</tr>
							</thead>
							<tbody>
								{ engines.map( ( e ) => (
									<tr key={ e.engine } className="itb:border-t itb:border-zinc-100">
										<td className="itb:py-1.5 itb:pr-3">{ ENGINE_LABEL[ e.engine ] ?? e.engine }</td>
										<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ `${ e.n } (${ pct( e.pct ) })` }</td>
										<td className="itb:py-1.5 itb:pr-3 itb:text-right">
											<Badge tone={ tone( e.lcp, 2500, 4000 ) }>{ ms( e.lcp ) }</Badge>
										</td>
										<td className="itb:py-1.5 itb:text-right">
											<Badge tone={ tone( e.inp, 200, 500 ) }>{ ms( e.inp ) }</Badge>
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					) }
				</CardContent>
			</Card>
			<Card>
				<CardHeader>
					<CardTitle>{ __( 'Qué frena las interacciones (INP lento)' ) }</CardTitle>
					<CardDescription>{ __( 'En las visitas con un INP de 200 ms o más, el script que más tiempo ocupó el navegador durante esa interacción (Long Animation Frames, solo Chrome). Si uno se repite, es el primero que revisar: retrasarlo, quitarlo de las páginas donde no hace falta o cambiarlo.' ) }</CardDescription>
				</CardHeader>
				<CardContent className="itb:text-[13px]">
					{ causes.length === 0 ? (
						<p className="itb:m-0 itb:text-zinc-500">{ __( 'Sin interacciones lentas registradas (se miden desde la 0.28.0).' ) }</p>
					) : (
						<ul className="itb:m-0 itb:list-none itb:p-0">
							{ causes.map( ( r ) => (
								<li key={ r.reason } className="itb:flex itb:justify-between itb:gap-2 itb:border-b itb:border-zinc-100 itb:py-1 itb:last:border-b-0">
									<span>{ culpritLabel( r.reason ) }</span>
									<span className="itb:tabular-nums">{ r.n }</span>
								</li>
							) ) }
						</ul>
					) }
				</CardContent>
			</Card>
		</div>
	);
}

function InsightsCard( { insights, report }: { insights: RumInsightsData; report: RumReportData } ) {
	const client = useQueryClient();
	const run = useAction( () => api<RumInsightsData>( 'navigation/insights', 'POST' ) );
	const predicted = Object.entries( insights.predicted );
	const lcp = Object.entries( insights.lcp );
	const fonts = Object.entries( insights.fonts ?? {} );
	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:flex-wrap itb:items-start itb:justify-between itb:gap-3">
					<div>
						<CardTitle>{ __( 'Lo que el RUM decidió' ) }</CardTitle>
						<CardDescription>{ __( 'Solo con muchas muestras de muchos visitantes distintos y contenido publicado del sitio: los beacons no se autentican.' ) }</CardDescription>
					</div>
					<Button size="sm" variant="outline" disabled={ run.isPending } onClick={ () => run.mutate( undefined, { onSuccess: () => void client.invalidateQueries( { queryKey: [ 'navigation' ] } ) } ) }>
						<Sparkles aria-hidden />
						{ run.isPending ? __( 'Calculando…' ) : __( 'Recalcular' ) }
					</Button>
				</div>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				<div>
					<p className="itb:m-0 itb:mb-1 itb:font-medium">{ __( 'Prefetch predictivo' ) }</p>
					{ predicted.length === 0 ? (
						<p className="itb:m-0 itb:text-xs itb:text-zinc-500">{ __( 'Aún no hay transiciones con suficientes visitantes (20 por página siguiente, de al menos 10 visitantes).' ) }</p>
					) : (
						<ul className="itb:m-0 itb:list-none itb:p-0">
							{ predicted.map( ( [ template, paths ] ) => (
								<li key={ template } className="itb:py-0.5">
									<code className="itb:text-xs">{ template }</code> → { paths.map( ( p ) => <code key={ p } className="itb:mr-1 itb:text-xs">{ p }</code> ) }
								</li>
							) ) }
						</ul>
					) }
				</div>
				<div>
					<p className="itb:m-0 itb:mb-1 itb:font-medium">{ __( 'Imagen LCP (móvil)' ) }</p>
					{ lcp.length === 0 ? (
						<p className="itb:m-0 itb:text-xs itb:text-zinc-500">{ __( 'Aún no hay una imagen que sea LCP en el 60 % de las visitas de una plantilla (50 muestras, 20 visitantes).' ) }</p>
					) : (
						<ul className="itb:m-0 itb:list-none itb:p-0">
							{ lcp.map( ( [ template, l ] ) => (
								<li key={ template } className="itb:py-0.5">
									<code className="itb:text-xs">{ template }</code> → { l.kind === 'featured' ? __( 'imagen destacada' ) : <code className="itb:text-xs">{ l.src }</code> } <span className="itb:text-xs itb:text-zinc-500">{ `(${ Math.round( l.share * 100 ) } %)` }</span>
								</li>
							) ) }
						</ul>
					) }
				</div>
				<div>
					<p className="itb:m-0 itb:mb-1 itb:font-medium">{ __( 'Fuentes del primer render' ) }</p>
					{ fonts.length === 0 ? (
						<p className="itb:m-0 itb:text-xs itb:text-zinc-500">{ __( 'Aún no hay fuentes del propio sitio pedidas antes del LCP con suficientes muestras (30, de 15 visitantes).' ) }</p>
					) : (
						<ul className="itb:m-0 itb:list-none itb:p-0">
							{ fonts.map( ( [ template, paths ] ) => (
								<li key={ template } className="itb:py-0.5">
									<code className="itb:text-xs">{ template }</code> → { paths.map( ( p ) => <code key={ p } className="itb:mr-1 itb:break-all itb:text-xs">{ p }</code> ) }
								</li>
							) ) }
						</ul>
					) }
				</div>
				{ report.next.length > 0 && (
					<details className="itb:text-xs">
						<summary className="itb:cursor-pointer itb:text-zinc-600">{ __( 'Transiciones registradas' ) }</summary>
						<ul className="itb:m-0 itb:mt-1 itb:list-none itb:p-0">
							{ report.next.slice( 0, 15 ).map( ( e ) => (
								<li key={ e.template + e.device + e.value } className="itb:flex itb:justify-between itb:gap-2">
									<span className="itb:truncate">
										<code>{ e.template }</code> → <code>{ e.value }</code>
									</span>
									<span className="itb:tabular-nums">{ e.n }</span>
								</li>
							) ) }
						</ul>
					</details>
				) }
				{ insights.generated > 0 && <p className="itb:m-0 itb:text-xs itb:text-zinc-500">{ `${ __( 'Calculado:' ) } ${ formatDate( insights.generated, config.locale ) }` }</p> }
				{ run.error && <Notice level="error">{ run.error.message }</Notice> }
			</CardContent>
		</Card>
	);
}

function BfcacheCard( { status }: { status: NavigationStatus } ) {
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'bfcache' ) }</CardTitle>
				<CardDescription>{ __( 'Por qué una vuelta atrás no se sirvió desde la memoria del navegador (Chrome, notRestoredReasons) y qué páginas propias salen con no-store.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				{ status.report.bfcache.length === 0 ? (
					<p className="itb:m-0 itb:text-zinc-500">{ __( 'Sin causas registradas.' ) }</p>
				) : (
					<ul className="itb:m-0 itb:list-none itb:p-0">
						{ status.report.bfcache.map( ( r ) => (
							<li key={ r.reason } className="itb:flex itb:justify-between itb:gap-2 itb:border-b itb:border-zinc-100 itb:py-1 itb:last:border-b-0">
								<code className="itb:text-xs">{ r.reason }</code>
								<span className="itb:tabular-nums">{ r.n }</span>
							</li>
						) ) }
					</ul>
				) }
				<div>
					<p className="itb:m-0 itb:mb-1 itb:font-medium">{ __( 'Páginas propias con Cache-Control: no-store (48 h)' ) }</p>
					{ status.no_store.length === 0 ? (
						<p className="itb:m-0 itb:text-xs itb:text-zinc-500">{ __( 'Ninguna en las muestras del perfilador.' ) }</p>
					) : (
						<ul className="itb:m-0 itb:list-none itb:p-0 itb:text-xs">
							{ status.no_store.map( ( r ) => (
								<li key={ r.route } className="itb:flex itb:justify-between itb:gap-2">
									<code>{ r.route }</code>
									<span>{ r.n }</span>
								</li>
							) ) }
						</ul>
					) }
					<p className="itb:m-0 itb:mt-1 itb:text-xs itb:text-zinc-500">{ __( 'Solo visitantes anónimos y respuestas 200: el no-store de las sesiones y de los 404 es de WordPress y es correcto. Firefox no guarda en el bfcache una página con no-store; Chrome sí, y la descarta si cambian las cookies. Una página pública con no-store se revisa en Caché y en Diagnóstico.' ) }</p>
				</div>
			</CardContent>
		</Card>
	);
}
