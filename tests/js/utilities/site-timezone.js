// When a test loads the formatter in jest.isolateModules, call this there too, so both share these WordPress and Moment instances.
export function createSiteTimezoneSetter() {
	jest.requireActual( 'moment-timezone' );
	const { getSettings, __experimentalGetSettings, setSettings } =
		jest.requireActual( '@wordpress/date' );
	// Newer versions of @wordpress/date have getSettings() and warn about the old name.
	const defaults = ( getSettings || __experimentalGetSettings )();
	return ( timezone ) => setSettings( { ...defaults, timezone } );
}
