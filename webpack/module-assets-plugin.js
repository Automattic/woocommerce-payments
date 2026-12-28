/**
 * External dependencies
 */
const { createHash } = require( 'crypto' );

/**
 * Writes `{entry}.asset.php` next to each module, with the script modules and WordPress scripts it
 * imports and a version that changes with its content.
 */
class ModuleAssetsPlugin {
	constructor( { getClassicScript } ) {
		this.getClassicScript = getClassicScript;
	}

	apply( compiler ) {
		compiler.hooks.thisCompilation.tap(
			'ModuleAssetsPlugin',
			( compilation ) => {
				compilation.hooks.processAssets.tap(
					{
						name: 'ModuleAssetsPlugin',
						stage: compiler.webpack.Compilation
							.PROCESS_ASSETS_STAGE_ANALYSE,
					},
					() => {
						for ( const [
							name,
							entrypoint,
						] of compilation.entrypoints ) {
							this.emitEntryAsset(
								compiler,
								compilation,
								name,
								entrypoint
							);
						}
					}
				);
			}
		);
	}

	emitEntryAsset( compiler, compilation, name, entrypoint ) {
		const modules = new Set();
		const scripts = new Set();
		const hash = createHash( 'md5' );

		for ( const chunk of entrypoint.chunks ) {
			for ( const chunkModule of compilation.chunkGraph.getChunkModulesIterable(
				chunk
			) ) {
				// Externals can be concatenated into the entry module.
				for ( const module of [
					chunkModule,
					...( chunkModule.modules ?? [] ),
				] ) {
					if ( module.externalType === 'module' ) {
						modules.add( module.userRequest );
					} else if ( module.externalType === 'window' ) {
						const classicScript = this.getClassicScript(
							module.userRequest
						);
						if ( classicScript ) {
							scripts.add( classicScript[ 1 ] );
						}
					}
				}
			}
			for ( const file of chunk.files ) {
				hash.update( compilation.getAsset( file ).source.buffer() );
			}
		}

		const toPhp = ( values ) =>
			[ ...values ]
				.sort()
				.map( ( value ) => `'${ value }'` )
				.join( ', ' );
		const moduleDependencies = [ ...modules ]
			.sort()
			.map( ( id ) => `array( 'id' => '${ id }', 'import' => 'static' )` )
			.join( ', ' );

		compilation.emitAsset(
			`${ name }.asset.php`,
			new compiler.webpack.sources.RawSource(
				`<?php return array( 'dependencies' => array( ${ toPhp(
					scripts
				) } ), 'module_dependencies' => array( ${ moduleDependencies } ), 'version' => '${ hash
					.digest( 'hex' )
					.slice( 0, 20 ) }' );\n`
			)
		);
	}
}

module.exports = ModuleAssetsPlugin;
