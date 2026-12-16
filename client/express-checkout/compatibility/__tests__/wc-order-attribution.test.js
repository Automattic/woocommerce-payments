/**
 * Internal dependencies
 */
import { replaceProperties } from '../../__fixtures__/properties';

const ORDER_ATTRIBUTION_ELEMENT_ID =
	'wcpay-express-checkout__order-attribution-inputs';

describe( 'Order Attribution compatibility', () => {
	const mockSetOrderTracking = jest.fn();
	let restoreAttribution, ownedElement;

	const initialize = () => {
		const existing = document.getElementById(
			ORDER_ATTRIBUTION_ELEMENT_ID
		);
		try {
			jest.isolateModules( () => {
				require( '../wc-order-attribution' );
			} );
		} finally {
			if ( ! existing ) {
				ownedElement = document.getElementById(
					ORDER_ATTRIBUTION_ELEMENT_ID
				);
			}
		}
	};

	beforeEach( () => {
		ownedElement = undefined;
		restoreAttribution = replaceProperties( window, {
			wc_order_attribution: undefined,
		} );
		delete window.wc_order_attribution;
	} );

	afterEach( () => {
		ownedElement?.remove();
		restoreAttribution();
	} );

	it( 'creates the missing element without the tracking helper', () => {
		expect(
			document.getElementById( ORDER_ATTRIBUTION_ELEMENT_ID )
		).toBeNull();

		initialize();

		const element = document.getElementById( ORDER_ATTRIBUTION_ELEMENT_ID );
		expect( element ).not.toBeNull();
		expect( element.tagName.toLowerCase() ).toBe(
			'wc-order-attribution-inputs'
		);
	} );

	it( 'should not create a duplicate element if one already exists', () => {
		const existingElement = document.createElement(
			'wc-order-attribution-inputs'
		);
		existingElement.id = ORDER_ATTRIBUTION_ELEMENT_ID;
		document.body.appendChild( existingElement );
		ownedElement = existingElement;

		initialize();

		const elements = document.querySelectorAll(
			`#${ ORDER_ATTRIBUTION_ELEMENT_ID }`
		);
		expect( elements.length ).toBe( 1 );
	} );

	it( 'should call setOrderTracking when wc_order_attribution is available', () => {
		global.wc_order_attribution = {
			params: {
				allowTracking: true,
			},
			setOrderTracking: mockSetOrderTracking,
		};

		initialize();

		expect( mockSetOrderTracking ).toHaveBeenCalledWith( true );
	} );
} );
