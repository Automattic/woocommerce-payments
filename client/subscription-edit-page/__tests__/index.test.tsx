/** @format */
/**
 * External dependencies
 */
import { within } from '@testing-library/react';
import type { Root } from 'react-dom/client';

/**
 * Internal dependencies
 */
import { fetchUserTokens } from '..';
import type { Token } from '../types';
import {
	overrideProperty,
	trackIsolatedReactDocument,
} from 'jest-utils/browser-state';

const GATEWAY = 'woocommerce_payments_amazon_pay';
const cardGateway = 'woocommerce_payments';
const ajaxUrl = 'http://test.com/wp-admin/admin-ajax.php';
const NONCE = 'test-nonce';
const amazonInput =
	'_payment_method_meta[woocommerce_payments_amazon_pay][wc_order_tokens][token]';
const cardInput =
	'_payment_method_meta[woocommerce_payments][wc_order_tokens][token]';
const tokens: Token[] = [
	{ tokenId: 1, displayName: 'Visa •••• 1234', isDefault: true },
	{ tokenId: 2, displayName: 'Mastercard •••• 5678', isDefault: false },
	{ tokenId: 3, displayName: 'Amex •••• 9012', isDefault: false },
];
const otherCustomerTokens: Token[] = [
	{
		tokenId: 7,
		displayName: 'Amazon Pay (buyer@example.test)',
		isDefault: true,
	},
];
const otherCardTokens: Token[] = [
	{ tokenId: 9, displayName: 'Visa •••• 9876', isDefault: true },
];
const amazonTokens: Token[] = [
	{
		tokenId: 5,
		displayName: 'Amazon Pay (first@example.test)',
		isDefault: true,
	},
	{
		tokenId: 6,
		displayName: 'Amazon Pay (second@example.test)',
		isDefault: false,
	},
];
const tokensWithoutDefault = tokens.slice( 0, 2 ).map( ( token ) => ( {
	...token,
	isDefault: false,
} ) );

const jquery =
	jest.requireActual<
		( element: HTMLSelectElement ) => { trigger: ( event: string ) => void }
	>( 'jquery' );

const tokenResponse = ( value: Token[] ) =>
	new Response(
		JSON.stringify( { success: true, data: { tokens: value } } )
	);

type SelectorOptions = {
	userId?: number;
	value?: number;
	initialTokens?: Token[];
	gatewayId?: string;
};

function appendSelector(
	form: HTMLFormElement,
	name: string,
	gatewayId: string,
	{ userId = 0, value = 0, initialTokens = [] }: SelectorOptions
) {
	const slot = document.createElement( 'span' );
	slot.className = 'wcpay-subscription-payment-method';
	slot.setAttribute(
		'data-wcpay-pm-selector',
		JSON.stringify( {
			userId,
			value,
			tokens: initialTokens,
			gatewayId,
			ajaxUrl: ajaxUrl,
			nonce: NONCE,
		} )
	);
	const nativeSelect = document.createElement( 'select' );
	nativeSelect.name = name;
	for ( const token of initialTokens ) {
		nativeSelect.add(
			new Option(
				token.displayName,
				String( token.tokenId ),
				false,
				token.tokenId === value
			)
		);
	}
	slot.append( nativeSelect );
	form.append( slot );
	return slot;
}

let request: jest.MockedFunction< typeof fetch >;
let restoreFetch: () => void;

beforeEach( () => {
	request = jest.fn();
	restoreFetch = overrideProperty( globalThis, 'fetch', request );
} );

afterEach( () => {
	restoreFetch();
} );

