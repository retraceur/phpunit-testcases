<?php
/**
 * Tests for the gap between the running version of Retraceur and the one a project was tested with.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use Retraceur\Tests\TestCase;

#[CoversFunction( 'retraceur_get_tested_gap' )]
#[CoversFunction( 'retraceur_has_tested_update' )]
#[CoversFunction( '_retraceur_sanitize_tested_version' )]
final class retraceurTestedGap extends TestCase {

	/*
	 * retraceur_get_tested_gap().
	 */

	public static function gaps(): array {
		return array(
			'same version'                   => array( '5.0.0', '5.0.0', 'none' ),
			'security release'               => array( '5.0.0', '5.0.1', 'patch' ),
			'minor version'                  => array( '5.0.0', '5.1.0', 'minor' ),
			'major version'                  => array( '5.0.0', '6.0.0', 'major' ),
			'major version skipped'          => array( '4.9.9', '5.0.0', 'major' ),
			'tested higher than running'     => array( '5.1.0', '5.0.9', 'none' ),
			'tested with a former branch'    => array( '5.0.0', '4.7.0', 'none' ),
			'running pre-release'            => array( '5.0.0', '5.0.0-beta1', 'none' ),
			'running pre-release of a minor' => array( '5.0.0', '5.1.0-beta1', 'minor' ),
			'tested pre-release'             => array( '5.0.0-beta1', '5.0.0', 'patch' ),
			'tested without minor and patch' => array( '5', '5.0.0', 'none' ),
			'tested major only, patch gap'   => array( '5', '5.0.3', 'patch' ),
			'tested major only, minor gap'   => array( '5', '5.2.0', 'minor' ),
			'tested without patch'           => array( '5.0', '5.0.0', 'none' ),
			'tested without patch, minor'    => array( '5.0', '5.1.0', 'minor' ),
			'tested without patch, major'    => array( '5.0', '6.0.0', 'major' ),
			'spaces around the value'        => array( ' 5.0.0 ', '6.0.0', 'major' ),
			'empty value'                    => array( '', '6.0.0', 'none' ),
			'not a version'                  => array( 'latest', '6.0.0', 'none' ),
			'text after the version'         => array( '5.0.0 and more', '6.0.0', 'none' ),
		);
	}

	#[DataProvider( 'gaps' )]
	public function test_get_tested_gap( string $tested, string $version, string $expected ) {
		$this->assertSame( $expected, retraceur_get_tested_gap( $tested, $version ) );
	}

	public function test_get_tested_gap_is_none_for_a_value_which_is_not_a_string() {
		$this->assertSame( 'none', retraceur_get_tested_gap( array( '1.0.0' ), '6.0.0' ) );
		$this->assertSame( 'none', retraceur_get_tested_gap( null, '6.0.0' ) );
		$this->assertSame( 'none', retraceur_get_tested_gap( false, '6.0.0' ) );
	}

	public function test_get_tested_gap_compares_with_the_current_version_by_default() {
		$this->assertSame( 'major', retraceur_get_tested_gap( '1.0.0' ) );
		$this->assertSame( 'none', retraceur_get_tested_gap( '99.0.0' ) );
	}

	/*
	 * retraceur_has_tested_update().
	 */

	public function test_update_covering_the_current_version_was_tested() {
		$this->assertTrue( retraceur_has_tested_update( array( 'tested' => '99.0.0' ) ) );
	}

	public function test_update_can_be_an_object() {
		$this->assertTrue( retraceur_has_tested_update( (object) array( 'tested' => '99.0.0' ) ) );
	}

	public function test_update_not_covering_the_current_version_was_not_tested() {
		$this->assertFalse( retraceur_has_tested_update( array( 'tested' => '1.0.0' ) ) );
	}

	public function test_update_without_a_valid_tested_version_was_not_tested() {
		$this->assertFalse( retraceur_has_tested_update( array( 'tested' => '' ) ) );
		$this->assertFalse( retraceur_has_tested_update( array( 'tested' => 'latest' ) ) );
		$this->assertFalse( retraceur_has_tested_update( array( 'tested' => array( '99.0.0' ) ) ) );
		$this->assertFalse( retraceur_has_tested_update( array( 'new_version' => '2.0.0' ) ) );
	}

	public function test_no_update_was_not_tested() {
		$this->assertFalse( retraceur_has_tested_update( null ) );
		$this->assertFalse( retraceur_has_tested_update( array() ) );
		$this->assertFalse( retraceur_has_tested_update( false ) );
	}

	/*
	 * _retraceur_sanitize_tested_version().
	 */

	public static function get_tested_versions(): array {
		return array(
			'full version'     => array( '5.0.0', '5.0.0' ),
			'short version'    => array( '5.0', '5.0' ),
			'major only'       => array( '5', '5' ),
			'pre-release'      => array( '5.0.0-beta1', '5.0.0-beta1' ),
			'spaces'           => array( "  5.0.0\n", '5.0.0' ),
			'words'            => array( 'latest', '' ),
			'tags'             => array( '<b>5.0.0</b>', '' ),
			'too many parts'   => array( '5.0.0.1', '' ),
			'text after'       => array( '5.0.0 and more', '' ),
			'empty'            => array( '', '' ),
		);
	}

	#[DataProvider( 'get_tested_versions' )]
	public function test_sanitize_tested_version( string $tested, string $expected ) {
		$this->assertSame( $expected, _retraceur_sanitize_tested_version( $tested ) );
	}

	public function test_sanitize_tested_version_ignores_values_which_are_not_strings() {
		$this->assertSame( '', _retraceur_sanitize_tested_version( false ) );
		$this->assertSame( '', _retraceur_sanitize_tested_version( null ) );
		$this->assertSame( '', _retraceur_sanitize_tested_version( 5 ) );
	}
}
