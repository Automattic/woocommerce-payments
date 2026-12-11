/**
 * Internal dependencies
 */
import '../index';

const TEXT_COLOR = 'rgb(10, 20, 30)';
const PAGE_BACKGROUND = 'rgb(1, 2, 3)';

const renderReceipt = () => {
	document.body.innerHTML = `
		<div style="background-color: ${ PAGE_BACKGROUND }">
			<div style="background-color: rgba(0, 0, 0, 0)">
				<div id="wc-payment-gateway-multibanco-instructions-container" style="color: ${ TEXT_COLOR }"></div>
			</div>
		</div>`;
	return document.getElementById(
		'wc-payment-gateway-multibanco-instructions-container'
	);
};

// Runs the script as the page does. It was imported once, so one listener runs.
const runSuccessScript = () => {
	document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
};

const colorVariables = ( container ) =>
	Object.fromEntries(
		[ 'text', 'bg', 'border', 'card-bg' ].map( ( name ) => [
			name,
			container.style.getPropertyValue(
				`--woopayments-multibanco-${ name }-color`
			),
		] )
	);

describe( 'Multibanco instructions on the order received page', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		jest.restoreAllMocks();
	} );

	test( 'are tinted with the text color, on the first solid background behind them', () => {
		const container = renderReceipt();

		runSuccessScript();

		expect( colorVariables( container ) ).toEqual( {
			text: 'rgb(10, 20, 30)',
			bg: 'rgba(10, 20, 30, 0.06)',
			border: 'rgba(10, 20, 30, 0.16)',
			'card-bg': 'rgb(1, 2, 3)',
		} );
	} );

	test( 'keep the stylesheet tints when the text color is not an rgb color', () => {
		const container = renderReceipt();
		const getComputedStyle = window.getComputedStyle.bind( window );
		jest.spyOn( window, 'getComputedStyle' ).mockImplementation(
			( element ) =>
				element === container
					? { color: 'oklch(0.4 0.1 250)' }
					: getComputedStyle( element )
		);

		runSuccessScript();

		expect( colorVariables( container ) ).toEqual( {
			text: 'oklch(0.4 0.1 250)',
			bg: '',
			border: '',
			'card-bg': 'rgb(1, 2, 3)',
		} );
	} );
} );
