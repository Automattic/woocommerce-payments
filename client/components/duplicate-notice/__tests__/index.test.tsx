/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import DuplicateNotice from '..';
import { saveOption } from 'wcpay/data/settings/actions';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';

jest.mock( 'wcpay/data/settings/actions', () => ( {
	saveOption: jest.fn(),
} ) );

const mockSaveOption = saveOption as jest.MockedFunction< any >;
const noticeText =
	'This payment method is enabled by other extensions. Review extensions to improve the shopper experience.';

describe( 'DuplicateNotice', () => {
	let restoreAnnouncements: () => void;
	beforeEach( () => {
		restoreAnnouncements = preserveWordPressAnnouncements();
	} );

	afterEach( () => {
		restoreAnnouncements();
	} );

	test( 'does not render when the payment method is dismissed', () => {
		const dismissedDuplicateNotices = {
			bancontact: [ 'woocommerce_payments' ],
		};
		const { container } = render(
			<DuplicateNotice
				paymentMethod="bancontact"
				gatewaysEnablingPaymentMethod={ [ 'woocommerce_payments' ] }
				dismissedNotices={ dismissedDuplicateNotices }
				setDismissedDuplicateNotices={ jest.fn() }
			/>
		);
		expect(
			within( container ).queryByText(
				/This payment method is enabled by other extensions/
			)
		).not.toBeInTheDocument();
	} );

	test( 'renders correctly when the payment method is dismissed by some plugins but not all', () => {
		const dismissedDuplicateNotices = {
			bancontact: [ 'woocommerce_payments' ],
		};

		const { container } = render(
			<DuplicateNotice
				paymentMethod="bancontact"
				gatewaysEnablingPaymentMethod={ [
					'woocommerce_payments',
					'another_plugin',
				] }
				dismissedNotices={ dismissedDuplicateNotices }
				setDismissedDuplicateNotices={ jest.fn() }
			/>
		);
		expect(
			within( container ).getByText(
				/This payment method is enabled by other extensions/
			)
		).toHaveTextContent( noticeText );
		expect(
			screen.getByText( noticeText, { selector: '[aria-live="polite"]' } )
		).toBeInTheDocument();
	} );

	test( 'renders correctly when the payment method is not dismissed', () => {
		const { container } = render(
			<DuplicateNotice
				paymentMethod="card"
				gatewaysEnablingPaymentMethod={ [ 'woocommerce_payments' ] }
				dismissedNotices={ {} }
				setDismissedDuplicateNotices={ jest.fn() }
			/>
		);
		expect(
			within( container ).getByText(
				/This payment method is enabled by other extensions/
			)
		).toHaveTextContent( noticeText );
		expect(
			screen.getByText( noticeText, { selector: '[aria-live="polite"]' } )
		).toBeInTheDocument();
	} );

	test( 'dismissal persists the payment method and its gateways', async () => {
		const paymentMethod = 'ideal';
		const props = {
			paymentMethod: paymentMethod,
			gatewaysEnablingPaymentMethod: [ 'woocommerce_payments' ],
			dismissedNotices: {},
			setDismissedDuplicateNotices: jest.fn(),
		};
		const originalDismissal = Object.getOwnPropertyDescriptor(
			wcpaySettings,
			'dismissedDuplicateNotices'
		);
		render( <DuplicateNotice { ...props } /> );
		try {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Close' } )
			);
			expect( props.setDismissedDuplicateNotices ).toHaveBeenCalledWith( {
				ideal: [ 'woocommerce_payments' ],
			} );
			expect( mockSaveOption ).toHaveBeenCalledWith(
				'wcpay_duplicate_payment_method_notices_dismissed',
				{ ideal: [ 'woocommerce_payments' ] }
			);
		} finally {
			if ( originalDismissal ) {
				Object.defineProperty(
					wcpaySettings,
					'dismissedDuplicateNotices',
					originalDismissal
				);
			} else {
				Reflect.deleteProperty(
					wcpaySettings,
					'dismissedDuplicateNotices'
				);
			}
		}
	} );

	test( 'links to the payment methods settings to review extensions', () => {
		render(
			<DuplicateNotice
				paymentMethod="ideal"
				gatewaysEnablingPaymentMethod={ [] }
				dismissedNotices={ {} }
				setDismissedDuplicateNotices={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'link', { name: 'Review extensions' } )
		).toHaveAttribute( 'href', 'admin.php?page=wc-settings&tab=checkout' );
	} );
} );
