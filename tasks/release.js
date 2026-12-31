/* eslint-disable no-console */
/* eslint no-process-exit: 0, no-undef: 0, strict: 0 */
'use strict';
require( 'shelljs/global' );
// shelljs only warns on a failed command, so without this a missing source
// directory would still produce a zip and exit 0.
config.fatal = true;
const chalk = require( 'chalk' );
const { ZipArchive } = require( 'archiver' );
const fs = require( 'fs' );

const pluginSlug = process.env.npm_package_name;

// some config
const releaseFolder = 'release';
const targetFolder = 'release/' + pluginSlug;
const filesToCopy = [
	'assets',
	'dist',
	'i18n',
	'includes',
	'languages',
	'lib',
	'src',
	'templates',
	'vendor',
	'woocommerce-payments.php',
	'changelog.txt',
	'license.txt',
	'readme.txt',
	'SECURITY.md',
];

// run npm dist
rm( '-rf', 'dist' );
const clientBuild = exec( 'pnpm run build:client', {
	// using fatal: false so that it doesn't throw
	fatal: false,
} );
// shelljs reports 0 when a command dies from a signal, and webpack creates
// dist before it finishes emitting - so look for an entry file, not the folder.
if ( clientBuild.code !== 0 || ! fs.existsSync( 'dist/index.js' ) ) {
	console.error(
		chalk.red( 'The client build failed; nothing was packaged.' )
	);
	process.exit( clientBuild.code || 1 );
}

// start with a clean release folder
rm( '-rf', releaseFolder );
mkdir( releaseFolder );
mkdir( targetFolder );

// copy the directories to the release folder
cp( '-Rf', filesToCopy, targetFolder );

// QIT's PHPStan run reads phpstan.neon from the zip root. The repo-root
// phpstan.neon is the dev config, so ship the QIT one under that name instead.
cp( 'tests/qit/phpstan.neon', targetFolder + '/phpstan.neon' );

// these files are only needed by `combine-pot-files.php`, keeping them out of the zip.
rm(
	'-f',
	targetFolder + '/dist/**/*.map',
	targetFolder + '/dist/i18n-chunk-entries.json'
);

// Documentation for developers, not used by the plugin. The other Markdown files in `vendor` stay: some carry license notices.
rm(
	'-f',
	targetFolder + '/{includes,languages,src}/**/*.md',
	targetFolder + '/vendor/automattic/jetpack-*/{CHANGELOG,SECURITY}.md'
);

// The '/includes/multi-currency/client' directory is removed because '/includes/multi-currency/*' should contain only server-side files.
// Furthermore, the './client' directory is already included in 'dist' during the build step.
rm( '-rf', targetFolder + '/includes/multi-currency/client' );

const output = fs.createWriteStream(
	releaseFolder + '/' + pluginSlug + '.zip'
);
const archive = new ZipArchive( { zlib: { level: 9 } } );

output.on( 'close', () => {
	console.log(
		chalk.green(
			'All done: Release is built in the ' + releaseFolder + ' folder.'
		)
	);
} );

archive.on( 'error', ( err ) => {
	console.error(
		chalk.red(
			'An error occured while creating the zip: ' +
				err +
				'\nYou can still probably create the zip manually from the ' +
				targetFolder +
				' folder.'
		)
	);
} );

archive.pipe( output );

archive.directory( targetFolder, pluginSlug );

archive.finalize();
