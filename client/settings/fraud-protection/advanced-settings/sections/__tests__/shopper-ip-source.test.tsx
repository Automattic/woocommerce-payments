/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import ShopperIPSourceSection from '../shopper-ip-source';
import FraudPreventionSettingsContext from '../../context';

function renderSection( {
	proxySupportUI = true,
	proxySupportDisabled = false,
}: { proxySupportUI?: boolean; proxySupportDisabled?: boolean } = {} ) {
	const setProxySupportUI = jest.fn();
	const setIsDirty = jest.fn();

	const utils = render(
		<FraudPreventionSettingsContext.Provider
			value={ {
				protectionSettingsUI: {},
				setProtectionSettingsUI: jest.fn(),
				proxySupportUI,
				setProxySupportUI,
				proxySupportDisabled,
				setIsDirty,
			} }
		>
			<ShopperIPSourceSection />
		</FraudPreventionSettingsContext.Provider>
	);

	return { ...utils, setProxySupportUI, setIsDirty };
}

describe( 'ShopperIPSourceSection', () => {
	test( 'selects the proxy radio when the draft value is true', () => {
		renderSection( { proxySupportUI: true } );

		expect(
			screen.getByRole( 'radio', { name: /Trust forwarded proxy/i } )
		).toBeChecked();
		expect(
			screen.getByRole( 'radio', { name: /direct connection IP only/i } )
		).not.toBeChecked();
	} );

	test( 'selects the strict radio when the draft value is false', () => {
		renderSection( { proxySupportUI: false } );

		expect(
			screen.getByRole( 'radio', { name: /direct connection IP only/i } )
		).toBeChecked();
	} );

	test( 'updates the draft and marks the page dirty when the strict option is chosen', async () => {
		const { setProxySupportUI, setIsDirty } = renderSection( {
			proxySupportUI: true,
		} );

		await userEvent.click(
			screen.getByRole( 'radio', { name: /direct connection IP only/i } )
		);

		expect( setProxySupportUI ).toHaveBeenCalledWith( false );
		expect( setIsDirty ).toHaveBeenCalledWith( true );
	} );

	test( 'disables the radios when the fraud settings failed to load', () => {
		renderSection( { proxySupportUI: true, proxySupportDisabled: true } );

		expect(
			screen.getByRole( 'radio', { name: /Trust forwarded proxy/i } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'radio', { name: /direct connection IP only/i } )
		).toBeDisabled();
	} );
} );
