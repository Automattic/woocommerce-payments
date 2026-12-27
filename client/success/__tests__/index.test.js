/**
 * Internal dependencies
 */
import '../index';

const TEXT_COLOR = 'rgb(10, 20, 30)';
const PAGE_BACKGROUND = 'rgb(1, 2, 3)';

const renderReceipt = (
	textColor = TEXT_COLOR,
	pageBackground = PAGE_BACKGROUND
) => {
	document.body.innerHTML = `
		<div style="background-color: ${ pageBackground }">
			<div style="background-color: rgba(0, 0, 0, 0)">
				<div id="wc-payment-gateway-multibanco-instructions-container" style="color: ${ textColor }"></div>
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

	// The stylesheet works out the tints from the text color, so the script leaves them alone.
	test.each( [ 'rgb(10, 20, 30)', 'rgba(10, 20, 30, 0.8)' ] )(
		'take a %s text color, on the first solid background behind them',
		( textColor ) => {
			const container = renderReceipt( textColor );

			runSuccessScript();

			expect( colorVariables( container ) ).toEqual( {
				text: textColor,
				bg: '',
				border: '',
				'card-bg': 'rgb(1, 2, 3)',
			} );
		}
	);

	test( 'sit on white when every background behind them is transparent', () => {
		const container = renderReceipt( TEXT_COLOR, 'rgba(0, 0, 0, 0)' );

		runSuccessScript();

		expect( colorVariables( container )[ 'card-bg' ] ).toBe(
			'rgb(255, 255, 255)'
		);
	} );

	test( 'take a text color that is not rgb, and count such a background as solid', () => {
		const container = renderReceipt();
		const getComputedStyle = window.getComputedStyle.bind( window );
		jest.spyOn( window, 'getComputedStyle' ).mockImplementation(
			( element ) => {
				if ( element === container ) {
					return { color: 'oklch(0.4 0.1 250)' };
				}
				if ( element === container.parentElement ) {
					return { backgroundColor: 'oklch(0.9 0.02 250)' };
				}
				return getComputedStyle( element );
			}
		);

		runSuccessScript();

		expect( colorVariables( container ) ).toEqual( {
			text: 'oklch(0.4 0.1 250)',
			bg: '',
			border: '',
			'card-bg': 'oklch(0.9 0.02 250)',
		} );
	} );
} );
