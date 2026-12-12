<?php
/**
 * Tests for the activation of themes: only block themes can be activated.
 *
 * Needs the `data/discovery-themes` fixtures:
 * - `github-theme`: a block theme (it has a `templates/index.html` file).
 * - `plain-theme`: a classic theme (it has an `index.php` file).
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'themes' )]
#[CoversFunction( 'retraceur_theme_can_be_activated' )]
#[CoversFunction( 'wp_prepare_themes_for_js' )]
final class retraceurThemeActivation extends TestCase {

	private array $original_theme_directories = array();

	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/theme.php';

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );
		$GLOBALS['wp_theme_directories']  = array_merge(
			$this->original_theme_directories,
			array( dirname( __DIR__ ) . '/data/discovery-themes' )
		);

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );
	}

	protected function tearDown(): void {
		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		parent::tearDown();
	}

	public function test_a_block_theme_can_be_activated(): void {
		$this->assertTrue( retraceur_theme_can_be_activated( wp_get_theme( 'github-theme' ) ) );
	}

	public function test_a_classic_theme_cannot_be_activated(): void {
		$result = retraceur_theme_can_be_activated( wp_get_theme( 'plain-theme' ) );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_classic_theme', $result->get_error_code() );
		$this->assertStringContainsString( 'Plain Theme', $result->get_error_message() );
	}

	public function test_a_missing_theme_cannot_be_activated(): void {
		$result = retraceur_theme_can_be_activated( wp_get_theme( 'does-not-exist' ) );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_theme_not_found', $result->get_error_code() );
	}

	public function test_something_which_is_not_a_theme_cannot_be_activated(): void {
		$result = retraceur_theme_can_be_activated( 'github-theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_theme_not_found', $result->get_error_code() );
	}

	public function test_the_themes_screen_data_flags_the_block_themes(): void {
		wp_set_current_user(
			wp_insert_user(
				array(
					'user_login' => 'activation_' . wp_generate_password( 8, false ),
					'user_pass'  => wp_generate_password(),
					'role'       => 'administrator',
				)
			)
		);

		$themes = wp_prepare_themes_for_js(
			array(
				wp_get_theme( 'github-theme' ),
				wp_get_theme( 'plain-theme' ),
			)
		);

		$tested = wp_list_pluck( $themes, 'blockTheme', 'id' );

		$this->assertTrue( $tested['github-theme'] );
		$this->assertFalse( $tested['plain-theme'] );
	}
}
