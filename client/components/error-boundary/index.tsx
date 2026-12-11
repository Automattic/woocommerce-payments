/**
 * External dependencies
 */
import React, { Component, type ReactNode } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import InlineNotice from 'wcpay/components/inline-notice';

interface ErrorBoundaryProps {
	children: any;
	onError?: ( error: Error, errorInfo: any ) => void;
	/** Shown instead of the default error notice when the children fail to render. */
	fallback?: ReactNode;
}

interface ErrorBoundaryState {
	error: Error | null;
}

export default class ErrorBoundary extends Component<
	ErrorBoundaryProps,
	ErrorBoundaryState
> {
	constructor( props: ErrorBoundaryProps ) {
		super( props );

		this.state = {
			error: null,
		};
	}

	static getDerivedStateFromError( error: Error ): { error: Error } {
		return { error };
	}

	componentDidCatch( error: Error, info: any ): void {
		if ( this.props.onError ) {
			this.props.onError( error, info );
		}
	}

	render(): any {
		if ( ! this.state.error ) {
			return this.props.children;
		}

		if ( this.props.fallback !== undefined ) {
			return this.props.fallback;
		}

		return (
			<InlineNotice icon status="error" isDismissible={ false }>
				{ __(
					'There was an error rendering this view. Please contact support for assistance if the problem persists.',
					'woocommerce-payments'
				) }
				<br />
				{ this.state.error.toString() }
			</InlineNotice>
		);
	}
}
