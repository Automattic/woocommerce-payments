// Jest loads the environment and test setup in separate realms.
const finalizeMswTest = Symbol.for( 'wcpay.finalizeMswTest' );

const withMswLifecycle = ( Environment ) =>
	class extends Environment {
		constructor( ...args ) {
			super( ...args );
			// MSW needs these from Node, and jsdom does not have them.
			Object.assign( this.global, {
				BroadcastChannel,
				TransformStream,
				NodeResponse: Response,
			} );
		}

		handleTestEvent( event ) {
			// Circus emits this after all test-owned afterEach hooks have finished.
			if ( event.name === 'test_done' ) {
				try {
					this.global[ finalizeMswTest ]?.();
				} catch ( error ) {
					event.test.errors.push( error );
				}
			}
		}
	};

module.exports = { finalizeMswTest, withMswLifecycle };
