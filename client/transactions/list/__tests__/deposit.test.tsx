/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Deposit from '../deposit';

describe( 'Deposit', () => {
	beforeEach( () => {
		// Mock the window.wcpaySettings property
		window.wcpaySettings.dateFormat = 'M j, Y';
		window.wcpaySettings.timeFormat = 'g:i a';
	} );

	test( 'renders with date and payout available', () => {
		const { container: link } = render(
			<Deposit dateAvailable="2020-01-07 00:00:00" depositId="po_mock" />
		);
		expect( link ).toMatchSnapshot();
	} );

	test( 'renders with date available but no payout', () => {
		const { container: link } = render(
			<Deposit dateAvailable="2020-01-07 00:00:00" />
		);
		expect( link ).toMatchSnapshot();
	} );

	test( 'renders with payout but no date available', () => {
		const { container: link } = render( <Deposit depositId="po_mock" /> );
		expect( link ).toMatchSnapshot();
	} );
} );
