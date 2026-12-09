const { TestEnvironment } = require( 'jest-environment-jsdom' );
const { withMswLifecycle } = require( './jest-msw-lifecycle' );

module.exports = withMswLifecycle( TestEnvironment );
