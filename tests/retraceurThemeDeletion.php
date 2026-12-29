<?php
/**
 * Tests for the Discovery caches when a theme is deleted.
 *
 * The theme to delete is created in `wp-content/themes`, the only directory
 * `delete_theme()` removes themes from.
 *
 * @see https://github.com/retraceur/coeur/issues/369
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
#[CoversFunction( 'delete_theme' )]
final class retraceurThemeDeletion extends TestCase {

	private const STYLESHEET = 'retraceur-tests-deletable-theme';

	private const FULL_NAME = 'retraceur-tests/deletable-theme';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/discovery.php';
	}

	protected function setUp(): void {
		parent::setUp();

		add_filter( 'filesystem_method', static fn() => 'direct' );

		$theme_dir = $this->get_theme_dir();
		wp_mkdir_p( $theme_dir . '/templates' );
		file_put_contents(
			$theme_dir . '/style.css',
			"/*\nTheme Name: Deletable Theme\nVersion: 1.0.0\nGitHub Theme URI: https://github.com/" . self::FULL_NAME . "\n*/\n"
		);
		file_put_contents( $theme_dir . '/templates/index.html', '' );

		wp_clean_themes_cache( false );
		retraceur_discovery_flush_installed_map();
	}

	protected function tearDown(): void {
		$theme_dir = $this->get_theme_dir();

		// Only needed when the test failed before the deletion.
		if ( is_dir( $theme_dir ) ) {
			unlink( $theme_dir . '/templates/index.html' );
			rmdir( $theme_dir . '/templates' );
			unlink( $theme_dir . '/style.css' );
			rmdir( $theme_dir );
		}

		wp_clean_themes_cache( false );
		retraceur_discovery_flush_installed_map();

		parent::tearDown();
	}

	private function get_theme_dir(): string {
		return WP_CONTENT_DIR . '/themes/' . self::STYLESHEET;
	}

	public function test_delete_theme_removes_it_from_the_installed_map(): void {
		$map = retraceur_discovery_get_installed_map( retraceur_get_themes_data(), 'themes' );
		$this->assertArrayHasKey( self::FULL_NAME, $map );

		$this->assertTrue( delete_theme( self::STYLESHEET ) );

		// The list of theme directories is kept for the whole request: refresh it, as the next one would.
		search_theme_directories( true );

		$map = retraceur_discovery_get_installed_map( retraceur_get_themes_data(), 'themes' );
		$this->assertArrayNotHasKey( self::FULL_NAME, $map );
	}

	public function test_delete_theme_cleans_the_repository_caches(): void {
		$suffix = md5( self::FULL_NAME );
		set_transient( 'retraceur_discovery_repo_' . $suffix, array( 'cached' ), HOUR_IN_SECONDS );
		set_transient( 'retraceur_discovery_changelog_' . $suffix, 'cached', HOUR_IN_SECONDS );

		$this->assertTrue( delete_theme( self::STYLESHEET ) );

		$this->assertFalse( get_transient( 'retraceur_discovery_repo_' . $suffix ) );
		$this->assertFalse( get_transient( 'retraceur_discovery_changelog_' . $suffix ) );
	}
}
