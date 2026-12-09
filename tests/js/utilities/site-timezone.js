// Call inside jest.isolateModules so the formatter shares these WordPress and Moment instances.
export function createSiteTimezoneSetter() {
	jest.requireActual( 'moment-timezone' );
	const { __experimentalGetSettings: getSettings, setSettings } =
		jest.requireActual( '@wordpress/date' );
	const defaults = getSettings();
	return ( timezone ) => setSettings( { ...defaults, timezone } );
}
