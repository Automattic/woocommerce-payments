/**
 * External dependencies
 */
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const webpack = require( 'webpack' );

/**
 * Internal dependencies
 */
const ModuleAssetsPlugin = require( '../module-assets-plugin' );
const { getClassicScript } = require( '../modules' );

const build = ( dir, source ) => {
	fs.writeFileSync( path.join( dir, 'entry.js' ), source );

	return new Promise( ( resolve, reject ) =>
		webpack(
			{
				mode: 'production',
				context: dir,
				entry: {
					'test-module': './entry.js',
				},
				experiments: { outputModule: true },
				output: {
					path: path.join( dir, 'dist' ),
					filename: '[name].js',
					module: true,
					chunkFormat: 'module',
					library: { type: 'module' },
				},
				optimization: {
					splitChunks: false,
					runtimeChunk: false,
				},
				externals: [
					( { request }, callback ) => {
						if ( request === '@wordpress/a11y' ) {
							return callback( null, request, 'module' );
						}
						const script = getClassicScript( request );
						if ( script ) {
							return callback( null, script[ 0 ], 'window' );
						}
						callback();
					},
				],
				plugins: [ new ModuleAssetsPlugin( { getClassicScript } ) ],
			},
			( err, stats ) =>
				err || stats.hasErrors()
					? reject( err || stats.toString() )
					: resolve()
		)
	);
};

describe( 'ModuleAssetsPlugin', () => {
	let dir;

	beforeEach( () => {
		dir = fs.mkdtempSync( path.join( os.tmpdir(), 'module-assets-' ) );
	} );

	afterEach( () => {
		fs.rmSync( dir, { recursive: true, force: true } );
	} );

	it( 'emits script dependencies, module dependencies, and a content hash version', async () => {
		await build(
			dir,
			`import { speak } from '@wordpress/a11y';
			import { __ } from '@wordpress/i18n';
			export const announce = () => speak( __( 'Saved', 'woocommerce-payments' ) );`
		);

		const firstAsset = fs.readFileSync(
			path.join( dir, 'dist/test-module.asset.php' ),
			'utf8'
		);
		expect( firstAsset ).toContain(
			"'dependencies' => array( 'wp-i18n' )"
		);
		expect( firstAsset ).toContain(
			"'module_dependencies' => array( array( 'id' => '@wordpress/a11y', 'import' => 'static' ) )"
		);
		const firstVersion = firstAsset.match(
			/'version' => '([0-9a-f]{20})'/
		)?.[ 1 ];
		expect( firstVersion ).toBeDefined();

		await build(
			dir,
			`import { speak } from '@wordpress/a11y';
			import { __ } from '@wordpress/i18n';
			export const announce = () => speak( __( 'Updated', 'woocommerce-payments' ) );`
		);

		const secondAsset = fs.readFileSync(
			path.join( dir, 'dist/test-module.asset.php' ),
			'utf8'
		);
		const secondVersion = secondAsset.match(
			/'version' => '([0-9a-f]{20})'/
		)?.[ 1 ];
		expect( secondVersion ).toBeDefined();
		expect( secondVersion ).not.toBe( firstVersion );
	} );
} );

describe( 'webpack.config.js', () => {
	const originalNodeEnv = process.env.NODE_ENV;

	afterEach( () => {
		process.env.NODE_ENV = originalNodeEnv;
		jest.resetModules();
	} );

	it.each( [
		[ 'development with HMR', 'development', { WEBPACK_SERVE: true } ],
		[ 'development', 'development', {} ],
		[ 'production', 'production', {} ],
	] )(
		'includes the script modules compiler in %s',
		( unused, env, argv ) => {
			process.env.NODE_ENV = env;
			const config = require( '../../webpack.config' )( argv );

			expect( Array.isArray( config ) ).toBe( true );
			expect( config ).toHaveLength( 2 );
			expect( config[ 1 ].name ).toBe( 'modules' );
			expect( config[ 1 ].devServer ).toBe( false );
		}
	);
} );
