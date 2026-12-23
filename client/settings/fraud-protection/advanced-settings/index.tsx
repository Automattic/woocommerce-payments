/**
 * External dependencies
 */
import React, { useEffect, useState, useRef, EffectCallback } from 'react';
import { isMatchWith } from 'lodash';
import { sprintf, __ } from '@wordpress/i18n';
import { Link } from '@woocommerce/components';
import { LoadableBlock } from 'wcpay/components/loadable';
import { Button } from '@wordpress/components';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	useCurrentProtectionLevel,
	useAdvancedFraudProtectionSettings,
	useFraudPreventionProxySupport,
	useSettings,
} from 'wcpay/data/settings';
import InlineNotice from 'wcpay/components/inline-notice';
import ErrorBoundary from 'wcpay/components/error-boundary';
import FormBusyState from 'wcpay/components/form-busy-state';
import { getAdminUrl, isVersionGreaterOrEqual } from 'wcpay/utils';
import SettingsLayout from 'wcpay/settings/settings-layout';
import AVSMismatchRuleCard from './cards/avs-mismatch';
import CVCVerificationRuleCard from './cards/cvc-verification';
import InternationalIPAddressRuleCard from './cards/international-ip-address';
import IPAddressMismatchRuleCard from './cards/ip-address-mismatch';
import AddressMismatchRuleCard from './cards/address-mismatch';
import PurchasePriceThresholdRuleCard, {
	PurchasePriceThresholdValidation,
} from './cards/purchase-price-threshold';
import OrderItemsThresholdRuleCard, {
	OrderItemsThresholdValidation,
} from './cards/order-items-threshold';
import ShopperIPSourceSection from './sections/shopper-ip-source';
import FraudPreventionSettingsContext from './context';
import './style.scss';

import { ProtectionLevel } from './constants';
import { readRuleset, writeRuleset } from './utils';
import { recordEvent } from 'tracks';
import { ProtectionSettingsUI } from '../interfaces';
import useConfirmNavigation from 'wcpay/utils/use-confirm-navigation';
import SettingsSection from 'wcpay/settings/settings-section';

const observerEventMapping: Record< string, string > = {
	'shopper-ip-source': 'wcpay_fraud_protection_shopper_ip_source_viewed',
	'avs-mismatch-card':
		'wcpay_fraud_protection_advanced_settings_card_avs_mismatch_viewed',
	'cvc-verification-card':
		'wcpay_fraud_protection_advanced_settings_card_cvc_verification_viewed',
	'international-ip-address-card':
		'wcpay_fraud_protection_advanced_settings_card_international_ip_address_card_viewed',
	'ip-address-mismatch':
		'wcpay_fraud_protection_advanced_settings_card_ip_address_mismatch_card_viewed',
	'address-mismatch-card':
		'wcpay_fraud_protection_advanced_settings_card_address_mismatch_viewed',
	'purchase-price-threshold-card':
		'wcpay_fraud_protection_advanced_settings_card_price_threshold_viewed',
	'order-items-threshold-card':
		'wcpay_fraud_protection_advanced_settings_card_items_threshold_viewed',
};

const AdvancedFraudSettingsDescription = () => (
	<>
		<h2>{ __( 'Filter configuration', 'woocommerce-payments' ) }</h2>
		<p>
			{ __(
				'Set up advanced fraud filters. Enable at least one filter to activate advanced protection.',
				'woocommerce-payments'
			) }
		</p>
	</>
);

