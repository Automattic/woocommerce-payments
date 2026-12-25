/**
 * External dependencies
 */
import { dispatch, register } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getFieldParts, FieldParts } from './field-parts';
import { afterSaveFraudRules, beforeSaveFraudRules } from './fraud-rules';
import type { Settings } from './shared';
import { createDraftStore } from './subpages/draft';
import './style.scss';

declare global {
	const wcpaySettingsScreenConfig: {
		kind: string;
		baseURL: string;
		recordId: string;
		entities: { name: string; label: string }[];
		fraudRulesUrl: string;
		payoutsUrl: string;
		overviewUrl: string;
		logsUrl: string;
		accountCountryName: string;
	};
	interface Window {
		wcpaySettingsScreen?: {
			fieldParts: Record< string, FieldParts >;
			useNavigate?: () => ( options: { to: string } ) => void;
			beforeSave?: Record<
				string,
				( data: Settings, edits: Settings ) => ( () => void ) | void
			>;
			afterSave?: Record<
				string,
				( data: Settings, edits: Settings ) => void
			>;
		};
	}
}

const { kind, baseURL, recordId, entities } = wcpaySettingsScreenConfig;
// The sub-pages' drafts, which the sub-pages' script modules share with this script's controls.
register( createDraftStore() );
const fieldParts = getFieldParts();
window.wcpaySettingsScreen = {
	fieldParts,
	beforeSave: {
		[ `${ recordId }/fraud-protection` ]: beforeSaveFraudRules,
	},
	afterSave: {
		[ `${ recordId }/fraud-protection` ]: afterSaveFraudRules,
	},
};

// WooCommerce shows the main page's entity, so the entities are registered before the screen loads.
// Sub-pages are named after their path below the main page and shown by WooPayments' own route
// (`subpages/`). Every page edits the same settings record; their fields come from PHP via the
// Entity Fields API (`wp_entity_fields_api_init`), merged with `fieldParts` through the fields
// script module.
dispatch( coreStore.name ).addEntities(
	entities.map( ( { name, label } ) => ( {
		kind,
		name,
		baseURL,
		key: 'id',
		label,
		getTitle: () => label,
		meta: {
			section: {
				label: __( 'Payments', 'woocommerce-payments' ),
				url: 'admin.php?page=wc-settings&tab=checkout',
			},
		},
	} ) )
);
