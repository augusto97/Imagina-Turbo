/**
 * Imagina Turbo · RUM (docs/02 módulo 11). Solo se descarga en la muestra (lo decide el script en línea).
 *
 * Mide LCP (y su imagen), INP aproximado (con el script que lo causó, por Long Animation Frames), CLS, TTFB (con conexión, espera y edad de la copia), prerender (activationStart), prefetch
 * (deliveryType), recargas y bfcache (con notRestoredReasons cuando existe), y la transición desde la
 * plantilla anterior, las fuentes del propio sitio del primer render y el peso de la carga (peticiones, KB de JS, CSS y
 * total). Envía un beacon al ocultarse la página. Sin datos personales.
 */
( function () {
	var c = window.itbRum;
	// Con PerformanceObserver también hay getEntriesByType, sendBeacon y JSON (Safari 11.1+).
	if ( ! c || ! window.PerformanceObserver ) {
		return;
	}
	var R = Math.round;
	var X = Math.max;
	var P = performance;
	var L = location;
	var d = window.matchMedia && matchMedia( '(max-width: 767px)' ).matches ? 'm' : 'd';
	var r = { t: c.t, d: d };
	var sent = 0;
	var lcp;
	var inp = 0;
	var cls = 0;
	var win = 0;
	var first = 0;
	var last = 0;
	var worst;
	var frames = [];
	var nav = P.getEntriesByType( 'navigation' )[ 0 ];
	var act = ( nav && nav.activationStart ) || 0;

	function watch( type, fn, extra ) {
		try {
			var o = { type: type, buffered: true };
			for ( var k in extra ) {
				o[ k ] = extra[ k ];
			}
			new PerformanceObserver( function ( list ) {
				list.getEntries().forEach( fn );
			} ).observe( o );
		} catch ( e ) {}
	}

	if ( nav ) {
		r.b = X( 0, R( nav.responseStart - act ) );
		var type = nav.type;
		r.n = act > 0 ? 'p' : nav.deliveryType === 'navigational-prefetch' ? 'f' : type === 'reload' ? 'r' : type === 'back_forward' ? 'b' : 'n';
		// Desglose del TTFB (0.14.0): conexión (redirecciones, DNS, TCP, TLS) y espera del servidor, solo
		// en navegaciones que fueron a la red; edad de la copia según la hora de generación del HTML.
		if ( r.n === 'n' || r.n === 'r' ) {
			r.k = X( 0, R( nav.requestStart ) );
			r.w = X( 0, R( nav.responseStart - nav.requestStart ) );
			if ( c.g ) {
				r.a = X( 0, R( P.timeOrigin / 1000 - c.g ) );
			}
		}
		var nrr = nav.notRestoredReasons;
		if ( type === 'back_forward' && nrr ) {
			var x = [];
			( function walk( n ) {
				if ( ! n ) {
					return;
				}
				( n.reasons || [] ).forEach( function ( q ) {
					x.push( String( q.reason || q ).slice( 0, 40 ) );
				} );
				( n.children || [] ).forEach( walk );
			} )( nrr );
			if ( x.length ) {
				r.x = x.slice( 0, 5 );
			}
		}
	}

	watch( 'largest-contentful-paint', function ( e ) {
		lcp = e;
		r.l = X( 0, R( e.startTime - act ) );
	} );
	watch( 'layout-shift', function ( e ) {
		if ( e.hadRecentInput ) {
			return;
		}
		if ( win && e.startTime - last < 1000 && e.startTime - first < 5000 ) {
			win += e.value;
		} else {
			win = e.value;
			first = e.startTime;
		}
		last = e.startTime;
		cls = X( cls, win );
	} );
	watch( 'event', function ( e ) {
		if ( e.interactionId && e.duration > inp ) {
			inp = e.duration;
			worst = e;
		}
	}, { durationThreshold: 40 } );
	// Fotogramas largos (Chrome 123+): dicen qué script ocupó el hilo durante la peor interacción.
	watch( 'long-animation-frame', function ( f ) {
		if ( frames.push( f ) > 99 ) {
			frames.shift();
		}
	} );
	watch( 'first-input', function ( e ) {
		inp = X( inp, e.duration );
	} );

	if ( c.pf ) {
		r.pf = c.pf;
		r.pu = L.pathname;
	}

	function image() {
		var u = lcp && ( lcp.url || ( lcp.element && lcp.element.currentSrc ) );
		var a;
		if ( ! u ) {
			return;
		}
		try {
			a = new URL( u, L.href );
		} catch ( e ) {
			return;
		}
		if ( a.origin !== L.origin ) {
			return;
		}
		// La imagen destacada de la página, con cualquier tamaño (nombre-300x200.jpg).
		var base = a.pathname.split( '/' ).pop().replace( /-\d+x\d+(?=\.\w+$)/, '' );
		if ( c.f && c.f.indexOf( base ) > -1 ) {
			r.lr = 'f';
		} else {
			r.lu = a.pathname;
		}
	}

	// Fuentes del propio sitio pedidas antes del LCP (0.15.0): son las del primer render. El informe
	// diario precarga las que se repiten en una plantilla.
	function fonts() {
		var until = lcp ? lcp.startTime : 3000;
		var out = [];
		P.getEntriesByType( 'resource' ).forEach( function ( e ) {
			var a;
			if ( out.length > 1 || e.startTime > until || ! /\.(woff2?|ttf|otf)(\?|$)/i.test( e.name ) ) {
				return;
			}
			try {
				a = new URL( e.name );
			} catch ( x ) {
				return;
			}
			if ( a.origin === L.origin && out.indexOf( a.pathname ) < 0 ) {
				out.push( a.pathname );
			}
		} );
		if ( out.length ) {
			r.fo = out;
		}
	}

	// Peso de la carga (0.19.0, presupuestos): peticiones y KB de JS, CSS y total hasta el evento load,
	// sin contar caché (tamaño del cuerpo). De otros dominios, los KB solo si lo permiten
	// (Timing-Allow-Origin); la petición sí se cuenta.
	function weight() {
		var end = nav && nav.loadEventEnd;
		var q = 1;
		var j = 0;
		var s = 0;
		var t;
		if ( ! end ) {
			return;
		}
		t = nav.encodedBodySize || 0;
		P.getEntriesByType( 'resource' ).forEach( function ( e ) {
			var b = e.encodedBodySize || e.transferSize || 0;
			if ( e.startTime > end ) {
				return;
			}
			q++;
			t += b;
			if ( e.initiatorType === 'script' || /\.m?js(\?|$)/i.test( e.name ) ) {
				j += b;
			} else if ( /\.css(\?|$)/i.test( e.name ) ) {
				s += b;
			}
		} );
		r.q = q;
		r.j = R( j / 1024 );
		r.s = R( s / 1024 );
		r.kb = R( t / 1024 );
	}

	// Script que más tardó durante la peor interacción, si fue lenta (≥ 200 ms): el plugin o tema
	// (p:slug, t:slug), el núcleo, o el dominio de donde vino (h:host; el propio sitio y el código en
	// línea dan el dominio del sitio).
	function culprit() {
		var top = 0;
		var u;
		var m;
		if ( ! worst || inp < 200 ) {
			return;
		}
		frames.forEach( function ( f ) {
			if ( f.startTime < worst.startTime + worst.duration && f.startTime + f.duration > worst.startTime ) {
				( f.scripts || [] ).forEach( function ( s ) {
					if ( s.duration > top ) {
						top = s.duration;
						u = s.sourceURL || '';
					}
				} );
			}
		} );
		if ( ! top ) {
			return;
		}
		m = /\/wp-content\/(plugins|themes)\/([^/?#]+)/.exec( u );
		try {
			r.is = m ? m[ 1 ][ 0 ] + ':' + m[ 2 ] : /\/wp-includes\//.test( u ) ? 'core' : 'h:' + new URL( u ).hostname;
		} catch ( e ) {}
	}

	function post( data ) {
		navigator.sendBeacon( c.e, JSON.stringify( data ) );
	}

	function send() {
		if ( sent ) {
			return;
		}
		sent = 1;
		image();
		fonts();
		weight();
		culprit();
		if ( inp ) {
			r.i = R( inp );
		}
		r.c = R( cls * 1000 );
		post( r );
	}

	addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) {
			send();
		}
	} );
	addEventListener( 'pagehide', send );
	// Vuelta desde el bfcache: la página no se volvió a cargar.
	addEventListener( 'pageshow', function ( e ) {
		if ( e.persisted ) {
			post( { t: c.t, d: d, n: 'B' } );
		}
	} );
} )();
