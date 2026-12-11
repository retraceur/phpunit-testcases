<?php
/**
 * Tests for the deprecated Themes API of wp-admin/includes/deprecated.php.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
final class retraceurDeprecatedThemesAPI extends TestCase {

	/**
	 * Functions reported as deprecated.
	 *
	 * @var string[]
	 */
	private array $deprecated_functions = array();

	/**
	 * Hooks reported as deprecated.
	 *
	 * @var string[]
	 */
	private array $deprecated_hooks = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		// Loads deprecated.php, and what it needs.
		require_once ABSPATH . 'wp-admin/includes/admin.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$this->deprecated_functions = array();
		$this->deprecated_hooks     = array();

		// The deprecations are recorded, they are not expected to raise errors.
		add_filter( 'deprecated_function_trigger_error', '__return_false' );
		add_filter( 'deprecated_hook_trigger_error', '__return_false' );

		add_action(
			'deprecated_function_run',
			function ( $function_name ) {
				$this->deprecated_functions[] = $function_name;
			}
		);

		add_action(
			'deprecated_hook_run',
			function ( $hook ) {
				$this->deprecated_hooks[] = $hook;
			}
		);
	}

	private function sorted( array $values ): array {
		sort( $values );

		return $values;
	}

	public static function data_actions(): array {
		return array(
			'query_themes'      => array( 'query_themes' ),
			'theme_information' => array( 'theme_information' ),
			'feature_list'      => array( 'feature_list' ),
			'hot_tags'          => array( 'hot_tags' ),
		);
	}

	/**
	 * @covers ::themes_api
	 */
	#[DataProvider( 'data_actions' )]
	public function test_themes_api_is_deprecated_and_disabled( string $action ): void {
		$result = themes_api( $action, array( 'slug' => 'github-theme' ) );

		$this->assertSame( array( 'themes_api' ), $this->deprecated_functions );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'themes_api_disabled', $result->get_error_code() );
	}

	/**
	 * @covers ::themes_api
	 */
	public function test_themes_api_does_not_request_anything(): void {
		$requests = 0;

		add_filter(
			'pre_http_request',
			function ( $preempt ) use ( &$requests ) {
				++$requests;

				return $preempt;
			}
		);

		themes_api( 'theme_information', array( 'slug' => 'github-theme' ) );

		$this->assertSame( 0, $requests );
	}

	/**
	 * @covers ::themes_api
	 */
	public function test_themes_api_filters_are_not_reported_when_nothing_uses_them(): void {
		themes_api( 'theme_information', array( 'slug' => 'github-theme' ) );

		$this->assertSame( array(), $this->deprecated_hooks );
	}

	/**
	 * @covers ::themes_api
	 */
	public function test_themes_api_can_still_be_overridden_by_a_deprecated_filter(): void {
		$received = array();

		add_filter(
			'themes_api',
			function ( $override, $action, $args ) use ( &$received ) {
				$received = array( $override, $action, $args );

				return (object) array( 'name' => 'Overridden theme' );
			},
			10,
			3
		);

		$result = themes_api( 'theme_information', array( 'slug' => 'github-theme' ) );

		$this->assertSame( 'Overridden theme', $result->name );
		$this->assertFalse( $received[0] );
		$this->assertSame( 'theme_information', $received[1] );
		$this->assertIsObject( $received[2], 'The arguments are an object.' );
		$this->assertSame( 'github-theme', $received[2]->slug );
		$this->assertContains( 'themes_api', $this->deprecated_hooks );
	}

	/**
	 * @covers ::themes_api
	 */
	public function test_themes_api_arguments_and_result_can_still_be_filtered_by_deprecated_filters(): void {
		add_filter(
			'themes_api_args',
			static function ( $args ) {
				$args->slug = 'filtered-slug';

				return $args;
			}
		);

		$received_args = null;

		add_filter(
			'themes_api',
			function ( $override, $action, $args ) use ( &$received_args ) {
				$received_args = $args;

				return (object) array( 'name' => 'Overridden theme' );
			},
			10,
			3
		);

		add_filter(
			'themes_api_result',
			static function ( $result ) {
				$result->name .= ' (filtered)';

				return $result;
			}
		);

		$result = themes_api( 'theme_information', array( 'slug' => 'github-theme' ) );

		$this->assertSame( 'filtered-slug', $received_args->slug );
		$this->assertSame( 'Overridden theme (filtered)', $result->name );
		$this->assertSame( array( 'themes_api', 'themes_api_args', 'themes_api_result' ), array_unique( $this->sorted( $this->deprecated_hooks ) ) );
	}

	/**
	 * @covers ::themes_api
	 */
	public function test_themes_api_result_filter_gets_the_error_when_nothing_overrides_the_api(): void {
		$received = null;

		add_filter(
			'themes_api_result',
			function ( $result ) use ( &$received ) {
				$received = $result;

				return $result;
			}
		);

		$result = themes_api( 'feature_list' );

		$this->assertTrue( is_wp_error( $received ) );
		$this->assertSame( 'themes_api_disabled', $received->get_error_code() );
		$this->assertSame( $received, $result );
	}

	/**
	 * @covers ::install_themes_feature_list
	 */
	public function test_install_themes_feature_list_returns_the_theme_feature_list_without_themes_api(): void {
		$feature_list = install_themes_feature_list();

		$this->assertSame( get_theme_feature_list(), $feature_list );
		$this->assertSame( array( 'install_themes_feature_list' ), $this->deprecated_functions, 'themes_api() must not be called.' );
		$this->assertFalse( get_transient( 'wporg_theme_feature_list' ) );
	}
}
