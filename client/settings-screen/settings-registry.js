/**
 * External dependencies
 */
import { createRegistry } from '@wordpress/data';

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

/** The entity of the settings page being shown, such as `woopayments` or `woopayments/woopay`. */
export const getCurrentEntityName = () =>
	new URLSearchParams( window.location.search )
		.get( 'p' )
		?.match( /^\/settings\/payments\/(.+?)\/?$/ )?.[ 1 ] ?? 'woopayments';

const registries = new WeakMap();

/**
 * Returns the adapter for a page, created once per parent registry and page. A registry keeps its
 * stores' subscriptions for good, so creating one each time the controls mount would add another.
 *
 * @param {Object} parent     The registry with the `core` and drafts stores.
 * @param {string} entityName The page's entity name.
 */
export function getSettingsRegistry( parent, entityName = 'woopayments' ) {
	if ( ! registries.has( parent ) ) {
		registries.set( parent, new Map() );
	}
	const byEntity = registries.get( parent );
	if ( ! byEntity.has( entityName ) ) {
		byEntity.set(
			entityName,
			createSettingsRegistry( parent, entityName )
		);
	}
	return byEntity.get( entityName );
}

/** Adapt the existing hooks without copying settings into a second store. */
export function createSettingsRegistry( parent, entityName = 'woopayments' ) {
	// Every page edits the same settings record.
	const entity = [ 'woo_settings_payments', entityName, 'woopayments' ];
	const registry = createRegistry( {}, parent );
	// The main page keeps its unsaved edits in core-data, as WooCommerce's form does. A sub-page keeps
	// them in its draft (`subpages/draft.ts`), so its controls read and write the draft.
	const hasDraft = entityName !== entity[ 2 ];
	const getSaved = () =>
		parent.select( 'core' ).getEntityRecord( ...entity ) || {};
	const getState = () => {
		const savingError = parent
			.select( 'core' )
			.getLastEntitySaveError( ...entity );
		if ( ! hasDraft ) {
			return {
				data: parent
					.select( 'core' )
					.getEditedEntityRecord( ...entity ),
				isDirty: parent
					.select( 'core' )
					.hasEditsForEntityRecord( ...entity ),
				isSaving: parent
					.select( 'core' )
					.isSavingEntityRecord( ...entity ),
				savingError,
			};
		}
		const saved = getSaved();
		const { edits, isSaving } = parent
			.select( draftStoreName )
			.getDraft( entityName );
		return {
			data: { ...saved, ...edits },
			isDirty: Object.keys( getChanges( edits, saved ) ).length > 0,
			isSaving,
			savingError,
		};
	};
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
				isResolving: () =>
					! parent
						.select( 'core' )
						.hasFinishedResolution( 'getEntityRecord', entity ),
				hasFinishedResolution: () =>
					parent
						.select( 'core' )
						.hasFinishedResolution( 'getEntityRecord', entity ),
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
									.editDraft( entityName, edits, getSaved() );
							}
							return parent
								.dispatch( 'core' )
								.editEntityRecord( ...entity, edits );
						},
					] )
				),
			subscribe: ( listener ) => {
				const unsubscribeCore = parent.subscribe( listener, 'core' );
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
