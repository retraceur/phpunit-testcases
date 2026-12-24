<?php
/**
 * Tests for the `Tested up to Retraceur` header of plugins, blocks and themes.
 *
 * Needs the fixtures of `data/header-plugins` and `data/header-themes`.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;
use Retraceur\Tests\TestCase;

#[CoversFunction( 'get_plugin_data' )]
#[CoversMethod( WP_Theme::class, 'get' )]
final class retraceurTestedHeader extends TestCase {

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	private function get_plugin_headers( string $file ): array {
		return get_plugin_data( DIR_TESTDATA . "/header-plugins/{$file}.php", false, false );
	}

	private function get_theme( string $slug ): WP_Theme {
		return new WP_Theme( $slug, DIR_TESTDATA . '/header-themes' );
	}

	/*
	 * Plugins and blocks.
	 */

	public function test_plugin_tested_header() {
		$headers = $this->get_plugin_headers( 'tested-plugin' );

		$this->assertSame( '5.0.0', $headers['TestedR'] );
	}

	public function test_plugin_tested_header_does_not_replace_the_required_version() {
		$headers = $this->get_plugin_headers( 'tested-plugin' );

		$this->assertSame( '4.0.0', $headers['RequiresR'] );
	}

	public function test_plugin_tested_header_is_empty_when_missing() {
		$headers = $this->get_plugin_headers( 'plain-plugin' );

		$this->assertArrayHasKey( 'TestedR', $headers );
		$this->assertSame( '', $headers['TestedR'] );
	}

	public function test_plugin_former_up_to_retraceur_header_is_ignored() {
		$headers = $this->get_plugin_headers( 'former-header-plugin' );

		$this->assertSame( '', $headers['TestedR'] );
	}

	/*
	 * Themes.
	 */

	public function test_theme_tested_header() {
		$this->assertSame( '5.0.0', $this->get_theme( 'tested-theme' )->get( 'TestedR' ) );
	}

	public function test_theme_tested_header_does_not_replace_the_required_version() {
		$this->assertSame( '4.0.0', $this->get_theme( 'tested-theme' )->get( 'RequiresR' ) );
	}

	public function test_theme_tested_header_is_empty_when_missing() {
		$this->assertEmpty( $this->get_theme( 'plain-theme' )->get( 'TestedR' ) );
	}

	public function test_theme_tested_header_is_sanitized() {
		$this->assertSame( '5.0.0', $this->get_theme( 'unsafe-tested-theme' )->get( 'TestedR' ) );
	}

	public function test_theme_former_up_to_retraceur_header_is_ignored() {
		$this->assertEmpty( $this->get_theme( 'former-header-theme' )->get( 'TestedR' ) );
	}
}
