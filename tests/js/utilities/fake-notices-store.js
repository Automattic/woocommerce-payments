/**
 * External dependencies
 */
import { createReduxStore, register } from '@wordpress/data';

/**
 * Registers a minimal stand-in for the `core/notices` store, which WooCommerce
 * Blocks provides on checkout.
 *
 * Unlike the real store, creating a notice with an existing ID adds a second
 * one rather than replacing it, so a test can tell whether code created a
 * notice twice.
 */
export const registerFakeNoticesStore = () =>
	register(
		createReduxStore( 'core/notices', {
			reducer: ( state = [], action ) => {
				switch ( action.type ) {
					case 'CREATE_NOTICE':
						return [ ...state, action.notice ];
					case 'REMOVE_NOTICE':
						return state.filter(
							( notice ) =>
								notice.id !== action.id ||
								notice.context !== action.context
						);
					default:
						return state;
				}
			},
			actions: {
				createErrorNotice: ( content, options ) => ( {
					type: 'CREATE_NOTICE',
					notice: { status: 'error', content, ...options },
				} ),
				removeNotice: ( id, context ) => ( {
					type: 'REMOVE_NOTICE',
					id,
					context,
				} ),
			},
			selectors: {
				getNotices: ( state, context = 'global' ) =>
					state.filter( ( notice ) => notice.context === context ),
			},
		} )
	);
