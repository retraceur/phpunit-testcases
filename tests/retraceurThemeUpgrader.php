<?php
/**
 * Tests for the installation of the parent theme of a child theme.
 *
 * Needs the fixtures:
 * - `data/discovery-child-themes`: child themes of the `parent-theme` theme, with or without a
 *   `GitHub Theme URI` header. Their manifest is faked, as it is read from their repository.
 * - `data/discovery-parent-themes/parent-theme`: the parent theme, when it is installed.
 */

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

/**
 * Records the feedback of an upgrader, instead of displaying it.
 */
trait retraceurRecordsUpgraderFeedback {

	public array $log = array();

	public function feedback( $feedback, ...$args ) {
		$this->log[] = array_merge( array( $feedback ), $args );
	}

	public function error( $errors ) {
		$this->log[] = array( 'error', is_wp_error( $errors ) ? $errors->get_error_code() : $errors );
	}

	public function header() {}

	public function footer() {}
}

#[Group( 'discovery' )]
#[CoversMethod( Theme_Upgrader::class, 'check_parent_theme_filter' )]
final class retraceurThemeUpgrader extends TestCase {

	private const ZIP = 'content of the parent theme package';

	/**
	 * The `requires.dependencies` of the child theme manifest.
	 */
	private const PARENT_DEPENDENCY = array(
		'type'    => 'theme',
		'repo'    => 'owner/parent-theme',
		'version' => '^1.0.0',
	);

	/**
	 * URLs requested through the HTTP API.
	 *
	 * @var string[]
	 */
	private array $requested_urls = array();

