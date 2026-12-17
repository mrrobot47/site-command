<?php

use EE\Dispatcher\CommandFactory;
use EE\Model\Site;
use EE\Site\Tests\SiteTestCase;

/**
 * Stands in for a php/wp site type: records each compose dump and the enable/restart calls instead of running docker.
 */
class UpdatePhpTestCommand extends \EE\Site\Type\HTML {

	/** @var string[] php_version of each docker-compose.yml dump. */
	public $dumped = [];

	public $enabled = 0;

	public $restarted = 0;

	public function dump_docker_compose_yml( $additional_filters = [] ) {
		$this->dumped[] = (string) $this->site_data['php_version'];
		file_put_contents( $this->site_data['site_fs_path'] . '/docker-compose.yml', 'php_version: ' . $this->site_data['php_version'] . "\n" );
	}

	public function enable( $args, $assoc_args, $exit_on_error = true ) {
		$this->enabled++;

		return true;
	}

	public function restart( $args, $assoc_args, $whitelisted_containers = [] ) {
		$this->restarted++;
	}
}

/**
 * `ee site update --php`: the synopsis check, the config switch done by update_php() and its rollback.
 */
class UpdatePhpTest extends SiteTestCase {

	const SITE = 'php.example.test';

	/** Values that the loose in_array() of the synopsis check matches to an option without being one. */
	const LOOSE_BOTH = [ '8.10', '8', '08.5', ' 8.5', '8.5 ', "8.5\n", '8.50', '7', '5.60', '7.00', '+8.5', '8.5e0', '85e-1' ];

	/** Leading-numeric strings, which PHP 7 still compares as numbers. */
	const LOOSE_PHP7 = [ '8.5.0', '8.5abc', '8.5.' ];

	private $error_log;

