<?php
/**
 * Tests for the plugins and the blocks which were not tested with the running major version of Retraceur.
 *
 * It renders the rows of the Plugins and Blocks list tables. The tested versions are `1.0.0`
 * (a former major version) or `99.0.0` (a future one), so the tests do not depend on the running version.
 */

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'plugins' )]
#[CoversMethod( WP_Plugins_List_Table::class, 'single_row' )]
final class retraceurUntestedPlugins extends TestCase {

	private const PLUGIN_FILE = 'untested-plugin/untested-plugin.php';

	// The `update` class of the row of the project, which joins it to its warning (not `plugin-update-tr`).
	private const UPDATE_CLASS = '/<tr[^>]*\sclass="(?:[^"]*\s)?update(?:\s[^"]*)?"/';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-plugins-list-table.php';
	}

	protected function setUp(): void {
		parent::setUp();

		wp_set_current_user(
			wp_insert_user(
				array(
					'user_login' => 'untested_' . wp_generate_password( 8, false ),
					'user_pass'  => wp_generate_password(),
					'role'       => 'administrator',
				)
			)
		);

		delete_site_transient( 'update_plugins' );
		update_option( 'active_plugins', array() );
	}

	protected function tearDown(): void {
		delete_site_transient( 'update_plugins' );

		parent::tearDown();
	}

	/**
	 * Renders the row of a plugin or a block.
	 *
	 * @param string     $type   Either `plugin` or `block`.
	 * @param array      $header The headers of the project.
	 * @param bool       $active Whether the project is active.
	 * @param array|null $update The update data of the project, if any.
	 * @return string The HTML of the row.
	 */
	private function render_row( string $type, array $header, bool $active = false, ?array $update = null ): string {
		global $status, $page, $s, $totals;

		$status = 'all';
		$page   = 1;
		$s      = '';
		$totals = array();

		set_current_screen( 'plugin' === $type ? 'plugins' : 'blocks' );

		$table = new WP_Plugins_List_Table(
			array(
				'singular' => $type,
				'plural'   => $type . 's',
				'screen'   => 'plugin' === $type ? 'plugins' : 'blocks',
			)
		);

		$plugin_data = array_merge(
			array(
				'Name'        => 'Untested ' . $type,
				'Title'       => 'Untested ' . $type,
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => 'A project to test.',
				'Author'      => 'Someone',
				'AuthorURI'   => '',
				'AuthorName'  => 'Someone',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'RequiresWP'  => '',
				'RequiresPHP' => '',
				'RequiresR'   => '1.0.0',
				'TestedR'     => '',
			),
			$header
		);

		if ( $active ) {
			update_option( 'active_plugins', array( self::PLUGIN_FILE ) );
		}

		if ( $update ) {
			set_site_transient(
				'update_plugins',
				(object) array(
					'response' => array(
						self::PLUGIN_FILE => (object) array_merge(
							array(
								'plugin'      => self::PLUGIN_FILE,
								'new_version' => '2.0.0',
							),
							$update
						),
					),
				)
			);
		}

		ob_start();
		$table->single_row( array( self::PLUGIN_FILE, $plugin_data ) );

		return (string) ob_get_clean();
	}

	private function count_notices( string $html ): int {
		return substr_count( $html, 'plugin-update-tr' );
	}

	public static function types(): array {
		return array(
			'plugin' => array( 'plugin', 'plugin’s' ),
			'block'  => array( 'block', 'block’s' ),
		);
	}

	#[DataProvider( 'types' )]
	public function test_an_active_project_tested_with_a_former_major_version_is_flagged( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '1.0.0' ), true );

		$this->assertSame( 1, $this->count_notices( $html ) );
		$this->assertStringContainsString( "The {$owner} author last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. It may generate issues.", $html );
		$this->assertStringNotContainsString( 'Activating it may generate issues', $html );
		$this->assertMatchesRegularExpression( self::UPDATE_CLASS, $html );
	}

	#[DataProvider( 'types' )]
	public function test_an_inactive_project_tested_with_a_former_major_version_is_flagged( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '1.0.0' ) );

		$this->assertSame( 1, $this->count_notices( $html ) );
		$this->assertStringContainsString( "The {$owner} author last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. Activating it may generate issues.", $html );
	}

	#[DataProvider( 'types' )]
	public function test_a_project_tested_with_the_current_version_is_not_flagged( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '99.0.0' ) );

		$this->assertSame( 0, $this->count_notices( $html ) );
		$this->assertStringNotContainsString( 'last tested', $html );
		$this->assertDoesNotMatchRegularExpression( self::UPDATE_CLASS, $html );
	}

	#[DataProvider( 'types' )]
	public function test_a_project_with_only_a_patch_gap_is_not_flagged( string $type, string $owner ) {
		$running = preg_replace( '/-.*$/', '', retraceur_get_version() );

		// A pre-release of the running version only differs by the patch level.
		$html = $this->render_row( $type, array( 'TestedR' => $running . '-alpha' ), true );

		$this->assertSame( 0, $this->count_notices( $html ) );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_a_project_without_tested_version_is_not_flagged( string $type, string $owner ) {
		$html = $this->render_row( $type, array() );

		$this->assertSame( 0, $this->count_notices( $html ) );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_a_project_tested_with_an_invalid_version_is_not_flagged( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => 'latest' ) );

		$this->assertSame( 0, $this->count_notices( $html ) );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_the_missing_requirement_comes_first_and_only_one_warning_is_displayed( string $type, string $owner ) {
		$header = array(
			'RequiresR' => '',
			'TestedR' => '1.0.0',
		);

		$html = $this->render_row( $type, $header );

		$this->assertSame( 1, $this->count_notices( $html ) );
		$this->assertStringContainsString( "The {$owner} author has not declared any compatibility with Retraceur. Activating it may generate issues.", $html );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_the_missing_requirement_comes_first_even_with_an_update_tested_with_the_running_version( string $type, string $owner ) {
		$header = array(
			'RequiresR' => '',
			'TestedR' => '1.0.0',
		);

		$html = $this->render_row( $type, $header, false, array( 'tested' => '99.0.0' ) );

		$this->assertSame( 1, $this->count_notices( $html ) );
		$this->assertStringContainsString( "The {$owner} author has not declared any compatibility with Retraceur.", $html );
		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_a_project_which_does_not_work_with_the_running_version_is_not_flagged_as_not_tested( string $type, string $owner ) {
		$header = array(
			'RequiresR' => '99.0.0',
			'TestedR' => '1.0.0',
		);

		$html = $this->render_row( $type, $header );

		$this->assertStringNotContainsString( 'last tested', $html );
	}

	#[DataProvider( 'types' )]
	public function test_an_update_tested_with_the_running_version_informs_about_it( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '1.0.0' ), true, array( 'tested' => '99.0.0' ) );

		$this->assertSame( 1, $this->count_notices( $html ) );
		$this->assertStringContainsString( "The {$owner} author last tested the installed version with Retraceur 1.0.0, an earlier major version than the one you are running. An update tested with your version of Retraceur is available on the", $html );
		$this->assertStringContainsString( admin_url( 'update-core.php' ), $html );
		$this->assertStringNotContainsString( 'may generate issues', $html );
	}

	#[DataProvider( 'types' )]
	public function test_the_update_message_is_the_same_for_an_inactive_project( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '1.0.0' ), false, array( 'tested' => '99.0.0' ) );

		$this->assertStringContainsString( "The {$owner} author last tested the installed version", $html );
		$this->assertStringContainsString( admin_url( 'update-core.php' ), $html );
	}

	#[DataProvider( 'types' )]
	public function test_an_update_not_tested_with_the_running_version_does_not_change_the_message( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '1.0.0' ), true, array( 'tested' => '2.0.0' ) );

		$this->assertStringContainsString( "The {$owner} author last tested it with Retraceur 1.0.0, an earlier major version than the one you are running. It may generate issues.", $html );
		$this->assertStringNotContainsString( 'update-core.php', $html );
	}

	#[DataProvider( 'types' )]
	public function test_an_update_without_tested_version_does_not_change_the_message( string $type, string $owner ) {
		$html = $this->render_row( $type, array( 'TestedR' => '1.0.0' ), true, array() );

		$this->assertStringContainsString( "The {$owner} author last tested it with Retraceur 1.0.0", $html );
		$this->assertStringNotContainsString( 'update-core.php', $html );
	}

	#[DataProvider( 'types' )]
	public function test_the_tested_version_is_escaped( string $type, string $owner ) {
		// An invalid value is not displayed, as it is not flagged.
		$html = $this->render_row( $type, array( 'TestedR' => '<script>1.0.0</script>' ), true );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'last tested', $html );
	}
}