// Temporary solution until we have wider header redesign.
const Breadcrumb = (): JSX.Element => {
	const showNewBackLink = isVersionGreaterOrEqual(
		window.wcSettings.wcVersion,
		'9.8.3'
	);

	return (
		<>
			{ showNewBackLink ? (
				<h2 className="fraud-protection-header-breadcrumb">
					<small>
						<Link
							type="wp-admin"
							href={ getAdminUrl( {
								page: 'wc-settings',
								tab: 'checkout',
								section: 'woocommerce_payments',
							} ) }
						>
							<span className="dashicons dashicons-arrow-left-alt2" />
						</Link>
					</small>
					{ __(
						'Advanced fraud protection',
						'woocommerce-payments'
					) }
				</h2>
			) : (
				<h2 className="fraud-protection-header-breadcrumb-legacy">
					{ __(
						'Advanced fraud protection',
						'woocommerce-payments'
					) }
					<small>
						<Link
							type="wp-admin"
							href={ getAdminUrl( {
								page: 'wc-settings',
								tab: 'checkout',
								section: 'woocommerce_payments',
							} ) }
						>
							&#x2934;&#xfe0e;
						</Link>
					</small>
				</h2>
			) }
		</>
	);
};

const FraudProtectionAdvancedSettingsPage: React.FC = () => {
	const [ isDirty, setIsDirty ] = useState( false );

	const { saveSettings, isLoading, isSaving } = useSettings();

	const cardObserver = useRef< IntersectionObserver | undefined >(
		undefined
	);

	const [ currentProtectionLevel, updateProtectionLevel ] =
		useCurrentProtectionLevel();
	const [
		advancedFraudProtectionSettings,
		updateAdvancedFraudProtectionSettings,
	] = useAdvancedFraudProtectionSettings();
	const [ fraudPreventionProxySupport, updateFraudPreventionProxySupport ] =
		useFraudPreventionProxySupport();
	const [ validationError, setValidationError ] = useState< string | null >(
		null
	);
	const [ protectionSettingsUI, setProtectionSettingsUI ] =
		useState< ProtectionSettingsUI >( {} );
	const [ proxySupportUI, setProxySupportUI ] = useState< boolean >(
		fraudPreventionProxySupport
	);

	// Reset the editable drafts when the server-loaded values change.
	// Render-time state adjustment avoids a cascading render from a sync effect
	// while preserving the original initial-empty-then-populated render order
	// (a11y-speak announcement queue depends on this).
	const prevAdvancedSettingsRef = useRef<
		typeof advancedFraudProtectionSettings | undefined
	>( undefined );
	// While a save is in flight, suppress the render-time seed so our own optimistic
	// and rollback dispatches don't reset the user's unsaved draft from the hook.
	const isSavingDraftRef = useRef< boolean >( false );
	if (
		! isSavingDraftRef.current &&
		prevAdvancedSettingsRef.current !== advancedFraudProtectionSettings
	) {
		prevAdvancedSettingsRef.current = advancedFraudProtectionSettings;
		setProtectionSettingsUI(
			readRuleset( advancedFraudProtectionSettings )
		);
	}
	const prevProxySupportRef = useRef< boolean | undefined >( undefined );
	if (
		! isSavingDraftRef.current &&
		prevProxySupportRef.current !== fraudPreventionProxySupport
	) {
		prevProxySupportRef.current = fraudPreventionProxySupport;
		setProxySupportUI( fraudPreventionProxySupport );
	}

	const validateSettings = (
		fraudProtectionSettings: ProtectionSettingsUI
	) => {
		setValidationError( null );

		const validators = {
			order_items_threshold: OrderItemsThresholdValidation,
			purchase_price_threshold: PurchasePriceThresholdValidation,
		};

		return Object.keys( validators )
			.map( ( key ) =>
				validators[ key as keyof typeof validators ](
					fraudProtectionSettings[ key ],
					setValidationError
				)
			)
			.every( Boolean );
	};

	const checkAnyRuleFilterEnabled = (
		settings: ProtectionSettingsUI
	): boolean => {
		return Object.values( settings ).some( ( setting ) => setting.enabled );
	};

	const { isFRTReviewFeatureActive } = wcpaySettings.featureFlags;

	const hasRulesetChanged = (): boolean => {
		if ( isLoading ) {
			return false;
		}
		return ! isMatchWith(
			readRuleset( advancedFraudProtectionSettings ),
			protectionSettingsUI,
			( source, target ) => {
				for ( const rule in source ) {
					// We need to skip checking the "block" property, as they are not the same with defaults.
					if ( ! isFRTReviewFeatureActive && rule === 'block' ) {
						continue;
					}
					if ( source[ rule ] !== target[ rule ] ) {
						return false;
					}
				}

				return true;
			}
		);
	};

	const hasProxySupportChanged = (): boolean =>
		proxySupportUI !== fraudPreventionProxySupport;

	const handleSaveSettings = async () => {
		if ( ! validateSettings( protectionSettingsUI ) ) {
			window.scrollTo( {
				top: 0,
			} );
			return;
		}

		const rulesetChanged = hasRulesetChanged();
		const proxySupportChanged = hasProxySupportChanged();

		// Capture originals so we can roll back the store on a failed save.
		const originalRuleset = advancedFraudProtectionSettings;
		const originalProtectionLevel = currentProtectionLevel;
		const originalProxySupport = fraudPreventionProxySupport;

		let serializedSettings: string | null = null;

		// When only the Shopper IP source changed, skip the ruleset validation
		// and protection-level logic so a Basic store can save it without
		// enabling a rule, and a Standard/High store does not get bumped to Advanced.
		if ( rulesetChanged ) {
			if ( ! checkAnyRuleFilterEnabled( protectionSettingsUI ) ) {
				if ( ProtectionLevel.BASIC === currentProtectionLevel ) {
					dispatch( 'core/notices' ).createErrorNotice(
						__(
							'At least one risk filter needs to be enabled for advanced protection.',
							'woocommerce-payments'
						)
					);
					return;
				}

				updateProtectionLevel( ProtectionLevel.BASIC );
			} else if ( ProtectionLevel.ADVANCED !== currentProtectionLevel ) {
				updateProtectionLevel( ProtectionLevel.ADVANCED );
			}

			const settings = writeRuleset( protectionSettingsUI );
			serializedSettings = JSON.stringify( settings );

			// Persist the AVS verification setting until the account cache is updated locally.
			if (
				wcpaySettings?.accountStatus?.fraudProtection
					?.declineOnAVSFailure
			) {
				wcpaySettings.accountStatus.fraudProtection.declineOnAVSFailure =
					settings.some(
						( setting ) => setting.key === 'avs_verification'
					);
			}

			updateAdvancedFraudProtectionSettings( settings );
		}

		if ( proxySupportChanged ) {
			updateFraudPreventionProxySupport( proxySupportUI );
		}

		// Flag the component so the render-time seed above skips any hook changes
		// caused by the dispatches around this await and the rollback below.
		isSavingDraftRef.current = true;

		// Avoid re-sending the ruleset (which triggers a WCPay server round-trip and a
		// partial-save window) when the merchant only changed the Shopper IP source.
		const saved = await saveSettings(
			rulesetChanged ? undefined : [ 'fraud_prevention_proxy_support' ]
		);

		if ( ! saved ) {
			// Roll back optimistic store updates so the hooks reflect the server state
			// and the draft keeps showing as unsaved until the merchant retries.
			if ( rulesetChanged ) {
				updateProtectionLevel( originalProtectionLevel );
				if ( Array.isArray( originalRuleset ) ) {
					updateAdvancedFraudProtectionSettings( originalRuleset );
				}
			}
			if ( proxySupportChanged ) {
				updateFraudPreventionProxySupport( originalProxySupport );
			}
			isSavingDraftRef.current = false;
			return;
		}

		isSavingDraftRef.current = false;

		if ( rulesetChanged && serializedSettings !== null ) {
			recordEvent( 'wcpay_fraud_protection_advanced_settings_saved', {
				settings: serializedSettings,
			} );
		}
		if ( proxySupportChanged ) {
			recordEvent( 'wcpay_fraud_protection_shopper_ip_source_changed', {
				enabled: proxySupportUI,
			} );
		}

		setIsDirty( false );
	};

	// Intersection observer callback for tracking card viewed events.
	const observerCallback = ( entries: IntersectionObserverEntry[] ) => {
		entries.forEach( ( entry: IntersectionObserverEntry ) => {
			const { target, intersectionRatio } = entry;

			if ( intersectionRatio > 0 ) {
				// Element is at least partially visible.
				const { id } = target;
				const event = observerEventMapping[ id ] || null;

				if ( event ) {
					recordEvent( event );
				}

				const element = document.getElementById( id );

				if ( element ) {
					cardObserver.current?.unobserve( element );
				}
			}
		} );
	};

	useEffect( () => {
		if ( isLoading ) return;

		cardObserver.current = new IntersectionObserver( observerCallback );

		Object.keys( observerEventMapping ).forEach( ( selector ) => {
			const element = document.getElementById( selector );

			if ( element ) {
				cardObserver.current?.observe( element );
			}
		} );

		return () => {
			cardObserver.current?.disconnect();
		};
	}, [ isLoading ] );

	const confirmLeaveCallback = useConfirmNavigation( () => {
		if ( ! hasRulesetChanged() && ! hasProxySupportChanged() ) {
			return;
		}

		// This message won't be applied because all major browsers disabled showing custom messages on onbeforeunload event.
		// Each browser now displays a hardcoded message for this cause.
		// Source: https://stackoverflow.com/a/68637899
		return __(
			'There are unsaved changes on this page. Are you sure you want to leave and discard the unsaved changes?',
			'woocommerce-payments'
		);
	} ) as EffectCallback;

	useEffect( confirmLeaveCallback, [
		confirmLeaveCallback,
		protectionSettingsUI,
		advancedFraudProtectionSettings,
		proxySupportUI,
		fraudPreventionProxySupport,
	] );

	return (
		<FraudPreventionSettingsContext.Provider
			value={ {
				protectionSettingsUI,
				setProtectionSettingsUI,
				proxySupportUI,
				setProxySupportUI,
				proxySupportDisabled:
					advancedFraudProtectionSettings === 'error',
				setIsDirty,
			} }
		>
			<Breadcrumb />
			<SettingsLayout>
				<FormBusyState isBusy={ isSaving }>
					<SettingsSection
						description={ AdvancedFraudSettingsDescription }
						id="advanced-fraud"
					>
						<ErrorBoundary>
							{ validationError && (
								<InlineNotice
									className="fraud-protection-advanced-settings-error-notice"
									status="error"
									isDismissible
									onRemove={ () => {
										setValidationError( null );
									} }
								>
									{ sprintf(
										'%s %s',
										__(
											'Settings were not saved.',
											'woocommerce-payments'
										),
										validationError
									) }
								</InlineNotice>
							) }
							{ advancedFraudProtectionSettings === 'error' && (
								<InlineNotice
									className="fraud-protection-advanced-settings-error-notice"
									status="error"
									isDismissible={ false }
								>
									{ __(
										'There was an error retrieving your fraud protection settings.' +
											' Please refresh the page to try again.',
										'woocommerce-payments'
									) }
								</InlineNotice>
							) }
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 10 }
							>
								<ShopperIPSourceSection />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<AVSMismatchRuleCard />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<InternationalIPAddressRuleCard />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<IPAddressMismatchRuleCard />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<AddressMismatchRuleCard />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<PurchasePriceThresholdRuleCard />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<OrderItemsThresholdRuleCard />
							</LoadableBlock>
							<LoadableBlock
								isLoading={ isLoading }
								numLines={ 20 }
							>
								<CVCVerificationRuleCard />
							</LoadableBlock>

							<footer className="fraud-protection-advanced-settings__footer">
								<Button
									variant="primary"
									isBusy={ isSaving }
									onClick={ handleSaveSettings }
									disabled={
										isSaving ||
										isLoading ||
										advancedFraudProtectionSettings ===
											'error' ||
										! isDirty
									}
								>
									{ __(
										'Save changes',
										'woocommerce-payments'
									) }
								</Button>
							</footer>
						</ErrorBoundary>
					</SettingsSection>
				</FormBusyState>
			</SettingsLayout>
		</FraudPreventionSettingsContext.Provider>
	);
};

export default FraudProtectionAdvancedSettingsPage;
