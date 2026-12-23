<?php

use WP_CLI\Utils;
use WP_CLI\Path;

class Server_Command extends WP_CLI_Command {

	/**
	 * Launches PHP's built-in web server for a specific WordPress installation.
	 *
	 * Uses `php -S` to launch a web server serving the WordPress webroot.
	 * <http://php.net/manual/en/features.commandline.webserver.php>
	 *
	 * Importantly, PHP's built-in web server doesn't support `.htaccess` files.
	 * If this is a requirement, please use a more advanced web server.
	 *
	 * ## OPTIONS
	 *
	 * [--host=<host>]
	 * : The hostname to bind the server to.
	 * ---
	 * default: localhost
	 * ---
	 *
	 * [--port=<port>]
	 * : The port number to bind the server to.
	 * ---
	 * default: 8080
	 * ---
	 *
	 * [--docroot=<path>]
	 * : The path to use as the document root. If the path global parameter is
	 * set, the default value is it.
	 *
	 * [--config=<file>]
	 * : Configure the server with a specific .ini file.
	 *
	 * [--adapt-scheme]
	 * : Replace HTTPS URLs matching the original site URL with HTTP in server responses.
	 * Useful when the site is configured with HTTPS but the development server runs on HTTP.
	 *
	 * [<passthrough>...]
	 * : Optional arguments to pass to the PHP binary. Any arguments after `--`
	 * will be passed through to the `php` command.
	 *
	 * ## EXAMPLES
	 *
	 *     # Make the instance available on any address (with port 8080)
	 *     $ wp server --host=0.0.0.0
	 *     PHP 5.6.9 Development Server started at Tue May 24 01:27:11 2016
	 *     Listening on http://0.0.0.0:8080
	 *     Document root is /
	 *     Press Ctrl-C to quit.
	 *
	 *     # Run on port 80 (for multisite)
	 *     $ wp server --host=localhost.localdomain --port=80
	 *     PHP 5.6.9 Development Server started at Tue May 24 01:30:06 2016
	 *     Listening on http://localhost1.localdomain1:80
	 *     Document root is /
	 *     Press Ctrl-C to quit.
	 *
	 *     # Configure the server with a specific .ini file
	 *     $ wp server --config=development.ini
	 *     PHP 7.0.9 Development Server started at Mon Aug 22 12:09:04 2016
	 *     Listening on http://localhost:8080
	 *     Document root is /
	 *     Press Ctrl-C to quit.
	 *
	 *     # Pass extra parameters to the PHP binary
	 *     $ wp server --docroot=public -- -dzend_extension=xdebug.so
	 *     PHP 7.4.0 Development Server started at Wed Nov 10 18:00:00 2025
	 *     Listening on http://localhost:8080
	 *     Document root is /var/www/public
	 *     Press Ctrl-C to quit.
	 *
	 *     # Adapt HTTPS links when the site is configured with HTTPS
	 *     $ wp server --adapt-scheme
	 *     PHP 8.0.0 Development Server started at Wed Nov 10 18:00:00 2025
	 *     Listening on http://localhost:8080
	 *     Document root is /var/www/html
	 *     Press Ctrl-C to quit.
	 *
	 * @when before_wp_load
	 *
	 * @param array<string> $args       Positional arguments passed through to the PHP binary.
	 * @param array{host: string, port: string, docroot?: string, config?: string, 'adapt-scheme'?: bool} $assoc_args Associative arguments passed to the command.
	 * @return void
	 */
	public function __invoke( $args, $assoc_args ) {
		$defaults   = array(
			'host'    => 'localhost',
			'port'    => 8080,
			'docroot' => ! is_null( WP_CLI::get_runner()->config['path'] ) ? WP_CLI::get_runner()->config['path'] : false,
			'config'  => get_cfg_var( 'cfg_file_path' ),
		);
		$assoc_args = array_merge( $defaults, $assoc_args );

		$docroot = $assoc_args['docroot'];

		if ( ! $docroot ) {
			$config_path = WP_CLI::get_runner()->project_config_path;

			if ( ! $config_path ) {
				$docroot = ABSPATH;
			} else {
				$docroot = dirname( $config_path );
			}
		}

		// Get the path to the router file
		$command_root = Path::phar_safe( dirname( __DIR__ ) );
		$router_path  = $command_root . '/router.php';
		if ( ! file_exists( $router_path ) ) {
			WP_CLI::error( "Couldn't find router.php" );
		}

		// Build the command with passthrough arguments
		$cmd_format = '%s';
		$cmd_args   = array( WP_CLI::get_php_binary() );

		// Add passthrough arguments before the -S flag
		if ( ! empty( $args ) ) {
			$cmd_format .= str_repeat( ' %s', count( $args ) );
			$cmd_args    = array_merge( $cmd_args, $args );
		}

		// Add the server flags
		$cmd_format .= ' -S %s -t %s';
		$cmd_args[]  = $assoc_args['host'] . ':' . $assoc_args['port'];
		$cmd_args[]  = (string) $docroot;

		if ( ! empty( $assoc_args['config'] ) && is_string( $assoc_args['config'] ) ) {
			$cmd_format .= ' -c %s';
			$cmd_args[]  = $assoc_args['config'];
		}

		$cmd_format .= ' %s';
		$cmd_args[]  = Utils\extract_from_phar( $router_path );

		$cmd = Utils\esc_cmd( $cmd_format, ...$cmd_args );

		$descriptors = array( STDIN, STDOUT, STDERR );

		$adapt_scheme          = Utils\get_flag_value( $assoc_args, 'adapt-scheme', false );
		$previous_adapt_scheme = false;
		if ( $adapt_scheme ) {
			$previous_adapt_scheme = getenv( 'WPCLI_SERVER_ADAPT_SCHEME' );
			putenv( 'WPCLI_SERVER_ADAPT_SCHEME=1' );
		}

		// https://bugs.php.net/bug.php?id=60181
		$options = array();
		if ( Utils\is_windows() ) {
			$options['bypass_shell'] = true;
		}

		try {
			// @phpstan-ignore argument.type
			$exit_code = proc_close( proc_open( $cmd, $descriptors, $pipes, null, null, $options ) );
		} finally {
			if ( $adapt_scheme ) {
				putenv( false === $previous_adapt_scheme ? 'WPCLI_SERVER_ADAPT_SCHEME' : 'WPCLI_SERVER_ADAPT_SCHEME=' . $previous_adapt_scheme );
			}
		}

		WP_CLI::halt( $exit_code );
	}
}
