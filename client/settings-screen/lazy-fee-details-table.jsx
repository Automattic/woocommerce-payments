/**
 * External dependencies
 */
import { lazy } from 'react';

// A `.jsx` file, like the reports' lazy wrappers: the TypeScript config targets ES6 modules,
// which have no dynamic `import()`.
export const LazyFeeDetailsTable = lazy(
	() =>
		import(
			/* webpackChunkName: "settings-screen-fee-details" */ './fee-details-table'
		)
);
