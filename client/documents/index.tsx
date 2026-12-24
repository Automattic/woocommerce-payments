/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import Page from 'components/page';
import { TestModeNotice } from 'components/test-mode-notice';
import ErrorBoundary from 'components/error-boundary';
import SpotlightPromotion from 'promotions/spotlight';
import DocumentsList from './list';
export const DocumentsPage = (): JSX.Element => {
	return (
		<Page>
			<TestModeNotice currentPage="documents" />
			<DocumentsList />
			<ErrorBoundary>
				<SpotlightPromotion />
			</ErrorBoundary>
		</Page>
	);
};

export default DocumentsPage;
