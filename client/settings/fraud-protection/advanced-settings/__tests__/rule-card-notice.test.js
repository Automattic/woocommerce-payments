/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCardNotice from '../rule-card-notice';
import RuleCardInfoNoticesContext from '../rule-card-notice-context';

describe( 'Fraud protection rule card notice tests', () => {
	test.each( [
		[
			'info',
			false,
			'Information notice',
			'polite',
			'Check the selling locations.',
		],
		[ 'warning', false, 'Warning notice', 'polite', 'Set a price limit.' ],
		[
			'warning',
			true,
			'Information notice',
			'polite',
			'Set a price limit.',
		],
		[
			'error',
			false,
			'Error notice',
			'assertive',
			'Settings were not saved.',
		],
	] )(
		'renders a non-dismissible %s notice (warningsAsInfo=%s)',
		( type, warningsAsInfo, severity, politeness, message ) => {
			const { container } = render(
				<RuleCardInfoNoticesContext.Provider value={ warningsAsInfo }>
					<FraudProtectionRuleCardNotice type={ type }>
						{ message }
					</FraudProtectionRuleCardNotice>
				</RuleCardInfoNoticesContext.Provider>
			);
			const notice = within( container );

			expect( notice.getByText( severity ) ).toBeInTheDocument();
			expect( notice.getByText( message ) ).toBeVisible();
			expect(
				notice.queryByRole( 'button', { name: 'Close' } )
			).not.toBeInTheDocument();
			expect(
				screen.getByText( message, { selector: '[aria-live]' } )
			).toHaveAttribute( 'aria-live', politeness );
		}
	);

	test( "doesn't render a notice when the type is invalid", () => {
		const { container } = render(
			<FraudProtectionRuleCardNotice type="invalid">
				This is the test content
			</FraudProtectionRuleCardNotice>
		);

		expect(
			within( container ).queryByText( 'This is the test content' )
		).not.toBeInTheDocument();
	} );
} );
