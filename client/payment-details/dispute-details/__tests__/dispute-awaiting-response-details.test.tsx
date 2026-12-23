/** @format */
/**
 * External dependencies
 */
import { act, cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import React from 'react';

/**
 * Internal dependencies
 */
import {
	setupUserWithFakeTimers,
	cleanupUserWithFakeTimers,
} from 'jest-utils/user-event-timers';
import DisputeAwaitingResponseDetails from '../dispute-awaiting-response-details';
import { useDisputeAccept } from 'wcpay/data/disputes';
import type { ChargeBillingDetails, ChargeDispute } from 'wcpay/types/charges';
import WCPaySettingsContext from 'wcpay/settings/wcpay-settings-context';
import { recordEvent } from 'tracks';
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';

const mockDisputeDoAccept = jest.fn();
const mockOnIssueRefund = jest.fn();

jest.mock( 'wcpay/data/disputes', () => ( {
	useDisputeAccept: jest.fn( () => ( {
		doAccept: mockDisputeDoAccept,
		isLoading: false,
	} ) ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	// Slice stores self-register on import; stub the registration APIs.
	createReduxStore: jest.fn(),
	register: jest.fn(),
	combineReducers: jest.fn(),
	createRegistryControl: jest.fn(),
	dispatch: jest.fn( () => ( {
		setIsMatching: jest.fn(),
		onLoad: jest.fn(),
	} ) ),
	registerStore: jest.fn(),
	select: jest.fn(),
	useDispatch: jest.fn( () => ( {
		createErrorNotice: jest.fn(),
	} ) ),
	useSelect: jest.fn( () => ( { getNotices: jest.fn() } ) ),
	withDispatch: jest.fn( () => jest.fn() ),
	withSelect: jest.fn( () => jest.fn() ),
} ) );

jest.mock( 'tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

const mockUseDisputeAccept = useDisputeAccept as jest.MockedFunction<
	typeof useDisputeAccept
>;

const getBaseDispute = (): ChargeDispute => ( {
	id: 'dp_visa_compliance_1',
	amount: 5000,
	charge: 'ch_mock',
	order: null,
	balance_transactions: [
		{
			amount: -5000,
			currency: 'usd',
			fee: 1500,
			reporting_category: 'dispute',
		},
	],
	created: 1693453017,
	currency: 'usd',
	evidence: {},
	evidence_details: {
		due_by: 1694303999,
		has_evidence: false,
		past_due: false,
		submission_count: 0,
	},
	issuer_evidence: null,
	metadata: {},
	payment_intent: 'pi_1',
	reason: 'noncompliant',
	status: 'needs_response',
	enhanced_eligibility_types: [ 'visa_compliance' ],
} );

const getBaseBillingDetails = (): ChargeBillingDetails => ( {
	name: 'Test Customer',
	email: 'test@example.com',
	phone: null,
	address: {
		city: 'Test City',
		country: 'US',
		line1: '123 Test St',
		line2: '',
		postal_code: '12345',
		state: 'CA',
	},
} );

const SettingsProvider: React.FC< { children: React.ReactNode } > = ( {
	children,
} ) => {
	const settingsContext = {
		accountStatus: {
			country: 'US',
		},
		storeName: 'Test Store',
		featureFlags: {
			isDisputeIssuerEvidenceEnabled: false,
		},
	};
	return (
		// @ts-expect-error: Only need a part of the settings for the test
		<WCPaySettingsContext.Provider value={ settingsContext }>
			{ children }
		</WCPaySettingsContext.Provider>
	);
};

const renderWithContext = ( component: React.ReactElement ) =>
	render( component, { wrapper: SettingsProvider } );

let restorePaymentSettings: () => void;
let restoreAnnouncements: () => void;

beforeEach( () => {
	restoreAnnouncements = preserveWordPressAnnouncements();
	restorePaymentSettings = overrideProperty( window, 'wcpaySettings', {
		...window.wcpaySettings,
		zeroDecimalCurrencies: [],
		connect: { country: 'US' },
		dateFormat: 'M j, Y',
	} );
} );

afterEach( () => {
	try {
		cleanup();
	} finally {
		restorePaymentSettings();
		restoreAnnouncements();
	}
} );

describe( 'DisputeAwaitingResponseDetails - Visa Compliance', () => {
	test( 'renders Visa compliance dispute with NonCompliantDisputeSteps', () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();
		const details = () => (
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);
		const clock = installScopedBrowserClock( {
			now: Date.parse( '2023-09-07T12:00:00Z' ),
			dateOnly: true,
		} );

		try {
			const { container, rerender } = renderWithContext( details() );
			expect(
				screen.getByRole( 'heading', { name: 'Dispute details' } )
			).toBeInTheDocument();
			expect( screen.getByText( 'Error notice' ) ).toBeInTheDocument();
			expect( screen.getByText( 'Accepting the dispute' ) ).toBeVisible();
			expect( screen.getByText( 'Challenge the dispute' ) ).toBeVisible();
			expect(
				screen.getByRole( 'checkbox', {
					name: 'By checking this box, you acknowledge that challenging this Visa compliance dispute incurs a $500 USD network fee, which will be refunded if you win the dispute.',
				} )
			).not.toBeChecked();
			const overview = within( container );
			const summaryRow = ( label: string ) =>
				within(
					overview.getByText( label ).closest( 'li' ) as HTMLLIElement
				);
			expect(
				summaryRow( 'Dispute Amount' ).getByText( '$50.00' )
			).toBeVisible();
			expect(
				summaryRow( 'Disputed On' ).getByText( 'Aug 30, 2023' )
			).toBeVisible();
			expect(
				summaryRow( 'Reason' ).getByText( 'Non-compliant' )
			).toBeVisible();
			expect(
				screen.getByText( 'September 9, 2023 7:59 PM' )
			).toBeVisible();
			expect(
				screen.getByText( '(2 days left to respond)' )
			).toBeVisible();

			clock.advanceBy( 3 * 24 * 60 * 60 * 1000 );
			rerender( details() );
			expect(
				screen.getByText( 'September 9, 2023 7:59 PM' )
			).toBeVisible();
			expect( screen.getByText( '(Past due)' ) ).toBeVisible();
		} finally {
			try {
				cleanup();
			} finally {
				clock.restore();
			}
		}
	} );

	test( 'renders Visa compliance checkbox unchecked when no staged evidence', () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		// Check for the checkbox with the $500 fee acknowledgment
		const checkbox = screen.getByRole( 'checkbox', {
			name: /By checking this box, you acknowledge that challenging this Visa compliance dispute incurs a \$500 USD network fee, which will be refunded if you win the dispute./i,
		} );

		expect( checkbox ).toBeInTheDocument();
		expect( checkbox ).not.toBeChecked();
	} );

	test( 'renders Visa compliance checkbox checked when there is staged evidence', () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			evidence_details: {
				due_by: 1694303999,
				has_evidence: true, // Has staged evidence
				past_due: false,
				submission_count: 0,
			},
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		// Check for the checkbox with the $500 fee acknowledgment
		const checkbox = screen.getByRole( 'checkbox', {
			name: /By checking this box, you acknowledge that challenging this Visa compliance dispute incurs a \$500 USD network fee, which will be refunded if you win the dispute./i,
		} );

		expect( checkbox ).toBeChecked();
	} );

	test( 'Challenge button is disabled when checkbox is not checked and no staged evidence', () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		const challengeButton = screen.getByRole( 'button', {
			name: /Challenge dispute/i,
		} );

		expect( challengeButton ).toBeDisabled();
	} );

	test( 'Challenge button is enabled when checkbox is checked', async () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		const checkbox = screen.getByRole( 'checkbox', {
			name: /By checking this box, you acknowledge that challenging this Visa compliance dispute incurs a \$500 USD network fee, which will be refunded if you win the dispute./i,
		} );

		// Check the checkbox
		await userEvent.click( checkbox );

		expect( checkbox ).toBeChecked();

		const challengeButton = screen.getByRole( 'button', {
			name: /Challenge dispute/i,
		} );

		expect( challengeButton ).not.toBeDisabled();
	} );

	test( 'Challenge button is enabled when there is staged evidence (checkbox is auto-checked)', () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			evidence_details: {
				due_by: 1694303999,
				has_evidence: true, // Has staged evidence
				past_due: false,
				submission_count: 0,
			},
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		const challengeButton = screen.getByRole( 'button', {
			name: /Continue with challenge/i,
		} );

		// Button should be enabled because checkbox is auto-checked when staged evidence exists
		expect( challengeButton ).not.toBeDisabled();

		// Verify the checkbox is indeed checked
		const checkbox = screen.getByRole( 'checkbox', {
			name: /By checking this box, you acknowledge that challenging this Visa compliance dispute incurs a \$500 USD network fee, which will be refunded if you win the dispute./i,
		} );
		expect( checkbox ).toBeChecked();
	} );

	test( 'renders correct help link for Visa compliance disputes', () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		const helpLink = screen.getByRole( 'link', {
			name: /Learn more about Visa compliance disputes/i,
		} );

		expect( helpLink ).toBeInTheDocument();
		expect( helpLink ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/fraud-and-disputes/managing-disputes/#visa-compliance-disputes'
		);
	} );

	test( 'Accept dispute modal names the fee that will be forfeited', async () => {
		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ getBaseDispute() }
				customer={ getBaseBillingDetails() }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: /Accept dispute/i } )
		);

		// The copy is split by an <em>, so assert on the dialog's text.
		expect( screen.getByRole( 'dialog' ).textContent ).toContain(
			'The disputed amount and the $15.00 dispute fee will not be returned to you.'
		);
	} );

	test( 'Accept dispute modal drops the fee clause when no fee was charged', async () => {
		// Previously rendered as "the - dispute fee will not be returned to
		// you" at the moment the merchant is about to forfeit funds.
		const dispute = { ...getBaseDispute(), effective_fee: null };

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ getBaseBillingDetails() }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: /Accept dispute/i } )
		);

		const modalText = screen.getByRole( 'dialog' ).textContent ?? '';

		expect( modalText ).toContain(
			'The disputed amount will not be returned to you.'
		);
		expect( modalText ).not.toContain( 'dispute fee' );
	} );

	test( 'Accept dispute button works correctly for Visa compliance disputes', async () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		const acceptButton = screen.getByRole( 'button', {
			name: /Accept dispute/i,
		} );

		// Accept button should be enabled
		expect( acceptButton ).not.toBeDisabled();

		// Click to open modal
		await userEvent.click( acceptButton );

		expect( mockDisputeDoAccept ).not.toHaveBeenCalled();

		// Check modal is displayed
		expect(
			screen.getByRole( 'heading', { name: /Accept the dispute\?/i } )
		).toBeInTheDocument();

		// Opening the modal should fire a tracks event identifying the dispute.
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_dispute_accept_modal_view',
			{
				dispute_id: dispute.id,
				dispute_status: dispute.status,
				dispute_reason: dispute.reason,
				on_page: 'transaction_details',
			}
		);

		// Confirm acceptance from within the modal.
		const confirmButton = within( screen.getByRole( 'dialog' ) ).getByRole(
			'button',
			{ name: /Accept dispute/i }
		);
		await userEvent.click( confirmButton );

		expect( mockUseDisputeAccept ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				id: 'dp_visa_compliance_1',
				payment_intent: 'pi_1',
			} )
		);
		expect( mockDisputeDoAccept ).toHaveBeenCalledTimes( 1 );

		// Confirming should fire a separate tracks event with matching properties,
		// so drop-off between open and confirm can be measured.
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_dispute_accept_click',
			{
				dispute_id: dispute.id,
				dispute_status: dispute.status,
				dispute_reason: dispute.reason,
				on_page: 'transaction_details',
			}
		);
	} );

	test( 'does not render checkbox for non-Visa compliance disputes', () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			reason: 'fraudulent', // Different reason
			enhanced_eligibility_types: [],
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		// Checkbox should not be present
		expect(
			screen.queryByRole( 'checkbox', {
				name: /By checking this box, you acknowledge that challenging this Visa compliance dispute/i,
			} )
		).not.toBeInTheDocument();
	} );

	test( 'render checkbox when reason is noncompliant but missing visa_compliance eligibility type', () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			enhanced_eligibility_types: [], // Missing visa_compliance
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		// Checkbox should not be present
		expect(
			screen.queryByRole( 'checkbox', {
				name: /By checking this box, you acknowledge that challenging this Visa compliance dispute/i,
			} )
		).toBeInTheDocument();
	} );

	test( 'Challenge button remains disabled during accept request', () => {
		mockUseDisputeAccept.mockReturnValueOnce( {
			doAccept: mockDisputeDoAccept,
			isLoading: true, // Request in progress
		} );

		const dispute: ChargeDispute = {
			...getBaseDispute(),
			reason: 'fraudulent',
			enhanced_eligibility_types: [],
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		const challengeButton = screen.getByRole( 'button', {
			name: /Challenge dispute/i,
		} );

		expect( challengeButton ).toBeDisabled();
	} );

	test( 'renders Visa-specific notice text in dispute notice', () => {
		const dispute = getBaseDispute();
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		// Check for Visa-specific text in the notice
		expect(
			screen.getByText(
				/Your customer’s bank, Chase Bank, claims this payment violates Visa’s rules/i,
				{ exact: false }
			)
		).toBeInTheDocument();

		expect(
			screen.getByText( /Challenging adds an additional \$500 USD/i, {
				exact: false,
			} )
		).toBeInTheDocument();
	} );
} );

