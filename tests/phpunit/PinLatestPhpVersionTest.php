<?php

use EE\Model\Option;
use EE\Site\Tests\SiteTestCase;
use EE\Tests\TestDB;

/**
 * SC-60: the DB migration that pins `latest` sites to the PHP version in their docker-compose.yml (migrations/db/*_pin_latest_php_version.php).
 */
class PinLatestPhpVersionTest extends SiteTestCase {

	const MIGRATION_GLOB = '/migrations/db/*_site-command_pin_latest_php_version.php';

	protected function setUp(): void {
		parent::setUp();
		Option::set( 'version', '4.14.2' );
	}

	/**
	 * Run the migration like Executor does; without the file (before the fix) nothing runs.
	 */
	private function migrate() {
		$files = glob( EE_VENDOR_DIR . '/easyengine/site-command' . self::MIGRATION_GLOB );
		if ( ! $files ) {
			return;
		}
		$this->assertCount( 1, $files );
		require_once $files[0];
		$class     = self::call_private( 'EE\Migration\Executor', 'get_migration_class_name', basename( $files[0] ) );
		$migration = new $class();
		$migration->up();
	}

	/** @return string Path of the site's docker-compose.yml with a php service on $php_image. */
	private function site_with_compose( $url, $php_version, $php_image, array $fields = [] ) {
		$dir = $this->track( EE_ROOT_DIR . '/sites/' . $url );
		mkdir( $dir, 0755, true );
		$compose = "$dir/docker-compose.yml";
		$content = "services:\n\n  db:\n    image: easyengine/mariadb:v4.9.1\n";
		if ( null !== $php_image ) {
			$content .= "\n  php:\n    image: $php_image\n    restart: always\n";
		}
		$content .= "\n  nginx:\n    image: easyengine/nginx:v4.14.0\n\n  postfix:\n    image: easyengine/postfix:v4.14.0\n";
		file_put_contents( $compose, $content );
		$this->insert_site( $fields + [ 'site_url' => $url, 'site_type' => 'wp', 'php_version' => $php_version, 'site_fs_path' => $dir ] );

		return $compose;
	}

	private static function php_versions() {
		return array_column( TestDB::rows( 'sites' ), 'php_version', 'site_url' );
	}

	public function running_images() {
		return [
			'8.4 image (latest in 4.13.x-4.14.x)' => [ 'easyengine/php8.4:v4.14.2', '8.4' ],
			'8.3 image (latest before)'           => [ 'easyengine/php8.3:v4.14.2', '8.3' ],
			'8.2 image'                           => [ 'easyengine/php8.2:v4.13.0', '8.2' ],
			'8.5 image (created on a nightly)'    => [ 'easyengine/php8.5:v4.14.2', '8.5' ],
			'unversioned image is PHP 7.4'        => [ 'easyengine/php:v4.6.6', '7.4' ],
			'quoted image'                        => [ '"easyengine/php8.3:v4.14.2"', '8.3' ],
			'untagged image'                      => [ 'easyengine/php7.4', '7.4' ],
			'image by digest'                     => [ 'easyengine/php8.2@sha256:' . str_repeat( 'a', 64 ), '8.2' ],
		];
	}

	/**
	 * @dataProvider running_images
	 */
	public function test_latest_site_is_pinned_to_the_image_it_runs( $image, $expected ) {
		$this->site_with_compose( 'lat.test', 'latest', $image );
		$this->migrate();

		$this->assertSame( [ 'lat.test' => $expected ], self::php_versions() );
		$this->assertStringContainsString( "Set the PHP version of lat.test from latest to $expected", $this->stdout() );
	}

