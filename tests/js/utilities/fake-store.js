/**
 * External dependencies
 */
import { createReduxStore, dispatch, register, select } from '@wordpress/data';

const RESET = 'RESET_FAKE_STORE';

/**
 * Registers a stand-in for a store. If a test before this one already did, only puts the state back to the initial one.
 *
 * Newer versions of @wordpress/data keep the first store registered under a name and log an error for any other.
 *
 * @param {string} name    The store's name.
 * @param {Object} options The reducer, actions and selectors, as for createReduxStore().
 */
export const registerFakeStore = ( name, { reducer, actions, selectors } ) => {
	if ( select( name ) ) {
		dispatch( name ).resetFakeStore();
		return;
	}

	register(
		createReduxStore( name, {
			reducer: ( state, action ) =>
				reducer( action.type === RESET ? undefined : state, action ),
			actions: { ...actions, resetFakeStore: () => ( { type: RESET } ) },
			selectors,
		} )
	);
};
