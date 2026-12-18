<?php
/**
 * Tests for the `wp pantheon cache` WP-CLI commands, run against the WP-CLI framework from Composer.
 *
 * @package Pantheon_Advanced_Page_Cache
 */

/**
 * Pantheon_Advanced_Page_Cache\CLI tests.
 */
class Test_CLI extends WP_UnitTestCase {

	/**
	 * Captures WP-CLI output instead of printing it.
	 *
	 * @var \WP_CLI\Loggers\Execution
	 */
	private $logger;

	/**
	 * Purges the commands requested, by type.
	 *
	 * @var array
	 */
	private $purged = [];

	/**
	 * Load the WP-CLI framework once, then register the plugin's commands.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$wp_cli_root = dirname( __DIR__, 2 ) . '/vendor/wp-cli/wp-cli';
		if ( ! defined( 'WP_CLI_ROOT' ) ) {
			define( 'WP_CLI_ROOT', $wp_cli_root );
		}
		require_once $wp_cli_root . '/php/utils.php';
		require_once $wp_cli_root . '/php/dispatcher.php';

		// WP_CLI::error() and halt() throw ExitException instead of exiting PHPUnit.
		$capture_exit = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$capture_exit->setAccessible( true );
		}
		$capture_exit->setValue( null, true );

		// The runner reads its config (debug, disabled commands) while registering commands.
		$runner = WP_CLI::get_runner();
		$config = new ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			$config->setAccessible( true );
		}
		$config->setValue( $runner, WP_CLI::get_configurator()->to_array()[0] );

		// The plugin registered nothing when it loaded, as WP-CLI was not running; same call as in pantheon-advanced-page-cache.php.
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		WP_CLI::add_command( 'pantheon cache', 'Pantheon_Advanced_Page_Cache\CLI' );

		// `pantheon cache` has no `pantheon` parent, so WP-CLI defers it until before a command runs.
		( new \WP_CLI\Bootstrap\RegisterDeferredCommands() )->add_deferred_commands();
	}

	/**
	 * Fresh output capture and purge log for each test.
	 */
	public function set_up() {
		parent::set_up();
		$this->logger = new \WP_CLI\Loggers\Execution();
		WP_CLI::set_logger( $this->logger );

		$this->purged = [];
		foreach ( [ 'keys', 'paths' ] as $type ) {
			add_action(
				"pantheon_wp_clear_edge_{$type}",
				function ( $items ) use ( $type ) {
					$this->purged[ $type ] = $items;
				}
			);
		}
		add_action(
			'pantheon_wp_clear_edge_all',
			function () {
				$this->purged['all'] = true;
			}
		);
	}

	/**
	 * Clears the failure switch the Pantheon purge stub reads.
	 */
	public function tear_down() {
		unset( $GLOBALS['pantheon_clear_edge_all_throw_exception'] );
		parent::tear_down();
	}

	/**
	 * Runs a command through WP-CLI's dispatcher, which validates arguments as `wp` does.
	 *
	 * @param string $command    Command after `wp pantheon cache`, e.g. 'purge-key'.
	 * @param array  $args       Positional arguments.
	 * @param array  $assoc_args Associative arguments.
	 */
	private function run_command( $command, $args = [], $assoc_args = [] ) {
		$subcommand = $this->find_command( 'pantheon', 'cache', $command );
		$this->assertNotFalse( $subcommand, "`wp pantheon cache {$command}` is not registered." );
		$subcommand->invoke( $args, $assoc_args, $assoc_args );
	}

	/**
	 * Looks up a registered command, e.g. find_command( 'pantheon', 'cache' ).
	 *
	 * @param string ...$path Command name, then subcommand names.
	 * @return \WP_CLI\Dispatcher\Subcommand|\WP_CLI\Dispatcher\CompositeCommand|false
	 */
	private function find_command( ...$path ) {
		$command = WP_CLI::get_root_command();
		foreach ( $path as $name ) {
			$args    = [ $name ];
			$command = $command->find_subcommand( $args );
			if ( ! $command ) {
				return false;
			}
		}
		return $command;
	}

