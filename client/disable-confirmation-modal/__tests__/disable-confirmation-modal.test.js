/** @format **/

/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import DisableConfirmationModal from '..';
import WCPaySettingsContext from 'wcpay/settings/wcpay-settings-context';

jest.mock( 'wcpay/data/settings', () => ( {
	useEnabledPaymentMethodIds: jest
		.fn()
		.mockReturnValue( [ [ 'card', 'giropay', 'link' ] ] ),
	useWooPayEnabledSettings: jest.fn().mockReturnValue( [ true ] ),
	usePaymentRequestEnabledSettings: jest.fn().mockReturnValue( [ true ] ),
	useAmazonPayEnabledSettings: jest.fn().mockReturnValue( [ false ] ),
	useGetAvailablePaymentMethodIds: jest.fn().mockReturnValue( [] ),
} ) );

const renderWithSettingsProvider = ( ui ) =>
	render(
		<WCPaySettingsContext.Provider
			value={ { featureFlags: { amazonPay: false } } }
		>
			{ ui }
		</WCPaySettingsContext.Provider>
	);

describe( 'DisableConfirmationModal', () => {
	it.each( [
		{ action: 'Cancel', closeCalls: 1, confirmCalls: 0 },
		{ action: 'Disable', closeCalls: 0, confirmCalls: 1 },
	] )(
		'$action invokes only its own handler',
		async ( { action, closeCalls, confirmCalls } ) => {
			const handleCloseMock = jest.fn();
			const handleConfirmMock = jest.fn();
			renderWithSettingsProvider(
				<DisableConfirmationModal
					onClose={ handleCloseMock }
					onConfirm={ handleConfirmMock }
				/>
			);
			const dialog = screen.getByRole( 'dialog', {
				name: 'Disable WooPayments',
			} );

			expect( handleCloseMock ).not.toHaveBeenCalled();
			expect( handleConfirmMock ).not.toHaveBeenCalled();
			await userEvent.click(
				within( dialog ).getByRole( 'button', { name: action } )
			);

			expect( handleCloseMock ).toHaveBeenCalledTimes( closeCalls );
			expect( handleConfirmMock ).toHaveBeenCalledTimes( confirmCalls );
		}
	);
} );
