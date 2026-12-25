/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
// eslint-disable-next-line import/no-unresolved
import { addAction, removeAction } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import CheckoutPageSaveUser from '../checkout-page-save-user';
import BlocksCheckoutPageSaveUser from '../blocks-checkout-page-save-user';
import useWooPayUser from '../../hooks/use-woopay-user';
import useSelectedPaymentMethod from '../../hooks/use-selected-payment-method';
import request from '../../../../checkout/utils/request';
import { getConfig } from 'utils/checkout';
import { useDispatch, useSelect } from '@wordpress/data';

const jQueryActions = new Set();
const jQueryMock = ( selector ) => {
	if ( typeof selector === 'function' ) {
		return selector( jQueryMock );
	}

	return {
		on: ( event, callbackOrSelector, callback2 ) => {
			const delegated = typeof callbackOrSelector === 'string';
			const hook = `payment-request-test.jquery-event.${ selector }${
				delegated ? `.${ callbackOrSelector }` : ''
			}.${ event }`;
			jQueryActions.add( hook );
			addAction(
				hook,
				'tests',
				delegated ? callback2 : callbackOrSelector
			);
		},
		val: () => null,
		is: () => null,
		remove: () => null,
	};
};

jest.mock( '../../hooks/use-woopay-user', () => jest.fn() );
jest.mock( '../../hooks/use-selected-payment-method', () => jest.fn() );
jest.mock( 'utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );
jest.mock( '../../../../checkout/utils/request', () => jest.fn() );

jest.mock( '@wordpress/data' );

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn().mockReturnValue( true ),
	events: {
		WOOPAY_EMAIL_CHECK: 'checkout_email_address_woopay_check',
		WOOPAY_OFFERED: 'checkout_woopay_save_my_info_offered',
		WOOPAY_SKIPPED: 'woopay_skipped',
		WOOPAY_BUTTON_LOAD: 'woopay_button_load',
		WOOPAY_BUTTON_CLICK: 'woopay_button_click',
		WOOPAY_SAVE_MY_INFO_COUNTRY_CLICK:
			'checkout_woopay_save_my_info_country_click',
		WOOPAY_SAVE_MY_INFO_CLICK: 'checkout_save_my_info_click',
		WOOPAY_SAVE_MY_INFO_MOBILE_ENTER:
			'checkout_woopay_save_my_info_mobile_enter',
		WOOPAY_SAVE_MY_INFO_TOS_CLICK: 'checkout_save_my_info_tos_click',
		WOOPAY_SAVE_MY_INFO_PRIVACY_CLICK:
			'checkout_save_my_info_privacy_policy_click',
		WOOPAY_SAVE_MY_INFO_TOOLTIP_CLICK:
			'checkout_save_my_info_tooltip_click',
		WOOPAY_SAVE_MY_INFO_TOOLTIP_LEARN_MORE_CLICK:
			'checkout_save_my_info_tooltip_learn_more_click',
	},
} ) );

// The block checkout stores the section reads, by key, with the given payment method active.
const blocksCheckoutStoresWith = ( activePaymentMethod ) => ( {
	'wc/store/checkout': {
		isProcessing: () => false,
		getUseShippingAsBilling: () => true,
	},
	'wc/store/payment': {
		getActivePaymentMethod: () => activePaymentMethod,
	},
} );

const BlocksCheckoutEnvironmentMock = ( {
	children,
	phoneFields = [ 'phone', 'billing-phone', 'shipping-phone' ],
} ) => (
	<div>
		<button className="wc-block-components-checkout-place-order-button">
			Place order
		</button>
		{ phoneFields.includes( 'phone' ) && (
			<input type="text" id="phone" defaultValue="+12015555551" />
		) }
		{ phoneFields.includes( 'shipping-phone' ) && (
			<input
				type="text"
				id="shipping-phone"
				defaultValue="+12015555552"
			/>
		) }
		{ phoneFields.includes( 'billing-phone' ) && (
			<input type="text" id="billing-phone" defaultValue="+12015555553" />
		) }
		{ children }
	</div>
);

const blocksCheckout = ( phoneFields ) => (
	<BlocksCheckoutEnvironmentMock phoneFields={ phoneFields }>
		<BlocksCheckoutPageSaveUser />
	</BlocksCheckoutEnvironmentMock>
);

