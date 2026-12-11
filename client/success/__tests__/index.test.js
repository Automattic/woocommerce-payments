const mockApplyThemeColors = jest.fn();
let mockColorsLoadError = null;
jest.mock( '../multibanco-colors', () => {
	if ( mockColorsLoadError ) {
		throw mockColorsLoadError;
	}
	return { applyThemeColors: mockApplyThemeColors };
} );

const MULTIBANCO_REFERENCE = '123 456 789';

const renderReceipt = ( { withMultibanco } ) => {
	document.body.innerHTML = withMultibanco
		? `<div id="wc-payment-gateway-multibanco-instructions-container">
				<button class="copy-btn" data-copy-value="${ MULTIBANCO_REFERENCE }"></button>
			</div>`
		: '<p>Order received</p>';
};

// Loads the script as the page does and lets its dynamic import settle.
const loadSuccessScript = async () => {
	jest.isolateModules( () => {
		require( '../index' );
	} );
	document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
};

describe( 'order received page script', () => {
	beforeEach( () => {
		mockColorsLoadError = null;
		Object.assign( navigator, {
			clipboard: { writeText: jest.fn( () => Promise.resolve() ) },
		} );
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	test( 'does not load the color code on a receipt without Multibanco instructions', async () => {
		renderReceipt( { withMultibanco: false } );

		await loadSuccessScript();

		expect( mockApplyThemeColors ).not.toHaveBeenCalled();
	} );

	test( 'tints the Multibanco instructions once the color code has loaded', async () => {
		renderReceipt( { withMultibanco: true } );

		await loadSuccessScript();

		expect( mockApplyThemeColors ).toHaveBeenCalledWith(
			document.getElementById(
				'wc-payment-gateway-multibanco-instructions-container'
			)
		);
	} );

	test( 'keeps the copy button working when the color code cannot load', async () => {
		mockColorsLoadError = new Error( 'Loading chunk failed' );
		renderReceipt( { withMultibanco: true } );

		await loadSuccessScript();
		document.querySelector( '.copy-btn' ).click();

		expect( navigator.clipboard.writeText ).toHaveBeenCalledWith(
			'123 456 789'
		);
	} );
} );