	public function generated_composes() {
		return [
			'wp 8.3'                => [ 'wp-8.3.yml', 'easyengine/php8.3:v4.14.2', '8.3' ],
			'wp 8.3, ssl and redis' => [ 'wp-8.3-ssl-redis.yml', 'easyengine/php8.3:v4.14.2', '8.3' ],
			'wp 8.4'                => [ 'wp-8.3.yml', 'easyengine/php8.4:v4.14.2', '8.4' ],
			'wp 8.3, local db'      => [ 'wp-8.3-local-db.yml', 'easyengine/php8.3:v4.14.2', '8.3' ],
			'php 8.3'               => [ 'php-8.3.yml', 'easyengine/php8.3:v4.14.2', '8.3' ],
			'php 8.2'               => [ 'php-8.3.yml', 'easyengine/php8.2:v4.14.2', '8.2' ],
		];
	}

	public function compose_shapes() {
		$php = "services:\n\n  php:\n    image: %s\n    restart: always\n\n  nginx:\n    image: easyengine/nginx:v4.14.0\n";

		return [
			'version header'  => [ "version: '3.5'\n\n" . sprintf( $php, 'easyengine/php8.3:v4.14.2' ) ],
			'CRLF endings'    => [ str_replace( "\n", "\r\n", sprintf( $php, 'easyengine/php8.3:v4.14.2' ) ) ],
			'trailing comment' => [ sprintf( $php, 'easyengine/php8.3:v4.14.2 # pinned' ) ],
			'single-quoted'   => [ sprintf( $php, "'easyengine/php8.3:v4.14.2'" ) ],
			'double-quoted'   => [ sprintf( $php, '"easyengine/php8.3:v4.14.2"' ) ],
		];
	}

	/**
	 * @dataProvider compose_shapes
	 */
	public function test_compose_shapes_are_read( $content ) {
		$compose = $this->site_with_compose( 'shape.test', 'latest', null );
		file_put_contents( $compose, $content );
		$this->migrate();

		$this->assertSame( [ 'shape.test' => '8.3' ], self::php_versions() );
	}

	/**
	 * Files rendered by site-type-wp's docker-compose template.
	 *
	 * @dataProvider generated_composes
	 */
	public function test_generated_compose_file_is_read( $fixture, $image, $expected ) {
		$compose = $this->site_with_compose( 'gen.test', 'latest', null );
		$content = file_get_contents( __DIR__ . '/fixtures/compose/' . $fixture );
		file_put_contents( $compose, str_replace( 'easyengine/php8.3:v4.14.2', $image, $content ) );
		$this->migrate();

		$this->assertSame( [ 'gen.test' => $expected ], self::php_versions() );
	}

	public function test_image_text_outside_service_image_fields_is_ignored() {
		$compose = $this->site_with_compose( 'txt.test', 'latest', 'easyengine/php7.4:v4.6.6' );
		file_put_contents( $compose, "\n  cron:\n    image: easyengine/cron:v4.14.0\n    environment:\n      EXAMPLE: |\n        image: easyengine/php8.3-custom:tag\n    labels:\n      - \"image: easyengine/php8.2:v1\"\n", FILE_APPEND );
		$this->migrate();

		$this->assertSame( [ 'txt.test' => '7.4' ], self::php_versions() );
	}

	public function no_services_maps() {
		return [
			'empty file'        => [ '' ],
			'scalar services'   => [ "services: easyengine/php8.3:v4.14.2\n" ],
			'top-level list'    => [ "- image: easyengine/php8.3:v4.14.2\n" ],
			'image at top'      => [ "image: easyengine/php8.3:v4.14.2\n" ],
			// Spyc doesn't read a tab after the colon; EasyEngine writes a space.
			'tab after colon'   => [ "services:\n  php:\n    image:\teasyengine/php8.3:v4.14.2\n" ],
		];
	}

	/**
	 * @dataProvider no_services_maps
	 */
	public function test_compose_without_a_services_map_falls_back_to_84( $content ) {
		$compose = $this->site_with_compose( 'bad.test', 'latest', 'easyengine/php8.3:v4.14.2' );
		file_put_contents( $compose, $content );
		$this->migrate();

		$this->assertSame( [ 'bad.test' => '8.4' ], self::php_versions() );
	}

