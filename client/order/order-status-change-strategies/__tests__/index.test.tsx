/**
 * External dependencies
 */
import { act, fireEvent, screen, within } from '@testing-library/react';
import type { Root } from 'react-dom/client';

/**
 * Internal dependencies
 */
import { overrideProperty } from 'jest-utils/browser-state';
import getStatusChangeStrategy from '..';

let mockCreateErrorNotice: jest.Mock;
jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		dispatch: () => ( { createErrorNotice: mockCreateErrorNotice } ),
	} )
);

const reactDom =
	jest.requireActual< typeof import( 'react-dom/client' ) >(
		'react-dom/client'
	);
const createRoot = reactDom.createRoot;
const BankTransferGatewayId = 'bacs';
const WooPaymentsGatewayId = 'woocommerce_payments';
const OnHoldStatus = 'wc-on-hold';
const CompletedStatus = 'wc-completed';
const ProcessingStatus = 'wc-processing';
const RefundedStatus = 'wc-refunded';
const CaptureTitle = 'Capture payment';

let form: HTMLFormElement;
let restoreCase: () => void;

beforeEach( () => {
	form = document.createElement( 'form' );
	document.body.prepend( form );

	const originalNotice = mockCreateErrorNotice;
	mockCreateErrorNotice = jest.fn();
	const restoreConfig = overrideProperty(
		globalThis,
		'wcpay_order_config',
		{}
	);
	const bodyClass = document.body.getAttribute( 'class' );
	const roots = new Map< Parameters< typeof createRoot >[ 0 ], Root >();
	const restoreRoot = overrideProperty(
		reactDom,
		'createRoot',
		( ...args: Parameters< typeof createRoot > ) => {
			const root = createRoot( ...args );
			roots.set( args[ 0 ], root );
			return root;
		}
	);

	restoreCase = () => {
		try {
			for ( const [ container, root ] of roots ) {
				act( () => root.unmount() );
				if ( container instanceof HTMLElement ) {
					container.remove();
				}
			}
		} finally {
			form.remove();
			if ( bodyClass === null ) {
				document.body.removeAttribute( 'class' );
			} else {
				document.body.setAttribute( 'class', bodyClass );
			}
			restoreRoot();
			restoreConfig();
			mockCreateErrorNotice = originalNotice;
		}
	};
} );

afterEach( () => {
	restoreCase();
} );

function setOrderConfig( config: Record< string, unknown > ) {
	Object.assign( Reflect.get( globalThis, 'wcpay_order_config' ), config );
}

function renderPaymentMethodSelect() {
	form.innerHTML = `
		<label for="_payment_method">Payment method</label>
		<select id="_payment_method">
			<option value="${ WooPaymentsGatewayId }">WooPayments</option>
			<option value="${ BankTransferGatewayId }">Direct bank transfer</option>
		</select>
	`;
	return screen.getByRole( 'combobox', { name: 'Payment method' } );
}

describe( 'Completing an order with an open authorization', () => {
	beforeEach( () => {
		setOrderConfig( { hasOpenAuthorization: true } );
	} );

	it( 'asks to capture while the order uses WooPayments', async () => {
		renderPaymentMethodSelect();

		await act( async () => {
			getStatusChangeStrategy( CompletedStatus )(
				OnHoldStatus,
				CompletedStatus
			);
		} );

		expect(
			within(
				screen.getByRole( 'dialog', { name: CaptureTitle } )
			).getByRole( 'button', {
				name: 'Complete order and capture payment',
			} )
		).toBeEnabled();
	} );

	it( "doesn't ask to capture once the payment method changes to another gateway", async () => {
		const paymentMethod = renderPaymentMethodSelect();
		fireEvent.change( paymentMethod, {
			target: { value: BankTransferGatewayId },
		} );

		await act( async () => {
			getStatusChangeStrategy( CompletedStatus )(
				OnHoldStatus,
				CompletedStatus
			);
		} );

		expect(
			screen.queryByRole( 'dialog', { name: CaptureTitle } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', {
				name: 'Complete order and capture payment',
			} )
		).not.toBeInTheDocument();
	} );
} );

describe( 'Marking an order as Refunded when it cannot be refunded automatically', () => {
	const ChargeId = 'ch_123';
	const RemainingRefundAmount = 18;

	function renderOrderStatusSelect() {
		form.innerHTML = `
			<label for="order_status">Order status</label>
			<select id="order_status">
				<option value="${ ProcessingStatus }">Processing</option>
				<option value="${ RefundedStatus }" selected>Refunded</option>
			</select>
		`;
		return screen.getByRole< HTMLSelectElement >( 'combobox', {
			name: 'Order status',
		} );
	}

	function configureRefundOrder( chargeId: string | null ) {
		setOrderConfig( {
			canRefund: false,
			refundAmount: RemainingRefundAmount,
			chargeId,
		} );
	}

	it( 'puts the status back when the order has a charge, so Update cannot record an unpaid refund', () => {
		configureRefundOrder( ChargeId );
		const orderStatusSelect = renderOrderStatusSelect();
		const onChange = jest.fn();
		orderStatusSelect.addEventListener( 'change', onChange );
		try {
			getStatusChangeStrategy( RefundedStatus )(
				ProcessingStatus,
				RefundedStatus
			);

			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'Order cannot be refunded'
			);
			expect( orderStatusSelect ).toHaveValue( 'wc-processing' );
			expect( onChange ).toHaveBeenCalledTimes( 1 );
		} finally {
			orderStatusSelect.removeEventListener( 'change', onChange );
		}
	} );

	it( 'keeps Refunded selected when the order has no charge to refund', () => {
		configureRefundOrder( null );
		const orderStatusSelect = renderOrderStatusSelect();

		getStatusChangeStrategy( RefundedStatus )(
			ProcessingStatus,
			RefundedStatus
		);

		expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
			'Order cannot be refunded'
		);
		expect( orderStatusSelect ).toHaveValue( 'wc-refunded' );
	} );
} );
