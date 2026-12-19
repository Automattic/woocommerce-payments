/**
 * External dependencies
 */
import React, { Component, lazy, Suspense } from 'react';

// The Amazon Pay placeholder is loaded on demand, so pages that don't show it
// don't pay for its logo. Used by the site editor and the express checkout
// settings preview. It has its own chunk because the settings page needs only
// this one, not the Apple Pay / Google Pay previews.
const AmazonPayPreview = lazy(
	() =>
		import(
			/* webpackChunkName: "amazon-pay-preview" */ './amazon-pay-preview'
		)
);

// A failed chunk load drops only the placeholder, instead of reaching the
// surrounding error boundary and taking the rest of the page with it.
class ChunkErrorBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { hasError: false };
	}

	static getDerivedStateFromError() {
		return { hasError: true };
	}

	render() {
		return this.state.hasError ? null : this.props.children;
	}
}

const LazyAmazonPayPreview = ( { fallbackHeight = 40, ...props } ) => (
	<ChunkErrorBoundary>
		<Suspense
			fallback={
				<div style={ { minHeight: `${ fallbackHeight }px` } } />
			}
		>
			<AmazonPayPreview { ...props } />
		</Suspense>
	</ChunkErrorBoundary>
);

export default LazyAmazonPayPreview;
