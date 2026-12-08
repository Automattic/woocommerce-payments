const {
	default: BaseJSDOMEnvironment,
} = require( '@jest/environment-jsdom-abstract' );
const jsdom = require( 'jsdom' );
const { withMswLifecycle } = require( './jest-msw-lifecycle' );

// DataViews injects layered and nested CSS at runtime, which requires a newer
// jsdom than the WordPress Jest preset provides.
class DataViewsEnvironment extends BaseJSDOMEnvironment {
	constructor( config, context ) {
		super( config, context, jsdom );
	}
}

module.exports = withMswLifecycle( DataViewsEnvironment );
