/** @format **/

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { useDebugLog, useDevMode } from 'wcpay/data/settings';
import DebugMode from '../debug-mode';

jest.mock( 'wcpay/data/settings', () => ( {
	useDevMode: jest.fn(),
	useDebugLog: jest.fn(),
} ) );

describe( 'DebugMode', () => {
	beforeEach( () => {
		useDevMode.mockReturnValue( false );
		useDebugLog.mockReturnValue( [ false, jest.fn() ] );
	} );

	it( 'toggles the logging checkbox', async () => {
		const setDebugLogMock = jest.fn();
		useDebugLog.mockReturnValue( [ false, setDebugLogMock ] );

		render( <DebugMode /> );

		const loggingCheckbox = screen.queryByRole( 'checkbox', {
			name: 'Log error messages',
		} );

		expect(
			screen.queryByText(
				'Sandbox mode is active so logging is on by default.'
			)
		).not.toBeInTheDocument();
		expect( loggingCheckbox ).not.toBeChecked();
		expect( setDebugLogMock ).not.toHaveBeenCalled();

		await userEvent.click( loggingCheckbox );

		expect( setDebugLogMock ).toHaveBeenCalledWith( true );
	} );

	it( 'forces logging on and prevents toggling it in sandbox mode', async () => {
		const setDebugLogMock = jest.fn();
		useDevMode.mockReturnValue( true );
		useDebugLog.mockReturnValue( [ false, setDebugLogMock ] );

		render( <DebugMode /> );

		const loggingCheckbox = screen.queryByRole( 'checkbox', {
			name: 'Log error messages (defaulted on for test accounts)',
		} );

		expect( loggingCheckbox ).toBeChecked();
		expect( loggingCheckbox ).toBeDisabled();
		await userEvent.click( loggingCheckbox );
		expect( setDebugLogMock ).not.toHaveBeenCalled();
	} );
} );
