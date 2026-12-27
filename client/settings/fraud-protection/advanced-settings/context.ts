/**
 * External dependencies
 */
import { createContext, Dispatch, SetStateAction } from 'react';
import { ProtectionSettingsUI } from '../interfaces';

const FraudPreventionSettingsContext = createContext< {
	protectionSettingsUI: ProtectionSettingsUI;
	setProtectionSettingsUI: Dispatch< SetStateAction< ProtectionSettingsUI > >;
	proxySupportUI: boolean;
	setProxySupportUI: Dispatch< SetStateAction< boolean > >;
	proxySupportDisabled: boolean;
	setIsDirty: Dispatch< SetStateAction< boolean > >;
} >( {
	protectionSettingsUI: {},
	setProtectionSettingsUI: () => null,
	proxySupportUI: true,
	setProxySupportUI: () => null,
	proxySupportDisabled: false,
	setIsDirty: () => null,
} );

export default FraudPreventionSettingsContext;