	public function test_yaml_that_spyc_chokes_on_does_not_fail_the_migration() {
		$compose = $this->site_with_compose( 'merge.test', 'latest', null );
		file_put_contents( $compose, "services:\n  php:\n    <<: broken\n    image: easyengine/php8.3:v4.14.2\n" );
		$this->migrate();

		// Spyc's array_merge() on a scalar merge key throws a TypeError on PHP 8 and only warns on PHP 7.
		$this->assertSame( [ 'merge.test' => PHP_MAJOR_VERSION >= 8 ? '8.4' : '8.3' ], self::php_versions() );
	}

	public function test_disabled_latest_site_is_pinned_from_its_compose_file() {
		$this->site_with_compose( 'off.test', 'latest', 'easyengine/php8.3:v4.14.2', [ 'site_enabled' => 0 ] );
		$this->migrate();

		$this->assertSame( [ 'off.test' => '8.3' ], self::php_versions() );
	}

	public function unreadable_composes() {
		return [
			'no php image'            => [ null ],
			'unknown version'         => [ 'easyengine/php9.9:v4.14.2' ],
			'other registry'          => [ 'example/php8.3:v1' ],
			'similar image name'      => [ 'easyengine/php8.3-custom:v1' ],
			'major version only'      => [ 'easyengine/php8:v1' ],
		];
	}

	/**
	 * @dataProvider unreadable_composes
	 */
	public function test_latest_site_without_a_known_php_image_falls_back_to_84( $image ) {
		$this->site_with_compose( 'odd.test', 'latest', $image );
		$this->migrate();

		$this->assertSame( [ 'odd.test' => '8.4' ], self::php_versions() );
	}

	public function test_two_different_php_images_fall_back_to_84() {
		$compose = $this->site_with_compose( 'two.test', 'latest', 'easyengine/php8.3:v4.14.2' );
		file_put_contents( $compose, "\n  php-worker:\n    image: easyengine/php8.2:v4.14.2\n", FILE_APPEND );
		$this->migrate();

		$this->assertSame( [ 'two.test' => '8.4' ], self::php_versions() );
	}

	public function test_a_custom_php_image_next_to_a_plain_one_falls_back_to_84() {
		$compose = $this->site_with_compose( 'mix.test', 'latest', 'easyengine/php7.4' );
		file_put_contents( $compose, "\n  php-worker:\n    image: easyengine/php8.3-custom:v1\n", FILE_APPEND );
		$this->migrate();

		$this->assertSame( [ 'mix.test' => '8.4' ], self::php_versions() );
	}

	public function test_latest_site_with_a_missing_compose_file_falls_back_to_84() {
		$this->insert_site( [ 'site_url' => 'gone.test', 'site_type' => 'wp', 'php_version' => 'latest', 'site_fs_path' => EE_ROOT_DIR . '/sites/gone.test' ] );
		$dir = $this->track( EE_ROOT_DIR . '/sites/half.test' );
		mkdir( $dir, 0755, true );
		$this->insert_site( [ 'site_url' => 'half.test', 'site_type' => 'php', 'php_version' => 'latest', 'site_fs_path' => $dir ] );
		$this->insert_site( [ 'site_url' => 'nopath.test', 'site_type' => 'wp', 'php_version' => 'latest', 'site_fs_path' => '' ] );
		$this->migrate();

		$this->assertSame( [ 'gone.test' => '8.4', 'half.test' => '8.4', 'nopath.test' => '8.4' ], self::php_versions() );
		$this->assertFileDoesNotExist( EE_ROOT_DIR . '/sites/gone.test' );
		$this->assertSame( [ '.', '..' ], scandir( $dir ) );
	}

