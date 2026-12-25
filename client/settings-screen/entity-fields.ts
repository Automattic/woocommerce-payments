/**
 * External dependencies
 */
import { useNavigate } from '@wordpress/route';

/**
 * Script module providing the JavaScript parts of WooPayments' server-registered entity fields
 * (custom controls, render callbacks, visibility, validation, and value getters/setters).
 *
 * The classic settings-screen script populates `window.wcpaySettingsScreen.fieldParts` before
 * `@wordpress/editor` fetches `/wp/v2/entity-fields` and imports this module.
 */
if ( window.wcpaySettingsScreen ) {
	window.wcpaySettingsScreen.useNavigate = useNavigate;
} else {
	// eslint-disable-next-line no-console -- Surfaces a script load-order mismatch instead of rendering an empty screen.
	console.error(
		'wcpaySettingsScreen is not defined; settings screen field parts will be unavailable.'
	);
}

const fields = window.wcpaySettingsScreen?.fieldParts ?? {};

export default fields;
