/**
 * Internal dependencies
 */
import { EditorPlaceholder } from './components/editor-placeholder';
import {
	registerPaymentMethods,
	registerExpressMethodsAndFilters,
} from './register';
import './style.scss';

registerPaymentMethods( ( name, _methods, _api, instructions ) => (
	<EditorPlaceholder
		paymentMethodId={ name }
		testingInstructions={ instructions }
	/>
) );
registerExpressMethodsAndFilters();
