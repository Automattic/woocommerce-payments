<?php
/**
 * General unit test helpers.
 *
 * @package WooCommerce/Tests
 */

use Symfony\Component\Process\Process;

/**
 * Class PHPUnit_Utils.
 */
class PHPUnit_Utils {

	/**
	 * Exercise an extension-presence variant in a PHP process that loads only the classes it uses.
	 * Starting a WordPress test process would install tables and clear uploads in the parent's fixture.
	 *
	 * @param string $code Standalone PHP source.
	 * @param string ...$arguments Paths to the source files to load.
	 * @return string Output from the child.
	 * @throws \Symfony\Component\Process\Exception\ExceptionInterface If PHP did not complete the probe successfully.
	 */
	public static function run_in_fresh_process( string $code, string ...$arguments ): string {
		$environment = array_fill_keys( array_keys( getenv() + $_ENV ), false );
		// PHP 7.4 can load JSON through php.ini. Keep configured extensions available to the child.
		$environment['XDEBUG_MODE'] = 'off';
		$process                    = new Process( [ PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', ...$arguments ], null, $environment );
		$process->mustRun();

		return $process->getOutput();
	}

	/**
	 * The same for a file in tests/fixtures/child-processes, which reads its arguments from `$argv[1]` on.
	 *
	 * @param string $file The name of the PHP file to run.
	 * @param string ...$arguments Arguments for the file.
	 * @return string Output from the child.
	 */
	public static function run_file_in_fresh_process( string $file, string ...$arguments ): string {
		return self::run_in_fresh_process( 'array_shift( $argv ); require $argv[0];', dirname( __DIR__, 2 ) . '/fixtures/child-processes/' . $file, ...$arguments );
	}

	/**
	 * Utility function to call a protected/private class method.
	 *
	 * @see https://stackoverflow.com/a/8702347
	 *
	 * @param  object $obj  The class instance.
	 * @param  string $name The name of the method to call.
	 * @param  array  $args The method arguments.
	 * @return mixed        The method return value.
	 */
	public static function call_method( $obj, $name, $args ) {
		$class  = new \ReflectionClass( $obj );
		$method = $class->getMethod( $name );
		$method->setAccessible( true );

		return $method->invokeArgs( $obj, $args );
	}

	/**
	 * Utility function to that supplies a spy function.
	 *
	 * @return object An object that handles spying on a function.
	 */
	public static function function_spy() {
		$the_args = null;
		$fn       = function ( ...$args ) use ( &$the_args ) {
			$the_args = $args;

			return $args;
		};

		return (object) [
			'fn'            => $fn,
			'computed_fn'   => function ( $compute_fn ) use ( $fn ) {
				return function ( ...$args ) use ( $fn, $compute_fn ) {
					return $compute_fn( ...$fn( ...$args ) );
				};
			},
			'received_args' => function () use ( &$the_args ) {
				return $the_args;
			},
			'received_arg'  => function ( $n ) use ( &$the_args ) {
				return $the_args[ $n ];
			},
		];
	}
}
