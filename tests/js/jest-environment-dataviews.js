const {
	default: BaseJSDOMEnvironment,
} = require( '@jest/environment-jsdom-abstract' );
const jsdom = require( 'jsdom' );

// DataViews injects layered and nested CSS at runtime, which requires a newer
// jsdom than the WordPress Jest preset provides.
module.exports = class DataViewsEnvironment extends BaseJSDOMEnvironment {
	constructor( config, context ) {
		super( config, context, jsdom );
	}
};
