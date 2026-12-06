/**
 * External dependencies
 */
import { act, cleanup, renderHook } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';
import { useReportExport } from '../use-report-export';

const mockCreateNotice = jest.fn();

jest.mock( '@wordpress/api-fetch' );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: ( storeName: string ) =>
		storeName === 'core/notices' ? { createNotice: mockCreateNotice } : {},
} ) );

const mockApiFetch = jest.mocked( apiFetch );
const pollingInterval = 1000;
const pollingDuration = 5000;

describe( 'useReportExport', () => {
	const testProps = {
		exportRequestURL: '/wc/v3/payments/transactions/download?status=paid',
		exportFileAvailabilityEndpoint: '/wc/v3/payments/transactions/download',
		userEmail: 'test@example.com',
	};
	let clock: ReturnType< typeof installScopedBrowserClock >;
	let restoreCreateElement: () => void;
	let downloads: string[];

	const advancePolling = ( milliseconds = pollingInterval ) =>
		act( async () => {
			await clock.advanceByAsync( milliseconds );
		} );

	beforeEach( () => {
		mockApiFetch.mockReset();
		clock = installScopedBrowserClock();
		downloads = [];

		// Record clicks on the real download link and prevent jsdom navigation.
		const createElement = document.createElement;
		restoreCreateElement = overrideProperty(
			document,
			'createElement',
			( ...args: Parameters< Document[ 'createElement' ] > ) => {
				const element = createElement.apply( document, args );
				if ( element instanceof HTMLAnchorElement ) {
					element.addEventListener( 'click', ( event ) => {
						event.preventDefault();
						downloads.push( element.href );
					} );
				}
				return element;
			}
		);
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restoreCreateElement();
			clock.restore();
			mockApiFetch.mockReset();
		}
	} );

	it( 'downloads the returned file on a successful export request without callbacks', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { export_id: '123' } )
			.mockResolvedValue( {
				status: 'success',
				download_url: 'https://exports.wordpress.com/file.csv',
			} );
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( testProps );
		} );
		expect( result.current.isExportInProgress ).toBe( true );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );

		await advancePolling();

		expect( downloads ).toStrictEqual( [
			'https://exports.wordpress.com/file.csv?force_download=true',
		] );
		await advancePolling( pollingDuration );

		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/transactions/download?status=paid',
					method: 'POST',
				},
			],
			[
				{
					path: '/wc/v3/payments/transactions/download/123',
					method: 'GET',
				},
			],
		] );
		expect( result.current.isExportInProgress ).toBe( false );
	} );

	it( 'returns to idle, reports a request error and shows a notice when the export POST fails', async () => {
		mockApiFetch.mockRejectedValueOnce( new Error( 'Failed to export' ) );
		const onError = jest.fn();
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( {
				...testProps,
				onError,
			} );
		} );
		await advancePolling( pollingDuration );

		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/transactions/download?status=paid',
					method: 'POST',
				},
			],
		] );
		expect( mockCreateNotice.mock.calls ).toStrictEqual( [
			[ 'error', 'There was a problem generating your export.' ],
		] );
		expect( onError.mock.calls ).toStrictEqual( [
			[ { reason: 'request' } ],
		] );
		expect( result.current.isExportInProgress ).toBe( false );
	} );

	it( 'reports a timeout and returns to idle after five pending responses', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { export_id: '123' } )
			.mockResolvedValue( { status: 'pending' } );
		const onError = jest.fn();
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( {
				...testProps,
				onError,
			} );
		} );
		await advancePolling( pollingDuration - 1 );

		expect( result.current.isExportInProgress ).toBe( true );
		expect( onError ).not.toHaveBeenCalled();

		await advancePolling( 1 );
		await advancePolling();

		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/transactions/download?status=paid',
					method: 'POST',
				},
			],
			...Array.from( { length: 5 }, () => [
				{
					path: '/wc/v3/payments/transactions/download/123',
					method: 'GET',
				},
			] ),
		] );
		expect( onError.mock.calls ).toStrictEqual( [
			[ { reason: 'timeout' } ],
		] );
		expect( result.current.isExportInProgress ).toBe( false );
	} );

	it( 'keeps polling after a failed status request and returns to idle at the retry limit', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { export_id: '123' } )
			.mockRejectedValue( new Error( 'Status unavailable' ) );
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( testProps );
		} );
		await advancePolling();
		expect( result.current.isExportInProgress ).toBe( true );

		await advancePolling( pollingDuration - pollingInterval );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 6 );
		expect( result.current.isExportInProgress ).toBe( false );
	} );

	it( 'cancels polling on unmount after receiving a pending status', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { export_id: '123' } )
			.mockResolvedValue( { status: 'pending' } );
		const { result, unmount } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( testProps );
		} );
		await advancePolling();
		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/transactions/download?status=paid',
					method: 'POST',
				},
			],
			[
				{
					path: '/wc/v3/payments/transactions/download/123',
					method: 'GET',
				},
			],
		] );

		unmount();
		await advancePolling( pollingDuration );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
		expect( downloads ).toStrictEqual( [] );
	} );

	it( 'invokes onSuccess when polling returns a download URL', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { export_id: 'abc' } )
			.mockResolvedValue( {
				status: 'success',
				download_url: 'https://example.test/file.csv',
			} );
		const onSuccess = jest.fn();
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( {
				...testProps,
				onSuccess,
			} );
		} );
		expect( onSuccess ).not.toHaveBeenCalled();

		await advancePolling();

		expect( downloads ).toStrictEqual( [
			'https://example.test/file.csv?force_download=true',
		] );
		await advancePolling();
		expect( onSuccess ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'recovers and invokes onError when the POST resolves without an export_id', async () => {
		mockApiFetch.mockResolvedValueOnce( {} );
		const onError = jest.fn();
		const onSuccess = jest.fn();
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( {
				...testProps,
				onError,
				onSuccess,
			} );
		} );
		await advancePolling( pollingDuration );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		expect( onError ).toHaveBeenCalledWith( { reason: 'request' } );
		expect( onSuccess ).not.toHaveBeenCalled();
		expect( result.current.isExportInProgress ).toBe( false );
	} );

	it( 'does not reuse retry count across export requests from the same hook instance', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { export_id: 'first-export' } )
			.mockResolvedValue( { status: 'pending' } );
		const firstOnError = jest.fn();
		const secondOnError = jest.fn();
		const { result } = renderHook( useReportExport );

		await act( async () => {
			await result.current.requestReportExport( {
				...testProps,
				onError: firstOnError,
			} );
		} );
		await advancePolling( pollingDuration );
		expect( firstOnError ).toHaveBeenCalledWith( { reason: 'timeout' } );

		mockApiFetch.mockResolvedValueOnce( { export_id: 'second-export' } );
		await act( async () => {
			await result.current.requestReportExport( {
				...testProps,
				onError: secondOnError,
			} );
		} );
		await advancePolling();
		expect( secondOnError ).not.toHaveBeenCalled();

		await advancePolling( pollingDuration - pollingInterval );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 12 );
		expect( mockApiFetch ).toHaveBeenLastCalledWith( {
			path: '/wc/v3/payments/transactions/download/second-export',
			method: 'GET',
		} );
		expect( secondOnError ).toHaveBeenCalledTimes( 1 );
		expect( secondOnError ).toHaveBeenCalledWith( { reason: 'timeout' } );
	} );
} );
