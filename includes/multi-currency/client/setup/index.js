/** @format **/

/**
 * Internal dependencies
 */
import { Page } from 'multi-currency/interface/components';
import { WCPaySettingsContext } from 'multi-currency/interface/functions';
import MultiCurrencySetup from './tasks/multi-currency-setup';

const MultiCurrencySetupPage = () => {
	const { isSetupCompleted } = window.wcpaySettings.multiCurrencySetup;

	return (
		<Page>
			<WCPaySettingsContext.Provider value={ window.wcpaySettings }>
				<MultiCurrencySetup isSetupCompleted={ isSetupCompleted } />
			</WCPaySettingsContext.Provider>
		</Page>
	);
};

export default MultiCurrencySetupPage;