describe( 'Payment method selector on the subscription editor', () => {
	let form: HTMLFormElement;
	let unmount: ( () => void ) | undefined;

	afterEach( () => {
		try {
			unmount?.();
		} finally {
			form?.remove();
			unmount = undefined;
		}
	} );

	function openEditor(
		options: SelectorOptions = {},
		includeAmazon = false
	) {
		const incomingSlots = Array.from(
			document.querySelectorAll( '.wcpay-subscription-payment-method' ),
			( element ) => ( {
				element,
				classes: element.getAttribute( 'class' ) ?? '',
			} )
		);
		const incomingCustomers = document.querySelectorAll(
			'[id="customer_user"]'
		);
		form = document.createElement( 'form' );
		form.innerHTML = `
			<label for="customer_user">Customer</label>
			<select id="customer_user">
				<option value="0">No customer</option>
				<option value="1">Customer one</option>
				<option value="2">Customer two</option>
				<option value="123">Customer 123</option>
			</select>
		`;
		const gateway = options.gatewayId ?? cardGateway;
		const name = gateway === cardGateway ? cardInput : amazonInput;
		const slot = appendSelector( form, name, gateway, options );
		const amazonSlot = includeAmazon
			? appendSelector( form, amazonInput, GATEWAY, options )
			: null;
		document.body.prepend( form );

		// The production module owns its cache and mounts its own React roots on import.
		// Track the real roots only to unmount them before removing the form.
		const roots: Root[] = [];
		const restoreJQuery = overrideProperty( globalThis, 'jQuery', jquery );
		const restoreDocument = trackIsolatedReactDocument( document );
		let act!: typeof import( '@testing-library/react' ).act;
		const closeEditor = () => {
			unmount = undefined;
			try {
				act?.( () =>
					roots.splice( 0 ).forEach( ( root ) => root.unmount() )
				);
			} finally {
				restoreDocument();
				restoreJQuery();
			}
		};
		unmount = closeEditor;
		try {
			// Hide only the bootstrap selectors. The incoming elements stay
			// attached so their focus, selection and event listeners are intact.
			for ( const { element } of incomingSlots ) {
				element.classList.remove( 'wcpay-subscription-payment-method' );
			}
			for ( const element of incomingCustomers ) {
				element.removeAttribute( 'id' );
			}
			jest.isolateModules( () => {
				( { act } = jest.requireActual(
					'@testing-library/react/pure'
				) );
				const reactDom =
					jest.requireActual< typeof import( 'react-dom/client' ) >(
						'react-dom/client'
					);
				const createRoot = reactDom.createRoot;
				const restoreCreateRoot = overrideProperty(
					reactDom,
					'createRoot',
					( ...args: Parameters< typeof createRoot > ) => {
						const root = createRoot( ...args );
						roots.push( root );
						return root;
					}
				);
				try {
					act( () => {
						jest.requireActual( '..' );
					} );
				} finally {
					restoreCreateRoot();
				}
			} );
		} finally {
			for ( const { element, classes } of incomingSlots ) {
				element.setAttribute( 'class', classes );
			}
			for ( const element of incomingCustomers ) {
				element.id = 'customer_user';
			}
		}

		const customer = within( form ).getByRole< HTMLSelectElement >(
			'combobox',
			{
				name: 'Customer',
			}
		);
		const selectCustomer = (
			userId: number,
			event: 'change' | 'select2:select' = 'change'
		) =>
			act( async () => {
				customer.value = String( userId );
				if ( event === 'select2:select' ) {
					jquery( customer ).trigger( event );
				} else {
					customer.dispatchEvent(
						new Event( event, { bubbles: true } )
					);
				}
			} );
		return {
			act,
			payment: within( slot ),
			amazon: amazonSlot ? within( amazonSlot ) : null,
			selectCustomer,
			unmount: closeEditor,
		};
	}

	test.each( [ 0, -1 ] )(
		'asks for a customer when the initial customer ID is %i',
		( userId ) => {
			const { payment } = openEditor( { userId } );

			expect(
				payment.getByRole( 'option', {
					name: 'Please select a customer first',
				} )
			).toBeInTheDocument();
		}
	);

	test( 'asks for a payment method when the selected customer has no cached tokens', () => {
		const { payment } = openEditor( { userId: 1 } );

		expect(
			payment.getByRole( 'option', {
				name: 'Please select a payment method',
			} )
		).toBeInTheDocument();
		expect( request ).not.toHaveBeenCalled();
	} );

	test( 'shows loading until the selected customer tokens arrive', async () => {
		let respond!: ( response: Response ) => void;
		const response = new Promise< Response >( ( resolve ) => {
			respond = resolve;
		} );
		request.mockReturnValueOnce( response );
		const editor = openEditor();

		expect(
			editor.payment.getByRole( 'option', {
				name: 'Please select a customer first',
			} )
		).toBeInTheDocument();
		try {
			await editor.selectCustomer( 1 );
			expect( editor.payment.getByText( 'Loading…' ) ).toBeVisible();
			expect(
				editor.payment.queryByRole( 'combobox' )
			).not.toBeInTheDocument();
		} finally {
			await editor.act( async () => {
				respond( tokenResponse( tokens ) );
				await response;
			} );
		}
		expect(
			editor.payment.queryByText( 'Loading…' )
		).not.toBeInTheDocument();
		expect(
			editor.payment.getByRole( 'option', { name: 'Visa •••• 1234' } )
		).toBeInTheDocument();
	} );

	test( 'shows the token lookup error after an unsuccessful response', async () => {
		request.mockResolvedValueOnce( new Response( null, { status: 500 } ) );
		const { payment, selectCustomer } = openEditor();

		await selectCustomer( 1 );

		expect(
			await payment.findByText( 'Failed to fetch user tokens' )
		).toBeVisible();
	} );

	test( 'renders tokens after customer select change', async () => {
		request.mockResolvedValueOnce( tokenResponse( tokens ) );
		const { payment, selectCustomer } = openEditor();

		await selectCustomer( 1 );

		expect(
			payment
				.getAllByRole< HTMLOptionElement >( 'option' )
				.map( ( option ) => [ option.value, option.textContent ] )
		).toStrictEqual( [
			[ '1', 'Visa •••• 1234' ],
			[ '2', 'Mastercard •••• 5678' ],
			[ '3', 'Amex •••• 9012' ],
		] );
	} );

	test( 'auto-selects the default token after fetch', async () => {
		request.mockResolvedValueOnce(
			tokenResponse( [ tokens[ 1 ], tokens[ 0 ] ] )
		);
		const { payment, selectCustomer } = openEditor();

		await selectCustomer( 1 );

		expect( payment.getByRole( 'combobox' ) ).toHaveValue( '1' );
		expect(
			payment.queryByRole( 'option', {
				name: 'Please select a payment method',
			} )
		).not.toBeInTheDocument();
	} );

	test( 'shows the payment placeholder when no token is marked default', async () => {
		request.mockResolvedValueOnce( tokenResponse( tokensWithoutDefault ) );
		const { payment, selectCustomer } = openEditor();

		await selectCustomer( 1 );

		expect(
			payment.getByRole( 'option', {
				name: 'Please select a payment method',
			} )
		).toBeInTheDocument();
	} );

	test( 'disables the payment placeholder', async () => {
		request.mockResolvedValueOnce( tokenResponse( tokensWithoutDefault ) );
		const { payment, selectCustomer } = openEditor();

		await selectCustomer( 1 );

		const placeholder = payment.getByRole( 'option', {
			name: 'Please select a payment method',
		} );
		expect( placeholder ).toBeDisabled();
		expect( placeholder ).toHaveValue( '0' );
	} );

	test( 'keeps the selected saved token and submits it for the configured gateway', async () => {
		request.mockResolvedValueOnce( tokenResponse( otherCustomerTokens ) );
		const editor = openEditor( {
			userId: 1,
			value: 6,
			initialTokens: amazonTokens,
			gatewayId: GATEWAY,
		} );

		const paymentSelect = editor.payment.getByRole( 'combobox' );
		expect( paymentSelect ).toHaveAttribute(
			'name',
			'_payment_method_meta[woocommerce_payments_amazon_pay][wc_order_tokens][token]'
		);
		expect( paymentSelect ).toHaveValue( '6' );
		expect( new FormData( form ).get( amazonInput ) ).toBe( '6' );
		expect( request ).not.toHaveBeenCalled();

		await editor.selectCustomer( 123, 'select2:select' );

		expect( editor.payment.getByRole( 'combobox' ) ).toHaveValue( '7' );
		expect( new FormData( form ).get( amazonInput ) ).toBe( '7' );
		expect( request ).toHaveBeenCalledTimes( 1 );
		expect( request.mock.calls[ 0 ][ 0 ] ).toBe(
			'http://test.com/wp-admin/admin-ajax.php'
		);
		expect( request.mock.calls[ 0 ][ 1 ]?.method ).toBe( 'POST' );
		expect(
			Object.fromEntries( request.mock.calls[ 0 ][ 1 ]?.body as FormData )
		).toStrictEqual( {
			action: 'wcpay_get_user_payment_tokens',
			nonce: 'test-nonce',
			user_id: '123',
			gateway_id: 'woocommerce_payments_amazon_pay',
		} );

		editor.unmount();
		await editor.selectCustomer( 2, 'select2:select' );
		await editor.selectCustomer( 2 );
		expect( request ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'caches each customer separately for each gateway', async () => {
		request.mockImplementation( ( url, options ) => {
			const fields = options?.body as FormData;
			const customerCards =
				fields.get( 'user_id' ) === '1' ? tokens : otherCardTokens;
			const result =
				fields.get( 'gateway_id' ) === GATEWAY
					? amazonTokens
					: customerCards;
			return Promise.resolve( tokenResponse( result ) );
		} );
		const { payment, amazon, selectCustomer } = openEditor( {}, true );

		await selectCustomer( 1 );
		expect( payment.getByRole( 'combobox' ) ).toHaveValue( '1' );
		expect( amazon?.getByRole( 'combobox' ) ).toHaveValue( '5' );
		expect( request ).toHaveBeenCalledTimes( 2 );

		await selectCustomer( 2 );
		expect( payment.getByRole( 'combobox' ) ).toHaveValue( '9' );
		expect(
			payment.queryByRole( 'option', { name: 'Visa •••• 1234' } )
		).not.toBeInTheDocument();
		expect( amazon?.getByRole( 'combobox' ) ).toHaveValue( '5' );
		expect( request ).toHaveBeenCalledTimes( 4 );

		await selectCustomer( 1 );
		expect(
			payment.getByRole( 'option', { name: 'Visa •••• 1234' } )
		).toBeInTheDocument();
		expect( amazon?.getByRole( 'combobox' ) ).toHaveValue( '5' );
		expect( request ).toHaveBeenCalledTimes( 4 );
	} );
} );

describe( 'fetchUserTokens', () => {
	test( 'sends correct request parameters', async () => {
		request.mockResolvedValueOnce( tokenResponse( [] ) );

		await fetchUserTokens( 123, ajaxUrl, NONCE, GATEWAY );

		expect( request ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = request.mock.calls[ 0 ];
		expect( url ).toBe( 'http://test.com/wp-admin/admin-ajax.php' );
		expect( options?.method ).toBe( 'POST' );
		expect( Object.fromEntries( options?.body as FormData ) ).toStrictEqual(
			{
				action: 'wcpay_get_user_payment_tokens',
				nonce: 'test-nonce',
				user_id: '123',
				gateway_id: 'woocommerce_payments_amazon_pay',
			}
		);
	} );

	test( 'returns tokens on successful response', async () => {
		request.mockResolvedValueOnce( tokenResponse( otherCustomerTokens ) );

		await expect(
			fetchUserTokens( 1, ajaxUrl, NONCE, GATEWAY )
		).resolves.toStrictEqual( [
			{
				tokenId: 7,
				displayName: 'Amazon Pay (buyer@example.test)',
				isDefault: true,
			},
		] );
	} );

	test( 'throws error when response is not ok', async () => {
		request.mockResolvedValueOnce( new Response( null, { status: 500 } ) );

		await expect(
			fetchUserTokens( 1, ajaxUrl, NONCE, GATEWAY )
		).rejects.toThrow( 'Failed to fetch user tokens' );
	} );

	test( 'throws error when response data is undefined', async () => {
		request.mockResolvedValueOnce( new Response( '{}' ) );

		await expect(
			fetchUserTokens( 1, ajaxUrl, NONCE, GATEWAY )
		).rejects.toThrow(
			'Failed to fetch user tokens. Please reload the page and try again.'
		);
	} );
} );