describe( 'CheckoutPageSaveUser', () => {
	const globalKeys = [ '$', 'jQuery', 'wc', 'wcSettings', 'wcpaySettings' ];
	let originalGlobals;
	let blocksCheckoutStores;

	beforeEach( () => {
		originalGlobals = globalKeys.map( ( key ) => [
			key,
			Object.getOwnPropertyDescriptor( window, key ),
		] );
		global.$ = jQueryMock;
		global.jQuery = jQueryMock;
		useDispatch.mockImplementation( () => {
			return {
				setValidationErrors: jest.fn(),
				clearValidationError: jest.fn(),
				setBillingAddress: jest.fn(),
				setShippingAddress: jest.fn(),
			};
		} );
		blocksCheckoutStores = blocksCheckoutStoresWith(
			'woocommerce_payments'
		);
		useSelect.mockImplementation( ( mapSelect ) =>
			mapSelect( ( storeKey ) => blocksCheckoutStores[ storeKey ] )
		);
		window.wc = {
			blocksCheckout: {
				ValidationInputError: () => <div>Dummy error element</div>,
			},
		};

		useWooPayUser.mockImplementation( () => false );
		request.mockImplementation( () => ( { then() {} } ) );
		request.mockClear();

		useSelectedPaymentMethod.mockImplementation( () => ( {
			isWCPayChosen: true,
			isNewPaymentTokenChosen: true,
		} ) );

		getConfig.mockImplementation(
			( setting ) => setting === 'forceNetworkSavedCards'
		);

		window.wcSettings = {
			wcVersion: '9.1.2',
			storePages: {
				checkout: {
					permalink: 'http://localhost/',
				},
			},
		};

		window.wcpaySettings = {
			accountStatus: {
				country: 'US',
			},
		};
	} );

	afterEach( () => {
		for ( const hook of jQueryActions ) {
			removeAction( hook, 'tests' );
		}
		jQueryActions.clear();
		for ( const [ key, descriptor ] of originalGlobals ) {
			if ( descriptor ) {
				Object.defineProperty( window, key, descriptor );
			} else {
				delete window[ key ];
			}
		}
		jest.resetAllMocks();
	} );

	it( 'should render checkbox for saving WooPay user when user is not registered and selected payment method is card', () => {
		render( <CheckoutPageSaveUser /> );
		expect(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).not.toBeChecked();
		expect(
			screen.queryAllByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).toHaveLength( 1 );
	} );

	it( 'should not render checkbox for saving WooPay user when user is already registered', () => {
		useWooPayUser.mockImplementation( () => true );

		render( <CheckoutPageSaveUser /> );
		expect(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).not.toBeInTheDocument();
	} );

	it( 'should not render checkbox for saving WooPay user when forceNetworkSavedCards is false', () => {
		getConfig.mockImplementation( () => false );

		render( <CheckoutPageSaveUser /> );
		expect(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).not.toBeInTheDocument();
	} );

	it( 'should not render checkbox for saving WooPay user when selected payment method is not card', () => {
		useSelectedPaymentMethod.mockImplementation( () => ( {
			isWCPayChosen: false,
		} ) );

		render( <CheckoutPageSaveUser /> );
		expect(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).not.toBeInTheDocument();
	} );

	it( 'should not render checkbox for saving WooPay user on blocks checkout when another payment method is active', () => {
		blocksCheckoutStores = blocksCheckoutStoresWith( 'cod' );

		render( <BlocksCheckoutPageSaveUser />, {
			wrapper: BlocksCheckoutEnvironmentMock,
		} );
		expect(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		).not.toBeInTheDocument();
	} );

	it( 'should render the save user form when checkbox is checked for classic checkout', async () => {
		render( <CheckoutPageSaveUser /> );

		const label = screen.getByLabelText(
			'Securely save my information for 1-click checkout'
		);

		expect( label ).not.toBeChecked();
		expect(
			screen.queryByTestId( 'save-user-form' )
		).not.toBeInTheDocument();

		// click on the checkbox
		await userEvent.click( label );

		expect( label ).toBeChecked();
		expect( screen.queryByTestId( 'save-user-form' ) ).toBeInTheDocument();
	} );

	it( 'should render the save user form when checkbox is checked for blocks checkout', async () => {
		render( <BlocksCheckoutPageSaveUser />, {
			wrapper: BlocksCheckoutEnvironmentMock,
		} );

		const label = screen.getByLabelText(
			'Securely save my information for 1-click checkout'
		);

		expect( label ).not.toBeChecked();
		expect(
			screen.queryByTestId( 'save-user-form' )
		).not.toBeInTheDocument();

		// click on the checkbox
		await userEvent.click( label );

		expect( label ).toBeChecked();
		expect( screen.queryByTestId( 'save-user-form' ) ).toBeInTheDocument();
		expect( screen.getAllByTestId( 'save-user-form' ) ).toHaveLength( 1 );
		expect( screen.getByText( 'Dummy error element' ) ).toBeInTheDocument();
	} );

	it( 'should not call `request` on classic checkout when checkbox is clicked', async () => {
		render( <CheckoutPageSaveUser isBlocksCheckout={ false } /> );

		expect( request ).not.toHaveBeenCalled();

		// click on the checkbox
		await userEvent.click(
			screen.queryByLabelText(
				'Securely save my information for 1-click checkout'
			)
		);

		expect( request ).not.toHaveBeenCalled();
	} );

	it( 'call `request` on blocks checkout when checkbox is clicked', async () => {
		render( <BlocksCheckoutPageSaveUser />, {
			wrapper: BlocksCheckoutEnvironmentMock,
		} );

		const label = screen.getByLabelText(
			'Securely save my information for 1-click checkout'
		);

		expect( label ).not.toBeChecked();
		expect( request ).not.toHaveBeenCalled();

		// click on the checkbox to select
		await userEvent.click( label );

		expect( label ).toBeChecked();
		await waitFor( () =>
			expect( request ).toHaveBeenLastCalledWith( 'false', {
				_ajax_nonce: false,
				save_user_in_woopay: 1,
				woopay_source_url: 'http://localhost/',
				woopay_is_blocks: 1,
				woopay_viewport: '0x0',
				woopay_user_phone_field: {
					full: '+12015555551',
				},
			} )
		);

		// click on the checkbox to unselect
		await userEvent.click( label );

		expect( label ).not.toBeChecked();
		await waitFor( () =>
			expect( request ).toHaveBeenLastCalledWith( 'false', {
				_ajax_nonce: false,
				empty: 1,
			} )
		);
	} );

	it( 'fills the phone input on blocks checkout with phone number field fallback', async () => {
		const { rerender } = render( blocksCheckout() );
		const saveMyInfoCheckbox = screen.getByLabelText(
			'Securely save my information for 1-click checkout'
		);
		const expectPhone = async ( number ) => {
			await userEvent.click( saveMyInfoCheckbox );
			expect( saveMyInfoCheckbox ).toBeChecked();
			await waitFor( () =>
				expect(
					screen.getByLabelText( 'Mobile phone number' )
				).toBeEnabled()
			);
			expect(
				screen.getByLabelText( 'Mobile phone number' )
			).toHaveValue( number );
		};

		expect( saveMyInfoCheckbox ).not.toBeChecked();
		await expectPhone( '2015555551' );

		await userEvent.click( saveMyInfoCheckbox );
		rerender( blocksCheckout( [ 'billing-phone', 'shipping-phone' ] ) );
		await expectPhone( '2015555553' );

		await userEvent.click( saveMyInfoCheckbox );
		rerender( blocksCheckout( [ 'shipping-phone' ] ) );
		await expectPhone( '2015555552' );

		await userEvent.click( saveMyInfoCheckbox );
		rerender( blocksCheckout( [] ) );
		await expectPhone( '' );
	} );

	it( 'call `request` on blocks checkout when checkbox is clicked with a phone without country code', async () => {
		render( <BlocksCheckoutPageSaveUser />, {
			wrapper: BlocksCheckoutEnvironmentMock,
		} );

		const label = screen.getByLabelText(
			'Securely save my information for 1-click checkout'
		);

		expect( label ).not.toBeChecked();
		expect( request ).not.toHaveBeenCalled();

		// click on the checkbox to select
		await userEvent.click( label );

		expect( label ).toBeChecked();
		await waitFor( () =>
			expect( request ).toHaveBeenLastCalledWith( 'false', {
				_ajax_nonce: false,
				save_user_in_woopay: 1,
				woopay_source_url: 'http://localhost/',
				woopay_is_blocks: 1,
				woopay_viewport: '0x0',
				woopay_user_phone_field: {
					full: '+12015555551',
				},
			} )
		);

		// click on the checkbox to unselect
		await userEvent.click( label );

		expect( label ).not.toBeChecked();
		await waitFor( () =>
			expect( request ).toHaveBeenLastCalledWith( 'false', {
				_ajax_nonce: false,
				empty: 1,
			} )
		);
	} );
} );