describe( 'DisputeAwaitingResponseDetails - Klarna Inquiry', () => {
	test( 'offers a Klarna inquiry refund before explaining why challenge is disabled', async () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			reason: 'credit_not_processed' as const,
			status: 'warning_needs_response' as const,
			enhanced_eligibility_types: [],
		};
		const customer = getBaseBillingDetails();

		const user = setupUserWithFakeTimers();
		try {
			renderWithContext(
				<DisputeAwaitingResponseDetails
					dispute={ dispute }
					customer={ customer }
					chargeCreated={ 1693453017 }
					onIssueRefund={ mockOnIssueRefund }
					paymentMethod="klarna"
					bankName={ null }
				/>
			);

			const refundButton = screen.getByRole( 'button', {
				name: 'Issue refund',
			} );
			const challenge = screen.getByRole( 'button', {
				name: 'Challenge dispute — available if the inquiry escalates to a dispute',
			} );
			expect( refundButton ).toBeEnabled();
			expect( challenge ).toHaveAttribute( 'aria-disabled', 'true' );
			expect(
				within( challenge ).getByRole( 'button', { hidden: true } )
			).toBeDisabled();
			expect(
				screen.getAllByRole( 'button', {
					name: /^(Issue refund|Challenge dispute —)/,
				} )
			).toEqual( [ refundButton, challenge ] );

			await user.hover( challenge );
			await act( async () => jest.runAllTimersAsync() );
			expect( screen.getByRole( 'tooltip' ) ).toHaveTextContent(
				'Challenge available if the inquiry escalates to a dispute'
			);
			expect( challenge ).toHaveAccessibleDescription(
				'Challenge available if the inquiry escalates to a dispute'
			);
		} finally {
			await cleanupUserWithFakeTimers();
		}
	} );

	test( 'does not show Visa compliance checkbox for Klarna inquiries', () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			reason: 'credit_not_processed' as const,
			status: 'warning_needs_response' as const,
			enhanced_eligibility_types: [],
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="klarna"
				bankName={ null }
			/>
		);

		expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
	} );

	test( 'opens the refund modal and fires tracks event when issuing an inquiry refund', async () => {
		const dispute: ChargeDispute = {
			...getBaseDispute(),
			reason: 'credit_not_processed' as const,
			status: 'warning_needs_response' as const,
			enhanced_eligibility_types: [],
		};
		const customer = getBaseBillingDetails();

		renderWithContext(
			<DisputeAwaitingResponseDetails
				dispute={ dispute }
				customer={ customer }
				chargeCreated={ 1693453017 }
				onIssueRefund={ mockOnIssueRefund }
				paymentMethod="klarna"
				bankName={ null }
			/>
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: /Issue refund/i } )
		);

		// The inquiry "Issue refund" button opens the refund modal inline.
		expect( mockOnIssueRefund ).toHaveBeenCalledTimes( 1 );

		// Inquiries don't show the local confirmation dialog.
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();

		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_dispute_inquiry_refund_modal_view',
			{
				dispute_id: dispute.id,
				dispute_status: dispute.status,
				dispute_reason: dispute.reason,
				on_page: 'transaction_details',
			}
		);
	} );
} );
