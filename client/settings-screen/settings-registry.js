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
import { draftStoreName, getChanges } from './subpages/draft';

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

const registries = new WeakMap();

/**
 * Returns the adapter for a page, created once per parent registry and page. A registry keeps its
 * stores' subscriptions for good, so creating one each time the controls mount would add another.
 *
 * @param {Object} parent     The registry with the `core` and drafts stores.
 * @param {string} entityName The page's entity name.
 */
export function getSettingsRegistry( parent, entityName ) {
	const name = getEntityTuple( entityName )[ 1 ];
	if ( ! registries.has( parent ) ) {
		registries.set( parent, new Map() );
	}
	const byEntity = registries.get( parent );
	if ( ! byEntity.has( name ) ) {
		byEntity.set( name, createSettingsRegistry( parent, name ) );
	}
	return byEntity.get( name );
}

/** Adapt the existing hooks without copying settings into a second store. */
export function createSettingsRegistry( parent, entityName ) {
	// Every page edits the same settings record.
	const entity = getEntityTuple( entityName );
	const registry = createRegistry( {}, parent );
	let onChangeHandler;
	registry.setOnChange = ( nextOnChange ) => {
		onChangeHandler = nextOnChange;
	};
	// The main page keeps its unsaved edits in core-data, as WooCommerce's form does. A sub-page keeps
	// them in its draft (`subpages/draft.ts`), so its controls read and write the draft.
	const hasDraft = entity[ 1 ] !== entity[ 2 ];
	const getSaved = () =>
		parent.select( coreStore ).getEntityRecord( ...entity ) || {};
	const getState = () => {
		const core = parent.select( coreStore );
		const savingError = core.getLastEntitySaveError( ...entity );
		if ( ! hasDraft ) {
			return {
				data: core.getEditedEntityRecord( ...entity ),
				isDirty: core.hasEditsForEntityRecord( ...entity ),
				isSaving: core.isSavingEntityRecord( ...entity ),
				savingError,
			};
		}
		const saved = getSaved();
		const { edits, isSaving } = parent
			.select( draftStoreName )
			.getDraft( entity[ 1 ] );
		return {
			data: { ...saved, ...edits },
			isDirty: Object.keys( getChanges( edits, saved ) ).length > 0,
			isSaving,
			savingError,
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
							// The main page ignores edits while it saves, as WooCommerce's form does. A
							// sub-page's draft keeps them as unsaved changes.
							if ( ! hasDraft && state.isSaving ) {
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
							if ( hasDraft ) {
								return parent
									.dispatch( draftStoreName )
									.editDraft(
										entity[ 1 ],
										edits,
										getSaved()
									);
							}
							if ( onChangeHandler ) {
								return onChangeHandler( edits );
							}
							return parent
								.dispatch( coreStore )
								.editEntityRecord( ...entity, edits );
						},
					] )
				),
			subscribe: ( listener ) => {
				const unsubscribeCore = parent.subscribe( listener, coreStore );
				const unsubscribeDrafts = hasDraft
					? parent.subscribe( listener, draftStoreName )
					: () => undefined;
				return () => {
					unsubscribeCore();
					unsubscribeDrafts();
				};
			},
		} ),
	} );
	return registry;
}
