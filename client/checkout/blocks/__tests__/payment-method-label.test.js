/**
 * External dependencies
 */
import { render, screen, act } from '@testing-library/react';

/**
 * Internal dependencies
 */
import PaymentMethodLabel from '../payment-method-label';
import { overrideProperty } from 'jest-utils/browser-state';
import { setCachedAppearance } from 'wcpay/utils/appearance-cache';

const CheckoutLabel = ( { text, icon } ) => (
	<span>
		{ text }
		{ icon }
	</span>
);

const defaultProps = {
	components: { PaymentMethodLabel: CheckoutLabel },
	title: 'iDEAL',
	paymentMethodId: 'ideal',
	icon: '/light-icon.svg',
	darkIcon: '/dark-icon.svg',
};

const getPaymentIcon = () => screen.getByRole( 'img', { name: 'iDEAL' } );

const cacheKey = 'wcpay_appearance_blocks_checkout';
const version = 'current-style-version';
const DARK_BACKGROUND = '#121212';
const LIGHT_BACKGROUND = '#ffffff';
const cacheNightTheme = ( cacheVersion = version ) =>
	setCachedAppearance( 'blocks_checkout', cacheVersion, {
		theme: 'night',
	} );

describe( 'PaymentMethodLabel', () => {
	let checkout;
	let originalCache;
	let restoreSettings;

	beforeEach( () => {
		checkout = document.createElement( 'div' );
		document.body.appendChild( checkout );
		originalCache = localStorage.getItem( cacheKey );
		localStorage.removeItem( cacheKey );
		restoreSettings = overrideProperty( window, 'wcpay_upe_config', {
			stylesCacheVersion: version,
		} );
	} );

	afterEach( () => {
		checkout.remove();
		document.body.style.backgroundColor = '';
		restoreSettings();
		if ( originalCache === null ) {
			localStorage.removeItem( cacheKey );
		} else {
			localStorage.setItem( cacheKey, originalCache );
		}
	} );

	test( 'renders light icon by default', () => {
		cacheNightTheme( 'previous-style-version' );
		render( <PaymentMethodLabel { ...defaultProps } /> );

		expect( getPaymentIcon().src ).toBe(
			new URL( '/light-icon.svg', document.baseURI ).href
		);
	} );

	test( 'renders dark icon when cached theme is night', () => {
		cacheNightTheme();
		render( <PaymentMethodLabel { ...defaultProps } /> );

		expect( getPaymentIcon().src ).toBe(
			new URL( '/dark-icon.svg', document.baseURI ).href
		);
	} );

	test( 'renders light icon after the shopper switches the page to light mode', () => {
		document.body.style.backgroundColor = DARK_BACKGROUND;
		cacheNightTheme();
		document.body.style.backgroundColor = LIGHT_BACKGROUND;

		render( <PaymentMethodLabel { ...defaultProps } /> );

		expect( getPaymentIcon().src ).toBe(
			new URL( '/light-icon.svg', document.baseURI ).href
		);
	} );

	test( 'falls back to light icon when darkIcon is not provided', () => {
		cacheNightTheme();
		render(
			<PaymentMethodLabel { ...defaultProps } darkIcon={ undefined } />
		);

		expect( getPaymentIcon().src ).toBe(
			new URL( '/light-icon.svg', document.baseURI ).href
		);
	} );

	test( 'renders dark icon immediately on dark background without cache', () => {
		checkout.innerHTML = `
			<div id="payment" style="background-color: #fff"></div>
			<div id="payment-method" style="background-color: #fff">
				<div class="wc-block-components-radio-control-accordion-option"
					style="background-color: #171717"></div>
			</div>`;
		const paymentOption = checkout.querySelector(
			'.wc-block-components-radio-control-accordion-option'
		);
		render( <PaymentMethodLabel { ...defaultProps } />, {
			container: paymentOption,
		} );

		expect( getPaymentIcon().src ).toBe(
			new URL( '/dark-icon.svg', document.baseURI ).href
		);
	} );

	test.each( [
		[
			'dark',
			'night',
			LIGHT_BACKGROUND,
			'/light-icon.svg',
			'/dark-icon.svg',
		],
		[
			'light',
			'stripe',
			DARK_BACKGROUND,
			'/dark-icon.svg',
			'/light-icon.svg',
		],
	] )(
		'swaps to the %s icon when the event carries the %s theme and nothing is cached',
		( _, theme, pageBackground, initialIcon, expectedIcon ) => {
			document.body.style.backgroundColor = pageBackground;
			render( <PaymentMethodLabel { ...defaultProps } /> );
			expect( getPaymentIcon().src ).toBe(
				new URL( initialIcon, document.baseURI ).href
			);

			act( () => {
				window.dispatchEvent(
					new CustomEvent( 'wcpay-appearance-cached', {
						detail: { theme },
					} )
				);
			} );

			expect( getPaymentIcon().src ).toBe(
				new URL( expectedIcon, document.baseURI ).href
			);
		}
	);
} );
