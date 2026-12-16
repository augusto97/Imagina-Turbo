import { zodResolver } from '@hookform/resolvers/zod';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Activity, Download, ExternalLink, Gauge, Link2, Play, RotateCcw, Send, ShieldOff, Unlink, Upload } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { z } from 'zod';
import { KeyValue, PageHeader } from '@/components/common';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/dialog';
import { Notice, Skeleton } from '@/components/ui/feedback';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { api } from '@/lib/api';
import { config } from '@/lib/config';
import { __ } from '@/lib/i18n';
import { useAction, useStatus } from '@/lib/queries';
import type { CompileResult, HubStatus, PublicSettings, Safety, SignedCookie, Status, VerifierRun, VerifierStatus } from '@/lib/types';
import { downloadFile, formatDate, safeHref } from '@/lib/utils';
import { ConnectorCard } from './ConnectorCard';

export function Advanced() {
	const { data, isLoading, error } = useStatus();
	return (
		<>
			<PageHeader title={ __( 'Avanzado' ) } description={ __( 'Seguridad operativa, configuración compilada, ajustes y licencia.' ) } />
			{ error && <Notice level="error">{ error.message }</Notice> }
			{ isLoading && <Skeleton className="itb:h-64" /> }
			{ data && (
				<div className="itb:grid itb:gap-4 itb:lg:grid-cols-2">
					<KillSwitchCard safety={ data.safety } />
					<OptimizationsOffCard safety={ data.safety } />
					<SignedCookieCard
						cookie={ data.safety.bypass_cookie }
						endpoint="safety/bypass-cookie"
						title={ __( 'Cookie de bypass' ) }
						description={ __( 'Navega el sitio "como si el plugin no existiera", solo tú y por un tiempo limitado. Sirve para comparar y diagnosticar.' ) }
						activeTone="amber"
						icon={ ShieldOff }
					/>
					<SignedCookieCard
						cookie={ data.safety.diag_cookie }
						endpoint="safety/diag-cookie"
						title={ __( 'Cookie de diagnóstico' ) }
						description={ __( 'Mide todas tus visitas (no solo la muestra) y añade la cabecera Server-Timing con las fases y los plugins más costosos. Míralo en las herramientas de desarrollo del navegador, pestaña Red → Tiempos.' ) }
						activeTone="blue"
						activeHint={ data.safety.bypass_cookie.active ? __( 'Tienes también la cookie de bypass: mientras esté activa, el plugin no corre para ti y no hay nada que medir.' ) : undefined }
						icon={ Activity }
					/>
					<SafeModeCard safety={ data.safety } />
					<ConfigCard status={ data } />
					<SettingsCard />
					<ConnectorCard />
					<AiCard />
					<ImportExportCard />
					<LicenseCard status={ data } />
					<HubCard />
					<LoaderCard status={ data } />
					<VerifierCard />
				</div>
			) }
		</>
	);
}

function ErrorText( { error }: { error: Error | null } ) {
	return error ? <Notice level="error" className="itb:mt-3">{ error.message }</Notice> : null;
}

