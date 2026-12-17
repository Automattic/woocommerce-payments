/**
 * External dependencies
 */
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const webpack = require( 'webpack' );
const MiniCssExtractPlugin = require( 'mini-css-extract-plugin' );

/**
 * Internal dependencies
 */
const WebpackRTLPlugin = require( '../webpack-rtl-plugin' );

const PUBLIC_PATH = '/dist/';

const withPage = async ( direction, run ) => {
	// Give each case its own browser globals, document and runtime timers.
	const frame = document.createElement( 'iframe' );
	try {
		document.body.appendChild( frame );
		const page = frame.contentWindow;
		if ( direction ) {
			page.document.dir = direction;
		}
		await run( page );
	} finally {
		frame.remove();
	}
};

const getStylesheetLinks = ( page ) =>
	Array.from( page.document.querySelectorAll( 'link[rel="stylesheet"]' ) );

describe( 'WebpackRTLPlugin', () => {
	let assets;
	let ltrStylesheet;
	let rtlStylesheet;

	beforeAll( async () => {
		const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'wcpay-rtl-' ) );
		const output = path.join( dir, 'dist' );
		try {
			fs.writeFileSync(
				path.join( dir, 'entry.js' ),
				"captureImport( import( './lazy' ) );"
			);
			fs.writeFileSync(
				path.join( dir, 'lazy.js' ),
				"import './lazy.css'; export default 'lazy chunk loaded';"
			);
			fs.writeFileSync( path.join( dir, 'lazy.css' ), '.a{float:left}' );

			const config = {
				mode: 'production',
				target: 'web',
				context: dir,
				entry: { main: './entry.js' },
				output: { path: output, publicPath: PUBLIC_PATH },
				module: {
					rules: [
						{
							test: /\.css$/,
							use: [
								MiniCssExtractPlugin.loader,
								require.resolve( 'css-loader' ),
							],
						},
					],
				},
				plugins: [
					new MiniCssExtractPlugin( {
						chunkFilename: '[name].css?ver=[contenthash]',
					} ),
					new WebpackRTLPlugin( { filenameSuffix: '-rtl.css' } ),
				],
			};
			// Webpack's callback API runs and closes the compiler before calling back.
			const stats = await new Promise( ( resolve, reject ) => {
				webpack( config, ( error, result ) => {
					if ( error ) {
						reject( error );
					} else if ( result.hasErrors() ) {
						reject( new Error( result.toString( 'errors-only' ) ) );
					} else {
						resolve( result );
					}
				} );
			} );
			const emitted = stats.toJson( { all: false, assets: true } ).assets;
			assets = new Map(
				emitted.map( ( { name } ) => {
					const [ filename ] = name.split( '?' );
					return [
						PUBLIC_PATH + name,
						fs.readFileSync(
							path.join( output, filename ),
							'utf8'
						),
					];
				} )
			);
			ltrStylesheet = Array.from( assets.keys() ).find(
				( url ) =>
					url.includes( '.css?ver=' ) && ! url.includes( '-rtl.css?' )
			);
			const [ filename, version ] = ltrStylesheet.split( '?' );
			rtlStylesheet = `${ filename.replace( /\.css$/, '-rtl.css' ) }?${ version }`;
		} finally {
			fs.rmSync( dir, { recursive: true, force: true } );
		}
	}, 30000 );

	const loadLazyChunks = async ( page, bootstrap = ( start ) => start() ) => {
		const getRequests = () =>
			Array.from(
				page.document.querySelectorAll(
					'script[src], link[rel="stylesheet"]'
				)
			);
		const existing = new Set( getRequests() );
		const newRequests = () =>
			getRequests().filter( ( element ) => ! existing.has( element ) );
		const pageOrigin = new URL( page.document.baseURI ).origin;
		const imports = [];
		try {
			const start = page.Function(
				'captureImport',
				assets.get( PUBLIC_PATH + 'main.js' )
			);
			bootstrap( () =>
				start( ( promise ) => {
					imports.push( promise );
				} )
			);

			// jsdom does not fetch these resources. Serve the emitted files at the
			// URLs the runtime requested and deliver the corresponding load events.
			for ( const element of newRequests() ) {
				const url = new URL( element.src || element.href );
				const content =
					url.origin === pageOrigin
						? assets.get( url.pathname + url.search )
						: undefined;
				if ( element.tagName === 'SCRIPT' && content !== undefined ) {
					page.eval( content );
				}
				element.dispatchEvent(
					new page.Event( content === undefined ? 'error' : 'load' )
				);
			}
			return ( await Promise.all( imports ) ).map(
				( module ) => module.default
			);
		} catch ( error ) {
			// Let the real loader release pending requests even if delivery throws.
			for ( const element of newRequests() ) {
				element.dispatchEvent( new page.Event( 'error' ) );
			}
			await Promise.allSettled( imports );
			throw error;
		}
	};

	it( 'writes a mirrored stylesheet for lazy chunks', () => {
		expect( assets.get( ltrStylesheet ) ).toContain( 'float:left' );
		expect( assets.get( rtlStylesheet ) ).toContain( 'float:right' );
	} );

	it( 'loads the RTL stylesheet with its cache buster on RTL pages', () =>
		withPage( 'rtl', async ( page ) => {
			await expect( loadLazyChunks( page ) ).resolves.toStrictEqual( [
				'lazy chunk loaded',
			] );
			expect( ltrStylesheet ).toMatch( /\.css\?ver=[0-9a-f]+$/i );
			expect(
				getStylesheetLinks( page ).map( ( link ) => link.href )
			).toStrictEqual( [
				new URL( rtlStylesheet, page.document.baseURI ).href,
			] );
		} ) );

	it( 'finds the RTL stylesheet already on the page', () =>
		withPage( 'rtl', async ( page ) => {
			let stylesheet;
			await expect(
				loadLazyChunks( page, ( start ) => {
					start();
					[ stylesheet ] = getStylesheetLinks( page );
					start();
					expect( getStylesheetLinks( page ) ).toHaveLength( 1 );
				} )
			).resolves.toStrictEqual( [
				'lazy chunk loaded',
				'lazy chunk loaded',
			] );

			await expect( loadLazyChunks( page ) ).resolves.toStrictEqual( [
				'lazy chunk loaded',
			] );
			const links = getStylesheetLinks( page );
			expect( links ).toHaveLength( 1 );
			expect( links[ 0 ] ).toBe( stylesheet );
		} ) );

	it( 'loads the plain stylesheet on LTR pages', async () => {
		expect( ltrStylesheet ).toMatch( /\.css\?ver=[0-9a-f]+$/i );
		const expectPlainStylesheet = async ( page ) => {
			await expect( loadLazyChunks( page ) ).resolves.toStrictEqual( [
				'lazy chunk loaded',
			] );
			expect(
				getStylesheetLinks( page ).map( ( link ) => link.href )
			).toStrictEqual( [
				new URL( ltrStylesheet, page.document.baseURI ).href,
			] );
		};
		await withPage( undefined, expectPlainStylesheet );
		await withPage( 'ltr', expectPlainStylesheet );
	} );
} );
