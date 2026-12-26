<?php
/**
 * Tests for the Site Health test about the plugins, blocks and themes last tested with an earlier version of Retraceur.
 *
 * - The tested versions are `1.0.0` (a former major version) or `99.0.0` (a future one), so the tests
 *   do not depend on the running version of Retraceur. A custom version is used to get a minor gap.
 * - Plugins and blocks use temporary plugins of `WP_PLUGIN_DIR`. Themes use the `data/untested-themes` fixtures.
 */

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'site-health' )]
#[CoversMethod( WP_Site_Health::class, 'get_test_tested_version' )]
#[CoversMethod( WP_Site_Health::class, 'populate_tested_version_data' )]
final class retraceurSiteHealthTested extends TestCase {

	private array $original_theme_directories = array();

	private array $plugin_slugs = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );

		update_option( 'active_plugins', array() );
	}

	protected function tearDown(): void {
		foreach ( $this->plugin_slugs as $slug ) {
			$dir = WP_PLUGIN_DIR . '/' . $slug;

			if ( is_dir( $dir ) ) {
				array_map( 'unlink', glob( $dir . '/*' ) );
				rmdir( $dir );
			}
		}

		wp_cache_delete( 'plugins', 'plugins' );

		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;
		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		parent::tearDown();
	}

	/*
	 * Helpers.
	 */

	private function install_plugin( string $slug, string $name, array $headers = array() ): void {
		$dir = WP_PLUGIN_DIR . '/' . $slug;

		wp_mkdir_p( $dir );

		$lines = array( '<?php', '/**' );

		foreach ( array_merge( array( 'Plugin Name' => $name, 'Version' => '1.0.0' ), $headers ) as $header => $value ) {
			$lines[] = " * {$header}: {$value}";
		}

		$lines[] = ' */';

		file_put_contents( $dir . '/' . $slug . '.php', implode( "\n", $lines ) . "\n" );

		$this->plugin_slugs[] = $slug;
		wp_cache_delete( 'plugins', 'plugins' );
	}

	private function register_themes(): void {
		$GLOBALS['wp_theme_directories'] = array_merge(
			$this->original_theme_directories,
			array( dirname( __DIR__ ) . '/data/untested-themes' )
		);

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );
	}

	private function get_health(): WP_Site_Health {
		return WP_Site_Health::get_instance();
	}

	private function names( array $projects ): array {
		return wp_list_pluck( $projects, 'name' );
	}

	/*
	 * The test.
	 */

	public function test_the_test_is_registered() {
		$tests = WP_Site_Health::get_tests();

		$this->assertSame( 'tested_version', $tests['direct']['tested_version']['test'] );
		$this->assertTrue( is_callable( array( $this->get_health(), 'get_test_tested_version' ) ) );
	}

	public function test_the_result_is_good_when_no_project_was_last_tested_with_an_earlier_version() {
		$this->install_plugin(
			'tested-health-plugin',
			'Tested Health Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '99.0.0',
			)
		);

		$result = $this->get_health()->get_test_tested_version();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'None of your plugins, blocks and themes was last tested with an earlier version of Retraceur', $result['label'] );
		$this->assertSame( 'tested_version', $result['test'] );
		$this->assertStringNotContainsString( 'Tested Health Plugin', $result['description'] );
		$this->assertSame( '', $result['actions'] );
	}

	public function test_an_inactive_plugin_tested_with_an_earlier_version_is_reported() {
		$this->install_plugin(
			'old-health-plugin',
			'Old Health Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);

		$result = $this->get_health()->get_test_tested_version();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( 'Some of your plugins, blocks or themes were last tested with an earlier version of Retraceur', $result['label'] );
		$this->assertStringContainsString( 'The following projects declare a version of Retraceur earlier than yours.', $result['description'] );
		$this->assertStringContainsString( '<strong>Plugins</strong>', $result['description'] );
		$this->assertStringContainsString( '<li>Old Health Plugin: tested up to Retraceur 1.0.0 (inactive)</li>', $result['description'] );
		$this->assertStringContainsString( 'plugins.php', $result['actions'] );
		$this->assertStringNotContainsString( 'blocks.php', $result['actions'] );
	}

	public function test_an_active_plugin_is_reported_as_active() {
		$this->install_plugin(
			'old-health-plugin',
			'Old Health Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);

		update_option( 'active_plugins', array( 'old-health-plugin/old-health-plugin.php' ) );

		$result = $this->get_health()->get_test_tested_version();

		$this->assertStringContainsString( '<li>Old Health Plugin: tested up to Retraceur 1.0.0 (active)</li>', $result['description'] );
	}

	public function test_blocks_and_plugins_are_reported_by_type() {
		$this->install_plugin(
			'old-health-plugin',
			'Old Health Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);
		$this->install_plugin(
			'old-health-block',
			'Old Health Block',
			array(
				'Plugin Type'            => 'block',
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);

		$projects = $this->get_health()->populate_tested_version_data();

		$this->assertSame( array( 'Old Health Plugin' ), $this->names( $projects['plugin'] ) );
		$this->assertSame( array( 'Old Health Block' ), $this->names( $projects['block'] ) );

		$result = $this->get_health()->get_test_tested_version();

		$this->assertStringContainsString( '<strong>Blocks</strong>', $result['description'] );
		$this->assertStringContainsString( 'blocks.php', $result['actions'] );
		$this->assertStringContainsString( 'plugins.php', $result['actions'] );
	}

	public function test_themes_are_reported() {
		$this->register_themes();

		$projects = $this->get_health()->populate_tested_version_data();

		$this->assertSame( array( 'Old Tested' ), $this->names( $projects['theme'] ) );
		$this->assertSame( '1.0.0', $projects['theme'][0]['tested'] );

		$result = $this->get_health()->get_test_tested_version();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '<strong>Themes</strong>', $result['description'] );
		$this->assertStringContainsString( '<li>Old Tested: tested up to Retraceur 1.0.0 (inactive)</li>', $result['description'] );
		$this->assertStringContainsString( 'themes.php', $result['actions'] );
	}

	public function test_the_active_theme_is_reported_as_active() {
		$this->register_themes();

		$stylesheet = get_option( 'stylesheet' );
		$template   = get_option( 'template' );

		update_option( 'stylesheet', 'old-tested' );
		update_option( 'template', 'old-tested' );
		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		$projects = $this->get_health()->populate_tested_version_data();

		update_option( 'stylesheet', $stylesheet );
		update_option( 'template', $template );

		$this->assertTrue( $projects['theme'][0]['active'] );
	}

	public function test_projects_which_are_not_concerned_are_not_reported() {
		$this->register_themes();

		$this->install_plugin( 'no-tested-plugin', 'No Tested Plugin', array( 'Requires Retraceur' => '1.0.0' ) );
		$this->install_plugin( 'undeclared-plugin', 'Undeclared Plugin', array( 'Tested up to Retraceur' => '1.0.0' ) );
		$this->install_plugin(
			'incompatible-plugin',
			'Incompatible Plugin',
			array(
				'Requires Retraceur'     => '99.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);
		$this->install_plugin(
			'invalid-plugin',
			'Invalid Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => 'latest',
			)
		);
		$this->install_plugin(
			'former-header-plugin',
			'Former Header Plugin',
			array(
				'Requires Retraceur' => '1.0.0',
				'Up to Retraceur'    => '1.0.0',
			)
		);

		$projects = $this->get_health()->populate_tested_version_data();

		// No plugin, `No Tested`, `Current Tested`, `Undeclared` and `Incompatible` themes.
		$this->assertSame( array(), $projects['plugin'] );
		$this->assertSame( array(), $projects['block'] );
		$this->assertSame( array( 'Old Tested' ), $this->names( $projects['theme'] ) );
	}

	public static function gaps(): array {
		return array(
			'security release' => array( '99.0.1', array() ),
			'minor version'    => array( '99.1.0', array( 'minor' ) ),
			'major version'    => array( '100.0.0', array( 'major' ) ),
			'same version'     => array( '99.0.0', array() ),
		);
	}

	#[DataProvider( 'gaps' )]
	public function test_only_a_minor_or_a_major_gap_is_reported( string $version, array $expected ) {
		$this->install_plugin(
			'gap-health-plugin',
			'Gap Health Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '99.0.0',
			)
		);

		$projects = $this->get_health()->populate_tested_version_data( $version );

		$this->assertSame( $expected, wp_list_pluck( $projects['plugin'], 'gap' ) );
	}

	public function test_the_names_are_escaped() {
		$this->install_plugin(
			'evil-health-plugin',
			'Evil <script>alert(1)</script> Plugin',
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);

		$result = $this->get_health()->get_test_tested_version();

		$this->assertStringNotContainsString( '<script>', $result['description'] );
		$this->assertStringContainsString( '&lt;script&gt;', $result['description'] );
	}
}