	protected function setUp(): void {
		parent::setUp();
		$this->set_config( [ 'custom-compose' => null ] );
		$this->error_log = ini_set( 'error_log', $this->sandbox() . '/php-errors.log' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', (string) $this->error_log );
		parent::tearDown();
	}

	/** @return string[] The `--php` options of `site update`, as strings. */
	private static function options() {
		$doc = new EE\DocParser( ( new \ReflectionMethod( EE\Site\Type\EE_Site_Command::class, 'update' ) )->getDocComment() );

		return array_map( 'strval', $doc->get_param_args( 'php' )['options'] );
	}

	/** Run core's synopsis check of `site update` on $php. */
	private function validate( $php ) {
		$update = CommandFactory::create( 'site', \EE\Site\Type\HTML::class, \EE::get_root_command() )->get_subcommands()['update'];

		return self::call_private( $update, 'validate_args', [ self::SITE ], [ 'php' => $php ], [] );
	}

	public function synopsis_cases() {
		$cases = [];
		foreach ( [ '5.6', '7.0', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6' ] as $v ) {
			$cases[ $v ] = [ $v, true ];
		}
		foreach ( [ 'latest', '7.1', '8.7', '9.0', '5.5', 'abc', '0', '' ] as $v ) {
			$cases[ json_encode( $v ) ] = [ $v, false ];
		}
		foreach ( self::LOOSE_BOTH as $v ) {
			$cases[ json_encode( $v ) ] = [ $v, true ];
		}
		foreach ( self::LOOSE_PHP7 as $v ) {
			$cases[ json_encode( $v ) ] = [ $v, PHP_MAJOR_VERSION < 8 ];
		}

		return $cases;
	}

	/**
	 * Core's check is a loose in_array() against options Spyc reads as floats (and '7.0', '8.0' as strings).
	 *
	 * @dataProvider synopsis_cases
	 */
	public function test_synopsis_check_of_update_php( $php, $passes ) {
		if ( $passes ) {
			$this->validate( $php );
			$this->assertSame( '', $this->stderr() );

			return;
		}
		$this->assert_ee_error(
			function () use ( $php ) {
				$this->validate( $php );
			},
			"Invalid value specified for 'php'"
		);
	}

	/**
	 * A bare --php only warns, and the runner then drops it, so the update runs without it.
	 */
	public function test_synopsis_check_drops_a_bare_php() {
		list( $to_unset ) = $this->validate( true );

		$this->assertSame( [ 'php' ], $to_unset );
		$this->assertStringContainsString( 'Warning: --php parameter needs a value', $this->stderr() );
	}

	public function test_update_php_options() {
		$this->assertSame( [ '5.6', '7.0', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6' ], self::options() );
	}

	/**
	 * A site whose config/php holds $config_version's zip, with a changed custom.ini and easyengine.conf.
	 *
	 * @return UpdatePhpTestCommand
	 */
	private function site_at( $php_version, $config_version = null ) {
		$root = $this->create_site( self::SITE, [ 'site_type' => 'wp', 'php_version' => $php_version ] )->site_fs_path;
		$conf = "$root/config/php";
		mkdir( $conf, 0755, true );
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( self::zip( $config_version ?: $php_version ) ) );
		$zip->extractTo( $conf );
		$zip->close();
		file_put_contents( "$conf/php/conf.d/custom.ini", "upload_max_filesize = 512M\n", FILE_APPEND );
		file_put_contents( "$conf/php-fpm.d/easyengine.conf", "pm.max_children = 42\n", FILE_APPEND );
		file_put_contents( "$root/docker-compose.yml", "php_version: $php_version\n" );

		$command = ( new \ReflectionClass( UpdatePhpTestCommand::class ) )->newInstanceWithoutConstructor();
		self::set_property( $command, 'fs', new \Symfony\Component\Filesystem\Filesystem() );

		return $command;
	}

	private static function zip( $version ) {
		return SITE_TEMPLATE_ROOT . '/config/php-fpm/php' . str_replace( '.', '', $version ) . '.zip';
	}

	/** @return string[] Relative path => md5 (or 'dir') of everything under $dir. */
	private static function tree( $dir ) {
		$tree = [];
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $path => $info ) {
			$tree[ substr( $path, strlen( $dir ) + 1 ) ] = $info->isDir() ? 'dir' : md5_file( $path );
		}
		ksort( $tree );

		return $tree;
	}

	/** @return string[] The tree of $version's zip, as update_php() writes it, with the site's own custom.ini and easyengine.conf. */
	private function expected_tree( $version, array $old ) {
		$dir = $this->sandbox();
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( self::zip( $version ) ) );
		$zip->extractTo( $dir );
		$zip->close();
		$tree                              = self::tree( $dir );
		$tree['php/conf.d/custom.ini']     = $old['php/conf.d/custom.ini'];
		$tree['php-fpm.d/easyengine.conf'] = $old['php-fpm.d/easyengine.conf'];

		return $tree;
	}

	private function update_php( $command, $php ) {
		$command->site_data = Site::find( self::SITE );
		self::call_private( $command, 'update_php', [ self::SITE ], [ 'php' => $php ] );
	}

	/** @return array [ old config tree, new config tree, backup tree ] after switching a $from site to $to. */
	private function switch_site( $from, $to, $config_version = null ) {
		$command = $this->site_at( $from, $config_version );
		$root    = WEBROOT . self::SITE;
		$old     = self::tree( "$root/config/php" );

		$this->update_php( $command, $to );

		$this->assertSame( $to, Site::find( self::SITE )->php_version );
		$this->assertSame( [ $to ], $command->dumped );
		$this->assertSame( 1, $command->enabled );
		$this->assertSame( 1, $command->restarted );
		$this->assertCount( 1, $this->runner->matching( '/ pull php$/' ) );
		$this->assertStringContainsString( "Updated site " . self::SITE . " to PHP version: $to", $this->stdout() );

		return [ $old, self::tree( "$root/config/php" ), self::tree( "$root/.backup/config/php-$from" ) ];
	}

	public function test_update_php_switches_an_8_5_site_to_8_6() {
		list( $old, $new, $backup ) = $this->switch_site( '8.5', '8.6' );

		$this->assertSame( $this->expected_tree( '8.6', $old ), $new );
		$this->assertArrayNotHasKey( 'pear.conf', $new );
		$this->assertSame( $old, $backup );
		$ini = file_get_contents( WEBROOT . self::SITE . '/config/php/php/conf.d/custom.ini' );
		$this->assertStringContainsString( 'upload_max_filesize = 512M', $ini );
		$this->assertStringContainsString( 'sendmail_path = /usr/bin/msmtp -t', $ini );
	}

	public function test_update_php_switches_an_8_6_site_back_to_8_5() {
		list( $old, $new, $backup ) = $this->switch_site( '8.6', '8.5' );

		$this->assertSame( $this->expected_tree( '8.5', $old ), $new );
		$this->assertArrayHasKey( 'pear.conf', $new );
		$this->assertSame( $old, $backup );
	}

	/**
	 * Sites created with --php=latest keep `latest` in the DB; their config came from the image `latest` mapped to then.
	 */
	public function test_update_php_switches_a_latest_site_to_8_5() {
		list( $old, $new, $backup ) = $this->switch_site( 'latest', '8.5', '8.4' );

		$this->assertSame( $this->expected_tree( '8.5', $old ), $new );
		$this->assertSame( $old, $backup );
		$this->assertDirectoryExists( WEBROOT . self::SITE . '/.backup/config/php-latest' );
	}

	public function test_update_php_switches_a_latest_site_to_8_4() {
		list( $old, $new ) = $this->switch_site( 'latest', '8.4', '8.4' );

		$this->assertSame( $this->expected_tree( '8.4', $old ), $new );
	}

	public function test_update_php_rolls_a_latest_site_back_when_the_pull_fails() {
		$command = $this->site_at( 'latest', '8.4' );
		$root    = WEBROOT . self::SITE;
		$old     = self::tree( "$root/config/php" );
		$this->runner->on( '/ pull php$/', '', 1 );

		$this->assert_ee_error(
			function () use ( $command ) {
				$this->update_php( $command, '8.5' );
			},
			'Could not pull the image of PHP 8.5.'
		);

		$this->assertSame( 'latest', Site::find( self::SITE )->php_version );
		$this->assertSame( [ '8.5', 'latest' ], $command->dumped );
		$this->assertSame( $old, self::tree( "$root/config/php" ) );
		$this->assertDirectoryDoesNotExist( "$root/.backup" );
		$this->assertSame( 0, $command->enabled );
	}

	public function same_version_cases() {
		return [
			'8.6'    => [ '8.6' ],
			'8.5'    => [ '8.5' ],
			'latest' => [ 'latest' ],
		];
	}

	/**
	 * @dataProvider same_version_cases
	 */
	public function test_update_php_refuses_the_version_the_site_is_at( $version ) {
		$command = $this->site_at( $version, 'latest' === $version ? '8.4' : $version );

		$this->assert_ee_error(
			function () use ( $command, $version ) {
				$this->update_php( $command, $version );
			},
			'Site ' . self::SITE . " is already at PHP version: $version"
		);
		$this->assertSame( [], $command->dumped );
		$this->assertSame( [], $this->runner->commands() );
	}

	/**
	 * Without the check in update(), a value like 08.5 reaches update_php(): the compose file names an image that doesn't
	 * exist, and when the pull fails the rollback writes the old compose file back.
	 */
	public function test_update_php_rolls_back_a_non_exact_value_when_the_pull_fails() {
		$command = $this->site_at( '8.5' );
		$root    = WEBROOT . self::SITE;
		$old     = self::tree( "$root/config/php" );
		$this->runner->on( '/ pull php$/', '', 1 );

		$this->assert_ee_error(
			function () use ( $command ) {
				$this->update_php( $command, '08.5' );
			},
			'Could not pull the image of PHP 08.5.'
		);

		$this->assertSame( [ '08.5', '8.5' ], $command->dumped );
		$this->assertSame( "php_version: 8.5\n", file_get_contents( "$root/docker-compose.yml" ) );
		$this->assertSame( '8.5', Site::find( self::SITE )->php_version );
		$this->assertSame( $old, self::tree( "$root/config/php" ) );
		$this->assertDirectoryDoesNotExist( "$root/.backup" );
	}

	/**
	 * Even past the pull, the missing php085.zip fails the switch and the rollback restores the config from the backup.
	 */
	public function test_update_php_rolls_back_a_non_exact_value_when_its_zip_is_missing() {
		$command = $this->site_at( '8.5' );
		$root    = WEBROOT . self::SITE;
		$old     = self::tree( "$root/config/php" );

		$this->assert_ee_error(
			function () use ( $command ) {
				$this->update_php( $command, '08.5' );
			},
			'php085.zip'
		);

		$this->assertSame( [ '08.5', '8.5' ], $command->dumped );
		$this->assertSame( '8.5', Site::find( self::SITE )->php_version );
		$this->assertSame( $old, self::tree( "$root/config/php" ) );
		$this->assertSame( $old, self::tree( "$root/.backup/config/php-8.5" ) );
		$this->assertSame( 0, $command->enabled );
		$this->assertCount( 1, $this->runner->matching( '/ stop php$/' ) );
	}

	public function non_exact_cases() {
		$cases = [];
		foreach ( array_merge( self::LOOSE_BOTH, self::LOOSE_PHP7 ) as $v ) {
			$cases[ json_encode( $v ) ] = [ $v ];
		}

		return $cases;
	}

	/**
	 * update() takes only the exact option strings, before it changes anything.
	 *
	 * @dataProvider non_exact_cases
	 */
	public function test_update_rejects_a_php_value_that_is_not_exactly_an_option( $php ) {
		$command = $this->site_at( '8.5' );
		$root    = WEBROOT . self::SITE;
		$old     = self::tree( "$root/config/php" );

		$this->assert_ee_error(
			function () use ( $command, $php ) {
				$command->update( [ self::SITE ], [ 'php' => $php ] );
			},
			"Invalid value specified for 'php'"
		);

		$this->assertSame( [], $command->dumped );
		$this->assertSame( [], $this->runner->commands() );
		$this->assertSame( '8.5', Site::find( self::SITE )->php_version );
		$this->assertSame( $old, self::tree( "$root/config/php" ) );
		$this->assertDirectoryDoesNotExist( "$root/.backup" );
	}

	public function test_update_switches_to_8_6() {
		$command = $this->site_at( '8.5' );

		$command->update( [ self::SITE ], [ 'php' => '8.6' ] );

		$this->assertSame( '8.6', Site::find( self::SITE )->php_version );
		$this->assertSame( [ '8.6' ], $command->dumped );
	}
}