	public function test_non_latest_rows_are_untouched() {
		$this->site_with_compose( 'p84.test', '8.4', 'easyengine/php8.4:v4.14.2', [ 'modified_on' => '2020-01-01 00:00:00' ] );
		$this->site_with_compose( 'p83.test', '8.3', 'easyengine/php8.4:v4.14.2', [ 'modified_on' => '2020-01-01 00:00:00' ] );
		$this->site_with_compose( 'p56.test', '5.6', 'easyengine/php5.6:v4.6.6', [ 'modified_on' => '2020-01-01 00:00:00' ] );
		$this->insert_site( [ 'site_url' => 'html.test', 'php_version' => null, 'modified_on' => '2020-01-01 00:00:00' ] );
		$this->insert_site( [ 'site_url' => 'upper.test', 'php_version' => 'Latest', 'modified_on' => '2020-01-01 00:00:00' ] );
		$this->site_with_compose( 'lat.test', 'latest', 'easyengine/php8.4:v4.14.2' );
		$before = TestDB::rows( 'sites' );
		$this->migrate();

		$after = TestDB::rows( 'sites' );
		$this->assertSame( array_slice( $before, 0, 5 ), array_slice( $after, 0, 5 ) );
		$this->assertSame( '8.4', $after[5]['php_version'] );
		$this->assertSame( 1, substr_count( $this->stdout(), 'Set the PHP version' ) );
	}

	public function test_rerun_is_a_no_op() {
		$this->site_with_compose( 'a.test', 'latest', 'easyengine/php8.3:v4.14.2' );
		$this->site_with_compose( 'b.test', 'latest', 'easyengine/php8.4:v4.14.2' );
		$this->migrate();
		$this->assertSame( [ 'a.test' => '8.3', 'b.test' => '8.4' ], self::php_versions() );
		$rows = TestDB::rows( 'sites' );

		self::logger()->stdout = '';
		$this->migrate();

		$this->assertSame( $rows, TestDB::rows( 'sites' ) );
		$this->assertSame( '', $this->stdout() );
	}

	public function test_touches_no_files_and_runs_no_commands() {
		$compose = $this->site_with_compose( 'lat.test', 'latest', 'easyengine/php8.3:v4.14.2' );
		$hash    = md5_file( $compose );
		$mtime   = filemtime( $compose );
		$listing = scandir( dirname( $compose ) );
		$this->migrate();

		$this->assertSame( [ 'lat.test' => '8.3' ], self::php_versions() );
		$this->assertSame( $hash, md5_file( $compose ) );
		$this->assertSame( $mtime, filemtime( $compose ) );
		$this->assertSame( $listing, scandir( dirname( $compose ) ) );
		$this->assertSame( [], $this->runner->calls );
	}

	public function test_failed_save_fails_the_migration_and_a_rerun_finishes() {
		$this->site_with_compose( 'a.test', 'latest', 'easyengine/php8.3:v4.14.2' );
		$this->site_with_compose( 'bad.test', 'latest', 'easyengine/php8.4:v4.14.2' );
		TestDB::pdo()->exec( "CREATE TRIGGER fail_bad BEFORE UPDATE ON sites WHEN NEW.site_url = 'bad.test' BEGIN SELECT RAISE(ABORT, 'locked'); END" );
		try {
			$this->migrate();
			$this->fail( 'A failed save must fail the migration.' );
		} catch ( \PHPUnit\Framework\AssertionFailedError $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( 'Could not set the PHP version of bad.test to 8.4', $e->getMessage() );
		}
		$this->assertSame( [ 'a.test' => '8.3', 'bad.test' => 'latest' ], self::php_versions() );
		$this->assertStringNotContainsString( 'Set the PHP version of bad.test', $this->stdout() );

		TestDB::pdo()->exec( 'DROP TRIGGER fail_bad' );
		self::logger()->stdout = '';
		$this->migrate();
		$this->assertSame( [ 'a.test' => '8.3', 'bad.test' => '8.4' ], self::php_versions() );
		$this->assertSame( 1, substr_count( $this->stdout(), 'Set the PHP version' ) );
	}

	public function test_first_execution_is_skipped() {
		TestDB::pdo()->exec( "DELETE FROM options WHERE key = 'version'" );
		$this->site_with_compose( 'lat.test', 'latest', 'easyengine/php8.3:v4.14.2' );
		$this->migrate();

		$this->assertSame( [ 'lat.test' => 'latest' ], self::php_versions() );
	}

	public function test_migration_file_exists() {
		$this->assertCount( 1, glob( EE_VENDOR_DIR . '/easyengine/site-command' . self::MIGRATION_GLOB ) );
	}
}
