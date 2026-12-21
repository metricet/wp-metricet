/**
 * The calendar part of assets/admin.js, checked against the browser's own
 * Intl calendars. Run with: node --test tests/js
 */
const test = require( 'node:test' );
const assert = require( 'node:assert' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const source = fs.readFileSync( path.join( __dirname, '../../assets/admin.js' ), 'utf8' );
const from = source.indexOf( '	var J_BREAKS' );
const to = source.indexOf( '	/**\n	 * A small range picker' );

function calendar( lang, weekStart ) {
	assert.ok( from > 0 && to > from, 'The calendar part has moved.' );
	const digits = ( s ) => String( s );
	const t = { weekStart, jMonths: Array.from( { length: 12 }, ( _, i ) => 'J' + ( i + 1 ) ) };
	return new Function( 'lang', 't', 'digits', source.slice( from, to ) + '; return { toCal, fromCal, monthDays, monthName, weekStart, isoToJdn, jdnToIso, dayLabel };' )( lang, t, digits );
}

function intl( iso, cal ) {
	const parts = new Intl.DateTimeFormat( 'en-u-ca-' + cal + '-nu-latn', { year: 'numeric', month: 'numeric', day: 'numeric', timeZone: 'UTC' } ).formatToParts( new Date( iso + 'T00:00:00Z' ) );
	return [ 'year', 'month', 'day' ].map( ( type ) => parseInt( parts.find( ( p ) => p.type === type ).value, 10 ) );
}

for ( const [ lang, cal ] of [ [ 'fa-IR', 'persian' ], [ 'en-US', 'gregory' ], [ 'de-DE', 'gregory' ] ] ) {
	test( lang + ' uses the ' + cal + ' calendar', () => {
		const c = calendar( lang, 1 );
		const first = c.isoToJdn( '2015-01-01' );
		for ( let jdn = first; jdn < first + 365 * 25; jdn++ ) {
			const iso = c.jdnToIso( jdn );
			const day = c.toCal( jdn );
			assert.deepStrictEqual( day, intl( iso, cal ), iso );
			assert.strictEqual( c.fromCal( ...day ), jdn, iso );
			assert.ok( day[ 2 ] <= c.monthDays( day[ 0 ], day[ 1 ] ), iso );
		}
	} );
}

test( 'month names and the first day of the week follow the language', () => {
	const fa = calendar( 'fa-IR', 1 );
	const en = calendar( 'en-US', 1 );
	const day = en.isoToJdn( '2026-12-21' );

	assert.strictEqual( en.dayLabel( day ), '21 December' );
	assert.strictEqual( fa.dayLabel( day ), '30 J9' );
	assert.strictEqual( en.weekStart, 1, 'The WordPress setting.' );
	assert.strictEqual( fa.weekStart, 6, 'Saturday.' );
} );
