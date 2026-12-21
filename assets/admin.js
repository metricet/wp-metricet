/**
 * Metricet admin: widget, summary page, embedded dashboard, settings.
 *
 * Everything shown comes from admin-ajax (the server talks to Metricet);
 * labels from Metricet are inserted with textContent, never as HTML. Locks
 * come only from Metricet's /status: removing one here unlocks nothing,
 * because Metricet does not send premium data to a free plan.
 *
 * Look: phase V, direction A (wordpress-plugin/docs/wordpress-plugin-tasks.md).
 * Charts are plain SVG drawn here; no chart library.
 */
( function () {
	'use strict';

	var cfg = window.MetricetAdmin || {};
	var t = cfg.i18n || {};
	var lang = document.documentElement.lang || 'en';
	var NS = 'http://www.w3.org/2000/svg';
	var reduceMotion = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	// ------------------------------------------------------------ helpers

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( k === 'className' ) {
				node.className = attrs[ k ];
			} else {
				node.setAttribute( k, attrs[ k ] );
			}
		} );
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	function svgEl( tag, attrs ) {
		var node = document.createElementNS( NS, tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			node.setAttribute( k, attrs[ k ] );
		} );
		return node;
	}

	/** Icons are fixed path data from this file, never from the server. */
	function icon( d, cls ) {
		var s = svgEl( 'svg', { viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' } );
		if ( cls ) {
			s.setAttribute( 'class', cls );
		}
		d.split( '|' ).forEach( function ( part ) {
			s.appendChild( svgEl( 'path', { d: part } ) );
		} );
		return s;
	}

	var ICONS = {
		visits: 'M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z|M12 9a3 3 0 1 0 0 6 3 3 0 1 0 0-6z',
		visitors: 'M9 4.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 1 0 0-7z|M2.5 20a6.5 6.5 0 0 1 13 0|M16 4.5a3.5 3.5 0 0 1 0 7|M18 14.5a6.5 6.5 0 0 1 3.5 5.5',
		pages: 'M6 3h8l4 4v14H6z|M14 3v4h4|M9 12h6|M9 16h6',
		bounce: 'M4 18c3-9 6-12 8-12s3 4 3 7 1 5 5 5|M17 15l3 3-3 3',
		online: 'M5 12.5a10 10 0 0 1 14 0|M8.5 16a5 5 0 0 1 7 0|M12 19.5h.01',
		ok: 'M5 12.5l4.5 4.5L19 7.5',
		warn: 'M12 8v5|M12 16.5v.5|M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18z',
		bad: 'M15 9l-6 6|M9 9l6 6|M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18z'
	};

	function num( n, decimals ) {
		var v = Number( n );
		return isFinite( v ) ? v.toLocaleString( lang, { maximumFractionDigits: decimals || 0 } ) : String( n );
	}

	/** Digits in the admin language (mm:ss and the like come from the server as ASCII). */
	function digits( s ) {
		return String( s ).replace( /\d/g, function ( d ) {
			return Number( d ).toLocaleString( lang );
		} );
	}

	function fmt( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( s ).replace( /%(\d+\$)?s/g, function ( m, pos ) {
			var idx = pos ? parseInt( pos, 10 ) - 1 : i++;
			return args[ idx ] !== undefined ? args[ idx ] : '';
		} );
	}

	function ajax( action, data, method ) {
		var body = new URLSearchParams( Object.assign( { action: 'metricet_' + action, nonce: cfg.nonce }, data || {} ) );
		var url = cfg.ajaxUrl;
		var opts = { credentials: 'same-origin' };
		if ( method === 'POST' ) {
			opts.method = 'POST';
			opts.body = body;
		} else {
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + body.toString();
		}
		return fetch( url, opts ).then( function ( r ) {
			return r.json();
		} );
	}

	function state( value ) {
		return value && typeof value === 'object' ? value.state : value;
	}

	function isApiUrl( url ) {
		try {
			var u = new URL( url );
			return u.origin === cfg.apiOrigin || u.host.replace( /^www\./, '' ) === new URL( cfg.apiOrigin ).host.replace( /^www\./, '' );
		} catch ( e ) {
			return false;
		}
	}

	function store( key, value ) {
		try {
			if ( value === undefined ) {
				return window.localStorage.getItem( key );
			}
			window.localStorage.setItem( key, value );
		} catch ( e ) {
			return null;
		}
		return null;
	}

	// ------------------------------------------------------------ tooltips

	/** A "?" with an explanation. Opens on hover, keyboard focus, or a tap. */
	function tip( text, title ) {
		var wrap = el( 'span', { className: 'mtp-tip' } );
		wrap.appendChild( el( 'button', { type: 'button', 'aria-label': t.whatIsThis || '?' }, '؟' ) );
		var body = el( 'span', { className: 'mtp-tip-body', role: 'tooltip' } );
		if ( title ) {
			body.appendChild( el( 'b', {}, title ) );
		}
		body.appendChild( document.createTextNode( text ) );
		wrap.appendChild( body );
		return wrap;
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '.mtp-tip > button' ) : null;
		document.querySelectorAll( '.mtp-tip.is-open' ).forEach( function ( x ) {
			if ( ! btn || x !== btn.parentNode ) {
				x.classList.remove( 'is-open' );
			}
		} );
		if ( btn ) {
			btn.parentNode.classList.toggle( 'is-open' );
		}
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			document.querySelectorAll( '.mtp-tip.is-open' ).forEach( function ( x ) {
				x.classList.remove( 'is-open' );
			} );
		}
	} );

	// ------------------------------------------------------------ motion

	function countUp( node, to, decimals, suffix ) {
		suffix = suffix || '';
		to = Number( to ) || 0;
		if ( reduceMotion || ! window.requestAnimationFrame ) {
			node.textContent = num( to, decimals ) + suffix;
			return;
		}
		var start = performance.now();
		( function step( now ) {
			var p = Math.min( 1, ( now - start ) / 700 );
			var eased = 1 - Math.pow( 1 - p, 3 );
			node.textContent = num( decimals ? to * eased : Math.round( to * eased ), decimals ) + suffix;
			if ( p < 1 ) {
				requestAnimationFrame( step );
			}
		}( start ) );
	}

	/** Smooth line through points (Catmull-Rom as cubic Béziers). */
	function smooth( pts ) {
		if ( ! pts.length ) {
			return '';
		}
		var d = 'M' + pts[ 0 ][ 0 ].toFixed( 1 ) + ',' + pts[ 0 ][ 1 ].toFixed( 1 );
		for ( var i = 0; i < pts.length - 1; i++ ) {
			var p0 = pts[ i - 1 ] || pts[ i ], p1 = pts[ i ], p2 = pts[ i + 1 ], p3 = pts[ i + 2 ] || p2;
			// Control points stay between the two ends of the segment, so the
			// curve never swings past a point: no dip below zero after a quiet
			// hour, no bump above a peak.
			var lo = Math.min( p1[ 1 ], p2[ 1 ] ), hi = Math.max( p1[ 1 ], p2[ 1 ] );
			var c1y = Math.min( hi, Math.max( lo, p1[ 1 ] + ( p2[ 1 ] - p0[ 1 ] ) / 6 ) );
			var c2y = Math.min( hi, Math.max( lo, p2[ 1 ] - ( p3[ 1 ] - p1[ 1 ] ) / 6 ) );
			d += 'C' + ( p1[ 0 ] + ( p2[ 0 ] - p0[ 0 ] ) / 6 ).toFixed( 1 ) + ',' + c1y.toFixed( 1 ) +
				' ' + ( p2[ 0 ] - ( p3[ 0 ] - p1[ 0 ] ) / 6 ).toFixed( 1 ) + ',' + c2y.toFixed( 1 ) +
				' ' + p2[ 0 ].toFixed( 1 ) + ',' + p2[ 1 ].toFixed( 1 );
		}
		return d;
	}

	/** The line draws itself; pathLength="1" lets CSS animate any length. */
	function drawn( path ) {
		path.setAttribute( 'pathLength', '1' );
		path.classList.add( 'mtp-anim-draw' );
		return path;
	}

	function sparkline( values ) {
		var s = svgEl( 'svg', { 'class': 'mtp-spark', viewBox: '0 0 200 38', preserveAspectRatio: 'none', 'aria-hidden': 'true' } );
		if ( values.length < 2 ) {
			return s;
		}
		var mn = Math.min.apply( null, values ), mx = Math.max.apply( null, values );
		var pts = values.map( function ( v, i ) {
			return [ 2 + i / ( values.length - 1 ) * 196, 34 - ( v - mn ) / ( ( mx - mn ) || 1 ) * 28 ];
		} );
		var line = smooth( pts );
		s.appendChild( svgEl( 'path', { 'class': 'area mtp-anim-fade', d: line + 'L198,38L2,38Z' } ) );
		s.appendChild( drawn( svgEl( 'path', { 'class': 'line', d: line } ) ) );
		return s;
	}

	// ------------------------------------------------------------ plan, usage, locks

	function renderPlan( box, status ) {
		var badge = document.querySelector( '[data-metricet-planbadge]' );
		if ( badge && status ) {
			var plan = status.plan || {};
			var premium = !! plan.is_premium;
			var days = typeof plan.days_remaining === 'number' ? plan.days_remaining : null;
			var name = plan.name || t.premium;
			badge.textContent = premium ? '★ ' + ( null === days ? name : fmt( t.planDays, name, num( days ) ) ) : t.free;
			badge.className = 'mtp-badge ' + ( premium ? 'is-premium' : 'is-free' );
			badge.removeAttribute( 'data-pending' );
			badge.hidden = false;
			// WP-102: free → "Buy premium"; premium ending within a week → "Renew".
			var buy = document.querySelector( '[data-metricet-buy]' );
			var url = upgradeUrl( status );
			if ( buy ) {
				var show = !! url && ( ! premium || ( null !== days && days <= 7 ) );
				if ( url ) {
					buy.href = url;
				}
				var label = buy.lastChild;
				if ( label && label.nodeType === 3 ) {
					label.nodeValue = premium ? t.renew : t.buyPremium;
				}
				buy.hidden = ! show;
			}
		}
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! status ) {
			return;
		}
		var usage = status.usage || {};
		if ( usage.mode === 'free' && usage.limit ) {
			var u = el( 'span', { className: 'mtp-usage' } );
			var pct = Math.min( 100, ( usage.used || 0 ) * 100 / usage.limit );
			var meter = el( 'span', { className: 'mtp-meter' + ( pct >= 80 ? ' is-high' : '' ), role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': String( usage.limit ), 'aria-valuenow': String( usage.used || 0 ) } );
			var fill = el( 'i' );
			meter.appendChild( fill );
			u.appendChild( meter );
			u.appendChild( el( 'span', {}, fmt( t.usageFree, num( usage.used || 0 ), num( usage.limit ) ) ) );
			u.appendChild( tip( t.tipUsage ) );
			box.appendChild( u );
			setTimeout( function () {
				fill.style.width = pct.toFixed( 1 ) + '%';
			}, 60 );
		}
		if ( usage.blocked ) {
			box.appendChild( el( 'span', { className: 'mtp-blocked' }, usage.message || usage.message_fa || t.blocked ) );
		}
		if ( status.stale ) {
			box.appendChild( el( 'span', { className: 'mtp-stale' }, t.stale ) );
		}
	}

	function upgradeUrl( status ) {
		return status && status.upgrade_url && isApiUrl( status.upgrade_url ) ? status.upgrade_url : '';
	}

	function applyRangeLocks( root, status ) {
		if ( ! status ) {
			return;
		}
		root.querySelectorAll( '[data-locked-range]' ).forEach( function ( btn ) {
			var locked = state( ( status.features || {} )[ btn.getAttribute( 'data-locked-range' ) ] ) !== 'open';
			btn.classList.toggle( 'is-locked', locked );
			btn.setAttribute( 'title', locked ? t.locked : t.openFull );
			btn.setAttribute( 'title', locked ? t.locked : '' );
			btn.onclick = function () {
				if ( locked && upgradeUrl( status ) ) {
					window.open( upgradeUrl( status ), '_blank', 'noopener' );
				} else if ( ! locked && root._openRange ) {
					root._openRange( btn.getAttribute( 'data-premium-range' ) ); // WP-108: right here
				}
			};
		} );
	}

	function renderUpsell( root, status ) {
		var box = root.querySelector( '[data-metricet-upsell]' );
		if ( ! box ) {
			return;
		}
		var url = upgradeUrl( status );
		var closedAt = Number( store( 'metricet_upsell_closed' ) ) || 0;
		var premium = status && ( status.plan || {} ).is_premium;
		box.hidden = ! url || premium || Date.now() - closedAt < 30 * 86400000;
		if ( url ) {
			box.querySelector( '[data-metricet-upgrade]' ).setAttribute( 'href', url );
		}
		var close = box.querySelector( '[data-metricet-upsell-close]' );
		close.onclick = function () {
			box.hidden = true;
			store( 'metricet_upsell_closed', String( Date.now() ) );
		};
	}

	// ------------------------------------------------------------ Jalali calendar (WP-108)

	/*
	 * Jalali <-> Gregorian through the Julian day number, after the
	 * well-known algorithm of the jalaali-js project (Borkowski's leap years
	 * with break years). Small and self-contained: the plugin loads no
	 * remote code and no date library.
	 */
	var J_BREAKS = [ -61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178 ];
	function idiv( a, b ) {
		return ~~( a / b );
	}
	function imod( a, b ) {
		return a - ~~( a / b ) * b;
	}
	function jalCal( jy ) {
		var gy = jy + 621, leapJ = -14, jp = J_BREAKS[ 0 ], jm, jump = 0, n, i;
		for ( i = 1; i < J_BREAKS.length; i++ ) {
			jm = J_BREAKS[ i ];
			jump = jm - jp;
			if ( jy < jm ) {
				break;
			}
			leapJ = leapJ + idiv( jump, 33 ) * 8 + idiv( imod( jump, 33 ), 4 );
			jp = jm;
		}
		n = jy - jp;
		leapJ = leapJ + idiv( n, 33 ) * 8 + idiv( imod( n, 33 ) + 3, 4 );
		if ( imod( jump, 33 ) === 4 && jump - n === 4 ) {
			leapJ += 1;
		}
		var leapG = idiv( gy, 4 ) - idiv( ( idiv( gy, 100 ) + 1 ) * 3, 4 ) - 150;
		if ( jump - n < 6 ) {
			n = n - jump + idiv( jump + 4, 33 ) * 33;
		}
		var leap = imod( imod( n + 1, 33 ) - 1, 4 );
		return { leap: leap === -1 ? 4 : leap, gy: gy, march: 20 + leapJ - leapG };
	}
	function g2d( gy, gm, gd ) {
		var d = idiv( ( gy + idiv( gm - 8, 6 ) + 100100 ) * 1461, 4 ) + idiv( 153 * imod( gm + 9, 12 ) + 2, 5 ) + gd - 34840408;
		return d - idiv( idiv( gy + 100100 + idiv( gm - 8, 6 ), 100 ) * 3, 4 ) + 752;
	}
	function d2g( jdn ) {
		var j = 4 * jdn + 139361631;
		j = j + idiv( idiv( 4 * jdn + 183187720, 146097 ) * 3, 4 ) * 4 - 3908;
		var i = idiv( imod( j, 1461 ), 4 ) * 5 + 308;
		var gm = imod( idiv( i, 153 ), 12 ) + 1;
		return [ idiv( j, 1461 ) - 100100 + idiv( 8 - gm, 6 ), gm, idiv( imod( i, 153 ), 5 ) + 1 ];
	}
	function j2d( jy, jm, jd ) {
		var r = jalCal( jy );
		return g2d( r.gy, 3, r.march ) + ( jm - 1 ) * 31 - idiv( jm, 7 ) * ( jm - 7 ) + jd - 1;
	}
	function d2j( jdn ) {
		var jy = d2g( jdn )[ 0 ] - 621, r = jalCal( jy ), k = jdn - g2d( r.gy, 3, r.march );
		if ( k >= 0 ) {
			if ( k <= 185 ) {
				return [ jy, 1 + idiv( k, 31 ), imod( k, 31 ) + 1 ];
			}
			k -= 186;
		} else {
			jy -= 1;
			k += 179;
			if ( r.leap === 1 ) {
				k += 1;
			}
		}
		return [ jy, 7 + idiv( k, 30 ), imod( k, 30 ) + 1 ];
	}
	function jMonthDays( jy, jm ) {
		return jm <= 6 ? 31 : jm <= 11 ? 30 : ( jalCal( jy ).leap === 0 ? 30 : 29 );
	}
	function todayJdn() {
		var d = new Date();
		return g2d( d.getFullYear(), d.getMonth() + 1, d.getDate() );
	}
	function jdnToIso( jdn ) {
		var g = d2g( jdn );
		return g[ 0 ] + '-' + ( '0' + g[ 1 ] ).slice( -2 ) + '-' + ( '0' + g[ 2 ] ).slice( -2 );
	}
	function isoToJdn( iso ) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( iso || '' );
		return m ? g2d( +m[ 1 ], +m[ 2 ], +m[ 3 ] ) : null;
	}
	function jLabel( jdn ) {
		var j = d2j( jdn );
		return digits( j[ 2 ] ) + ' ' + ( t.jMonths || [] )[ j[ 1 ] - 1 ];
	}
	function jLabelYear( jdn ) {
		return jLabel( jdn ) + ' ' + digits( d2j( jdn )[ 0 ] );
	}

	/**
	 * A small Jalali range picker: pick the first day, then the last, then
	 * Apply. Shortcuts for this month and last month. Days after today and
	 * ranges over a year cannot be applied (the server checks too).
	 */
	function rangePicker( box, onApply ) {
		var today = todayJdn(), start = null, end = null, view = d2j( today );
		var MAX = 366;

		function close() {
			box.hidden = true;
			document.removeEventListener( 'keydown', onKey );
			document.removeEventListener( 'mousedown', onOutside );
		}
		function onKey( e ) {
			if ( e.key === 'Escape' ) {
				close();
			}
		}
		function onOutside( e ) {
			if ( ! box.contains( e.target ) && ! e.target.closest( '[data-premium-range="custom"]' ) ) {
				close();
			}
		}
		function shift( n ) {
			var m = view[ 1 ] + n, y = view[ 0 ];
			if ( m < 1 ) {
				m = 12;
				y--;
			} else if ( m > 12 ) {
				m = 1;
				y++;
			}
			view = [ y, m, 1 ];
			draw();
		}
		function pick( d ) {
			if ( start === null || end !== null || d < start ) {
				start = d;
				end = null;
			} else {
				end = d;
			}
			draw();
		}
		function draw() {
			box.textContent = '';
			var head = el( 'div', { className: 'mtp-pk-head' } );
			var prev = el( 'button', { type: 'button', className: 'mtp-pk-nav is-prev', 'aria-label': t.prevMonth } );
			var next = el( 'button', { type: 'button', className: 'mtp-pk-nav is-next', 'aria-label': t.nextMonth } );
			[ prev, next ].forEach( function ( nb ) {
				var ic = svgEl( 'svg', { viewBox: '0 0 24 24', 'aria-hidden': 'true' } );
				ic.appendChild( svgEl( 'path', { d: 'M15 6l-6 6 6 6', fill: 'none', stroke: 'currentColor', 'stroke-width': '2.2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' } ) );
				nb.appendChild( ic );
			} );
			prev.onclick = function () {
				shift( -1 );
			};
			next.onclick = function () {
				shift( 1 );
			};
			var first = j2d( view[ 0 ], view[ 1 ], 1 );
			next.disabled = first + jMonthDays( view[ 0 ], view[ 1 ] ) > today;
			head.appendChild( prev );
			head.appendChild( el( 'strong', {}, ( t.jMonths || [] )[ view[ 1 ] - 1 ] + ' ' + digits( view[ 0 ] ) ) );
			head.appendChild( next );
			box.appendChild( head );

			var grid = el( 'div', { className: 'mtp-pk-grid', role: 'grid' } );
			( t.jWeekdays || [] ).forEach( function ( w ) {
				grid.appendChild( el( 'span', { className: 'mtp-pk-wd' }, w ) );
			} );
			var lead = ( imod( first, 7 ) + 2 ) % 7; // Saturday first
			for ( var b = 0; b < lead; b++ ) {
				grid.appendChild( el( 'span' ) );
			}
			for ( var i = 0; i < jMonthDays( view[ 0 ], view[ 1 ] ); i++ ) {
				( function ( d ) {
					var c = 'mtp-pk-day';
					if ( d === today ) {
						c += ' is-today';
					}
					if ( start !== null && ( d === start || d === end ) ) {
						c += ' is-edge';
					} else if ( start !== null && end !== null && d > start && d < end ) {
						c += ' is-in';
					}
					var btn = el( 'button', { type: 'button', className: c }, digits( d - first + 1 ) );
					btn.disabled = d > today;
					btn.onclick = function () {
						pick( d );
					};
					grid.appendChild( btn );
				} )( first + i );
			}
			box.appendChild( grid );

			var quick = el( 'div', { className: 'mtp-pk-quick' } );
			var cur = d2j( today );
			var thisFirst = j2d( cur[ 0 ], cur[ 1 ], 1 );
			var lastY = cur[ 1 ] === 1 ? cur[ 0 ] - 1 : cur[ 0 ], lastM = cur[ 1 ] === 1 ? 12 : cur[ 1 ] - 1;
			var lastFirst = j2d( lastY, lastM, 1 );
			[ [ t.thisMonth, thisFirst, today ], [ t.lastMonth, lastFirst, thisFirst - 1 ] ].forEach( function ( q ) {
				var qb = el( 'button', { type: 'button', className: 'mtp-pk-chip' }, q[ 0 ] );
				qb.onclick = function () {
					start = q[ 1 ];
					end = q[ 2 ];
					view = d2j( q[ 1 ] );
					draw();
				};
				quick.appendChild( qb );
			} );
			box.appendChild( quick );

			var foot = el( 'div', { className: 'mtp-pk-foot' } );
			var tooLong = start !== null && end !== null && end - start + 1 > MAX;
			var note = start === null ? t.pickStart : end === null ? t.pickEnd : tooLong ? t.rangeTooLong : fmt( t.period, jLabelYear( start ), jLabelYear( end ) );
			foot.appendChild( el( 'span', { className: 'mtp-pk-note' + ( tooLong ? ' is-bad' : '' ), role: 'status', dir: 'auto' }, note ) );
			var cancel = el( 'button', { type: 'button', className: 'mtp-btn mtp-btn-ghost' }, t.cancel );
			cancel.onclick = close;
			var apply = el( 'button', { type: 'button', className: 'mtp-btn mtp-btn-primary' }, t.apply );
			apply.disabled = start === null || end === null || tooLong;
			apply.onclick = function () {
				close();
				onApply( jdnToIso( start ), jdnToIso( end ), start, end );
			};
			foot.appendChild( cancel );
			foot.appendChild( apply );
			box.appendChild( foot );
		}

		return {
			open: function ( fromIso, toIso ) {
				start = isoToJdn( fromIso );
				end = isoToJdn( toIso );
				view = d2j( end || today );
				draw();
				box.hidden = false;
				setTimeout( function () {
					document.addEventListener( 'keydown', onKey );
					document.addEventListener( 'mousedown', onOutside );
				}, 0 );
			},
			close: close,
		};
	}

	// ------------------------------------------------------------ number cards

	function previousOf( value, trend ) {
		var tr = Number( trend );
		return isFinite( tr ) && tr > -100 ? value / ( 1 + tr / 100 ) : null;
	}

	/**
	 * @param {Object} c  label, value, decimals, suffix, trend, previous, invert, tip, icon, spark, note
	 */
	function kpiCard( c ) {
		var card = el( 'div', { className: 'mtp-card mtp-kpi' } );
		var label = el( 'div', { className: 'mtp-kpi-label' } );
		var ico = el( 'span', { className: 'mtp-kpi-ico' } );
		ico.appendChild( icon( ICONS[ c.icon ] ) );
		label.appendChild( ico );
		label.appendChild( el( 'span', {}, c.label ) );
		if ( c.tip ) {
			label.appendChild( tip( c.tip, c.label ) );
		}
		card.appendChild( label );

		var value = el( 'div', { className: 'mtp-kpi-value' } );
		card.appendChild( value );
		if ( typeof c.value === 'number' ) {
			countUp( value, c.value, c.decimals, c.suffix );
		} else {
			value.textContent = c.value;
		}

		var foot = el( 'div', { className: 'mtp-kpi-foot' } );
		var tr = Number( c.trend );
		if ( c.trend !== null && c.trend !== undefined && isFinite( tr ) ) {
			var good = c.invert ? tr <= 0 : tr >= 0;
			var dWrap = el( 'span', { className: 'mtp-tip' } );
			dWrap.appendChild( el( 'span', { className: 'mtp-delta ' + ( good ? 'is-up' : 'is-down' ), tabindex: '0' }, ( tr >= 0 ? '▲ ' : '▼ ' ) + num( Math.abs( tr ), 1 ) + '%' ) );
			if ( c.previous !== null && c.previous !== undefined ) {
				dWrap.appendChild( el( 'span', { className: 'mtp-tip-body', role: 'tooltip' }, fmt( t.prevValue, num( Math.round( c.previous ) ) ) ) );
			}
			foot.appendChild( dWrap );
			foot.appendChild( el( 'span', {}, t.vsPrevious ) );
		} else if ( c.note ) {
			foot.appendChild( el( 'span', {}, c.note ) );
		}
		card.appendChild( foot );
		if ( c.spark ) {
			card.appendChild( sparkline( c.spark ) );
		}
		return card;
	}

	function renderCards( box, s, compact ) {
		box.textContent = '';
		var totals = s.totals || {};
		var trend = s.trend || {};
		var chart = s.chart || [];
		var sparkVisits = chart.length > 1 ? chart.map( function ( p ) {
			return Number( p.visits ) || 0;
		} ) : null;
		var sparkVisitors = chart.length > 1 ? chart.map( function ( p ) {
			return Number( p.visitors ) || 0;
		} ) : null;
		var visits = Number( totals.visits ) || 0;
		var pageviews = Number( totals.pageviews ) || 0;

		box.appendChild( kpiCard( {
			label: t.visits, value: visits, trend: trend.visits, icon: 'visits', spark: sparkVisits, tip: t.tipVisits,
			previous: s.previous && s.previous.visits !== undefined ? s.previous.visits : previousOf( visits, trend.visits )
		} ) );
		box.appendChild( kpiCard( {
			label: t.visitors, value: Number( totals.visitors ) || 0, trend: trend.visitors, icon: 'visitors', spark: sparkVisitors, tip: t.tipVisitors,
			previous: previousOf( Number( totals.visitors ) || 0, trend.visitors )
		} ) );
		if ( compact ) {
			box.appendChild( kpiCard( { label: t.online, value: Number( s.live_visitors ) || 0, icon: 'online', note: t.onlineNote } ) );
			return;
		}
		box.appendChild( kpiCard( {
			label: t.pageviews, value: pageviews, trend: trend.pageviews, icon: 'pages', tip: t.tipPageviews,
			previous: previousOf( pageviews, trend.pageviews ),
			note: visits ? fmt( t.perVisit, num( pageviews / visits, 1 ) ) : ''
		} ) );
		box.appendChild( kpiCard( {
			label: t.bounce, value: Number( totals.bounce_rate ) || 0, decimals: 1, suffix: '%', icon: 'bounce', tip: t.tipBounce,
			note: fmt( t.avgVisit, digits( totals.avg_duration || '00:00' ) )
		} ) );
	}

	// ------------------------------------------------------------ lists

	function renderList( ul, rows, unit ) {
		if ( ! ul ) {
			return;
		}
		ul.textContent = '';
		rows = rows || [];
		if ( ! rows.length ) {
			ul.appendChild( el( 'li', { className: 'mtp-empty' }, t.noData ) );
			return;
		}
		rows.forEach( function ( r, i ) {
			var li = el( 'li', { className: 'mtp-row', tabindex: '0' } );
			var name = el( 'span', { className: 'mtp-row-name' } );
			name.appendChild( el( 'span', { dir: 'auto' }, r.label ) );
			var bar = el( 'span', { className: 'mtp-bar' } );
			var fill = el( 'i' );
			bar.appendChild( fill );
			name.appendChild( bar );
			li.appendChild( name );
			var val = el( 'span', { className: 'mtp-row-val' }, num( r.share ) + '%' );
			val.appendChild( el( 'small', {}, num( r.visits ) ) );
			li.appendChild( val );
			var body = el( 'span', { className: 'mtp-tip-body', role: 'tooltip' } );
			body.appendChild( el( 'b', { dir: 'auto' }, r.label ) );
			body.appendChild( document.createTextNode( fmt( unit, num( r.visits ), num( r.share ) + '%' ) ) );
			li.appendChild( body );
			ul.appendChild( li );
			setTimeout( function () {
				fill.style.width = Math.max( 2, Math.min( 100, Number( r.share ) || 0 ) ) + '%';
			}, reduceMotion ? 0 : 150 + i * 90 );
		} );
	}

	// ------------------------------------------------------------ main chart

	function niceStep( max ) {
		var raw = max / 4;
		var mag = Math.pow( 10, Math.floor( Math.log( raw ) / Math.LN10 ) );
		var n = raw / mag;
		return ( n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10 ) * mag;
	}

	function renderChart( box, points, unit ) {
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		box.classList.remove( 'is-hover' );
		points = points || [];
		box._points = points;
		box._unit = unit;
		if ( points.length < 2 ) {
			box.appendChild( el( 'div', { className: 'mtp-chart-empty' }, points.length ? ( unit === 'hour' ? t.chartHourly : t.chartToday ) : t.noData ) );
			return;
		}
		box._width = box.clientWidth || 0;
		var W = Math.max( 320, box.clientWidth || 800 ), H = 250, L = 46, R = 14, T = 12, B = 30;
		var max = Math.max.apply( null, points.map( function ( p ) {
			return Math.max( Number( p.visits ) || 0, Number( p.visitors ) || 0 );
		} ).concat( [ 4 ] ) );
		var step = niceStep( max ), top = Math.ceil( max / step ) * step;
		var x = function ( i ) {
			return L + i / ( points.length - 1 ) * ( W - L - R );
		};
		var y = function ( v ) {
			return T + ( 1 - v / top ) * ( H - T - B );
		};

		var svg = svgEl( 'svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': t.chartLabel || t.visits } );
		var defs = svgEl( 'defs' );
		var gid = 'mtp-grad-' + Math.random().toString( 36 ).slice( 2 );
		var grad = svgEl( 'linearGradient', { id: gid, x1: '0', y1: '0', x2: '0', y2: '1' } );
		var s1 = svgEl( 'stop', { offset: '0', 'stop-opacity': '.28' } );
		var s2 = svgEl( 'stop', { offset: '1', 'stop-opacity': '0' } );
		s1.style.stopColor = 'var(--mtp-accent)';
		s2.style.stopColor = 'var(--mtp-accent)';
		grad.appendChild( s1 );
		grad.appendChild( s2 );
		defs.appendChild( grad );
		svg.appendChild( defs );

		var grid = svgEl( 'g', { 'class': 'grid' } );
		for ( var v = 0; v <= top + 1e-9; v += step ) {
			grid.appendChild( svgEl( 'line', { x1: L, x2: W - R, y1: y( v ).toFixed( 1 ), y2: y( v ).toFixed( 1 ) } ) );
			var tl = svgEl( 'text', { x: L - 8, y: ( y( v ) + 4 ).toFixed( 1 ), 'text-anchor': 'end' } );
			tl.textContent = num( v );
			grid.appendChild( tl );
		}
		svg.appendChild( grid );

		var maxLabels = Math.max( 3, Math.min( 7, Math.floor( ( W - L - R ) / 90 ) ) );
		var every = points.length <= maxLabels ? 1 : Math.ceil( points.length / maxLabels );
		points.forEach( function ( p, i ) {
			if ( i % every === 0 || i === points.length - 1 ) {
				if ( i !== points.length - 1 && points.length - 1 - i < every / 2 ) {
					return; // keep the last label clear of the one before
				}
				var xl = svgEl( 'text', { x: x( i ).toFixed( 1 ), y: H - 8, 'text-anchor': i === 0 ? 'start' : i === points.length - 1 ? 'end' : 'middle' } );
				xl.textContent = p.label || p.label_fa || p.date;
				svg.appendChild( xl );
			}
		} );

		var pv = points.map( function ( p, i ) {
			return [ x( i ), y( Number( p.visits ) || 0 ) ];
		} );
		var pu = points.map( function ( p, i ) {
			return [ x( i ), y( Number( p.visitors ) || 0 ) ];
		} );
		var lv = smooth( pv ), last = pv[ pv.length - 1 ];
		var area = svgEl( 'path', { 'class': 'mtp-anim-fade', d: lv + 'L' + last[ 0 ].toFixed( 1 ) + ',' + ( H - B ) + 'L' + pv[ 0 ][ 0 ].toFixed( 1 ) + ',' + ( H - B ) + 'Z', fill: 'url(#' + gid + ')' } );
		svg.appendChild( area );
		svg.appendChild( svgEl( 'path', { 'class': 'l-visitors mtp-anim-fade', d: smooth( pu ) } ) );
		svg.appendChild( drawn( svgEl( 'path', { 'class': 'l-visits', d: lv } ) ) );
		svg.appendChild( svgEl( 'circle', { 'class': 'endpoint mtp-anim-pop', cx: last[ 0 ].toFixed( 1 ), cy: last[ 1 ].toFixed( 1 ), r: '4.5' } ) );
		var cursor = svgEl( 'line', { 'class': 'cursor', y1: T, y2: H - B } );
		var dot2 = svgEl( 'circle', { 'class': 'dot2', r: '4' } );
		var dot = svgEl( 'circle', { 'class': 'dot', r: '5' } );
		svg.appendChild( cursor );
		svg.appendChild( dot2 );
		svg.appendChild( dot );
		box.appendChild( svg );

		var ctip = el( 'div', { className: 'mtp-ctip', 'aria-hidden': 'true' } );
		box.appendChild( ctip );

		function show( clientX ) {
			var rect = svg.getBoundingClientRect();
			var sx = ( clientX - rect.left ) / rect.width * W;
			var best = 0, bd = Infinity;
			pv.forEach( function ( pt, i ) {
				var d = Math.abs( pt[ 0 ] - sx );
				if ( d < bd ) {
					bd = d;
					best = i;
				}
			} );
			var p = points[ best ], a = pv[ best ], b = pu[ best ], prev = points[ best - 1 ];
			box.classList.add( 'is-hover' );
			cursor.setAttribute( 'x1', a[ 0 ] );
			cursor.setAttribute( 'x2', a[ 0 ] );
			dot.setAttribute( 'cx', a[ 0 ] );
			dot.setAttribute( 'cy', a[ 1 ] );
			dot2.setAttribute( 'cx', b[ 0 ] );
			dot2.setAttribute( 'cy', b[ 1 ] );

			ctip.textContent = '';
			ctip.appendChild( el( 'b', { dir: 'auto' }, p.tip || p.tip_fa || p.label || p.label_fa || p.date ) );
			[ [ t.visits, p.visits, '' ], [ t.visitors, p.visitors, ' is-visitors' ] ].forEach( function ( row ) {
				var r = el( 'div', { className: 'r' } );
				var lab = el( 'span' );
				lab.appendChild( el( 'i', { className: row[ 2 ] } ) );
				lab.appendChild( document.createTextNode( row[ 0 ] ) );
				r.appendChild( lab );
				r.appendChild( el( 'strong', {}, num( row[ 1 ] ) ) );
				ctip.appendChild( r );
			} );
			if ( prev && Number( prev.visits ) > 0 ) {
				var ch = ( p.visits - prev.visits ) / prev.visits * 100;
				ctip.appendChild( el( 'div', { className: 'cmp' }, ( ch >= 0 ? '▲ ' : '▼ ' ) + num( Math.abs( ch ), 1 ) + '% ' + ( unit === 'hour' ? t.vsHourBefore : unit === 'week' ? t.vsWeekBefore : t.vsDayBefore ) ) );
			}
			ctip.classList.add( 'is-on' );
			var bx = box.getBoundingClientRect();
			var px = rect.left - bx.left + a[ 0 ] / W * rect.width;
			var py = rect.top - bx.top + a[ 1 ] / H * rect.height;
			var tw = ctip.offsetWidth;
			var left = px + 14;
			if ( left + tw > bx.width ) {
				left = px - tw - 14;
			}
			ctip.style.insetInlineStart = 'auto';
			ctip.style.left = Math.max( 0, left ) + 'px';
			ctip.style.top = Math.max( 0, py - 44 ) + 'px';
		}
		function hide() {
			box.classList.remove( 'is-hover' );
			ctip.classList.remove( 'is-on' );
		}
		svg.addEventListener( 'mousemove', function ( e ) {
			show( e.clientX );
		} );
		svg.addEventListener( 'mouseleave', hide );
		svg.addEventListener( 'touchstart', function ( e ) {
			show( e.touches[ 0 ].clientX );
		}, { passive: true } );
		svg.addEventListener( 'touchmove', function ( e ) {
			show( e.touches[ 0 ].clientX );
		}, { passive: true } );
		svg.addEventListener( 'touchend', function () {
			setTimeout( hide, 1800 );
		} );
	}

	var resizeTimer;
	window.addEventListener( 'resize', function () {
		clearTimeout( resizeTimer );
		resizeTimer = setTimeout( function () {
			document.querySelectorAll( '[data-metricet-chart]' ).forEach( function ( box ) {
				// Only when the width really changed (a full-page screenshot or zoom fires resize too).
				if ( box._points && Math.abs( ( box.clientWidth || 0 ) - ( box._width || 0 ) ) > 8 ) {
					renderChart( box, box._points, box._unit );
				}
			} );
		}, 200 );
	} );

	function showError( box, message ) {
		if ( box ) {
			box.textContent = '';
			box.appendChild( el( 'p', { className: 'mtp-error' }, message || t.error ) );
		}
	}

	// ------------------------------------------------------------ widget

	function initWidget( root ) {
		ajax( 'summary', { range: '7d' } ).then( function ( res ) {
			if ( ! res.success ) {
				showError( root.querySelector( '[data-metricet-cards]' ), res.data && res.data.message );
				return;
			}
			var s = res.data.summary;
			renderPlan( root.querySelector( '[data-metricet-planbar]' ), res.data.status );
			renderCards( root.querySelector( '[data-metricet-cards]' ), s, true );
			var top = ( s.top_sources || [] )[ 0 ];
			var p = root.querySelector( '[data-metricet-top-source]' );
			if ( p && top ) {
				p.textContent = top.label + ' · ' + num( top.share ) + '%';
			}
		} ).catch( function () {
			showError( root.querySelector( '[data-metricet-cards]' ) );
		} );
	}

	// ------------------------------------------------------------ summary page

	function initSummary( root ) {
		var q = new URLSearchParams( window.location.search );
		var current = q.get( 'range' ) || root.getAttribute( 'data-range' ) || '30d';
		var custom = { from: q.get( 'from' ) || '', to: q.get( 'to' ) || '' };
		var reload = root.querySelector( '[data-metricet-reload]' );
		var customLabel = root.querySelector( '[data-metricet-custom-label]' );
		var pickerBox = root.querySelector( '[data-metricet-picker]' );
		var picker = pickerBox ? rangePicker( pickerBox, function ( from, to, a, b ) {
			custom = { from: from, to: to };
			load( 'custom' );
		} ) : null;

		/** The chosen range stays in the address, so a reload keeps it (WP-108). */
		function remember( range ) {
			try {
				var u = new URL( window.location.href );
				u.searchParams.set( 'range', range );
				if ( range === 'custom' ) {
					u.searchParams.set( 'from', custom.from );
					u.searchParams.set( 'to', custom.to );
				} else {
					u.searchParams.delete( 'from' );
					u.searchParams.delete( 'to' );
				}
				window.history.replaceState( null, '', u.toString() );
			} catch ( e ) {}
		}

		function load( range, force ) {
			current = range;
			root.querySelectorAll( 'button[data-range], button[data-premium-range]' ).forEach( function ( b ) {
				var r = b.getAttribute( 'data-range' ) || b.getAttribute( 'data-premium-range' );
				b.setAttribute( 'aria-pressed', r === range ? 'true' : 'false' );
			} );
			if ( customLabel ) {
				var a = isoToJdn( custom.from ), z = isoToJdn( custom.to );
				customLabel.textContent = range === 'custom' && a && z ? fmt( t.period, jLabel( a ), jLabel( z ) ) : t.customRange;
			}
			remember( range );
			root.classList.add( 'is-busy' );
			if ( reload ) {
				reload.classList.add( 'is-spinning' );
				reload.disabled = true;
			}
			var args = { range: range };
			if ( range === 'custom' ) {
				args.from = custom.from;
				args.to = custom.to;
			}
			if ( force ) {
				args.force = '1';
			}
			ajax( 'summary', args ).then( function ( res ) {
				root.classList.remove( 'is-busy' );
				if ( reload ) {
					reload.classList.remove( 'is-spinning' );
					reload.disabled = false;
				}
				if ( ! res.success ) {
					showError( root.querySelector( '[data-metricet-cards]' ), res.data && res.data.message );
					return;
				}
				var s = res.data.summary;
				var status = res.data.status;
				renderPlan( root.querySelector( '[data-metricet-planbar]' ), status );
				applyRangeLocks( root, status );
				renderUpsell( root, status );
				renderCards( root.querySelector( '[data-metricet-cards]' ), s, false );
				renderChart( root.querySelector( '[data-metricet-chart]' ), s.chart, s.chart_unit );
				renderList( root.querySelector( '[data-metricet-sources]' ), s.top_sources, t.rowVisits );
				renderList( root.querySelector( '[data-metricet-pages]' ), s.top_pages, t.rowVisits );

				var period = root.querySelector( '[data-metricet-period]' );
				if ( period ) {
					// WP-110: from_text/to_text/label are in the admin's language; *_fa come from older servers.
					var from = s.from_text || s.from_fa, to = s.to_text || s.to_fa;
					period.textContent = from && to && from !== to ? fmt( t.period, digits( from ), digits( to ) ) : ( s.label || s.label_fa || '' );
				}
				var live = root.querySelector( '[data-metricet-live]' );
				if ( live ) {
					live.hidden = false;
					live.querySelector( '[data-metricet-live-n]' ).textContent = num( s.live_visitors || 0 );
				}
				var upd = root.querySelector( '[data-metricet-updated]' );
				if ( upd && s.generated_at ) {
					var d = new Date( s.generated_at );
					upd.textContent = isNaN( d ) ? '' : fmt( t.updated, d.toLocaleTimeString( lang, { hour: '2-digit', minute: '2-digit' } ) );
					if ( s.refresh_throttled ) {
						upd.textContent += ' · ' + t.justRefreshed;
					}
				}
			} ).catch( function () {
				root.classList.remove( 'is-busy' );
				if ( reload ) {
					reload.classList.remove( 'is-spinning' );
					reload.disabled = false;
				}
				showError( root.querySelector( '[data-metricet-cards]' ) );
			} );
		}

		/** Premium ranges, opened by applyRangeLocks when the plan allows them. */
		root._openRange = function ( range ) {
			if ( range === 'custom' && picker ) {
				picker.open( custom.from, custom.to );
				// Under its own button, kept inside the toolbar (works LTR and RTL).
				var btn = root.querySelector( '[data-premium-range="custom"]' );
				var bar = pickerBox.parentNode.getBoundingClientRect(), b = btn.getBoundingClientRect();
				var w = pickerBox.offsetWidth;
				var left = document.dir === 'rtl' || getComputedStyle( root ).direction === 'rtl' ? b.right - bar.left - w : b.left - bar.left;
				pickerBox.style.insetInlineStart = 'auto';
				pickerBox.style.left = Math.max( 0, Math.min( left, bar.width - w ) ) + 'px';
			} else if ( range ) {
				load( range );
			}
		};

		root.querySelectorAll( 'button[data-range]' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				load( b.getAttribute( 'data-range' ) );
			} );
		} );
		if ( reload ) {
			reload.addEventListener( 'click', function () {
				load( current, true ); // WP-106: fresh numbers, past every cache
			} );
		}
		var refresh = root.querySelector( '[data-metricet-refresh]' );
		if ( refresh ) {
			refresh.addEventListener( 'click', function () {
				refresh.disabled = true;
				ajax( 'refresh_status', {}, 'POST' ).then( function () {
					refresh.disabled = false;
					load( current );
				} );
			} );
		}
		if ( current === 'custom' && ! ( isoToJdn( custom.from ) && isoToJdn( custom.to ) ) ) {
			current = '30d';
		}
		load( current );
	}

	// ------------------------------------------------------------ embedded dashboard

	/**
	 * Height protocol (wordpress-plugin/docs/wordpress-plugin-tasks.md WP-12/WP-27): back to
	 * 700px on every page load inside the iframe, then trust metricet:height.
	 * Messages are accepted from the Metricet origin only.
	 */
	function initFrame( frame ) {
		// WP-100: the outline stays until the dashboard inside says it is drawn
		// (its first metricet:height); a slow or silent page still shows after 8s.
		var stage = frame.closest( '[data-metricet-stage]' );
		var ready = function () {
			if ( stage ) {
				stage.classList.remove( 'is-loading' );
			}
		};
		setTimeout( ready, 8000 );
		frame.addEventListener( 'load', function () {
			frame.style.height = '700px';
		} );
		window.addEventListener( 'message', function ( e ) {
			if ( e.origin !== cfg.apiOrigin || e.source !== frame.contentWindow || ! e.data || typeof e.data !== 'object' ) {
				return;
			}
			if ( e.data.type === 'metricet:height' && isFinite( e.data.height ) ) {
				frame.style.height = Math.max( 300, Math.min( 20000, Number( e.data.height ) ) ) + 'px';
				ready();
			} else if ( e.data.type === 'metricet:session-expired' ) {
				ajax( 'embed_token', { page: frame.getAttribute( 'data-page' ) || 'dashboard' }, 'POST' ).then( function ( res ) {
					if ( res.success && res.data && isApiUrl( res.data.url ) ) {
						frame.src = res.data.url;
					}
				} );
			}
		} );
	}

	// ------------------------------------------------------------ settings

	var HEALTH = {
		ok: [ 'is-ok', 'ok', 'hOk' ],
		no_data_yet: [ 'is-warn', 'warn', 'hNoData' ],
		tracking_off: [ 'is-warn', 'warn', 'hOff' ],
		capped: [ 'is-warn', 'warn', 'hCapped' ],
		unknown: [ 'is-warn', 'warn', 'hUnknown' ],
		stopped: [ 'is-bad', 'bad', 'hStopped' ],
		duplicate: [ 'is-bad', 'bad', 'hDuplicate' ]
	};

	function renderHealth( box, h ) {
		var look = HEALTH[ h.state ] || HEALTH.unknown;
		box.textContent = '';
		box.className = 'mtp-health ' + look[ 0 ];
		var ico = el( 'span', { className: 'mtp-health-ico' } );
		ico.appendChild( icon( ICONS[ look[ 1 ] ] ) );
		box.appendChild( ico );
		var text = el( 'div' );
		text.appendChild( el( 'h3', {}, t[ look[ 2 ] ] || h.state ) );
		text.appendChild( el( 'p', {}, h.message || h.message_fa || '' ) );
		box.appendChild( text );

		var checks = el( 'ul', { className: 'mtp-checks' } );
		var local = h.local || {};
		function check( ok, label ) {
			var li = el( 'li' );
			li.appendChild( icon( ICONS[ ok ? 'ok' : 'warn' ], ok ? 'is-ok' : 'is-warn' ) );
			li.appendChild( document.createTextNode( label ) );
			checks.appendChild( li );
		}
		if ( local.reachable === false ) {
			check( false, t.cUnreachable );
		} else if ( local.found !== undefined ) {
			check( local.found > 0, local.found > 0 ? t.cSnippet : t.cNoSnippet );
			if ( local.found > 1 ) {
				check( false, t.cDuplicate );
			}
		}
		if ( h.last_visit_text || h.last_visit_fa ) {
			check( true, fmt( t.cLastVisit, digits( h.last_visit_text || h.last_visit_fa ) ) );
		}
		box.parentNode.insertBefore( checks, box.nextSibling );
		var old = checks.nextSibling;
		if ( old && old.classList && old.classList.contains( 'mtp-checks' ) ) {
			old.parentNode.removeChild( old );
		}
	}

	function initSettings( root ) {
		var healthBox = root.querySelector( '[data-metricet-health]' );
		var healthTime = root.querySelector( '[data-metricet-health-time]' );
		function health() {
			healthBox.style.opacity = '.55';
			ajax( 'health', {}, 'POST' ).then( function ( res ) {
				healthBox.style.opacity = '';
				if ( ! res.success ) {
					showError( healthBox, res.data && res.data.message );
					return;
				}
				renderHealth( healthBox, res.data );
				if ( healthTime ) {
					healthTime.textContent = fmt( t.healthChecked, new Date().toLocaleTimeString( lang, { hour: '2-digit', minute: '2-digit' } ) );
				}
			} ).catch( function () {
				healthBox.style.opacity = '';
				showError( healthBox );
			} );
		}
		var run = root.querySelector( '[data-metricet-health-run]' );
		if ( run ) {
			run.addEventListener( 'click', health );
		}
		health();

		// The consent switch saves itself (the form posts with its nonce, as before).
		root.querySelectorAll( '[data-metricet-autosubmit] input[type="checkbox"]' ).forEach( function ( box ) {
			box.addEventListener( 'change', function () {
				box.form.submit();
			} );
		} );

		var note = root.querySelector( '[data-metricet-toggle-note]' );
		ajax( 'refresh_status', {}, 'POST' ).then( function ( res ) {
			if ( ! res.success ) {
				return;
			}
			var st = res.data.status;
			renderPlan( null, st );
			var planText = root.querySelector( '[data-metricet-plan-text]' );
			if ( planText ) {
				var plan = st.plan || {};
				planText.textContent = plan.is_premium ? ( plan.days_remaining ? fmt( t.premiumDays, num( plan.days_remaining ) ) : t.premium ) : t.free;
			}
			var locked = state( ( st.features || {} ).heatmaps ) !== 'open';
			root.querySelectorAll( '[data-metricet-lock-note]' ).forEach( function ( n ) {
				n.hidden = ! locked;
			} );
			root.querySelectorAll( '[data-metricet-toggle]' ).forEach( function ( box ) {
				var field = box.getAttribute( 'data-metricet-toggle' );
				var feature = field === 'heatmap_enabled' ? 'heatmaps' : 'recordings';
				var open = state( ( st.features || {} )[ feature ] ) === 'open';
				box.checked = !! ( st.settings || {} )[ field ];
				// A locked switch can still be turned off (a lapsed plan with a stale "on").
				box.disabled = ! open && ! box.checked;
				box.addEventListener( 'change', function () {
					box.disabled = true;
					ajax( 'toggle', { field: field, on: box.checked ? '1' : '0' }, 'POST' ).then( function ( r ) {
						box.disabled = false;
						if ( ! r.success ) {
							box.checked = ! box.checked;
							note.textContent = ( r.data && r.data.message ) || t.error;
							return;
						}
						box.checked = !! r.data[ field ];
						note.textContent = fmt( t.saved, num( r.data.propagates_within_minutes || 5 ) );
					} );
				} );
			} );
			if ( note && locked ) {
				note.textContent = t.toggleLocked;
				if ( upgradeUrl( st ) ) {
					note.appendChild( document.createTextNode( ' ' ) );
					note.appendChild( el( 'a', { href: upgradeUrl( st ), target: '_blank', rel: 'noopener' }, t.upgrade ) );
				}
			}
		} );
	}

	// ------------------------------------------------------------ boot

	// Sample numbers on the connect page, in the admin language's digits.
	document.querySelectorAll( '.mtp-mock-kpis b' ).forEach( function ( b ) {
		b.textContent = num( Number( b.textContent.replace( /\D/g, '' ) ) );
	} );

	// WP-102: no stored plan yet (first visit after connecting) and this page
	// does not ask for it itself: fetch it so the header is never blank.
	var pendingPlan = document.querySelector( '[data-metricet-planbadge][data-pending]' );
	if ( pendingPlan && ! document.querySelector( '[data-metricet-summary], [data-metricet-settings]' ) ) {
		ajax( 'refresh_status', {}, 'POST' ).then( function ( res ) {
			if ( res.success ) {
				renderPlan( null, res.data.status );
			}
		} );
	}

	document.querySelectorAll( '[data-metricet-widget]' ).forEach( initWidget );
	document.querySelectorAll( '[data-metricet-summary]' ).forEach( initSummary );
	document.querySelectorAll( '[data-metricet-frame]' ).forEach( initFrame );
	document.querySelectorAll( '[data-metricet-settings]' ).forEach( initSettings );
}() );