function KillSwitchCard( { safety }: { safety: Safety } ) {
	const [ confirm, setConfirm ] = useState<boolean | null>( null );
	const action = useAction( ( enabled: boolean ) => api<Safety>( 'safety/kill-switch', 'POST', { enabled } ) );
	const active = safety.kill_switch.file || safety.kill_switch.constant;

	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<CardTitle>{ __( 'Kill switch' ) }</CardTitle>
					<Switch checked={ active } disabled={ safety.kill_switch.constant || action.isPending } onCheckedChange={ ( value ) => setConfirm( value ) } aria-label={ __( 'Kill switch' ) } />
				</div>
				<CardDescription>{ __( 'Desactiva el plugin en todo el sitio, salvo esta pantalla. Crea el archivo wp-content/imagina-turbo/disable.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				{ safety.kill_switch.constant && <Notice level="warning">{ __( 'Está activo por la constante ITB_DISABLE en wp-config.php: quítala de ahí para reactivar el plugin.' ) }</Notice> }
				{ ! safety.kill_switch.constant && <p className="itb:text-xs itb:text-zinc-500">{ __( 'También funciona sin acceso al admin: define ITB_DISABLE en wp-config.php o crea el archivo por FTP.' ) }</p> }
				<ErrorText error={ action.error } />
			</CardContent>
			<ConfirmDialog
				open={ confirm !== null }
				onOpenChange={ ( open ) => ! open && setConfirm( null ) }
				title={ confirm ? __( '¿Activar el kill switch?' ) : __( '¿Desactivar el kill switch?' ) }
				description={ confirm ? __( 'Imagina Turbo dejará de actuar en todo el sitio hasta que lo desactives.' ) : __( 'Imagina Turbo volverá a actuar con su configuración actual.' ) }
				confirmLabel={ confirm ? __( 'Activar' ) : __( 'Desactivar' ) }
				destructive={ confirm === true }
				pending={ action.isPending }
				onConfirm={ () => action.mutate( confirm === true, { onSettled: () => setConfirm( null ) } ) }
			/>
		</Card>
	);
}

function OptimizationsOffCard( { safety }: { safety: Safety } ) {
	const [ confirm, setConfirm ] = useState<boolean | null>( null );
	const action = useAction( ( enabled: boolean ) => api<Safety>( 'safety/optimizations', 'POST', { enabled } ) );
	const state = safety.optimizations_off;

	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<CardTitle>{ __( 'Solo protección' ) }</CardTitle>
					<Switch checked={ state.active } disabled={ state.constant || action.isPending } onCheckedChange={ ( value ) => setConfirm( value ) } aria-label={ __( 'Solo protección' ) } />
				</div>
				<CardDescription>{ __( 'Apaga las optimizaciones (assets, scripts, navegación, ajustes rápidos, carga condicional de plugins, RUM) y deja el escudo, el firewall, Turnstile y la coordinación de caché. Sirve para descartar a Imagina Turbo cuando algo se ve o funciona mal, sin dejar el sitio desprotegido.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				{ state.constant && <Notice level="warning">{ __( 'Está activo por la constante ITB_DISABLE_OPTIMIZATIONS en wp-config.php: quítala de ahí para volver a encender las optimizaciones.' ) }</Notice> }
				{ ! state.constant && <p className="itb:text-xs itb:text-zinc-500">{ __( 'Al cambiarlo, la caché se purga en un minuto para que las páginas guardadas no sigan con el HTML anterior. Sin acceso al admin: define ITB_DISABLE_OPTIMIZATIONS en wp-config.php o crea el archivo wp-content/imagina-turbo/optimizations-off.' ) }</p> }
				<ErrorText error={ action.error } />
			</CardContent>
			<ConfirmDialog
				open={ confirm !== null }
				onOpenChange={ ( open ) => ! open && setConfirm( null ) }
				title={ confirm ? __( '¿Apagar las optimizaciones?' ) : __( '¿Encender de nuevo las optimizaciones?' ) }
				description={ confirm ? __( 'El sitio queda solo con la protección y la coordinación de caché. La caché se purga en un minuto.' ) : __( 'Imagina Turbo vuelve a optimizar con su configuración actual. La caché se purga en un minuto.' ) }
				confirmLabel={ confirm ? __( 'Apagar optimizaciones' ) : __( 'Encender' ) }
				destructive={ confirm === true }
				pending={ action.isPending }
				onConfirm={ () => action.mutate( confirm === true, { onSettled: () => setConfirm( null ) } ) }
			/>
		</Card>
	);
}

function SignedCookieCard( { cookie, endpoint, title, description, activeTone, activeHint, icon: Icon }: { cookie: SignedCookie; endpoint: string; title: string; description: string; activeTone: 'amber' | 'blue'; activeHint?: string; icon: typeof ShieldOff } ) {
	const [ hours, setHours ] = useState( '1' );
	const action = useAction( ( vars: { enabled: boolean; hours: number } ) => api<{ active: boolean; expires: number | null }>( endpoint, 'POST', vars ) );

	return (
		<Card>
			<CardHeader>
				<CardTitle>{ title }</CardTitle>
				<CardDescription>{ description }</CardDescription>
			</CardHeader>
			<CardContent>
				{ ! cookie.available ? (
					<Notice level="warning">{ __( 'Faltan AUTH_KEY y AUTH_SALT en wp-config.php: no se puede firmar la cookie.' ) }</Notice>
				) : cookie.active ? (
					<>
						<div className="itb:flex itb:flex-wrap itb:items-center itb:justify-between itb:gap-3">
							<span className="itb:text-[13px]">
								<Badge tone={ activeTone }>{ __( 'Activa' ) }</Badge> { __( 'hasta' ) } { formatDate( cookie.expires, config.locale ) }
							</span>
							<Button variant="outline" size="sm" disabled={ action.isPending } onClick={ () => action.mutate( { enabled: false, hours: 1 } ) }>
								{ __( 'Retirar' ) }
							</Button>
						</div>
						{ activeHint && <p className="itb:mt-3 itb:text-xs itb:text-zinc-500">{ activeHint }</p> }
					</>
				) : (
					<div className="itb:flex itb:flex-wrap itb:items-center itb:gap-2">
						<Select className="itb:w-32" value={ hours } onChange={ ( e ) => setHours( e.target.value ) } aria-label={ __( 'Duración' ) }>
							{ [ 1, 2, 4, 8 ].map( ( h ) => (
								<option key={ h } value={ h }>
									{ h } { h === 1 ? __( 'hora' ) : __( 'horas' ) }
								</option>
							) ) }
						</Select>
						<Button size="sm" disabled={ action.isPending } onClick={ () => action.mutate( { enabled: true, hours: Number( hours ) } ) }>
							<Icon aria-hidden />
							{ __( 'Emitir para mí' ) }
						</Button>
					</div>
				) }
				<ErrorText error={ action.error } />
			</CardContent>
		</Card>
	);
}

function SafeModeCard( { safety }: { safety: Safety } ) {
	const [ open, setOpen ] = useState( false );
	const action = useAction( () => api<Safety>( 'safety/safe-mode/exit', 'POST' ) );
	const details = safety.safe_mode.details;

	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:justify-between">
					<CardTitle>{ __( 'Modo seguro' ) }</CardTitle>
					<Badge tone={ safety.safe_mode.active ? 'red' : 'green' }>{ safety.safe_mode.active ? __( 'Activo' ) : __( 'Inactivo' ) }</Badge>
				</div>
				<CardDescription>{ __( 'Se activa solo tras 3 errores fatales atribuibles al plugin en 5 minutos. Apaga todos los módulos.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				{ safety.safe_mode.active && details && (
					<dl className="itb:m-0 itb:mb-3">
						<KeyValue label={ __( 'Desde' ) }>{ formatDate( details.at, config.locale ) }</KeyValue>
						<KeyValue label={ __( 'Fatales' ) }>{ details.context?.count ?? '—' }</KeyValue>
						<KeyValue label={ __( 'Archivo' ) }>
							<code className="itb:text-xs">{ details.context?.file ? `${ details.context.file }:${ details.context.line ?? '' }` : '—' }</code>
						</KeyValue>
						<div className="itb:mt-2 itb:rounded-md itb:bg-zinc-50 itb:p-2 itb:font-mono itb:text-xs itb:break-words itb:text-zinc-700">{ details.context?.message ?? '—' }</div>
					</dl>
				) }
				<Button variant="outline" size="sm" disabled={ ! safety.safe_mode.active || action.isPending } onClick={ () => setOpen( true ) }>
					<RotateCcw aria-hidden />
					{ __( 'Salir del modo seguro' ) }
				</Button>
				<ErrorText error={ action.error } />
			</CardContent>
			<ConfirmDialog
				open={ open }
				onOpenChange={ setOpen }
				title={ __( '¿Salir del modo seguro?' ) }
				description={ __( 'Confirma que resolviste la causa del error. Se recompila la configuración y los módulos vuelven a actuar. Si los fatales se repiten, el modo seguro se activará de nuevo.' ) }
				confirmLabel={ __( 'Salir del modo seguro' ) }
				pending={ action.isPending }
				onConfirm={ () => action.mutate( undefined, { onSettled: () => setOpen( false ) } ) }
			/>
		</Card>
	);
}

function ConfigCard( { status }: { status: Status } ) {
	const action = useAction( () => api<{ result: CompileResult }>( 'config/recompile', 'POST' ) );
	const result = action.data?.result;

	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Configuración compilada' ) }</CardTitle>
				<CardDescription>{ __( 'Archivo PHP que lee el frontend desde OPcache. Se regenera solo al cambiar ajustes, plugins, tema o páginas de WooCommerce.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<dl className="itb:m-0 itb:mb-3">
					<KeyValue label={ __( 'Estado' ) }>{ status.config.exists ? <Badge tone="green">{ __( 'Vigente' ) }</Badge> : <Badge tone="amber">{ __( 'Falta' ) }</Badge> }</KeyValue>
					<KeyValue label="Hash">
						<code className="itb:text-xs">{ status.config.hash || '—' }</code>
					</KeyValue>
					<KeyValue label={ __( 'Generada' ) }>{ formatDate( status.config.generated, config.locale ) }</KeyValue>
					<KeyValue label={ __( 'Archivo' ) }>
						<code className="itb:text-xs">{ status.config.file }</code>
					</KeyValue>
				</dl>
				<Button variant="outline" size="sm" disabled={ action.isPending || status.safety.safe_mode.active } onClick={ () => action.mutate( undefined ) }>
					<RotateCcw aria-hidden />
					{ action.isPending ? __( 'Recompilando…' ) : __( 'Recompilar configuración' ) }
				</Button>
				{ result?.ok && <Notice level="success" className="itb:mt-3">{ __( 'Configuración recompilada.' ) }</Notice> }
				{ result && result.warnings.length > 0 && (
					<Notice level="warning" className="itb:mt-3">
						{ result.warnings.map( ( w ) => (
							<div key={ w }>{ w }</div>
						) ) }
					</Notice>
				) }
				<ErrorText error={ action.error } />
			</CardContent>
		</Card>
	);
}

const domainPattern = /^[a-z0-9.-]{2,253}$/;

const settingsSchema = z.object( {
	debug: z.boolean(),
	stagingDomains: z.string().refine(
		( value ) => value.split( /\s+/ ).filter( Boolean ).every( ( d ) => domainPattern.test( d.toLowerCase() ) ),
		{ message: __( 'Cada línea debe ser un dominio o sufijo válido (por ejemplo, .staging.misitio.com).' ) }
	),
} );

type SettingsForm = z.infer<typeof settingsSchema>;

function SettingsCard() {
	const { data, isLoading } = useQuery( { queryKey: [ 'settings' ], queryFn: () => api<PublicSettings>( 'settings' ) } );
	const action = useAction( ( vars: { debug: boolean; staging_domains: string[] } ) => api<PublicSettings>( 'settings', 'PUT', vars ) );
	const form = useForm<SettingsForm>( { resolver: zodResolver( settingsSchema ), defaultValues: { debug: false, stagingDomains: '' } } );

	useEffect( () => {
		if ( data ) {
			form.reset( { debug: data.debug, stagingDomains: data.staging_domains.join( '\n' ) } );
		}
	}, [ data, form ] );

	const onSubmit = form.handleSubmit( ( values ) =>
		action.mutate(
			{
				debug: values.debug,
				staging_domains: values.stagingDomains.split( /\s+/ ).map( ( d ) => d.trim().toLowerCase() ).filter( Boolean ),
			},
			{
				// El servidor normaliza (minúsculas, sin duplicados): el formulario muestra lo que quedó guardado.
				onSuccess: ( saved ) => form.reset( { debug: saved.debug, stagingDomains: saved.staging_domains.join( '\n' ) } ),
			}
		)
	);

	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Ajustes generales' ) }</CardTitle>
				<CardDescription>{ __( 'En dominios de staging no se aplican reglas de Cloudflare ni purgas. Se suman a los 61 de la matriz.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				{ isLoading ? (
					<Skeleton className="itb:h-32" />
				) : (
					<form onSubmit={ ( e ) => void onSubmit( e ) } className="itb:flex itb:flex-col itb:gap-3" noValidate>
						<label className="itb:flex itb:flex-col itb:gap-1.5 itb:text-[13px]">
							<span className="itb:font-medium">{ __( 'Dominios de staging propios (uno por línea)' ) }</span>
							<Textarea rows={ 3 } placeholder=".staging.misitio.com" { ...form.register( 'stagingDomains' ) } aria-invalid={ !! form.formState.errors.stagingDomains } />
							{ form.formState.errors.stagingDomains && <span className="itb:text-xs itb:text-red-600">{ form.formState.errors.stagingDomains.message }</span> }
						</label>
						<label className="itb:flex itb:items-center itb:justify-between itb:gap-3 itb:text-[13px]">
							<span>
								<span className="itb:font-medium">{ __( 'Modo depuración' ) }</span>
								<span className="itb:block itb:text-xs itb:text-zinc-500">{ __( 'Reservado para las fases siguientes (registro más detallado). Para Server-Timing usa la cookie de diagnóstico.' ) }</span>
							</span>
							<Switch checked={ form.watch( 'debug' ) } onCheckedChange={ ( value ) => form.setValue( 'debug', value, { shouldDirty: true } ) } />
						</label>
						<div>
							<Button type="submit" size="sm" disabled={ action.isPending || ! form.formState.isDirty }>
								{ action.isPending ? __( 'Guardando…' ) : __( 'Guardar' ) }
							</Button>
						</div>
						{ action.isSuccess && ! form.formState.isDirty && <Notice level="success">{ __( 'Ajustes guardados.' ) }</Notice> }
						<ErrorText error={ action.error } />
					</form>
				) }
			</CardContent>
		</Card>
	);
}

const ABILITIES = [ 'get-status', 'get-vitals', 'get-cache-status', 'get-platform-audit', 'get-events' ];

function AiCard() {
	const client = useQueryClient();
	const { data } = useQuery( { queryKey: [ 'settings' ], queryFn: () => api<PublicSettings>( 'settings' ) } );
	const action = useAction( ( aiWrite: boolean ) => api<PublicSettings>( 'settings', 'PUT', { ai_write: aiWrite } ) );
	if ( ! data ) {
		return null;
	}
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Asistentes de IA (MCP)' ) }</CardTitle>
				<CardDescription>{ __( 'Imagina Turbo registra habilidades en la Abilities API de WordPress. Con el plugin MCP Adapter, un asistente (Claude, Cursor, ChatGPT…) conectado con una contraseña de aplicación de un administrador puede leer las métricas reales, el estado de la caché y el diagnóstico.' ) }</CardDescription>
			</CardHeader>
			<CardContent className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
				{ ! data.abilities_api && <Notice level="info">{ __( 'Requiere WordPress 6.9 o posterior.' ) }</Notice> }
				<div className="itb:flex itb:flex-wrap itb:gap-1">
					{ [ ...ABILITIES, ...( data.ai_write ? [ 'purge-cache', 'set-module' ] : [] ) ].map( ( a ) => (
						<code key={ a } className="itb:rounded itb:bg-zinc-100 itb:px-1.5 itb:py-0.5 itb:text-xs">{ `imagina-turbo/${ a }` }</code>
					) ) }
				</div>
				<label className="itb:flex itb:items-center itb:justify-between itb:gap-3">
					<span>
						<span className="itb:font-medium">{ __( 'Permitir cambios' ) }</span>
						<span className="itb:block itb:text-xs itb:text-zinc-500">{ __( 'Agrega purgar la caché y encender o apagar módulos seguros (los moderados e invasivos solo desde aquí). Cada cambio pasa por las mismas validaciones del admin y queda en el registro de eventos.' ) }</span>
					</span>
					<Switch
						checked={ data.ai_write }
						disabled={ action.isPending }
						onCheckedChange={ ( v ) => action.mutate( v, { onSuccess: ( saved ) => client.setQueryData( [ 'settings' ], saved ) } ) }
						aria-label={ __( 'Permitir cambios' ) }
					/>
				</label>
				<ErrorText error={ action.error } />
			</CardContent>
		</Card>
	);
}

