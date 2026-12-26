/**
 * Internal dependencies
 */
import reducer from '../reducer';
import { updateIsWCPaySubscriptionsEnabled } from '../actions';
import {
	getIsWCPaySubscriptionsEnabled,
	getIsWCPaySubscriptionsEligible,
} from '../selectors';

describe( 'Deprecated built-in subscriptions setting', () => {
	const savedState = {
		isSaving: false,
		data: { is_wcpay_enabled: true },
		savingError: null,
		isDirty: false,
	};

	test( 'the action changes neither the settings nor the dirty flag', () => {
		const state = reducer(
			savedState,
			updateIsWCPaySubscriptionsEnabled( true )
		);

		expect( state ).toBe( savedState );
	} );

	test( 'the selectors report the feature as gone whatever the store holds', () => {
		const state = {
			settings: {
				data: {
					is_wcpay_subscriptions_enabled: true,
					is_wcpay_subscriptions_eligible: true,
				},
			},
		};

		expect( getIsWCPaySubscriptionsEnabled( state ) ).toBe( false );
		expect( getIsWCPaySubscriptionsEligible( state ) ).toBe( false );
	} );
} );