	private array $original_theme_directories = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/discovery.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$this->requested_urls = array();

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );
		$this->set_theme_directories( array( DIR_TESTDATA . '/discovery-child-themes' ) );

		if ( is_dir( get_theme_root() . '/parent-theme' ) ) {
			$this->markTestSkipped( 'A parent-theme theme is already installed.' );
		}
	}

	protected function tearDown(): void {
		$parent_theme_dir = get_theme_root() . '/parent-theme';

		if ( is_dir( $parent_theme_dir ) ) {
			rmdir( $parent_theme_dir );
		}

		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );

		parent::tearDown();
	}

	/*
	 * Helpers.
	 */

	private function set_theme_directories( array $directories ): void {
		$GLOBALS['wp_theme_directories'] = array_merge( array( WP_CONTENT_DIR . '/themes' ), $directories );

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );
	}

	/**
	 * Fakes the HTTP API: the first route whose key is found in the URL answers.
	 * Put the most specific routes first. Other requests get a 404.
	 *
	 * The body of a response is written in the file a download streams to.
	 *
	 * @param array $routes URL part => array( code, body (array or string) ).
	 */
	private function mock_http( array $routes ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $routes ) {
				$this->requested_urls[] = $url;

				$code = 404;
				$body = wp_json_encode( array( 'message' => 'Not Found' ) );

				foreach ( $routes as $url_part => $response ) {
					if ( str_contains( $url, $url_part ) ) {
						$code = $response[0];
						$body = is_array( $response[1] ) ? wp_json_encode( $response[1] ) : $response[1];
						break;
					}
				}

				if ( ! empty( $args['filename'] ) ) {
					file_put_contents( $args['filename'], $body );
				}

				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => $code,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => $args['filename'] ?? null,
				);
			},
			10,
			3
		);
	}

	/**
	 * Gets the routes of the `owner/child-theme` repository.
	 *
	 * @param array|string|null $manifest Optional. The manifest of the repository: an array, a raw
	 *                                    file content, or null if it has none. Default a theme
	 *                                    manifest declaring `owner/parent-theme`.
	 */
	private function get_child_theme_routes( $manifest = array( 'type' => 'theme', 'requires' => array( 'dependencies' => array( self::PARENT_DEPENDENCY ) ) ) ): array {
		$content = is_array( $manifest ) ? wp_json_encode( $manifest ) : $manifest;

		return array(
			'/repos/owner/child-theme/contents/' => null === $content ? array( 404, array() ) : array( 200, array( 'content' => base64_encode( $content ) ) ),
			'/repos/owner/child-theme/releases/' => array( 404, array() ),
			'/repos/owner/child-theme'           => array( 200, array( 'name' => 'child-theme' ) ),
		);
	}

	/**
	 * Fakes the `owner/child-theme` and `owner/parent-theme` repositories.
	 *
	 * @param array $args {
	 *     Optional. The repository.
	 *
	 *     @type string $type     The type of the manifest. Default 'theme'.
	 *     @type string $tag      The tag of the latest release. Default '1.2.0'.
	 *     @type string $zip      The package the download URL serves. Default self::ZIP.
	 *     @type string $digest   The digest of the release asset. Default the digest of self::ZIP.
	 *     @type int    $download The HTTP code of the package download. Default 200.
	 * }
	 */
	private function mock_parent_theme_repository( array $args = array() ): void {
		$args = array_merge(
			array(
				'type'     => 'theme',
				'tag'      => '1.2.0',
				'zip'      => self::ZIP,
				'digest'   => 'sha256:' . hash( 'sha256', self::ZIP ),
				'download' => 200,
			),
			$args
		);

		$this->mock_http(
			$this->get_child_theme_routes() + array(
				'/releases/download/'               => array( $args['download'], $args['zip'] ),
				'/contents/retraceur/manifest.json' => array( 200, array( 'content' => base64_encode( wp_json_encode( array( 'type' => $args['type'] ) ) ) ) ),
				'/releases/latest'                  => array(
					200,
					array(
						'tag_name' => $args['tag'],
						'assets'   => array(
							array(
								'name'                 => 'parent-theme.zip',
								'browser_download_url' => 'https://github.com/owner/parent-theme/releases/download/' . $args['tag'] . '/parent-theme.zip',
								'digest'               => $args['digest'],
							),
						),
					),
				),
				'/repos/owner/parent-theme'         => array(
					200,
					array(
						'name'      => 'parent-theme',
						'full_name' => 'owner/parent-theme',
					),
				),
			)
		);
	}

	private function was_package_downloaded(): bool {
		foreach ( $this->requested_urls as $url ) {
			if ( str_contains( $url, '/releases/download/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Gets a skin recording the feedback. It has an `api` property, as the Theme_Installer_Skin.
	 */
	private function get_skin_with_api(): WP_Upgrader_Skin {
		return new class() extends WP_Upgrader_Skin {
			use retraceurRecordsUpgraderFeedback;

			public $api = 'child-api';
		};
	}

	/**
	 * Gets a skin recording the feedback. It has no `api` property, as the WP_Ajax_Upgrader_Skin
	 * used by the REST API.
	 */
	private function get_skin_without_api(): WP_Upgrader_Skin {
		return new class() extends WP_Upgrader_Skin {
			use retraceurRecordsUpgraderFeedback;
		};
	}

	/**
	 * Gets an upgrader which has just installed a child theme.
	 *
	 * Installing a package is not what is tested: `run()` only records its arguments, and
	 * creates the folder of the parent theme (unless asked not to).
	 */
	private function get_upgrader( WP_Upgrader_Skin $skin, string $child_theme = 'child-theme' ): Theme_Upgrader {
		$upgrader = new class( $skin ) extends Theme_Upgrader {
			public array $run_calls = array();

			public $run_result = array( 'destination_name' => 'parent-theme' );

			public bool $creates_the_parent_theme = true;

			public function run( $options ) {
				$call                    = $options;
				$call['package_exists']  = file_exists( $options['package'] );
				$call['package_content'] = $call['package_exists'] ? file_get_contents( $options['package'] ) : null;

				$this->run_calls[] = $call;

				if ( $this->creates_the_parent_theme ) {
					wp_mkdir_p( get_theme_root() . '/parent-theme' );
				}

				return $this->run_result;
			}
		};

		$upgrader->init();
		$upgrader->install_strings();

		$upgrader->result = array( 'destination_name' => $child_theme );

		return $upgrader;
	}

	/**
	 * Gets the actions available after the installation of a theme.
	 */
	private function get_complete_actions(): array {
		return apply_filters(
			'install_theme_complete_actions',
			array(
				'activate'    => 'Activate',
				'preview'     => 'Live Preview',
				'themes_page' => 'Return to Themes page',
			)
		);
	}

	private function assert_activation_is_hidden(): void {
		$this->assertSame( array( 'themes_page' ), array_keys( $this->get_complete_actions() ) );
	}

	private function assert_activation_is_not_hidden(): void {
		$this->assertSame( array( 'activate', 'preview', 'themes_page' ), array_keys( $this->get_complete_actions() ) );
	}

	/*
	 * Nothing to install.
	 */

	public function test_a_theme_without_a_parent_is_left_alone(): void {
		$this->set_theme_directories( array( DIR_TESTDATA . '/discovery-parent-themes' ) );
		$this->mock_http( array() );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin, 'parent-theme' );

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), array() ) );
		$this->assertSame( array(), $skin->log );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assertSame( array(), $this->requested_urls );
		$this->assertNull( $upgrader->parent_theme_error );
	}

	public function test_an_installed_parent_theme_is_not_installed_again(): void {
		$this->set_theme_directories(
			array(
				DIR_TESTDATA . '/discovery-child-themes',
				DIR_TESTDATA . '/discovery-parent-themes',
			)
		);
		$this->mock_http( array() );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), array() ) );
		$this->assertSame(
			array(
				array( 'parent_theme_search' ),
				array( 'parent_theme_currently_installed', 'Parent Theme', '1.0.0' ),
			),
			$skin->log
		);
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assertSame( array(), $this->requested_urls );
	}

	public static function data_children_without_a_declared_parent(): array {
		$dependency = array( 'dependencies' => array( self::PARENT_DEPENDENCY ) );

		return array(
			'no manifest'                     => array( null ),
			'a manifest which is not a theme' => array(
				array(
					'type'     => 'plugin',
					'requires' => $dependency,
				),
			),
			'an invalid manifest'             => array( '{ "type": "theme", ' ),
			'a manifest without dependencies' => array( array( 'type' => 'theme' ) ),
		);
	}

	#[DataProvider( 'data_children_without_a_declared_parent' )]
	public function test_the_parent_theme_is_not_found_when_the_child_theme_does_not_declare_it( $manifest ): void {
		$this->mock_http( $this->get_child_theme_routes( $manifest ) );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), array() ) );
		$this->assertSame(
			array(
				array( 'parent_theme_search' ),
				array( 'parent_theme_not_found', 'parent-theme' ),
			),
			$skin->log
		);
		$this->assertSame( 'retraceur_parent_theme_undeclared', $upgrader->parent_theme_error->get_error_code() );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assertStringNotContainsString( 'owner/parent-theme', implode( ' ', $this->requested_urls ), 'The parent theme must not be guessed from its name.' );
		$this->assert_activation_is_hidden();
	}

	public function test_no_request_is_made_for_a_child_theme_without_a_repository(): void {
		$this->mock_http( array() );

		$upgrader = $this->get_upgrader( $this->get_skin_with_api(), 'child-no-repository' );

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertSame( array(), $this->requested_urls );
		$this->assertSame( 'retraceur_parent_theme_undeclared', $upgrader->parent_theme_error->get_error_code() );
		$this->assert_activation_is_hidden();
	}

	public function test_the_error_of_the_child_theme_repository_is_reported(): void {
		$this->mock_http( array() );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertTrue( is_wp_error( $upgrader->parent_theme_error ) );
		$this->assertNotSame( 'retraceur_parent_theme_undeclared', $upgrader->parent_theme_error->get_error_code() );
		$this->assertSame( $upgrader->parent_theme_error->get_error_message(), $skin->log[2][0] );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assert_activation_is_hidden();
	}

	/*
	 * Installation.
	 */

	public function test_the_declared_parent_theme_is_installed_from_its_checked_package(): void {
		$this->mock_parent_theme_repository();

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$strings_before = $upgrader->strings['process_success'];

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), 'child-result' ) );

		$this->assertCount( 1, $upgrader->run_calls );

		$call = $upgrader->run_calls[0];

		$this->assertTrue( $call['package_exists'] );
		$this->assertSame( self::ZIP, $call['package_content'], 'The local file the digest was checked on is installed.' );
		$this->assertSame( get_theme_root(), $call['destination'] );
		$this->assertFalse( $call['clear_destination'] );
		$this->assertTrue( $call['clear_working'] );

		$this->assertSame(
			array(
				array( 'parent_theme_search' ),
				array( 'parent_theme_prepare_install', 'parent-theme', '1.2.0' ),
			),
			$skin->log
		);

		// The temporary package is deleted.
		$this->assertFileDoesNotExist( $call['package'] );

		// The result and the data of the child theme are restored.
		$this->assertSame( 'child-result', $upgrader->result );
		$this->assertSame( 'child-api', $skin->api );
		$this->assertSame( $strings_before, $upgrader->strings['process_success'] );
		$this->assert_activation_is_not_hidden();
		$this->assertNull( $upgrader->parent_theme_error );
	}

	public function test_the_parent_theme_is_installed_with_a_skin_without_api(): void {
		$this->mock_parent_theme_repository();

		$skin     = $this->get_skin_without_api();
		$upgrader = $this->get_upgrader( $skin );

		$errors = array();

		set_error_handler(
			static function ( $errno, $errstr ) use ( &$errors ) {
				$errors[] = $errstr;

				return true;
			},
			E_ALL
		);

		try {
			$upgrader->check_parent_theme_filter( true, array(), 'child-result' );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $errors, 'The skin of the REST API has no api property.' );
		$this->assertFalse( property_exists( $skin, 'api' ) );
		$this->assertCount( 1, $upgrader->run_calls );
		$this->assertSame( 'child-result', $upgrader->result );
	}

	public function test_the_parent_theme_can_be_the_latest_release_of_a_range(): void {
		// The child theme requires ^1.0.0.
		$this->mock_parent_theme_repository( array( 'tag' => 'v1.9.3' ) );

		$upgrader = $this->get_upgrader( $this->get_skin_with_api() );

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertCount( 1, $upgrader->run_calls );
	}

	/*
	 * Parent theme which cannot be installed.
	 */

	public function test_the_parent_theme_is_not_installed_when_its_release_does_not_satisfy_the_version(): void {
		// The child theme requires ^1.0.0.
		$this->mock_parent_theme_repository( array( 'tag' => '2.0.0' ) );

		$skin          = $this->get_skin_with_api();
		$upgrader      = $this->get_upgrader( $skin );
		$error_message = 'The latest release of owner/parent-theme is 2.0.0, which does not satisfy the version ^1.0.0 required by the child theme.';

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), array() ) );

		$this->assertSame( array( 'parent_theme_search' ), $skin->log[0] );
		$this->assertSame( array( 'parent_theme_not_found', 'parent-theme' ), $skin->log[1] );
		$this->assertSame( $error_message, $skin->log[2][0] );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assertFalse( $this->was_package_downloaded() );
		$this->assert_activation_is_hidden();
		$this->assertSame( 'retraceur_discovery_version_mismatch', $upgrader->parent_theme_error->get_error_code() );
	}

	public function test_the_parent_theme_is_not_installed_when_its_repository_is_not_a_theme(): void {
		$this->mock_parent_theme_repository( array( 'type' => 'plugin' ) );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertSame( array( 'parent_theme_not_found', 'parent-theme' ), $skin->log[1] );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assertFalse( $this->was_package_downloaded() );
		$this->assert_activation_is_hidden();
		$this->assertSame( 'retraceur_discovery_type_mismatch', $upgrader->parent_theme_error->get_error_code() );
	}

	public function test_the_parent_theme_is_not_installed_when_its_repository_cannot_be_reached(): void {
		$this->mock_http( $this->get_child_theme_routes() );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertSame( array( 'parent_theme_not_found', 'parent-theme' ), $skin->log[1] );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assert_activation_is_hidden();
	}

	public function test_the_parent_theme_is_not_installed_when_its_package_does_not_match_the_digest(): void {
		$this->mock_parent_theme_repository( array( 'zip' => 'a tampered package' ) );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$strings_before = $upgrader->strings['process_success'];

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), 'child-result' ) );

		$this->assertSame( array( 'error', 'retraceur_install_digest_mismatch' ), end( $skin->log ) );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assertSame( 'child-result', $upgrader->result );
		$this->assertSame( 'child-api', $skin->api );
		$this->assertSame( $strings_before, $upgrader->strings['process_success'] );
		$this->assert_activation_is_hidden();
		$this->assertSame( 'retraceur_install_digest_mismatch', $upgrader->parent_theme_error->get_error_code() );
	}

	public function test_the_parent_theme_is_not_installed_when_its_package_cannot_be_downloaded(): void {
		$this->mock_parent_theme_repository( array( 'download' => 404 ) );

		$skin     = $this->get_skin_with_api();
		$upgrader = $this->get_upgrader( $skin );

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertSame( 'error', end( $skin->log )[0] );
		$this->assertSame( array(), $upgrader->run_calls );
		$this->assert_activation_is_hidden();
	}

	public static function data_failed_installations(): array {
		return array(
			'an error' => array( new WP_Error( 'folder_exists', 'The folder exists.' ) ),
			'false'    => array( false ),
		);
	}

	#[DataProvider( 'data_failed_installations' )]
	public function test_activating_the_child_theme_is_hidden_when_the_installation_of_the_parent_theme_fails( $result ): void {
		$this->mock_parent_theme_repository();

		$upgrader                           = $this->get_upgrader( $this->get_skin_with_api() );
		$upgrader->run_result               = $result;
		$upgrader->creates_the_parent_theme = false;

		$this->assertTrue( $upgrader->check_parent_theme_filter( true, array(), 'child-result' ) );

		$this->assertCount( 1, $upgrader->run_calls );
		$this->assertSame( 'child-result', $upgrader->result );
		$this->assert_activation_is_hidden();
		$this->assertTrue( is_wp_error( $upgrader->parent_theme_error ) );
	}

	public function test_activating_the_child_theme_is_hidden_when_the_package_is_not_the_parent_theme(): void {
		$this->mock_parent_theme_repository();

		$skin                               = $this->get_skin_with_api();
		$upgrader                           = $this->get_upgrader( $skin );
		$upgrader->creates_the_parent_theme = false;

		$upgrader->check_parent_theme_filter( true, array(), array() );

		$this->assertCount( 1, $upgrader->run_calls );
		$this->assertSame( array( 'parent_theme_mismatch', 'parent-theme' ), end( $skin->log ) );
		$this->assert_activation_is_hidden();
		$this->assertSame( 'retraceur_parent_theme_mismatch', $upgrader->parent_theme_error->get_error_code() );
	}
}
