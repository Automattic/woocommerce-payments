/**
 * External dependencies
 */
import React, { useState } from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import FraudProtectionRuleToggle from '../rule-toggle';
import FraudPreventionSettingsContext from '../context';

const toggleName = 'Test rule toggle';

function RuleSettings( { enabled, block } ) {
	const [ protectionSettingsUI, setProtectionSettingsUI ] = useState( {
		test_rule: { enabled, block },
		other_rule: { enabled: true, block: true },
	} );
	const [ isDirty, setIsDirty ] = useState( false );

	return (
		<FraudPreventionSettingsContext.Provider
			value={ {
				protectionSettingsUI,
				setProtectionSettingsUI,
				setIsDirty,
			} }
		>
			<section aria-label="Test rule">
				<FraudProtectionRuleToggle
					setting="test_rule"
					label={ toggleName }
					description="Test rule toggle description"
				>
					<label htmlFor="test-rule-threshold">Threshold</label>
					<input type="number" id="test-rule-threshold" />
				</FraudProtectionRuleToggle>
			</section>
			<FraudProtectionRuleToggle
				setting="other_rule"
				label="Other rule toggle"
			/>
			<button disabled={ ! isDirty }>Save changes</button>
		</FraudPreventionSettingsContext.Provider>
	);
}

describe( 'Fraud protection rule toggle tests', () => {
	const originalWcpaySettings = global.wcpaySettings;
	const reviewName = 'Authorize and hold for review';
	const blockName = 'Block Payment';

	const renderToggle = ( { enabled, block, reviewFeature } ) => {
		global.wcpaySettings = {
			...originalWcpaySettings,
			featureFlags: { isFRTReviewFeatureActive: reviewFeature },
		};
		render( <RuleSettings enabled={ enabled } block={ block } /> );
		return within( screen.getByRole( 'region', { name: 'Test rule' } ) );
	};

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
	} );

	test( 'hides the action and threshold when the rule is disabled', () => {
		const rule = renderToggle( {
			enabled: false,
			block: false,
			reviewFeature: true,
		} );
		const toggle = rule.getByRole( 'checkbox', { name: toggleName } );
		expect( toggle ).not.toBeChecked();
		expect( toggle ).toHaveAccessibleDescription(
			'Test rule toggle description'
		);
		expect(
			rule.queryByRole( 'spinbutton', { name: 'Threshold' } )
		).not.toBeInTheDocument();
		expect( rule.queryByRole( 'radio' ) ).not.toBeInTheDocument();
	} );

	test.each( [
		[ false, reviewName, blockName ],
		[ true, blockName, reviewName ],
	] )(
		'shows the threshold and selects the configured action when block is %s',
		async ( block, selectedAction, otherAction ) => {
			const rule = renderToggle( {
				enabled: true,
				block,
				reviewFeature: true,
			} );
			const toggle = rule.getByRole( 'checkbox', { name: toggleName } );
			expect( toggle ).toBeChecked();
			expect( toggle ).toHaveAccessibleDescription(
				'Test rule toggle description'
			);
			expect(
				rule.getByRole( 'spinbutton', { name: 'Threshold' } )
			).toBeEnabled();

			const selected = rule.getByRole( 'radio', {
				name: selectedAction,
			} );
			const alternative = rule.getByRole( 'radio', {
				name: otherAction,
			} );
			expect( selected ).toBeChecked();
			expect( alternative ).not.toBeChecked();

			await userEvent.click( alternative );

			expect( alternative ).toBeChecked();
			expect( selected ).not.toBeChecked();
			expect(
				screen.getByRole( 'button', { name: 'Save changes' } )
			).toBeEnabled();
		}
	);

	test( 'clicking the label enables only that rule and makes the form dirty', async () => {
		renderToggle( { enabled: false, block: false, reviewFeature: false } );
		const toggle = screen.getByRole( 'checkbox', { name: toggleName } );
		const otherRule = screen.getByRole( 'checkbox', {
			name: 'Other rule toggle',
		} );
		const save = screen.getByRole( 'button', { name: 'Save changes' } );
		expect( toggle ).not.toBeChecked();
		expect( otherRule ).toBeChecked();
		expect( save ).toBeDisabled();

		await userEvent.click( screen.getByText( toggleName ) );

		expect( toggle ).toBeChecked();
		expect( otherRule ).toBeChecked();
		expect( save ).toBeEnabled();
		expect(
			screen.getByRole( 'spinbutton', { name: 'Threshold' } )
		).toBeEnabled();
		expect(
			screen.queryByRole( 'radio', { name: reviewName } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'radio', { name: blockName } )
		).not.toBeInTheDocument();
	} );
} );
