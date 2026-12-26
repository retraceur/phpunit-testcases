<?php
/**
 * Tests for the warnings displayed when uploading a plugin, a block or a theme.
 *
 * - The warnings are displayed on the confirmation screen of an upload replacing an installed project
 *   (`do_overwrite()`), and on the result screen of the installation of a new one (`after()`).
 * - The tested versions are `1.0.0` (a former major version) or `99.0.0` (a future one), so the tests
 *   do not depend on the running version of Retraceur.
 * - Plugins and blocks use a temporary plugin of `WP_PLUGIN_DIR`. Themes use the `data/untested-themes` fixtures.
 */

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'upload' )]
#[CoversMethod( Plugin_Installer_Skin::class, 'after' )]
#[CoversMethod( Theme_Installer_Skin::class, 'after' )]
final class retraceurUploadWarnings extends TestCase {

	private const PLUGIN_SLUG = 'untested-upload-plugin';

	private array $original_theme_directories = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );
		$GLOBALS['wp_theme_directories']  = array_merge(
			$this->original_theme_directories,
			array( dirname( __DIR__ ) . '/data/untested-themes' )
		);

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		wp_set_current_user(
			wp_insert_user(
				array(
					'user_login' => 'upload_' . wp_generate_password( 8, false ),
					'user_pass'  => wp_generate_password(),
					'role'       => 'administrator',
				)
			)
		);
	}

	protected function tearDown(): void {
		$this->remove_plugin();

		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;
		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		parent::tearDown();
	}

	/*
	 * Helpers.
	 */

	private function install_plugin( array $headers ): void {
		$dir = WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG;

		wp_mkdir_p( $dir );

		$lines = array( '<?php', '/**' );

		foreach ( array_merge( array( 'Plugin Name' => 'Untested Upload Plugin', 'Version' => '1.0.0' ), $headers ) as $name => $value ) {
			$lines[] = " * {$name}: {$value}";
		}

		$lines[] = ' */';

		file_put_contents( $dir . '/' . self::PLUGIN_SLUG . '.php', implode( "\n", $lines ) . "\n" );
		wp_cache_delete( 'plugins', 'plugins' );
	}

	private function remove_plugin(): void {
		$dir = WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG;

		if ( is_dir( $dir ) ) {
			array_map( 'unlink', glob( $dir . '/*' ) );
			rmdir( $dir );
		}

		wp_cache_delete( 'plugins', 'plugins' );
	}

	/**
	 * Gets a skin which does not display its feedback, as it flushes the output buffers.
	 */
	private function get_plugin_skin( string $type ): Plugin_Installer_Skin {
		return new class(
			array(
				'type'  => $type,
				'url'   => 'update.php?action=upload-plugin',
				'nonce' => 'plugin-upload',
			)
		) extends Plugin_Installer_Skin {
			public function feedback( $feedback, ...$args ) {}
		};
	}

	private function get_theme_skin( string $type ): Theme_Installer_Skin {
		return new class(
			array(
				'type'  => $type,
				'url'   => 'update.php?action=upload-theme',
				'nonce' => 'theme-upload',
			)
		) extends Theme_Installer_Skin {
			public function feedback( $feedback, ...$args ) {}
		};
	}

	/**
	 * Gets the output of the result screen of a plugin or a block which was just installed.
	 */
	private function install_screen( string $type, array $headers, string $skin_type = 'upload' ): string {
		$this->install_plugin( array_merge( array( 'Plugin Type' => 'plugin' === $type ? 'regular' : 'block' ), $headers ) );

		$skin     = $this->get_plugin_skin( $skin_type );
		$upgrader = new Plugin_Upgrader( $skin );

		// Sets the upgrader of the skin, as it is done when the package is installed.
		$upgrader->init();

		$upgrader->result = array( 'destination_name' => self::PLUGIN_SLUG );
		$skin->result     = $upgrader->result;

		ob_start();
		$skin->after();

		return (string) ob_get_clean();
	}

	/**
	 * Gets the output of the confirmation screen of a plugin or a block replacing an installed one.
	 */
	private function overwrite_screen( string $type, array $uploaded ): string {
		$this->install_plugin( array( 'Requires Retraceur' => '1.0.0' ) );

		$skin     = $this->get_plugin_skin( 'upload' );
		$upgrader = new Plugin_Upgrader( $skin );

		// Sets the upgrader of the skin, as it is done when the package is installed.
		$upgrader->init();

		$upgrader->new_plugin_data = array_merge(
			array(
				'Name'    => 'Untested Upload Plugin',
				'Version' => '2.0.0',
				'Type'    => 'plugin' === $type ? 'regular' : 'block',
			),
			$uploaded
		);
		$skin->result              = new WP_Error( 'folder_exists', 'Destination folder already exists.', WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG . '/' );

		ob_start();
		$skin->after();

		return (string) ob_get_clean();
	}

	private function theme_install_screen( string $slug, string $skin_type = 'upload' ): string {
		$skin     = $this->get_theme_skin( $skin_type );
		$upgrader = new Theme_Upgrader( $skin );

		// Sets the upgrader of the skin, as it is done when the package is installed.
		$upgrader->init();

		$upgrader->result = array( 'destination_name' => $slug );
		$skin->result     = $upgrader->result;

		ob_start();
		$skin->after();

		return (string) ob_get_clean();
	}

	private function theme_overwrite_screen( array $uploaded ): string {
		$skin     = $this->get_theme_skin( 'upload' );
		$upgrader = new Theme_Upgrader( $skin );

		// Sets the upgrader of the skin, as it is done when the package is installed.
		$upgrader->init();

		$upgrader->new_theme_data = array_merge(
			array(
				'Name'    => 'Old Tested',
				'Version' => '2.0.0',
			),
			$uploaded
		);
		$skin->result             = new WP_Error(
			'folder_exists',
			'Destination folder already exists.',
			wp_normalize_path( wp_get_theme( 'old-tested' )->get_stylesheet_directory() )
		);

		ob_start();
		$skin->after();

		return (string) ob_get_clean();
	}

	public static function types(): array {
		return array(
			'plugin' => array( 'plugin', 'plugin’s', 'uploaded plugin' ),
			'block'  => array( 'block', 'block’s', 'uploaded block' ),
		);
	}

	/*
	 * Plugins and blocks: result screen of a new installation.
	 */

	#[DataProvider( 'types' )]
	public function test_installing_a_project_tested_with_a_former_major_version_displays_a_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->install_screen(
			$type,
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			)
		);

		$this->assertStringContainsString( "The {$owner} author last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. Activating it may generate issues.", $html );
		$this->assertStringContainsString( 'notice-warning', $html );
	}

	#[DataProvider( 'types' )]
	public function test_installing_a_project_tested_with_the_current_version_displays_no_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->install_screen(
			$type,
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '99.0.0',
			)
		);

		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	#[DataProvider( 'types' )]
	public function test_a_project_with_only_a_patch_gap_displays_no_warning( string $type, string $owner, string $uploaded ) {
		$running = preg_replace( '/-.*$/', '', retraceur_get_version() );

		// A pre-release of the running version only differs by the patch level.
		$headers = array(
			'Requires Retraceur'     => '1.0.0',
			'Tested up to Retraceur' => $running . '-alpha',
		);

		$this->assertStringNotContainsString( 'last tested', $this->install_screen( $type, $headers ) );

		$this->remove_plugin();
		$overwrite = $this->overwrite_screen(
			$type,
			array(
				'RequiresR' => '1.0.0',
				'TestedR'   => $running . '-alpha',
			)
		);

		$this->assertStringContainsString( 'update-from-upload-overwrite', $overwrite );
		$this->assertStringNotContainsString( 'last tested', $overwrite );
	}

	#[DataProvider( 'types' )]
	public function test_installing_a_project_without_tested_version_displays_no_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->install_screen( $type, array( 'Requires Retraceur' => '1.0.0' ) );

		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	#[DataProvider( 'types' )]
	public function test_installing_a_project_without_requirement_displays_only_the_requirement_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->install_screen( $type, array( 'Tested up to Retraceur' => '1.0.0' ) );

		$this->assertStringContainsString( "The {$owner} author has not declared any compatibility with Retraceur. Activating it may generate issues.", $html );
		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertSame( 1, substr_count( $html, 'notice-warning' ) );
	}

	#[DataProvider( 'types' )]
	public function test_the_warning_is_only_for_uploads( string $type, string $owner, string $uploaded ) {
		$html = $this->install_screen(
			$type,
			array(
				'Requires Retraceur'     => '1.0.0',
				'Tested up to Retraceur' => '1.0.0',
			),
			'web'
		);

		$this->assertStringNotContainsString( 'last tested', $html );
	}

	/*
	 * Plugins and blocks: confirmation screen replacing an installed project.
	 */

	#[DataProvider( 'types' )]
	public function test_replacing_a_project_tested_with_a_former_major_version_displays_a_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->overwrite_screen(
			$type,
			array(
				'RequiresR' => '1.0.0',
				'TestedR'   => '1.0.0',
			)
		);

		$this->assertStringContainsString( "The author of the {$uploaded} last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. It may generate issues.", $html );
		$this->assertStringContainsString( 'update-from-upload-overwrite', $html, 'The replacement is not prevented.' );
	}

	#[DataProvider( 'types' )]
	public function test_the_confirmation_table_compares_the_required_and_tested_versions( string $type, string $owner, string $uploaded ) {
		$html = $this->overwrite_screen(
			$type,
			array(
				'RequiresR' => '1.0.0',
				'TestedR'   => '99.0.0',
			)
		);

		$this->assertStringContainsString( 'Required Retraceur version', $html );
		$this->assertStringContainsString( 'Tested up to Retraceur</td><td>-</td><td class="warning">99.0.0</td>', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_replacing_a_project_without_requirement_displays_only_the_requirement_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->overwrite_screen( $type, array( 'TestedR' => '1.0.0' ) );

		$this->assertStringContainsString( "The {$owner} author has not declared any compatibility with Retraceur. Activating it may generate issues.", $html );
		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertStringContainsString( 'update-from-upload-overwrite', $html );
	}

	#[DataProvider( 'types' )]
	public function test_replacing_a_project_which_does_not_work_with_the_running_version_is_blocked_without_the_tested_warning( string $type, string $owner, string $uploaded ) {
		$html = $this->overwrite_screen(
			$type,
			array(
				'RequiresR' => '99.0.0',
				'TestedR'   => '1.0.0',
			)
		);

		$this->assertStringContainsString( 'cannot be updated due to the following', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertStringNotContainsString( 'update-from-upload-overwrite', $html );
	}

	/*
	 * Themes.
	 */

	public function test_installing_a_theme_tested_with_a_former_major_version_displays_a_warning() {
		$html = $this->theme_install_screen( 'old-tested' );

		$this->assertStringContainsString( 'The theme’s author last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. Activating it may generate issues.', $html );
	}

	public function test_installing_a_theme_tested_with_the_current_version_displays_no_warning() {
		$html = $this->theme_install_screen( 'current-tested' );

		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	public function test_installing_a_theme_without_tested_version_displays_no_warning() {
		$html = $this->theme_install_screen( 'no-tested' );

		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	public function test_installing_a_theme_without_requirement_displays_only_the_requirement_warning() {
		$html = $this->theme_install_screen( 'undeclared' );

		$this->assertStringContainsString( 'The theme’s author has not declared compatibility with Retraceur. Activating it may generate issues.', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertSame( 1, substr_count( $html, 'notice-warning' ) );
	}

	public function test_the_theme_warning_is_only_for_uploads() {
		$html = $this->theme_install_screen( 'old-tested', 'web' );

		$this->assertStringNotContainsString( 'last tested', $html );
	}

	public function test_replacing_a_theme_tested_with_a_former_major_version_displays_a_warning() {
		$html = $this->theme_overwrite_screen(
			array(
				'RequiresR' => '1.0.0',
				'TestedR'   => '1.0.0',
			)
		);

		$this->assertStringContainsString( 'The author of the uploaded theme last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. It may generate issues.', $html );
		$this->assertStringContainsString( 'update-from-upload-overwrite', $html );
	}

	public function test_the_theme_confirmation_table_compares_the_required_and_tested_versions() {
		$html = $this->theme_overwrite_screen(
			array(
				'RequiresR' => '1.0.0',
				'TestedR'   => '99.0.0',
			)
		);

		$this->assertStringContainsString( 'Tested up to Retraceur</td><td>1.0.0</td><td class="warning">99.0.0</td>', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	public function test_replacing_a_theme_without_requirement_displays_only_the_requirement_warning() {
		$html = $this->theme_overwrite_screen( array( 'TestedR' => '1.0.0' ) );

		$this->assertStringContainsString( 'The theme’s author has not declared compatibility with Retraceur. Activating it may generate issues.', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	public function test_replacing_a_theme_which_does_not_work_with_the_running_version_is_blocked_without_the_tested_warning() {
		$html = $this->theme_overwrite_screen(
			array(
				'RequiresR' => '99.0.0',
				'TestedR'   => '1.0.0',
			)
		);

		$this->assertStringContainsString( 'cannot be updated due to the following', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertStringNotContainsString( 'update-from-upload-overwrite', $html );
	}
}
