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
			'Information notice',
			'polite',
			'Check the selling locations.',
		],
		[ 'warning', 'Warning notice', 'polite', 'Set a price limit.' ],
		[ 'error', 'Error notice', 'assertive', 'Settings were not saved.' ],
	] )(
		'renders a non-dismissible %s notice',
		( type, severity, politeness, message ) => {
			const { container } = render(
				<FraudProtectionRuleCardNotice type={ type }>
					{ message }
				</FraudProtectionRuleCardNotice>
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
	test( 'renders a warning as info on the payment settings screen', () => {
		const { container } = render(
			<RuleCardInfoNoticesContext.Provider value={ true }>
				<FraudProtectionRuleCardNotice type="warning">
					This is the test content
				</FraudProtectionRuleCardNotice>
			</RuleCardInfoNoticesContext.Provider>
		);
		expect( container.querySelector( '.is-info' ) ).toBeInTheDocument();
		expect(
			container.querySelector( '.is-warning' )
		).not.toBeInTheDocument();
	} );
} );