const importSchema = z.object( {
	plugin: z.literal( 'imagina-turbo' ),
	version: z.number().int().positive(),
	settings: z.record( z.string(), z.unknown() ),
} );

function ImportExportCard() {
	const [ pending, setPending ] = useState<z.infer<typeof importSchema> | null>( null );
	const [ parseError, setParseError ] = useState( '' );
	const [ exportError, setExportError ] = useState( '' );
	const action = useAction( ( data: unknown ) => api<PublicSettings & { skipped?: string[] }>( 'settings/import', 'POST', { data } ) );
	const skipped = action.data?.skipped ?? [];

	const exportSettings = async () => {
		setExportError( '' );
		try {
			const data = await api<unknown>( 'settings/export' );
			downloadFile( `imagina-turbo-ajustes-${ new Date().toISOString().slice( 0, 10 ) }.json`, JSON.stringify( data, null, 2 ), 'application/json' );
		} catch ( e ) {
			setExportError( e instanceof Error ? e.message : String( e ) );
		}
	};

	const onFile = async ( file: File | undefined ) => {
		setParseError( '' );
		if ( ! file ) {
			return;
		}
		if ( file.size > 1_000_000 ) {
			setParseError( __( 'El archivo es demasiado grande.' ) );
			return;
		}
		try {
			const parsed = importSchema.safeParse( JSON.parse( await file.text() ) );
			if ( ! parsed.success ) {
				setParseError( __( 'El archivo no es una exportación de Imagina Turbo.' ) );
				return;
			}
			setPending( parsed.data );
		} catch {
			setParseError( __( 'El archivo no es JSON válido.' ) );
		}
	};

	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Exportar e importar ajustes' ) }</CardTitle>
				<CardDescription>{ __( 'La exportación nunca incluye el token de Cloudflare ni datos de clientes.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<div className="itb:flex itb:flex-wrap itb:gap-2">
					<Button variant="outline" size="sm" onClick={ () => void exportSettings() }>
						<Download aria-hidden />
						{ __( 'Exportar' ) }
					</Button>
					<Button variant="outline" size="sm" asChild>
						<label className="itb:cursor-pointer">
							<Upload aria-hidden />
							{ __( 'Importar…' ) }
							<input
								type="file"
								accept="application/json,.json"
								className="itb:sr-only"
								onChange={ ( e ) => {
									void onFile( e.target.files?.[ 0 ] );
									e.target.value = '';
								} }
							/>
						</label>
					</Button>
				</div>
				{ parseError && <Notice level="error" className="itb:mt-3">{ parseError }</Notice> }
				{ exportError && <Notice level="error" className="itb:mt-3">{ exportError }</Notice> }
				{ action.isSuccess && <Notice level="success" className="itb:mt-3">{ __( 'Ajustes importados.' ) }</Notice> }
				{ action.isSuccess && skipped.length > 0 && (
					<Notice level="warning" className="itb:mt-3">
						{ __( 'No se encendieron %s: no son seguros por defecto y se activan a mano en Módulos, con su confirmación.' ).replace( '%s', skipped.join( ', ' ) ) }
					</Notice>
				) }
				<ErrorText error={ action.error } />
			</CardContent>
			<ConfirmDialog
				open={ pending !== null }
				onOpenChange={ ( open ) => ! open && setPending( null ) }
				title={ __( '¿Importar estos ajustes?' ) }
				description={ __( 'Se reemplazan los ajustes actuales y se recompila la configuración. No cambian el acceso de los asistentes de IA, el hub ni el control remoto de la flota, y los módulos que no son seguros por defecto no se encienden. Queda registrado en el registro de eventos.' ) }
				confirmLabel={ __( 'Importar' ) }
				pending={ action.isPending }
				onConfirm={ () => pending && action.mutate( pending, { onSettled: () => setPending( null ) } ) }
			/>
		</Card>
	);
}

function LicenseCard( { status }: { status: Status } ) {
	const license = status.license;
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Licencia y actualizaciones' ) }</CardTitle>
				<CardDescription>{ __( 'Gestionadas por Imagina Updater.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<dl className="itb:m-0 itb:mb-3">
					<KeyValue label={ __( 'Licencia' ) }>
						{ ! license.protected ? <Badge>{ __( 'Copia sin protección (desarrollo)' ) }</Badge> : license.licensed ? <Badge tone="green">{ __( 'Activa' ) }</Badge> : <Badge tone="red">{ __( 'No activa' ) }</Badge> }
					</KeyValue>
					{ license.masked_key && <KeyValue label={ __( 'Clave' ) }>{ license.masked_key }</KeyValue> }
					<KeyValue label="Imagina Updater Client">{ license.client_active ? __( 'Activo' ) : __( 'No instalado' ) }</KeyValue>
				</dl>
				{ license.license_page && (
					<Button variant="outline" size="sm" asChild>
						<a href={ license.license_page }>
							<ExternalLink aria-hidden />
							{ __( 'Gestionar licencia' ) }
						</a>
					</Button>
				) }
			</CardContent>
		</Card>
	);
}

function LoaderCard( { status }: { status: Status } ) {
	const loader = status.loader;
	return (
		<Card>
			<CardHeader>
				<CardTitle>{ __( 'Loader MU' ) }</CardTitle>
				<CardDescription>{ __( 'Corre antes que los demás plugins: clasifica el request, aplica el kill switch y decide la muestra del perfilador.' ) }</CardDescription>
			</CardHeader>
			<CardContent>
				<dl className="itb:m-0">
					<KeyValue label={ __( 'Instalado' ) }>{ loader.installed ? ( loader.current ? __( 'Sí, vigente' ) : __( 'Sí, desactualizado' ) ) : __( 'No' ) }</KeyValue>
					<KeyValue label={ __( 'Corrió en este request' ) }>{ loader.ran_this_request ? __( 'Sí' ) : __( 'No' ) }</KeyValue>
					<KeyValue label={ __( 'mu-plugins escribible' ) }>{ loader.writable ? __( 'Sí' ) : __( 'No' ) }</KeyValue>
					<KeyValue label={ __( 'Ruta' ) }>
						<code className="itb:text-xs">{ loader.path }</code>
					</KeyValue>
					<KeyValue label={ __( 'Directorio de datos' ) }>
						<code className="itb:text-xs">{ status.safety.data_dir.path }</code>
					</KeyValue>
				</dl>
			</CardContent>
		</Card>
	);
}

const hubSchema = z.object( {
	url: z
		.string()
		.trim()
		.max( 200 )
		.refine( ( value ) => value === '' || /^https:\/\/[^\s?#@]+$/i.test( value ) || /^http:\/\/(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(\/[^\s?#@]*)?$/i.test( value ), {
			message: __( 'Debe ser https (http solo para localhost), sin usuario, consulta ni fragmento.' ),
		} ),
} );

function HubCard() {
	const client = useQueryClient();
	const { data, isLoading, error } = useQuery( { queryKey: [ 'hub' ], queryFn: () => api<HubStatus>( 'hub' ) } );
	const [ confirmDisconnect, setConfirmDisconnect ] = useState( false );
	const form = useForm<z.infer<typeof hubSchema>>( { resolver: zodResolver( hubSchema ), defaultValues: { url: '' } } );
	const onDone = ( status: HubStatus ) => client.setQueryData( [ 'hub' ], status );
	const save = useAction( ( url: string ) => api<HubStatus>( 'hub', 'PUT', { url } ) );
	const register = useAction( () => api<HubStatus>( 'hub/register', 'POST' ) );
	const send = useAction( () => api<HubStatus>( 'hub/send', 'POST' ) );
	const disconnect = useAction( () => api<HubStatus>( 'hub', 'DELETE' ) );
	const pending = save.isPending || register.isPending || send.isPending || disconnect.isPending;
	const actionError = save.error ?? register.error ?? send.error ?? disconnect.error;

	useEffect( () => {
		if ( data ) {
			form.reset( { url: data.url } );
		}
	}, [ data, form ] );

	const reasons: Record<string, string> = {
		ok: __( 'Telemetría enviada.' ),
		nothing_pending: __( 'Nada pendiente: el siguiente lote sale al cerrar la hora.' ),
		not_registered: __( 'El sitio no está registrado en el hub.' ),
		hub_changed: __( 'La URL del hub cambió: registra el sitio de nuevo.' ),
	};
	const result = send.data?.result;

	return (
		<Card>
			<CardHeader>
				<div className="itb:flex itb:items-center itb:justify-between">
					<CardTitle>{ __( 'Hub de Imagina' ) }</CardTitle>
					{ data && <Badge tone={ data.registered ? ( data.failures > 0 ? 'amber' : 'green' ) : 'neutral' }>{ data.registered ? ( data.failures > 0 ? __( 'Con errores' ) : __( 'Conectado' ) ) : data.configured ? __( 'Sin registrar' ) : __( 'Apagado' ) }</Badge> }
				</div>
				<CardDescription>
					{ __( 'Envía cada hora métricas agregadas, el inventario de plugins y los avisos. Nunca datos de clientes, correos, pedidos ni IPs. Si el hub falla, el sitio sigue igual y se reintenta (lo de más de 24 h se descarta).' ) }
				</CardDescription>
			</CardHeader>
			<CardContent>
				{ isLoading && <Skeleton className="itb:h-24" /> }
				{ error && <Notice level="error">{ error.message }</Notice> }
				{ data && (
					<div className="itb:flex itb:flex-col itb:gap-3">
						<form
							noValidate
							className="itb:flex itb:flex-wrap itb:items-start itb:gap-2"
							onSubmit={ ( e ) => void form.handleSubmit( ( values ) => save.mutate( values.url, { onSuccess: onDone } ) )( e ) }
						>
							<div className="itb:min-w-0 itb:flex-1">
								<Input placeholder="https://hub.imaginawp.com" aria-label={ __( 'URL del hub' ) } aria-invalid={ !! form.formState.errors.url } { ...form.register( 'url' ) } />
								{ form.formState.errors.url && <span className="itb:mt-1 itb:block itb:text-xs itb:text-red-600">{ form.formState.errors.url.message }</span> }
							</div>
							<Button type="submit" size="sm" className="itb:h-9" variant="outline" disabled={ pending || ! form.formState.isDirty }>
								{ __( 'Guardar' ) }
							</Button>
						</form>
						{ data.configured && (
							<dl className="itb:m-0">
								<KeyValue label={ __( 'Sitio' ) }>{ data.registered ? <code className="itb:text-xs">{ data.site_id }</code> : '—' }</KeyValue>
								<KeyValue label={ __( 'Último envío correcto' ) }>{ formatDate( data.last_ok_at, config.locale ) }</KeyValue>
								<KeyValue label={ __( 'Horas pendientes' ) }>{ data.registered ? data.pending_hours : '—' }</KeyValue>
								{ data.failures > 0 && (
									<KeyValue label={ __( 'Próximo intento' ) }>
										{ formatDate( data.next_attempt, config.locale ) } ({ data.failures } { data.failures === 1 ? __( 'fallo' ) : __( 'fallos' ) })
									</KeyValue>
								) }
								<KeyValue label={ __( 'Licencia enviada' ) }>{ data.license ? __( 'Sí' ) : __( 'No (copia sin licencia)' ) }</KeyValue>
							</dl>
						) }
						{ data.last_error && <Notice level="warning">{ data.last_error }</Notice> }
						{ data.configured && (
							<div className="itb:flex itb:flex-wrap itb:gap-2">
								{ ! data.registered ? (
									<Button size="sm" disabled={ pending } onClick={ () => register.mutate( undefined, { onSuccess: onDone } ) }>
										<Link2 aria-hidden />
										{ register.isPending ? __( 'Registrando…' ) : __( 'Registrar el sitio' ) }
									</Button>
								) : (
									<>
										<Button size="sm" variant="outline" disabled={ pending } onClick={ () => send.mutate( undefined, { onSuccess: onDone } ) }>
											<Send aria-hidden />
											{ send.isPending ? __( 'Enviando…' ) : __( 'Enviar ahora' ) }
										</Button>
										<Button size="sm" variant="ghost" disabled={ pending } onClick={ () => setConfirmDisconnect( true ) }>
											<Unlink aria-hidden />
											{ __( 'Desconectar' ) }
										</Button>
									</>
								) }
							</div>
						) }
						{ result && <Notice level={ result.sent ? 'success' : 'info' }>{ reasons[ result.reason ] ?? result.reason }</Notice> }
						<ErrorText error={ actionError } />
					</div>
				) }
			</CardContent>
			<ConfirmDialog
				open={ confirmDisconnect }
				onOpenChange={ setConfirmDisconnect }
				title={ __( '¿Desconectar del hub?' ) }
				description={ __( 'Se borran el identificador y la clave del sitio. Para volver a conectar habrá que registrarlo de nuevo.' ) }
				confirmLabel={ __( 'Desconectar' ) }
				destructive
				pending={ disconnect.isPending }
				onConfirm={ () => disconnect.mutate( undefined, { onSuccess: onDone, onSettled: () => setConfirmDisconnect( false ) } ) }
			/>
		</Card>
	);
}

const runStatus: Record<VerifierRun[ 'status' ], string> = { queued: __( 'En cola' ), running: __( 'Corriendo' ), done: __( 'Terminada' ), error: __( 'Error' ) };

function VerifierCard() {
	const client = useQueryClient();
	const { data, isLoading, error } = useQuery( { queryKey: [ 'verifier' ], queryFn: () => api<VerifierStatus>( 'verifier' ) } );
	const [ url, setUrl ] = useState( '' );
	const [ site, setSite ] = useState( '' );
	const [ newKey, setNewKey ] = useState( '' );
	const [ run, setRun ] = useState<VerifierRun | null>( null );
	const [ runError, setRunError ] = useState( '' );
	const [ polling, setPolling ] = useState( false );
	const save = useAction( ( body: { url: string; site: string; new_key: boolean } ) => api<VerifierStatus>( 'verifier', 'PUT', body ) );
	const health = useAction( () => api<{ ok: boolean; version: string; queue: number }>( 'verifier/health' ) );
	const baseline = useAction( ( runId: string ) => api<{ updated: number }>( 'verifier/baseline', 'POST', { run_id: runId } ) );
	useEffect( () => {
		if ( data ) {
			setUrl( data.url );
			setSite( data.site || data.site_url.replace( /^https?:\/\//, '' ).replace( /[^A-Za-z0-9_.-]/g, '-' ) );
		}
	}, [ data ] );
	const onSaved = ( s: VerifierStatus ) => {
		client.setQueryData( [ 'verifier' ], s );
		setNewKey( s.new_key ?? '' );
	};
	// Pide la corrida y la sigue hasta que termina (el verificador trabaja de una en una).
	const start = async ( lighthouse: boolean ) => {
		setRunError( '' );
		setPolling( true );
		try {
			const started = await api<{ id: string }>( 'verifier/runs', 'POST', { lighthouse } );
			let current = await api<VerifierRun>( `verifier/runs/${ started.id }` );
			setRun( current );
			while ( current.status === 'queued' || current.status === 'running' ) {
				await new Promise( ( r ) => setTimeout( r, 3000 ) );
				current = await api<VerifierRun>( `verifier/runs/${ started.id }` );
				setRun( current );
			}
			void client.invalidateQueries( { queryKey: [ 'verifier' ] } );
		} catch ( e ) {
			setRunError( e instanceof Error ? e.message : String( e ) );
		} finally {
			setPolling( false );
		}
	};
	const open = async ( id: string ) => {
		setRunError( '' );
		try {
			setRun( await api<VerifierRun>( `verifier/runs/${ id }` ) );
		} catch ( e ) {
			setRunError( e instanceof Error ? e.message : String( e ) );
		}
	};
	const snippet = data && newKey ? JSON.stringify( { [ data.site ]: { key: newKey, ...Object.fromEntries( Object.entries( data.sites_json ).filter( ( [ k ] ) => k !== 'id' ) ) } }, null, 2 ) : '';
	return (
		<Card className="itb:lg:col-span-2">
			<CardHeader>
				<div className="itb:flex itb:items-center itb:justify-between">
					<CardTitle>{ __( 'Verificador externo' ) }</CardTitle>
					{ data && <Badge tone={ data.configured ? ( data.error ? 'amber' : 'green' ) : 'neutral' }>{ data.configured ? ( data.error ? __( 'Con errores' ) : __( 'Configurado' ) ) : __( 'Apagado' ) }</Badge> }
				</div>
				<CardDescription>
					{ __( 'Servicio aparte (Node + Playwright, en tu VPS; está en la carpeta verifier/ del repositorio). Abre las páginas clave como un visitante en el móvil, interactúa para que carguen los scripts retrasados y avisa de errores de JavaScript o PHP, peticiones rotas, cambios visuales y si se puede añadir al carrito. Cada noche corre también Lighthouse y el registro avisa si algo falla o baja 10 puntos. Firma cada petición; nunca recibe usuarios ni contraseñas del sitio.' ) }
				</CardDescription>
			</CardHeader>
			<CardContent>
				{ isLoading && <Skeleton className="itb:h-24" /> }
				{ error && <Notice level="error">{ error.message }</Notice> }
				{ data && (
					<div className="itb:flex itb:flex-col itb:gap-3 itb:text-[13px]">
						<div className="itb:flex itb:flex-wrap itb:items-start itb:gap-2">
							<Input className="itb:min-w-0 itb:flex-1" placeholder="https://verificador.imaginawp.com" aria-label={ __( 'URL del verificador' ) } value={ url } onChange={ ( e ) => setUrl( e.target.value ) } />
							<Input className="itb:w-56" placeholder={ __( 'Id del sitio' ) } aria-label={ __( 'Id del sitio' ) } value={ site } onChange={ ( e ) => setSite( e.target.value ) } />
							<Button size="sm" className="itb:h-9" variant="outline" disabled={ save.isPending } onClick={ () => save.mutate( { url, site, new_key: false }, { onSuccess: onSaved } ) }>
								{ __( 'Guardar' ) }
							</Button>
						</div>
						{ data.key.state !== 'none' && (
							<dl className="itb:m-0">
								<KeyValue label={ __( 'Clave' ) }>{ data.key.state === 'ok' ? `…${ data.key.last4 }` : data.key.state }</KeyValue>
								<KeyValue label={ __( 'Páginas que prueba' ) }>{ data.pages.map( ( p ) => p.label ).join( ', ' ) }</KeyValue>
							</dl>
						) }
						{ newKey && (
							<Notice level="info">
								{ __( 'Clave nueva (solo se muestra ahora). Copia este bloque dentro de "sites" en sites.json del verificador y recárgalo (docker compose kill -s HUP verifier):' ) }
								<Textarea readOnly rows={ 8 } className="itb:mt-2 itb:font-mono itb:text-xs" value={ snippet } />
							</Notice>
						) }
						{ data.error && <Notice level="warning">{ data.error }</Notice> }
						<div className="itb:flex itb:flex-wrap itb:gap-2">
							<Button size="sm" variant="ghost" disabled={ save.isPending || ! data.url } onClick={ () => save.mutate( { url, site, new_key: true }, { onSuccess: onSaved } ) }>
								<RotateCcw aria-hidden />
								{ __( 'Generar clave nueva' ) }
							</Button>
							<Button size="sm" variant="outline" disabled={ ! data.configured || health.isPending } onClick={ () => health.mutate( undefined ) }>
								<Activity aria-hidden />
								{ __( 'Probar conexión' ) }
							</Button>
							<Button size="sm" disabled={ ! data.configured || polling } onClick={ () => void start( false ) }>
								<Play aria-hidden />
								{ polling ? __( 'Corriendo…' ) : __( 'Ejecutar batería' ) }
							</Button>
							<Button size="sm" variant="outline" disabled={ ! data.configured || polling } onClick={ () => void start( true ) }>
								<Gauge aria-hidden />
								{ __( 'Batería + Lighthouse' ) }
							</Button>
						</div>
						{ health.data && <Notice level="success">{ `${ __( 'Conectado con el verificador' ) } ${ health.data.version } · ${ __( 'en cola:' ) } ${ health.data.queue }` }</Notice> }
						<ErrorText error={ save.error ?? health.error ?? baseline.error } />
						{ runError && <Notice level="error">{ runError }</Notice> }
						{ run && (
							<div className="itb:overflow-x-auto">
								<div className="itb:mb-1 itb:flex itb:flex-wrap itb:items-center itb:gap-2 itb:text-xs itb:text-zinc-500">
									<span>{ `${ run.trigger === 'nightly' ? __( 'Nocturna' ) : __( 'Manual' ) } · ${ formatDate( run.created_at, config.locale ) } · ${ runStatus[ run.status ] }` }</span>
									{ run.pass !== null && <Badge tone={ run.pass ? 'green' : 'red' }>{ run.pass ? __( 'Pasa' ) : __( 'Falla' ) }</Badge> }
									{ run.status === 'done' && run.options.visual && (
										<Button size="sm" variant="ghost" disabled={ baseline.isPending } onClick={ () => baseline.mutate( run.id ) }>
											{ baseline.data ? __( 'Referencia actualizada' ) : __( 'Usar como referencia visual' ) }
										</Button>
									) }
								</div>
								{ run.error && <Notice level="error">{ run.error }</Notice> }
								{ run.alerts.length > 0 && <Notice level="warning">{ run.alerts.join( ' · ' ) }</Notice> }
								<table className="itb:w-full itb:border-collapse">
									<thead>
										<tr className="itb:text-left itb:text-xs itb:text-zinc-500">
											<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Página' ) }</th>
											<th className="itb:py-1 itb:pr-3 itb:font-medium">{ __( 'Resultado' ) }</th>
											<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">LCP · CLS</th>
											<th className="itb:py-1 itb:pr-3 itb:text-right itb:font-medium">Lighthouse</th>
											<th className="itb:py-1 itb:font-medium">{ __( 'Detalle' ) }</th>
										</tr>
									</thead>
									<tbody>
										{ run.results.map( ( r ) => (
											<tr key={ r.url } className="itb:border-t itb:border-zinc-100 itb:align-top">
												<td className="itb:py-1.5 itb:pr-3">
													<a href={ safeHref( r.url ) } target="_blank" rel="noreferrer">{ r.label }</a>
													<span className="itb:block itb:text-xs itb:text-zinc-500">{ `HTTP ${ r.status }${ r.ttfb !== null ? ` · TTFB ${ r.ttfb } ms` : '' }` }</span>
												</td>
												<td className="itb:py-1.5 itb:pr-3">
													<Badge tone={ r.pass ? 'green' : 'red' }>{ r.pass ? __( 'Pasa' ) : __( 'Falla' ) }</Badge>
													{ r.flow && <span className="itb:block itb:text-xs itb:text-zinc-500">{ r.flow.pass ? __( 'Carrito: bien' ) : __( 'Carrito: falla' ) }</span> }
												</td>
												<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ `${ r.lcp ?? '—' } ms · ${ r.cls ?? '—' }` }</td>
												<td className="itb:py-1.5 itb:pr-3 itb:text-right itb:tabular-nums">{ r.lighthouse ? ( r.lighthouse.score ?? r.lighthouse.error ?? '—' ) : '—' }</td>
												<td className="itb:py-1.5 itb:text-xs">
													{ r.failures.slice( 0, 3 ).map( ( f ) => (
														<span key={ f } className="itb:block itb:text-red-700">{ f }</span>
													) ) }
													{ r.warnings.length > 0 && <span className="itb:block itb:text-zinc-500">{ `${ r.warnings.length } ${ r.warnings.length === 1 ? __( 'aviso' ) : __( 'avisos' ) }` }</span> }
													{ typeof r.visual === 'number' && r.visual > 0 && <span className="itb:block itb:text-zinc-500">{ `${ __( 'Cambio visual' ) }: ${ Math.round( r.visual * 100 ) } %` }</span> }
												</td>
											</tr>
										) ) }
									</tbody>
								</table>
							</div>
						) }
						{ data.runs && data.runs.length > 0 && (
							<div className="itb:overflow-x-auto">
								<p className="itb:m-0 itb:mb-1 itb:text-xs itb:text-zinc-500">{ __( 'Últimas corridas' ) }</p>
								<table className="itb:w-full itb:border-collapse">
									<tbody>
										{ data.runs.map( ( r ) => (
											<tr key={ r.id } className="itb:border-t itb:border-zinc-100">
												<td className="itb:py-1.5 itb:pr-3">
													<button type="button" className="itb:cursor-pointer itb:border-0 itb:bg-transparent itb:p-0 itb:text-left itb:text-[13px] itb:text-zinc-900 itb:underline" onClick={ () => void open( r.id ) }>
														{ formatDate( r.created_at, config.locale ) }
													</button>
												</td>
												<td className="itb:py-1.5 itb:pr-3">{ r.trigger === 'nightly' ? __( 'Nocturna' ) : __( 'Manual' ) }</td>
												<td className="itb:py-1.5 itb:pr-3">{ r.pass === null ? runStatus[ r.status ] : <Badge tone={ r.pass ? 'green' : 'red' }>{ r.pass ? __( 'Pasa' ) : __( 'Falla' ) }</Badge> }</td>
												<td className="itb:py-1.5 itb:text-xs itb:text-zinc-500">{ r.alerts.slice( 0, 2 ).join( ' · ' ) }</td>
											</tr>
										) ) }
									</tbody>
								</table>
							</div>
						) }
					</div>
				) }
			</CardContent>
		</Card>
	);
}

