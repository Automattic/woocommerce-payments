/**
 * External dependencies
 */
import { useSelect, useDispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	useAccountStatementDescriptor,
	useEnabledPaymentMethodIds,
	useIsWCPayEnabled,
	useManualCapture,
	useSettings,
	useTestMode,
	usePaymentRequestEnabledSettings,
	usePaymentRequestLocations,
	useExpressCheckoutInPaymentMethodsEnabledSettings,
	useWooPayEnabledSettings,
	useWooPayCustomMessage,
	useWooPayStoreLogo,
	useFraudPreventionProxySupport,
	useGetDuplicatedPaymentMethodIds,
} from '../hooks';
import { STORE_NAME } from '../store';

jest.mock( '@wordpress/data' );

describe( 'Settings hooks tests', () => {
	let actions;
	let selectors;

	beforeEach( () => {
		actions = {};
		selectors = {};

		const selectMock = jest.fn( ( storeName ) => {
			return STORE_NAME === storeName ? selectors : {};
		} );
		useDispatch.mockImplementation( ( storeName ) => {
			return STORE_NAME === storeName ? actions : {};
		} );
		useSelect.mockImplementation( ( cb ) => {
			return cb( selectMock );
		} );
	} );

	describe( 'useEnabledPaymentMethodIds()', () => {
		test( 'returns enabled payment method IDs from selector', () => {
			actions = {
				updateEnabledPaymentMethodIds: jest.fn(),
			};

			selectors = {
				getEnabledPaymentMethodIds: jest.fn( () => [ 'foo', 'bar' ] ),
			};

			const [ enabledPaymentMethodIds, updateEnabledPaymentMethodIds ] =
				useEnabledPaymentMethodIds();
			updateEnabledPaymentMethodIds( [ 'baz', 'quux' ] );

			expect( enabledPaymentMethodIds ).toEqual( [ 'foo', 'bar' ] );
			expect(
				actions.updateEnabledPaymentMethodIds
			).toHaveBeenCalledWith( [ 'baz', 'quux' ] );
		} );
	} );

	describe( 'useTestMode()', () => {
		test( 'returns the test mode flag and a function', () => {
			actions = {
				updateIsTestModeEnabled: jest.fn(),
			};

			selectors = {
				getIsTestModeEnabled: jest.fn().mockReturnValue( true ),
			};

			const [ isTestModeEnabled, setTestMode ] = useTestMode();

			expect( isTestModeEnabled ).toEqual( true );
			expect( setTestMode ).toHaveBeenCalledTimes( 0 );

			setTestMode( false );

			expect( actions.updateIsTestModeEnabled ).toHaveBeenCalledWith(
				false
			);
		} );
	} );

	describe( 'useIsWCPayEnabled()', () => {
		test( 'returns the flag value and a function', () => {
			actions = {
				updateIsWCPayEnabled: jest.fn(),
			};

			selectors = {
				getIsWCPayEnabled: jest.fn().mockReturnValue( true ),
			};

			const [ isWCPayEnabled, setWCPayEnabled ] = useIsWCPayEnabled();

			expect( isWCPayEnabled ).toEqual( true );
			expect( setWCPayEnabled ).toHaveBeenCalledTimes( 0 );

			setWCPayEnabled( false );

			expect( actions.updateIsWCPayEnabled ).toHaveBeenCalledWith(
				false
			);
		} );
	} );

	describe( 'useAccountStatementDescriptor()', () => {
		test( 'returns the statement description value and a function', () => {
			actions = {
				updateAccountStatementDescriptor: jest.fn(),
			};

			selectors = {
				getAccountStatementDescriptor: jest
					.fn()
					.mockReturnValue( 'statement value' ),
			};

			const [ statementDescriptor, setStatementDescriptor ] =
				useAccountStatementDescriptor();

			expect( statementDescriptor ).toEqual( 'statement value' );
			expect( setStatementDescriptor ).toHaveBeenCalledTimes( 0 );

			setStatementDescriptor( 'statement value update' );

			expect(
				actions.updateAccountStatementDescriptor
			).toHaveBeenCalledWith( 'statement value update' );
		} );
	} );

	describe( 'useManualCapture()', () => {
		test( 'returns the manual capture flag and a function', () => {
			actions = {
				updateIsManualCaptureEnabled: jest.fn(),
			};

			selectors = {
				getIsManualCaptureEnabled: jest.fn().mockReturnValue( true ),
			};

			const [ isManualCaptureEnabled, setManualCaptureValue ] =
				useManualCapture();

			expect( isManualCaptureEnabled ).toEqual( true );
			expect( setManualCaptureValue ).toHaveBeenCalledTimes( 0 );

			setManualCaptureValue( false );

			expect( actions.updateIsManualCaptureEnabled ).toHaveBeenCalledWith(
				false
			);
		} );
	} );

	describe( 'useSettings()', () => {
		beforeEach( () => {
			actions = {
				saveSettings: jest.fn(),
			};

			selectors = {
				getSettings: jest.fn( () => ( { foo: 'bar' } ) ),
				hasFinishedResolution: jest.fn(),
				isResolving: jest.fn(),
				isSavingSettings: jest.fn(),
				isDirty: jest.fn(),
			};
		} );

		test( 'returns isLoading = false when isResolving = false and hasFinishedResolution = true', () => {
			selectors.hasFinishedResolution.mockReturnValue( true );
			selectors.isResolving.mockReturnValue( false );

			const { isLoading } = useSettings();

			expect( isLoading ).toBeFalsy();
		} );

		test.each( [
			[ false, false ],
			[ true, false ],
			[ true, true ],
		] )(
			'returns isLoading = true when isResolving = %s and hasFinishedResolution = %s',
			( isResolving, hasFinishedResolution ) => {
				selectors.hasFinishedResolution.mockReturnValue(
					hasFinishedResolution
				);
				selectors.isResolving.mockReturnValue( isResolving );

				const { isLoading } = useSettings();

				expect( isLoading ).toBeTruthy();
			}
		);
	} );

	describe( 'usePaymentRequestEnabledSettings()', () => {
		test( 'returns payment request settings from selector', () => {
			actions = {
				updateIsPaymentRequestEnabled: jest.fn(),
			};

			selectors = {
				getIsPaymentRequestEnabled: jest.fn( () => true ),
			};

			const [ isPaymentRequestEnabled, updateIsPaymentRequestEnabled ] =
				usePaymentRequestEnabledSettings();

			updateIsPaymentRequestEnabled( false );

			expect( isPaymentRequestEnabled ).toEqual( true );
			expect(
				actions.updateIsPaymentRequestEnabled
			).toHaveBeenCalledWith( false );
		} );
	} );

	describe( 'useExpressCheckoutInPaymentMethodsEnabledSettings()', () => {
		test( 'returns express checkout in payment methods settings from selector', () => {
			actions = {
				updateIsExpressCheckoutInPaymentMethodsEnabled: jest.fn(),
			};

			selectors = {
				getIsExpressCheckoutInPaymentMethodsEnabled: jest.fn(
					() => true
				),
			};

			const [
				isExpressCheckoutInPaymentMethodsEnabled,
				updateIsExpressCheckoutInPaymentMethodsEnabled,
			] = useExpressCheckoutInPaymentMethodsEnabledSettings();

			updateIsExpressCheckoutInPaymentMethodsEnabled( false );

			expect( isExpressCheckoutInPaymentMethodsEnabled ).toEqual( true );
			expect(
				actions.updateIsExpressCheckoutInPaymentMethodsEnabled
			).toHaveBeenCalledWith( false );
		} );
	} );

	describe( 'usePaymentRequestLocations()', () => {
		test( 'returns locations where payment_request is enabled', () => {
			actions = {
				updateExpressCheckoutProductMethods: jest.fn(),
				updateExpressCheckoutCartMethods: jest.fn(),
				updateExpressCheckoutCheckoutMethods: jest.fn(),
			};

			selectors = {
				getExpressCheckoutProductMethods: jest.fn( () => [
					'payment_request',
					'woopay',
				] ),
				getExpressCheckoutCartMethods: jest.fn( () => [ 'woopay' ] ),
				getExpressCheckoutCheckoutMethods: jest.fn( () => [
					'payment_request',
				] ),
			};

			const [ enabledLocations ] = usePaymentRequestLocations();

			expect( enabledLocations ).toEqual( [ 'product', 'checkout' ] );
		} );

		test( 'updater adds payment_request to a location when checked', () => {
			actions = {
				updateExpressCheckoutProductMethods: jest.fn(),
				updateExpressCheckoutCartMethods: jest.fn(),
				updateExpressCheckoutCheckoutMethods: jest.fn(),
			};

			selectors = {
				getExpressCheckoutProductMethods: jest.fn( () => [ 'woopay' ] ),
				getExpressCheckoutCartMethods: jest.fn( () => [ 'woopay' ] ),
				getExpressCheckoutCheckoutMethods: jest.fn( () => [] ),
			};

			const [ , locationUpdater ] = usePaymentRequestLocations();

			locationUpdater( 'cart', true );

			expect(
				actions.updateExpressCheckoutCartMethods
			).toHaveBeenCalledWith( [ 'woopay', 'payment_request' ] );
		} );

		test( 'updater removes payment_request from a location when unchecked', () => {
			actions = {
				updateExpressCheckoutProductMethods: jest.fn(),
				updateExpressCheckoutCartMethods: jest.fn(),
				updateExpressCheckoutCheckoutMethods: jest.fn(),
			};

			selectors = {
				getExpressCheckoutProductMethods: jest.fn( () => [
					'payment_request',
					'woopay',
				] ),
				getExpressCheckoutCartMethods: jest.fn( () => [
					'payment_request',
				] ),
				getExpressCheckoutCheckoutMethods: jest.fn( () => [] ),
			};

			const [ , locationUpdater ] = usePaymentRequestLocations();

			locationUpdater( 'product', false );

			expect(
				actions.updateExpressCheckoutProductMethods
			).toHaveBeenCalledWith( [ 'woopay' ] );
		} );
	} );

	describe( 'useWooPayEnabledSettings()', () => {
		test( 'returns woopay setting from selector', () => {
			actions = {
				updateIsWooPayEnabled: jest.fn(),
			};

			selectors = {
				getIsWooPayEnabled: jest.fn( () => true ),
			};

			const [ isWooPayEnabled, updateIsWooPayEnabled ] =
				useWooPayEnabledSettings();

			updateIsWooPayEnabled( false );

			expect( isWooPayEnabled ).toEqual( true );
			expect( actions.updateIsWooPayEnabled ).toHaveBeenCalledWith(
				false
			);
		} );
	} );

	describe( 'useWooPayCustomMessage()', () => {
		test( 'returns and updates woopay custom message', () => {
			const messageBeforeUpdate = '';
			const messageAfterUpdate = 'test';

			actions = {
				updateWooPayCustomMessage: jest.fn(),
			};

			selectors = {
				getWooPayCustomMessage: jest.fn( () => messageBeforeUpdate ),
			};

			const [ woopayCustomMessage, updateWooPayCustomMessage ] =
				useWooPayCustomMessage();

			updateWooPayCustomMessage( messageAfterUpdate );

			expect( woopayCustomMessage ).toEqual( messageBeforeUpdate );
			expect( actions.updateWooPayCustomMessage ).toHaveBeenCalledWith(
				messageAfterUpdate
			);
		} );
	} );

	describe( 'useWooPayStoreLogo()', () => {
		test( 'returns and updates woopay custom message', () => {
			const messageBeforeUpdate = '';
			const messageAfterUpdate = 'test';

			actions = {
				updateWooPayStoreLogo: jest.fn(),
			};

			selectors = {
				getWooPayStoreLogo: jest.fn( () => messageBeforeUpdate ),
			};

			const [ woopayStoreLogo, updateWooPayStoreLogo ] =
				useWooPayStoreLogo();

			updateWooPayStoreLogo( messageAfterUpdate );

			expect( woopayStoreLogo ).toEqual( messageBeforeUpdate );
			expect( actions.updateWooPayStoreLogo ).toHaveBeenCalledWith(
				messageAfterUpdate
			);
		} );
	} );

	describe( 'useFraudPreventionProxySupport()', () => {
		test( 'returns and updates the proxy-support flag', () => {
			actions = {
				updateFraudPreventionProxySupport: jest.fn(),
			};

			selectors = {
				getFraudPreventionProxySupport: jest.fn( () => true ),
			};

			const [ proxySupport, updateProxySupport ] =
				useFraudPreventionProxySupport();

			updateProxySupport( false );

			expect( proxySupport ).toEqual( true );
			expect(
				actions.updateFraudPreventionProxySupport
			).toHaveBeenCalledWith( false );
		} );
	} );

	describe( 'useGetDuplicatedPaymentMethodIds', () => {
		beforeEach( () => {
			useSelect.mockImplementation( ( selector ) =>
				selector( ( name ) => {
					if ( name === STORE_NAME ) {
						return {
							getDuplicatedPaymentMethodIds: jest.fn( () => [
								'card',
								'bancontact',
							] ),
						};
					}
					return {};
				} )
			);
		} );

		test( 'returns duplicated payment method IDs from selector', () => {
			const duplicatedPaymentMethodIds =
				useGetDuplicatedPaymentMethodIds();
			expect( duplicatedPaymentMethodIds ).toEqual( [
				'card',
				'bancontact',
			] );

			expect( useSelect ).toHaveBeenCalled();
		} );
	} );
} );