	/**
	 * Expects a command to stop with WP_CLI::error() and the given message.
	 *
	 * @param string   $message Expected error text.
	 * @param callable $run     Runs the command.
	 */
	private function assert_cli_error( $message, $run ) {
		try {
			$run();
			$this->fail( 'Expected WP_CLI::error().' );
		} catch ( \WP_CLI\ExitException $e ) {
			$this->assertSame( 1, $e->getCode() );
			$this->assertStringContainsString( $message, $this->logger->stderr );
		}
	}

	/**
	 * `wp pantheon cache` and its three subcommands are registered from the docblocks.
	 */
	public function test_commands_are_registered() {
		$cache = $this->find_command( 'pantheon', 'cache' );
		$this->assertNotFalse( $cache, '`wp pantheon cache` is not registered.' );

		$subcommands = array_keys( $cache->get_subcommands() );
		sort( $subcommands );
		$this->assertSame( [ 'purge-all', 'purge-key', 'purge-path' ], $subcommands );
	}

	/**
	 * `purge-key` purges one surrogate key.
	 */
	public function test_purge_key() {
		$this->run_command( 'purge-key', [ 'post-1' ] );

		$this->assertSame( [ 'keys' => [ 'post-1' ] ], $this->purged );
		$this->assertStringContainsString( 'Success: Purged key.', $this->logger->stdout );
	}

	/**
	 * `purge-key` purges several surrogate keys in one request.
	 */
	public function test_purge_keys() {
		$this->run_command( 'purge-key', [ 'post-1', 'home' ] );

		$this->assertSame( [ 'keys' => [ 'post-1', 'home' ] ], $this->purged );
		$this->assertStringContainsString( 'Success: Purged keys.', $this->logger->stdout );
	}

	/**
	 * `purge-key` requires at least one argument; WP-CLI shows the usage and exits otherwise.
	 */
	public function test_purge_key_requires_a_key() {
		$this->assertSame( '<key>...', $this->find_command( 'pantheon', 'cache', 'purge-key' )->get_synopsis() );
	}

	/**
	 * `purge-path` purges one path.
	 */
	public function test_purge_path() {
		$this->run_command( 'purge-path', [ '/' ] );

		$this->assertSame( [ 'paths' => [ '/' ] ], $this->purged );
		$this->assertStringContainsString( 'Success: Purged path.', $this->logger->stdout );
	}

	/**
	 * `purge-path` purges several paths in one request.
	 */
	public function test_purge_paths() {
		$this->run_command( 'purge-path', [ '/', '/about/' ] );

		$this->assertSame( [ 'paths' => [ '/', '/about/' ] ], $this->purged );
		$this->assertStringContainsString( 'Success: Purged paths.', $this->logger->stdout );
	}

	/**
	 * `purge-path` requires at least one argument; WP-CLI shows the usage and exits otherwise.
	 */
	public function test_purge_path_requires_a_path() {
		$this->assertSame( '<key>...', $this->find_command( 'pantheon', 'cache', 'purge-path' )->get_synopsis() );
	}

	/**
	 * `purge-all --yes` purges the whole cache without asking.
	 */
	public function test_purge_all() {
		$this->run_command( 'purge-all', [], [ 'yes' => true ] );

		$this->assertSame( [ 'all' => true ], $this->purged );
		$this->assertStringContainsString( 'Success: Purged page cache.', $this->logger->stdout );
	}

	/**
	 * `purge-all` keeps its confirmation prompt and the `--yes` flag to skip it.
	 */
	public function test_purge_all_asks_for_confirmation() {
		$this->assertStringContainsString( '[--yes]', $this->find_command( 'pantheon', 'cache', 'purge-all' )->get_synopsis() );
	}

	/**
	 * `purge-all` reports a failed purge as an error.
	 */
	public function test_purge_all_failure() {
		$GLOBALS['pantheon_clear_edge_all_throw_exception'] = true;

		$this->assert_cli_error(
			'A global made me do this',
			function () {
				$this->run_command( 'purge-all', [], [ 'yes' => true ] );
			}
		);
	}
}
