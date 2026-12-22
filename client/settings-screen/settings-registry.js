/**
 * External dependencies
 */
import { createRegistry } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

/**
 * Internal dependencies
 */
import { SETTINGS_STORE_NAME } from '../data/store-names';
import * as selectors from '../data/settings/selectors';
import {
	updateEnabledPaymentMethodIds,
	updateSelectedPaymentMethod,
	updateUnselectedPaymentMethod,
	updateIsPaymentRequestEnabled,
	updateIsWooPayEnabled,
} from '../data/settings/actions';
import reducer from '../data/settings/reducer';

const getScreenConfig = () =>
	( typeof window !== 'undefined' && window.wcpaySettingsScreenConfig ) || {};

/** Returns the `[ kind, name, recordId ]` tuple for the given settings entity. */
export const getEntityTuple = ( entityName ) => {
	const { kind = 'woo_settings_payments', recordId = 'woopayments' } =
		getScreenConfig();
	return [ kind, entityName ?? recordId, recordId ];
};

/** The entity of the settings page being shown, such as `woopayments` or `woopayments/woopay`. */
export const getCurrentEntityName = () => {
	const { recordId = 'woopayments' } = getScreenConfig();
	return (
		new URLSearchParams( window.location.search )
			.get( 'p' )
			?.match( /^\/settings\/payments\/(.+?)\/?$/ )?.[ 1 ] ?? recordId
	);
};

/** Adapt the existing hooks without copying settings into a second store. */
export function createSettingsRegistry( parent, entityName ) {
	// Every page edits the same settings record.
	const entity = getEntityTuple( entityName );
	const registry = createRegistry( {}, parent );
	let onChangeHandler;
	registry.setOnChange = ( nextOnChange ) => {
		onChangeHandler = nextOnChange;
	};
	const getState = () => {
		const core = parent.select( coreStore );
		return {
			data: core.getEditedEntityRecord( ...entity ),
			isDirty: core.hasEditsForEntityRecord( ...entity ),
			isSaving: core.isSavingEntityRecord( ...entity ),
			savingError: core.getLastEntitySaveError( ...entity ),
		};
	};
	const hasFinishedResolution = () =>
		parent
			.select( coreStore )
			.hasFinishedResolution( 'getEntityRecord', entity );
	const setters = {
		updateEnabledPaymentMethodIds,
		updateSelectedPaymentMethod,
		updateUnselectedPaymentMethod,
		updateIsPaymentRequestEnabled,
		updateIsWooPayEnabled,
	};
	registry.register( {
		name: SETTINGS_STORE_NAME,
		instantiate: () => ( {
			getSelectors: () => ( {
				...Object.fromEntries(
					Object.entries( selectors ).map( ( [ name, selector ] ) => [
						name,
						( ...args ) =>
							selector( { settings: getState() }, ...args ),
					] )
				),
				isResolving: () => ! hasFinishedResolution(),
				hasFinishedResolution,
			} ),
			getActions: () =>
				Object.fromEntries(
					Object.entries( setters ).map( ( [ name, action ] ) => [
						name,
						( ...args ) => {
							const state = getState();
							if ( state.isSaving ) {
								return;
							}
							const next = reducer(
								state,
								action( ...args )
							).data;
							const edits = Object.fromEntries(
								Object.entries( next ).filter(
									( [ key, value ] ) =>
										value !== state.data[ key ]
								)
							);
							if ( onChangeHandler ) {
								return onChangeHandler( edits );
							}
							return parent
								.dispatch( coreStore )
								.editEntityRecord( ...entity, edits );
						},
					] )
				),
			subscribe: ( listener ) => parent.subscribe( listener, coreStore ),
		} ),
	} );
	return registry;
}
