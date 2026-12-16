/**
 * Internal dependencies
 */
import { swapDarkIcons } from '../swap-dark-icons';

function mountPaymentMethod(
	payment,
	paymentMethodType,
	imgSrcs = [ '/original.svg' ]
) {
	const container = document.createElement( 'div' );
	container.classList.add( 'wc_payment_method' );

	const label = document.createElement( 'label' );
	const imgs = imgSrcs.map( ( src ) => {
		const img = document.createElement( 'img' );
		img.src = src;
		label.appendChild( img );
		return img;
	} );

	const upeElement = document.createElement( 'div' );
	// The label sits above the payment box, which can use a lighter color.
	upeElement.classList.add( 'payment_box', 'wcpay-upe-element' );
	upeElement.style.backgroundColor = '#fff';
	upeElement.dataset.paymentMethodType = paymentMethodType;

	container.appendChild( label );
	container.appendChild( upeElement );
	payment.appendChild( container );

	return imgs;
}

describe( 'swapDarkIcons in classic checkout', () => {
	let checkout;
	let payment;
	let originalSettings;

	beforeEach( () => {
		checkout = document.createElement( 'form' );
		checkout.className = 'checkout';
		checkout.innerHTML = `
			<div id="payment-method" style="background-color: #fff"></div>
			<div id="payment" style="background-color: #171717"></div>`;
		document.body.appendChild( checkout );
		payment = checkout.querySelector( '#payment' );

		originalSettings = Object.getOwnPropertyDescriptor(
			window,
			'wcpay_upe_config'
		);
		Object.defineProperty( window, 'wcpay_upe_config', {
			configurable: true,
			value: {
				paymentMethodsConfig: {
					giropay: {
						icon: '/giropay.svg',
						darkIcon: '/dark-giropay.svg',
					},
					card: {
						icon: '/card.svg',
						darkIcon: '/dark-card.svg',
					},
				},
			},
		} );
	} );

	afterEach( () => {
		checkout.remove();
		if ( originalSettings ) {
			Object.defineProperty(
				window,
				'wcpay_upe_config',
				originalSettings
			);
		} else {
			delete window.wcpay_upe_config;
		}
	} );

	test( 'swaps non-card icons when background is dark', () => {
		const [ icon ] = mountPaymentMethod( payment, 'giropay' );

		swapDarkIcons();

		expect( icon.src ).toBe(
			new URL( '/dark-giropay.svg', document.baseURI ).href
		);
	} );

	test( 'does not swap card brand icons', () => {
		const imgs = mountPaymentMethod( payment, 'card', [
			'/visa.svg',
			'/mc.svg',
		] );

		swapDarkIcons();

		expect( imgs[ 0 ].src ).toBe(
			new URL( '/visa.svg', document.baseURI ).href
		);
		expect( imgs[ 1 ].src ).toBe(
			new URL( '/mc.svg', document.baseURI ).href
		);
	} );

	test( 'reverts to light icons when background is light', () => {
		// First swap to dark icons.
		const [ icon ] = mountPaymentMethod( payment, 'giropay' );

		swapDarkIcons();
		expect( icon.src ).toBe(
			new URL( '/dark-giropay.svg', document.baseURI ).href
		);

		// Now switch to light background and swap again.
		payment.style.backgroundColor = '#fff';
		swapDarkIcons();
		expect( icon.src ).toBe(
			new URL( '/giropay.svg', document.baseURI ).href
		);
	} );
} );
