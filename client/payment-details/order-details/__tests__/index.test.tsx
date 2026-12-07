/** @format */

/**
 * External dependencies
 */
import { cleanup, render } from '@testing-library/react';
import { useSelect } from '@wordpress/data';
import React from 'react';

/**
 * Internal dependencies
 */
import PaymentOrderDetails from '..';
import { chargeMock } from 'wcpay/data/payment-intents/__fixtures__';
import { useAuthorization } from 'wcpay/data/authorizations';
import { useChargeFromOrder } from 'wcpay/data/charges';
import { useTimeline } from 'wcpay/data/timeline';
import { ApiError } from 'wcpay/types/errors';
import { redirectTo } from 'wcpay/utils';
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';

// jsdom marks `window.location` unforgeable, so navigation is asserted through
// the `redirectTo` helper the component calls instead of the location itself.
jest.mock( 'wcpay/utils', () => ( {
	...jest.requireActual( 'wcpay/utils' ),
	redirectTo: jest.fn(),
} ) );

const mockTimeline = [
	{
		type: 'fraud_outcome_block',
		datetime: 1679911782,
		ruleset_results: { purchase_price_threshold: 'block' },
	},
];

const chargeFromOrderMock = {
	id: '776',
	amount: 1500,
	amount_captured: 0,
	amount_refunded: 0,
	application_fee_amount: 0,
	balance_transaction: { currency: 'USD', amount: 1500, fee: 0 },
	billing_details: {
		address: {
			city: 'San Francisco',
			country: 'US',
			line1: '60 29th street',
			line2: '',
			postal_code: '91140',
			state: 'CA',
		},
		email: 'admin_test_example@email.com',
		name: 'First Last',
		phone: '20000000000',
		formatted_address: '60 29th street<br/>San Francisco, CA 91140',
	},
	created: 1679922581,
	currency: 'USD',
	disputed: false,
	outcome: null,
	order: {
		id: 776,
		number: 'custom-776',
		url: 'http://wcpay.test/wp-admin/post.php?post=776&action=edit',
		customer_url:
			'admin.php?page=wc-admin&path=/customers&filter=single_customer&customers=55',
		customer_name: '',
		customer_email: '',
		subscriptions: [],
		fraud_meta_box_type: 'succeeded',
		ip_address: '127.0.0.1',
	},
	paid: false,
	paydown: null,
	payment_method: '',
	payment_intent: null,
	payment_method_details: {
		card: { country: 'US', checks: [], network: '' },
		type: 'card' as any,
	},
	refunded: false,
	refunds: null,
	status: 'pending',
};

jest.mock( 'wcpay/data/authorizations', () => ( {
	useAuthorization: jest.fn(),
} ) );
jest.mock( 'wcpay/data/charges', () => ( {
	// Keep the real module (notably `getChargeData`, used by the
	// payment-intents charge-fallback hook exercised via shared fixtures) and
	// only stub the hook this suite drives.
	...jest.requireActual( 'wcpay/data/charges' ),
	useChargeFromOrder: jest.fn(),
} ) );
jest.mock( 'wcpay/data/timeline', () => ( {
	useTimeline: jest.fn(),
} ) );

// Workaround for mocking @wordpress/data.
// See https://github.com/WordPress/gutenberg/issues/15031
jest.mock( '@wordpress/data', () => ( {
	// Slice stores self-register on import; stub the registration APIs.
	createReduxStore: jest.fn(),
	register: jest.fn(),
	createRegistryControl: jest.fn(),
	dispatch: jest.fn( () => ( {
		setIsMatching: jest.fn(),
		onLoad: jest.fn(),
	} ) ),
	registerStore: jest.fn(),
	select: jest.fn(),
	combineReducers: jest.fn(),
	useDispatch: jest.fn( () => ( { createNotice: jest.fn() } ) ),
	withDispatch: jest.fn( () => jest.fn() ),
	withSelect: jest.fn( () => jest.fn() ),
	useSelect: jest.fn(),
} ) );

const mockUseChargeFromOrder = useChargeFromOrder as jest.MockedFunction<
	typeof useChargeFromOrder
>;

const mockUseAuthorization = useAuthorization as jest.MockedFunction<
	typeof useAuthorization
>;

const mockUseTimeline = useTimeline as jest.MockedFunction<
	typeof useTimeline
>;

describe( 'Order details page', () => {
	const orderId = '42';

	const redirectUrl =
		'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock';

	let selectors: Record< string, () => any >;

	let restoreCountries: () => void;
	let restorePaymentSettings: () => void;
	let restoreClock: () => void;

	beforeEach( () => {
		selectors = {};

		// Freeze only the date read by relative-date formatting.
		restoreClock = installScopedBrowserClock( {
			now: Date.parse( '2022-09-28T12:00:00Z' ),
			dateOnly: true,
		} ).restore;

		restoreCountries = overrideProperty( window, 'wcSettings', {
			countries: {
				US: 'United States of America',
			},
		} );

		restorePaymentSettings = overrideProperty( window, 'wcpaySettings', {
			accountStatus: {
				country: 'US',
			},
			featureFlags: { paymentTimeline: true },
			zeroDecimalCurrencies: [],
			connect: { country: 'US' },
			timeFormat: 'g:ia',
			dateFormat: 'M j, Y',
		} );

		// The charge-fallback hook reads from the charges and payment-intents
		// stores (passed as descriptors); return the test's selectors regardless
		// of which store is selected.
		const selectMock = jest.fn( () => selectors );

		( useSelect as jest.Mock ).mockImplementation(
			( cb: ( callback: any ) => jest.Mock ) => cb( selectMock )
		);

		mockUseAuthorization.mockReturnValue( {
			authorization: {
				created: '2022-09-27 17:07:09',
			} as any,
			doCaptureAuthorization: jest.fn(),
			doCancelAuthorization: jest.fn(),
			isLoading: false,
			isRequesting: false,
		} );
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restoreClock();
			restorePaymentSettings();
			restoreCountries();
		}
	} );

	beforeEach( () => {
		( redirectTo as jest.Mock ).mockClear();
	} );

	it( 'should match the snapshot - Charge without payment intent', () => {
		mockUseChargeFromOrder.mockReturnValue( {
			data: chargeFromOrderMock,
			error: {} as ApiError,
			isLoading: false,
		} );

		mockUseTimeline.mockReturnValue( {
			timeline: mockTimeline,
			timelineError: undefined,
			isLoading: false,
		} );

		const { container } = render( <PaymentOrderDetails id={ orderId } /> );

		expect( redirectTo ).not.toHaveBeenCalled();

		expect( container ).toMatchSnapshot();
	} );

	it( 'should match the snapshot - Charge with payment intent', () => {
		mockUseChargeFromOrder.mockReturnValue( {
			data: chargeMock,
			error: {} as ApiError,
			isLoading: false,
		} );

		mockUseTimeline.mockReturnValue( {
			timeline: mockTimeline,
			timelineError: undefined,
			isLoading: false,
		} );

		render( <PaymentOrderDetails id={ orderId } /> );

		expect( redirectTo ).toHaveBeenCalledWith( redirectUrl );
	} );
} );
