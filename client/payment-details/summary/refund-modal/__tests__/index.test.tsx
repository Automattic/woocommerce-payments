/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen, act } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { Charge } from 'wcpay/types/charges';
import RefundModal from '..';
import { usePaymentIntentWithChargeFallback } from 'wcpay/data/payment-intents';
import { ApiError } from 'wcpay/types/errors';
import { recordEvent } from 'tracks';

jest.mock( 'wcpay/data/payment-intents', () => ( {
	usePaymentIntentWithChargeFallback: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

const getOpenInquiryDispute = (): any => ( {
	id: 'dp_inquiry_1',
	status: 'warning_needs_response',
	reason: 'fraudulent',
} );

const getWonDispute = (): any => ( {
	id: 'dp_won_1',
	status: 'won',
	reason: 'fraudulent',
} );

const mockUsePaymentIntentWithChargeFallback =
	usePaymentIntentWithChargeFallback as jest.MockedFunction<
		typeof usePaymentIntentWithChargeFallback
	>;
const mockDoRefund = jest.fn();

const getMockCharge = (): any => ( {
	id: 'ch_refund_776',
	amount: 1500,
	amount_captured: 1500,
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
		number: 776,
		url: 'http://wcpay.test/wp-admin/post.php?post=776&action=edit',
		customer_url:
			'admin.php?page=wc-admin&path=/customers&filter=single_customer&customers=55',
		customer_name: '',
		customer_email: '',
		subscriptions: [],
		fraud_meta_box_type: 'succeeded',
	},
	paid: true,
	paydown: null,
	payment_method: '',
	payment_intent: 'pi_refund_776',
	payment_method_details: {
		card: { country: 'US', checks: [], network: '' },
		type: 'card' as any,
	},
	refunded: false,
	refunds: null,
	status: 'succeeded',
} );

describe( 'RefundModal', () => {
	beforeEach( () => {
		mockDoRefund.mockReset();
		mockUsePaymentIntentWithChargeFallback.mockReturnValue( {
			doRefund: mockDoRefund,
			data: getMockCharge(),
			error: {} as ApiError,
			isLoading: false,
		} );
	} );

	test( 'it renders the refund confirmation with the amount and reasons', () => {
		render(
			<RefundModal
				charge={ getMockCharge() as Charge }
				formattedAmount={ 'USD 15' }
				onModalClose={ jest.fn() }
			/>
		);

		const modal = screen.getByRole( 'dialog', {
			name: 'Refund transaction',
		} );
		expect( modal ).toHaveTextContent(
			'This will issue a full refund of USD 15 to the customer.'
		);
		expect(
			screen
				.getAllByRole( 'radio' )
				.map( ( radio ) => radio.getAttribute( 'value' ) )
		).toEqual( [
			'duplicate',
			'fraudulent',
			'requested_by_customer',
			'other',
		] );
		expect(
			screen.getByRole( 'button', { name: 'Cancel' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Refund transaction' } )
		).toBeEnabled();
	} );

	test( 'offers a link to the order when orderUrl is provided', () => {
		const charge = getMockCharge();

		render(
			<RefundModal
				charge={ charge as Charge }
				formattedAmount={ 'USD 15' }
				orderUrl={ charge.order.url }
				onModalClose={ jest.fn() }
			/>
		);

		const orderLink = screen.getByRole( 'link', {
			name: /Go to the order/i,
		} );

		expect( orderLink ).toHaveAttribute( 'href', charge.order.url );
	} );

	test( 'does not offer the order link when orderUrl is omitted', () => {
		render(
			<RefundModal
				charge={ getMockCharge() as Charge }
				formattedAmount={ 'USD 15' }
				onModalClose={ jest.fn() }
			/>
		);

		expect(
			screen.queryByRole( 'link', { name: /Go to the order/i } )
		).not.toBeInTheDocument();
	} );

	test( 'explains the inquiry will be closed when the charge has an open inquiry', () => {
		const charge = { ...getMockCharge(), dispute: getOpenInquiryDispute() };

		render(
			<RefundModal
				charge={ charge as Charge }
				formattedAmount={ 'USD 15' }
				onModalClose={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( /Issuing a refund will close the inquiry/i )
		).toBeInTheDocument();
	} );

	test( 'does not mention the inquiry for a charge without an open inquiry', () => {
		render(
			<RefundModal
				charge={ getMockCharge() as Charge }
				formattedAmount={ 'USD 15' }
				onModalClose={ jest.fn() }
			/>
		);

		expect(
			screen.queryByText( /Issuing a refund will close the inquiry/i )
		).not.toBeInTheDocument();
	} );

	test( 'tracks the open inquiry and sends no refund reason when choosing Other', async () => {
		const dispute = getOpenInquiryDispute();
		const charge = { ...getMockCharge(), dispute };

		render(
			<RefundModal
				charge={ charge as Charge }
				formattedAmount={ 'USD 15' }
				onModalClose={ jest.fn() }
			/>
		);

		// Wrap in act so the refund promise and its trailing state updates flush.
		userEvent.click( screen.getByRole( 'radio', { name: 'Other' } ) );
		await act( async () => {
			userEvent.click(
				screen.getByRole( 'button', { name: /Refund transaction/i } )
			);
		} );

		expect( mockDoRefund ).toHaveBeenCalledTimes( 1 );
		expect( mockDoRefund ).toHaveBeenCalledWith(
			expect.objectContaining( {
				id: 'ch_refund_776',
				payment_intent: 'pi_refund_776',
			} ),
			null
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_dispute_inquiry_refund_click',
			{
				dispute_id: dispute.id,
				dispute_status: dispute.status,
				dispute_reason: dispute.reason,
				on_page: 'transaction_details',
			}
		);
	} );

	test( 'uses the initiating dispute over the singular charge.dispute', () => {
		// The charge's singular dispute is already won, but the merchant clicked
		// "Issue refund" on a separate open inquiry pane.
		const inquiry = getOpenInquiryDispute();
		const charge = { ...getMockCharge(), dispute: getWonDispute() };

		render(
			<RefundModal
				charge={ charge as Charge }
				dispute={ inquiry }
				formattedAmount={ 'USD 15' }
				onModalClose={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( /Issuing a refund will close the inquiry/i )
		).toBeInTheDocument();
	} );

	test( 'confirms one refund for the displayed charge and records the initiating inquiry', async () => {
		const inquiry = getOpenInquiryDispute();
		const charge = { ...getMockCharge(), dispute: getWonDispute() };
		const onModalClose = jest.fn();
		let resolveRefund!: () => void;
		const pendingRefund = new Promise< void >( ( resolve ) => {
			resolveRefund = resolve;
		} );
		mockDoRefund.mockReturnValue( pendingRefund );

		render(
			<RefundModal
				charge={ charge as Charge }
				dispute={ inquiry }
				formattedAmount={ 'USD 15' }
				onModalClose={ onModalClose }
			/>
		);

		const reason = screen.getByRole( 'radio', {
			name: 'Requested by customer',
		} );
		const confirm = screen.getByRole( 'button', {
			name: 'Refund transaction',
		} );

		try {
			userEvent.click( reason );
			expect( mockDoRefund ).not.toHaveBeenCalled();
			userEvent.click( confirm );
			expect(
				mockUsePaymentIntentWithChargeFallback
			).toHaveBeenCalledWith( 'pi_refund_776' );
			expect( mockDoRefund ).toHaveBeenCalledWith(
				charge,
				'requested_by_customer'
			);
			// A second confirmation while the first refund is unsettled must
			// never send a second request or close the dialog prematurely.
			userEvent.click( confirm );
			expect( mockDoRefund ).toHaveBeenCalledTimes( 1 );
			expect( confirm ).toBeDisabled();
			expect( onModalClose ).not.toHaveBeenCalled();
		} finally {
			await act( async () => resolveRefund() );
		}

		expect( onModalClose ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'payments_transactions_details_refund_full',
			{ payment_intent_id: 'pi_refund_776' }
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_dispute_inquiry_refund_click',
			{
				dispute_id: 'dp_inquiry_1',
				dispute_status: 'warning_needs_response',
				dispute_reason: 'fraudulent',
				on_page: 'transaction_details',
			}
		);
	} );
} );
