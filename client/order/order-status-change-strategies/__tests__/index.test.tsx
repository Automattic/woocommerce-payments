/**
 * External dependencies
 */
import { act, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import getStatusChangeStrategy from '..';
import { getConfig } from 'wcpay/utils/order';

jest.mock( 'wcpay/utils/order', () => ( {
	getConfig: jest.fn(),
} ) );

const mockCreateErrorNotice = jest.fn();
jest.mock( '@wordpress/data', () => ( {
	dispatch: () => ( { createErrorNotice: mockCreateErrorNotice } ),
} ) );

const BankTransferGatewayId = 'bacs';
const WooPaymentsGatewayId = 'woocommerce_payments';
const OnHoldStatus = 'wc-on-hold';
const CompletedStatus = 'wc-completed';

function renderPaymentMethodSelect( selectedGatewayId: string ) {
	document.body.innerHTML = `
		<select id="_payment_method">
			<option value="${ WooPaymentsGatewayId }">WooPayments</option>
			<option value="${ BankTransferGatewayId }">Direct bank transfer</option>
		</select>
	`;
	(
		document.getElementById( '_payment_method' ) as HTMLSelectElement
	 ).value = selectedGatewayId;
}

describe( 'Completing an order with an open authorization', () => {
	beforeEach( () => {
		( getConfig as jest.Mock ).mockImplementation(
			( name: string ) => name === 'hasOpenAuthorization'
		);
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'asks to capture while the order uses WooPayments', async () => {
		renderPaymentMethodSelect( WooPaymentsGatewayId );

		act( () => {
			getStatusChangeStrategy( CompletedStatus )(
				OnHoldStatus,
				CompletedStatus
			);
		} );

		expect(
			await screen.findByText( 'Complete order and capture payment' )
		).toBeInTheDocument();
	} );

	it( "doesn't ask to capture once the payment method changes to another gateway", () => {
		renderPaymentMethodSelect( BankTransferGatewayId );

		getStatusChangeStrategy( CompletedStatus )(
			OnHoldStatus,
			CompletedStatus
		);

		expect(
			document.getElementById( 'wcpay-orderstatus-confirm-container' )
		).toBeNull();
	} );
} );

describe( 'Marking an order as Refunded when it cannot be refunded automatically', () => {
	const ProcessingStatus = 'wc-processing';
	const RefundedStatus = 'wc-refunded';
	const ChargeId = 'ch_123';
	const RemainingRefundAmount = 18;

	function renderOrderStatusSelect( selectedStatus: string ) {
		document.body.innerHTML = `
			<select id="order_status">
				<option value="${ ProcessingStatus }">Processing</option>
				<option value="${ RefundedStatus }">Refunded</option>
			</select>
		`;
		const orderStatusSelect = document.getElementById(
			'order_status'
		) as HTMLSelectElement;
		orderStatusSelect.value = selectedStatus;
		return orderStatusSelect;
	}

	function mockOrderConfig( chargeId: string | null ) {
		const config: Record< string, unknown > = {
			canRefund: false,
			refundAmount: RemainingRefundAmount,
			chargeId,
		};
		( getConfig as jest.Mock ).mockImplementation(
			( name: string ) => config[ name ]
		);
	}

	afterEach( () => {
		document.body.innerHTML = '';
		mockCreateErrorNotice.mockClear();
	} );

	it( 'puts the status back when the order has a charge, so Update cannot record an unpaid refund', () => {
		mockOrderConfig( ChargeId );
		const orderStatusSelect = renderOrderStatusSelect( RefundedStatus );
		const onChange = jest.fn();
		orderStatusSelect.addEventListener( 'change', onChange );

		getStatusChangeStrategy( RefundedStatus )(
			ProcessingStatus,
			RefundedStatus
		);

		expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
			'Order cannot be refunded'
		);
		expect( orderStatusSelect.value ).toBe( 'wc-processing' );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps Refunded selected when the order has no charge to refund', () => {
		mockOrderConfig( null );
		const orderStatusSelect = renderOrderStatusSelect( RefundedStatus );

		getStatusChangeStrategy( RefundedStatus )(
			ProcessingStatus,
			RefundedStatus
		);

		expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
			'Order cannot be refunded'
		);
		expect( orderStatusSelect.value ).toBe( 'wc-refunded' );
	} );
} );
