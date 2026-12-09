/** @format */

/**
 * External dependencies
 */
import { cleanup, render, screen } from '@testing-library/react';
import { useSelect } from '@wordpress/data';
import React from 'react';

/**
 * Internal dependencies
 */
import PaymentDetailsPage from '..';
import DisputeNotice from '../dispute-details/dispute-notice';
import { overrideProperty } from 'jest-utils/browser-state';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';
import type { Dispute } from 'wcpay/types/disputes';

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

const mockHistoryReplace = jest.fn();
jest.mock( '@woocommerce/navigation', () => ( {
	getPersistedQuery: () => ( {} ),
	getQuery: () => {
		return {
			status_is: '',
			type_is: '',
		};
	},
	getHistory: () => ( {
		replace: mockHistoryReplace,
	} ),
	addHistoryListener: jest.fn(),
} ) );

const chargeMock = {
	id: 'ch_mock',
	amount: 1500,
	application_fee_amount: 74,
	balance_transaction: {
		amount: 1500,
		currency: 'usd',
		fee: 74,
	},
	billing_details: {
		address: {
			city: 'City',
			country: 'US',
			line1: 'Line 1 Street',
			line2: 'Line 2',
			postal_code: '99999',
			state: 'CA',
		},
		email: 'email@example.com',
		name: 'First Name',
		phone: '1-000-000-0000',
		formatted_address: 'Line 1 Street<br/>Line 2<br/>City, CA 99999',
	},
	captured: true,
	created: 1655921807,
	currency: 'usd',
	customer: 'cus_mock',
	dispute: null,
	disputed: false,
	paid: true,
	payment_intent: 'pi_mock',
	payment_method: 'pm_mock',
	payment_method_details: {
		card: {
			brand: 'visa',
			checks: {
				address_line1_check: 'pass',
				address_postal_code_check: 'pass',
				cvc_check: 'pass',
			},
			country: 'US',
			exp_month: 12,
			exp_year: 2099,
			fingerprint: 'fingerprint',
			funding: 'credit',
			last4: '4242',
			network: 'visa',
		},
		type: 'card',
	},
	refunded: false,
	refunds: {},
	status: 'succeeded',
};

( useSelect as jest.Mock ).mockImplementation( ( cb ) =>
	cb(
		jest.fn().mockReturnValue( {
			getCharge: jest.fn().mockReturnValue( chargeMock ),
			isResolving: jest.fn().mockReturnValue( false ),
			hasFinishedResolution: jest.fn().mockReturnValue( true ),
			getChargeError: jest.fn().mockReturnValue( null ),
			getPaymentIntent: jest.fn().mockReturnValue( {
				id: 'pi_mock',
				charge: chargeMock,
			} ),
			getPaymentIntentError: jest.fn().mockReturnValue( null ),
			getTimeline: jest.fn().mockReturnValue( {} ),
			getTimelineError: jest.fn().mockReturnValue( null ),
			getAuthorization: jest.fn().mockReturnValue( {
				created: '2022-09-27 17:07:09',
			} ),
			getIsRequesting: jest.fn().mockReturnValue( false ),
		} )
	)
);

let restoreCountries: () => void;
let restorePaymentSettings: () => void;
let restoreAnnouncements: () => void;

beforeEach( () => {
	restoreAnnouncements = preserveWordPressAnnouncements();
	restoreCountries = overrideProperty( window, 'wcSettings', {
		countries: { US: 'United States of America' },
	} );
	restorePaymentSettings = overrideProperty( window, 'wcpaySettings', {
		accountStatus: { country: 'US' },
		featureFlags: { paymentTimeline: true },
		zeroDecimalCurrencies: [ 'usd' ],
		connect: { country: 'US' },
		dateFormat: 'M j, Y',
		timeFormat: 'g:ia',
	} );
} );

afterEach( () => {
	try {
		cleanup();
	} finally {
		restorePaymentSettings();
		restoreCountries();
		restoreAnnouncements();
	}
} );

describe( 'Payment details page', () => {
	const chargeQuery = { id: 'ch_mock' };
	const paymentIntentQuery = { id: 'pi_mock' };
	const redirectUrl =
		'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock';

	beforeEach( () => {
		mockHistoryReplace.mockReset();
	} );

	it( 'should match the snapshot - Payment Intent query param', () => {
		const { container } = render(
			<PaymentDetailsPage query={ paymentIntentQuery } />
		);

		expect( container ).toMatchSnapshot();
	} );

	it( 'should match the snapshot - Charge query param', () => {
		const { container } = render(
			<PaymentDetailsPage query={ chargeQuery } />
		);

		expect( container ).toMatchSnapshot();
	} );

	it( 'should redirect from ch_mock to pi_mock', () => {
		render( <PaymentDetailsPage query={ chargeQuery } /> );

		expect( mockHistoryReplace ).toHaveBeenCalledWith( redirectUrl );
	} );

	it( 'should not redirect with a payment intent ID as query param', () => {
		render( <PaymentDetailsPage query={ paymentIntentQuery } /> );

		expect( mockHistoryReplace ).not.toHaveBeenCalled();
	} );
} );

describe( 'DisputeNotice bank name logic', () => {
	const dispute: Pick< Dispute, 'reason' | 'status' | 'evidence_details' > = {
		reason: 'fraudulent',
		status: 'needs_response',
		evidence_details: {
			due_by: 1655921807,
			has_evidence: false,
			past_due: false,
			submission_count: 0,
		},
	};

	it( 'refers to the customer’s bank when no issuer is supplied', () => {
		render(
			<DisputeNotice
				dispute={ dispute }
				isUrgent={ false }
				paymentMethod="card"
				bankName={ null }
			/>
		);

		expect(
			screen.getByText(
				/challenge the dispute with your customer's bank\.$/,
				{
					ignore: '.a11y-speak-region',
				}
			)
		).toBeInTheDocument();
	} );

	it( 'names the supplied issuer in the challenge instructions', () => {
		render(
			<DisputeNotice
				dispute={ dispute }
				isUrgent={ false }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		expect(
			screen.getByText(
				/challenge the dispute with your customer's bank, Chase Bank\.$/,
				{
					ignore: '.a11y-speak-region',
				}
			)
		).toBeInTheDocument();
	} );
} );
