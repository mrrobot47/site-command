<?php

use EE\Site\Tests\SiteTestCase;

/**
 * The php-fpm config zips `ee site update --php` swaps in (templates/config/php-fpm/php<version>.zip).
 */
class PhpConfigTemplateTest extends SiteTestCase {

	/** @return string[] The values `ee site update --php` accepts. */
	private static function update_php_versions() {
		$doc = new EE\DocParser( ( new \ReflectionMethod( EE\Site\Type\EE_Site_Command::class, 'update' ) )->getDocComment() );

		return array_map( 'strval', $doc->get_param_args( 'php' )['options'] );
	}

	/** @return string[] Entry names of a config zip. */
	private static function entries( $zip_path ) {
		$zip = new \ZipArchive();
		self::assertTrue( true === $zip->open( $zip_path ), $zip_path );
		$names = [];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$names[] = $zip->getNameIndex( $i );
		}
		$zip->close();

		return $names;
	}

	public function test_update_accepts_php_8_6() {
		$this->assertContains( '8.6', self::update_php_versions() );
	}

	public function test_every_update_php_version_has_a_config_zip() {
		foreach ( self::update_php_versions() as $version ) {
			$this->assertFileExists( SITE_TEMPLATE_ROOT . '/config/php-fpm/php' . str_replace( '.', '', $version ) . '.zip' );
		}
	}

	public function test_php_8_6_zip_has_the_layout_of_the_8_5_zip() {
		$dir = SITE_TEMPLATE_ROOT . '/config/php-fpm/';
		// Extension ini files differ per image; everything else matches.
		$layout = function ( $names ) {
			return array_values( array_filter( $names, function ( $name ) {
				return 0 !== strpos( $name, 'php/conf.d/' ) || in_array( $name, [ 'php/conf.d/', 'php/conf.d/custom.ini', 'php/conf.d/expose_off.ini', 'php/conf.d/opcache-recommended.ini' ], true );
			} ) );
		};
		// The 8.6 base image ships without PEAR, so there's no pear.conf.
		$expected = array_diff( $layout( self::entries( $dir . 'php85.zip' ) ), [ 'pear.conf' ] );
		$actual   = $layout( self::entries( $dir . 'php86.zip' ) );
		sort( $expected );
		sort( $actual );
		$this->assertSame( $expected, $actual );
	}

	/** The sid migration cleans 8.4, 8.5 and `latest` sites once; switching to these versions later must not bring the settings back. */
	public function sid_free_versions() {
		return [ '8.4' => [ '84' ], '8.5' => [ '85' ], '8.6' => [ '86' ] ];
	}

	/**
	 * @dataProvider sid_free_versions
	 */
	public function test_zip_has_no_deprecated_session_sid_settings( $version ) {
		$ini = file_get_contents( 'zip://' . SITE_TEMPLATE_ROOT . "/config/php-fpm/php$version.zip#php/php.ini" );
		$this->assertNotFalse( $ini );
		$this->assertDoesNotMatchRegularExpression( '/^\s*session\.sid_(length|bits_per_character)\s*=/m', $ini );
	}

	/** @return array<string,string> The active directives of a zip's php.ini, raw. */
	private static function zip_php_ini( $version ) {
		$ini = parse_ini_string( file_get_contents( 'zip://' . SITE_TEMPLATE_ROOT . "/config/php-fpm/php$version.zip#php/php.ini" ), false, INI_SCANNER_RAW );
		self::assertIsArray( $ini );

		return $ini;
	}

	/** PHP 8.6 turns strict mode and HttpOnly on by default; the 8.6 php.ini must not turn them back off. SameSite stays unset (PHP's Lax). */
	public function test_php_8_6_zip_keeps_the_php_8_6_session_defaults() {
		$ini = self::zip_php_ini( '86' );
		$this->assertSame( '1', $ini['session.use_strict_mode'] );
		$this->assertSame( '1', $ini['session.cookie_httponly'] );
		$this->assertArrayNotHasKey( 'session.cookie_samesite', $ini );
	}

	public function test_php_8_5_zip_keeps_its_session_settings() {
		$ini = self::zip_php_ini( '85' );
		$this->assertSame( '0', $ini['session.use_strict_mode'] );
		$this->assertSame( '', $ini['session.cookie_httponly'] );
		$this->assertArrayNotHasKey( 'session.cookie_samesite', $ini );
	}

	public function test_php_8_6_zip_sends_mail_through_postfix() {
		$zip = 'zip://' . SITE_TEMPLATE_ROOT . '/config/php-fpm/php86.zip#';
		$this->assertStringContainsString( 'sendmail_path = /usr/bin/msmtp -t', file_get_contents( $zip . 'php/conf.d/custom.ini' ) );
		$this->assertSame( "host postfix\ntls off\nfrom no-reply@86.com", file_get_contents( $zip . 'misc/msmtprc' ) );
	}
}
