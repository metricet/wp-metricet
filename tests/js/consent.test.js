/**
 * The browser's side of consent (Metricet_Privacy::consent_script()), run
 * against a small stand-in for the WP Consent API. Run with: node --test tests/js
 */
const test = require( 'node:test' );
const assert = require( 'node:assert' );
const path = require( 'node:path' );
const { execFileSync } = require( 'node:child_process' );

const file = path.join( __dirname, '../../includes/class-metricet-privacy.php' );
const script = execFileSync( 'php', [ '-r', 'define( "ABSPATH", 1 ); require $argv[1]; echo Metricet_Privacy::consent_script( "load();" );', file ], { encoding: 'utf8' } );

/** A page: `log` holds, in order, what the tracker was told and when it was loaded. */
function page( allowed, win = {} ) {
	const on = {};
	const log = [];
	const p = { allowed, log };
	p.window = Object.assign( { _paq: { push: ( c ) => log.push( c[ 0 ] ) }, wp_has_consent: ( category ) => 'statistics' === category && p.allowed }, win );
	p.fire = ( name ) => ( on[ name ] || [] ).forEach( ( f ) => f() );
	const document = { addEventListener: ( name, f ) => ( on[ name ] = on[ name ] || [] ).push( f ) };
	new Function( 'window', 'document', 'setTimeout', 'load', script )( p.window, document, ( f ) => f(), () => log.push( 'load' ) );
	return p;
}

test( 'the tracker is not even loaded before the visitor agrees', () => {
	const p = page( false );
	p.fire( 'DOMContentLoaded' );
	assert.deepStrictEqual( p.log, [] );
	p.allowed = true;
	p.fire( 'wp_listen_for_consent_change' );
	assert.deepStrictEqual( p.log, [ 'setConsentGiven', 'load' ] );
} );

test( 'an earlier yes reaches the tracker before it loads, or it deletes the visitor id', () => {
	const p = page( true );
	assert.deepStrictEqual( p.log, [] );
	p.fire( 'DOMContentLoaded' );
	assert.deepStrictEqual( p.log, [ 'setConsentGiven', 'load' ] );
} );

test( 'taking consent back stops it, and a new yes does not load it twice', () => {
	const p = page( true );
	p.fire( 'DOMContentLoaded' );
	p.allowed = false;
	p.fire( 'wp_listen_for_consent_change' );
	p.allowed = true;
	p.fire( 'wp_listen_for_consent_change' );
	assert.deepStrictEqual( p.log, [ 'setConsentGiven', 'load', 'forgetConsentGiven', 'setConsentGiven' ] );
} );

test( 'waits when the banner still has to find out which rules apply', () => {
	const p = page( true, { waitfor_consent_hook: '1' } );
	p.fire( 'DOMContentLoaded' );
	assert.strictEqual( p.window.metricetConsent(), false );
	assert.deepStrictEqual( p.log, [] );
	p.window.wp_consent_type = 'optout';
	p.fire( 'wp_consent_type_defined' );
	assert.deepStrictEqual( p.log, [ 'setConsentGiven', 'load' ] );
} );
