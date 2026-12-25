<?php
/**
 * Tests for the themes which were not tested with the running major version of Retraceur.
 *
 * Needs the `data/untested-themes` fixtures, which declare `1.0.0` (a former major version) or
 * `99.0.0` (a future one) as the tested version:
 * - `old-tested`: requires Retraceur and was tested with `1.0.0`.
 * - `current-tested`: requires Retraceur and was tested with `99.0.0`.
 * - `undeclared`: was tested with `1.0.0`, but does not require Retraceur.
 * - `no-tested`: requires Retraceur, without any tested version.
 * - `incompatible`: requires a future version of Retraceur and was tested with `1.0.0`.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'themes' )]
#[CoversFunction( 'wp_prepare_themes_for_js' )]
final class retraceurUntestedThemes extends TestCase {

	private array $original_theme_directories = array();

	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/theme.php';

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );
		$GLOBALS['wp_theme_directories']  = array_merge(
			$this->original_theme_directories,
			array( dirname( __DIR__ ) . '/data/untested-themes' )
		);

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );
		delete_site_transient( 'update_themes' );

		wp_set_current_user(
			wp_insert_user(
				array(
					'user_login' => 'untested_' . wp_generate_password( 8, false ),
					'user_pass'  => wp_generate_password(),
					'role'       => 'administrator',
				)
			)
		);
	}

	protected function tearDown(): void {
		delete_site_transient( 'update_themes' );
		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;
		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		parent::tearDown();
	}

	private function prepare( string ...$slugs ): array {
		$themes = wp_prepare_themes_for_js( array_map( 'wp_get_theme', $slugs ) );

		return array_column( $themes, null, 'id' );
	}

	public function test_a_theme_tested_with_a_former_major_version_is_flagged() {
		$themes = $this->prepare( 'old-tested' );

		$this->assertTrue( $themes['old-tested']['untestedR'] );
		$this->assertSame( '1.0.0', $themes['old-tested']['testedR'] );
		$this->assertFalse( $themes['old-tested']['testedUpdateR'] );
	}

	public function test_a_theme_tested_with_the_current_version_is_not_flagged() {
		$themes = $this->prepare( 'current-tested' );

		$this->assertFalse( $themes['current-tested']['untestedR'] );
		$this->assertFalse( $themes['current-tested']['testedUpdateR'] );
		$this->assertSame( '99.0.0', $themes['current-tested']['testedR'] );
	}

	public function test_a_theme_without_tested_version_is_not_flagged() {
		$themes = $this->prepare( 'no-tested' );

		$this->assertFalse( $themes['no-tested']['untestedR'] );
		$this->assertSame( '', $themes['no-tested']['testedR'] );
	}

	public function test_a_theme_which_does_not_require_retraceur_is_not_flagged() {
		$themes = $this->prepare( 'undeclared' );

		// It already gets the warning about the compatibility it did not declare.
		$this->assertFalse( $themes['undeclared']['isRetraceurD'] );
		$this->assertFalse( $themes['undeclared']['untestedR'] );
	}

	public function test_a_theme_which_does_not_work_with_the_running_version_is_not_flagged() {
		$themes = $this->prepare( 'incompatible' );

		$this->assertFalse( $themes['incompatible']['compatibleWP'] );
		$this->assertFalse( $themes['incompatible']['untestedR'] );
	}

	public function test_an_update_covering_the_running_version_keeps_the_flag_and_informs_about_it() {
		set_site_transient(
			'update_themes',
			(object) array(
				'response' => array(
					'old-tested' => array(
						'theme'       => 'old-tested',
						'new_version' => '2.0.0',
						'tested'      => '99.0.0',
					),
				),
			)
		);

		$themes = $this->prepare( 'old-tested' );

		$this->assertTrue( $themes['old-tested']['untestedR'] );
		$this->assertTrue( $themes['old-tested']['testedUpdateR'] );
	}

	public function test_an_update_which_does_not_cover_the_running_version_keeps_the_flag() {
		set_site_transient(
			'update_themes',
			(object) array(
				'response' => array(
					'old-tested' => array(
						'theme'       => 'old-tested',
						'new_version' => '2.0.0',
						'tested'      => '',
					),
				),
			)
		);

		$themes = $this->prepare( 'old-tested' );

		$this->assertTrue( $themes['old-tested']['untestedR'] );
		$this->assertFalse( $themes['old-tested']['testedUpdateR'] );
	}

	public function test_an_update_is_not_reported_for_a_theme_tested_with_the_running_version() {
		set_site_transient(
			'update_themes',
			(object) array(
				'response' => array(
					'current-tested' => array(
						'theme'       => 'current-tested',
						'new_version' => '2.0.0',
						'tested'      => '99.0.0',
					),
				),
			)
		);

		$themes = $this->prepare( 'current-tested' );

		$this->assertFalse( $themes['current-tested']['untestedR'] );
		$this->assertFalse( $themes['current-tested']['testedUpdateR'] );
	}
}
