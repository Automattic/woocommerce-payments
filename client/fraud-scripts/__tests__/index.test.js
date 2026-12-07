/**
 * Internal dependencies
 */
import enqueueFraudScripts from '..';

const V3_URL = 'https://js.stripe.com/v3/';
const DAHLIA_URL = 'https://js.stripe.com/dahlia/stripe.js';
const FRAUD_SERVICES = { stripe: {} };
const CONFIG_KEYS = [ 'wcpaySettings', 'wcpay_upe_config' ];

const addScriptTag = ( src ) => {
	const script = document.createElement( 'script' );
	script.src = src;
	document.head.appendChild( script );
	return script;
};

const getStripeJsScripts = () =>
	Array.from( document.scripts ).filter( ( script ) =>
		script.src.startsWith( 'https://js.stripe.com/' )
	);

const getStripeJsSources = () =>
	getStripeJsScripts().map( ( script ) => script.src );

describe( 'Stripe fraud script', () => {
	let originalConfig;
	let originalScripts;

	beforeEach( () => {
		originalScripts = new Set( document.scripts );
		originalConfig = CONFIG_KEYS.map( ( key ) =>
			Object.getOwnPropertyDescriptor( global, key )
		);
		CONFIG_KEYS.forEach( ( key ) => {
			delete global[ key ];
		} );
	} );

	afterEach( () => {
		CONFIG_KEYS.forEach( ( key, index ) => {
			const descriptor = originalConfig[ index ];
			if ( descriptor ) {
				Object.defineProperty( global, key, descriptor );
			} else {
				delete global[ key ];
			}
		} );

		for ( const script of Array.from( document.scripts ) ) {
			if ( ! originalScripts.has( script ) ) {
				script.remove();
			}
		}
	} );

	it( 'adds the admin Stripe.js URL when the page has none', () => {
		global.wcpaySettings = { stripeJsUrl: DAHLIA_URL };

		enqueueFraudScripts( FRAUD_SERVICES );

		expect( getStripeJsSources() ).toEqual( [
			'https://js.stripe.com/dahlia/stripe.js',
		] );
	} );

	it( 'adds the checkout Stripe.js URL when the page has none', () => {
		global.wcpay_upe_config = { stripeJsUrl: DAHLIA_URL };

		enqueueFraudScripts( FRAUD_SERVICES );

		const checkoutScripts = getStripeJsScripts();
		expect( checkoutScripts.map( ( script ) => script.src ) ).toEqual( [
			'https://js.stripe.com/dahlia/stripe.js',
		] );
		const [ checkoutScript ] = checkoutScripts;
		expect( originalScripts.has( checkoutScript ) ).toBe( false );
		checkoutScript.remove();

		global.wcpaySettings = { stripeJsUrl: V3_URL };

		enqueueFraudScripts( FRAUD_SERVICES );

		expect( getStripeJsSources() ).toEqual( [
			'https://js.stripe.com/dahlia/stripe.js',
		] );
	} );

	it( 'falls back to v3 without a configured URL', () => {
		global.wcpaySettings = {};

		enqueueFraudScripts( FRAUD_SERVICES );

		expect( getStripeJsSources() ).toEqual( [
			'https://js.stripe.com/v3/',
		] );
	} );

	it.each( [
		[ 'v3', `${ V3_URL }?ver=3.0`, DAHLIA_URL ],
		[ 'Dahlia', DAHLIA_URL, V3_URL ],
	] )(
		'does not add another tag when a %s tag is on the page',
		( _, existingSrc, configuredSrc ) => {
			global.wcpaySettings = { stripeJsUrl: configuredSrc };
			const existingScript = addScriptTag( existingSrc );

			enqueueFraudScripts( FRAUD_SERVICES );

			const scripts = getStripeJsScripts();
			expect( scripts ).toHaveLength( 1 );
			expect( scripts[ 0 ] ).toBe( existingScript );
			expect( existingScript.src ).toBe( existingSrc );
		}
	);
} );
