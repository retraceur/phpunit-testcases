<?php
/**
 * Tests for the Discovery REST controller (blocks, plugins & themes).
 *
 * Needs the `data/discovery-themes/github-theme` fixture, a theme whose style.css has:
 * `GitHub Theme URI: https://github.com/owner/github-theme`.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
#[Group( 'rest-api' )]
final class retraceurRestDiscoveryControllerTest extends TestCase {

	private const INSTALLED_THEME = 'owner/github-theme';

	private const ATOM_FEED = '<?xml version="1.0" encoding="UTF-8"?><feed xmlns="http://www.w3.org/2005/Atom"><id>tag:github.com,2008:https://github.com/owner/github-theme/releases</id><title>Release notes</title><updated>2026-11-20T10:00:00Z</updated><entry><id>tag:github.com,2008:Repository/1/1.0.0</id><updated>2026-11-20T10:00:00Z</updated><link rel="alternate" type="text/html" href="https://github.com/owner/github-theme/releases/tag/1.0.0"/><title>1.0.0</title><content type="html">Notes</content></entry></feed>';

	/**
	 * URLs requested through the HTTP API.
	 *
	 * @var string[]
	 */
	private array $requested_urls = array();

	private array $original_theme_directories = array();

	protected function setUp(): void {
		parent::setUp();

		$this->requested_urls = array();

		// Start from a fresh REST server, so that the routes are registered again.
		$GLOBALS['wp_rest_server'] = null;

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );
		$GLOBALS['wp_theme_directories']  = array_merge(
			$this->original_theme_directories,
			array( dirname( __DIR__ ) . '/data/discovery-themes' )
		);

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );
		delete_transient( 'retraceur_discovery_installed_map' );

		wp_set_current_user( $this->create_user( 'administrator' ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;
		$GLOBALS['wp_rest_server']       = null;

		wp_clean_themes_cache();
		unset( $GLOBALS['wp_themes'] );
		delete_transient( 'retraceur_discovery_installed_map' );

		parent::tearDown();
	}

	/*
	 * Helpers.
	 */

	private function create_user( string $role, array $capabilities = array() ): int {
		$user_id = wp_insert_user(
			array(
				'user_login' => 'discover_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);

		if ( is_wp_error( $user_id ) ) {
			$this->fail( $user_id->get_error_message() );
		}

		$user = new WP_User( $user_id );

		foreach ( $capabilities as $capability ) {
			$user->add_cap( $capability );
		}

		return $user_id;
	}

	private function dispatch( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * Fakes the HTTP API: the first route whose key is found in the URL answers.
	 * Put the most specific routes first. Other requests get a 404.
	 *
	 * @param array $routes URL part => array( code, body (array or string), headers (optional) ).
	 */
	private function mock_http( array $routes ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $routes ) {
				$this->requested_urls[] = $url;

				$code    = 404;
				$body    = wp_json_encode( array( 'message' => 'Not Found' ) );
				$headers = array();

				foreach ( $routes as $url_part => $response ) {
					if ( str_contains( $url, $url_part ) ) {
						$code    = $response[0];
						$body    = is_array( $response[1] ) ? wp_json_encode( $response[1] ) : $response[1];
						$headers = $response[2] ?? array();
						break;
					}
				}

				return array(
					'headers'  => $headers,
					'body'     => $body,
					'response' => array(
						'code'    => $code,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	private function github_repository( string $full_name ): array {
		list( $owner, $name ) = explode( '/', $full_name );

		return array(
			'id'                => 1,
			'name'              => $name,
			'full_name'         => $full_name,
			'html_url'          => "https://github.com/{$full_name}",
			'description'       => 'A test repository.',
			'owner'             => array(
				'login'      => $owner,
				'avatar_url' => "https://avatars.githubusercontent.com/{$owner}",
				'html_url'   => "https://github.com/{$owner}",
			),
			'updated_at'        => '2026-11-20T10:00:00Z',
			'stargazers_count'  => 3,
			'open_issues_count' => 1,
			'default_branch'    => 'trunk',
		);
	}

	private function mock_search( array $full_names ): void {
		$this->mock_http(
			array(
				'/search/repositories' => array(
					200,
					array(
						'total_count' => count( $full_names ),
						'items'       => array_map( array( $this, 'github_repository' ), $full_names ),
					),
				),
			)
		);
	}

	private function mock_single_repository( string $full_name, array $manifest, string $note = 'Notes' ): void {
		$slug = explode( '/', $full_name )[1];

		$this->mock_http(
			array(
				'/contents/retraceur/manifest.json' => array(
					200,
					array( 'content' => base64_encode( wp_json_encode( $manifest ) ) ),
				),
				'/releases/latest'                  => array(
					200,
					array(
						'name'     => '1.0.0',
						'tag_name' => '1.0.0',
						'body'     => $note,
						'html_url' => "https://github.com/{$full_name}/releases/tag/1.0.0",
						'assets'   => array(
							array(
								'name'                 => $slug . '.zip',
								'browser_download_url' => "https://github.com/{$full_name}/releases/download/1.0.0/{$slug}.zip",
								'digest'               => 'sha256:' . str_repeat( 'a', 64 ),
							),
						),
					),
				),
				'/repos/' . $full_name              => array( 200, $this->github_repository( $full_name ) ),
			)
		);
	}

	private function get_requested_search_query(): string {
		foreach ( $this->requested_urls as $url ) {
			if ( str_contains( $url, '/search/repositories' ) ) {
				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

				return $query['q'] ?? '';
			}
		}

		return '';
	}

	/*
	 * Repositories (collection).
	 */

	public function test_collection_searches_the_theme_topic(): void {
		$this->mock_search( array() );

		$response = $this->dispatch( 'GET', '/wp/v2/discover/repositories', array( 'type' => 'theme' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'topic:retraceur-theme', $this->get_requested_search_query() );
	}

	public function test_collection_flags_the_installed_themes(): void {
		$this->mock_search( array( self::INSTALLED_THEME, 'owner/other-theme' ) );

		$response  = $this->dispatch( 'GET', '/wp/v2/discover/repositories', array( 'type' => 'theme' ) );
		$installed = array();

		foreach ( $response->get_data()['repositories'] as $repository ) {
			$installed[ $repository['full_name'] ] = $repository['is_installed'];
		}

		$this->assertSame(
			array(
				self::INSTALLED_THEME => true,
				'owner/other-theme'   => false,
			),
			$installed
		);
	}

	public function test_installed_state_depends_on_the_requested_type(): void {
		$this->mock_search( array( self::INSTALLED_THEME ) );

		// The installed theme is not an installed plugin.
		$response = $this->dispatch( 'GET', '/wp/v2/discover/repositories', array( 'type' => 'plugin' ) );

		$this->assertFalse( $response->get_data()['repositories'][0]['is_installed'] );
	}

	public function test_collection_rejects_an_unknown_type(): void {
		$this->mock_search( array() );

		$response = $this->dispatch( 'GET', '/wp/v2/discover/repositories', array( 'type' => 'unknown' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/*
	 * Permissions.
	 */

	public static function provide_get_items_capabilities(): array {
		return array(
			'theme with the theme capabilities'   => array( 'theme', array( 'install_themes' ), 200 ),
			'theme with the plugin capabilities'  => array( 'theme', array( 'install_plugins' ), 403 ),
			'theme without capabilities'          => array( 'theme', array(), 403 ),
			'plugin with the plugin capabilities' => array( 'plugin', array( 'install_plugins', ), 200 ),
			'plugin with the theme capabilities'  => array( 'plugin', array( 'install_themes', ), 403 ),
			'plugin without capabilities'         => array( 'plugin', array(), 403 ),
			'block with the plugin capabilities'  => array( 'block', array( 'install_plugins', ), 200 ),
			'block with the theme capabilities'   => array( 'block', array( 'install_themes', ), 403 ),
		);
	}

	public static function provide_install_capabilities(): array {
		return array(
			'theme with the theme capabilities'     => array( 'theme', array( 'install_themes', 'switch_themes' ), 200 ),
			'theme with the plugin capabilities'    => array( 'theme', array( 'install_plugins', 'activate_plugins' ), 403 ),
			'theme without capabilities'            => array( 'theme', array(), 403 ),
			'plugin with the plugin capabilities'   => array( 'plugin', array( 'install_plugins', 'activate_plugins' ), 200 ),
			'plugin with the theme capabilities'    => array( 'plugin', array( 'install_themes', 'switch_themes' ), 403 ),
			'plugin without capabilities'           => array( 'plugin', array(), 403 ),
			'block with the plugin capabilities'    => array( 'block', array( 'install_plugins', 'activate_plugins' ), 200 ),
			'block with the theme capabilities'     => array( 'block', array( 'install_themes', 'switch_themes' ), 403 ),
			// Recommended behavior: installing goes with activating (the install response gives an activation link).
			'theme without switch_themes'           => array( 'theme', array( 'install_themes' ), 403 ),
			'plugin without activate_plugins'       => array( 'plugin', array( 'install_plugins' ), 403 ),
			'block without activate_plugins'        => array( 'block', array( 'install_plugins' ), 403 ),
		);
	}

	#[DataProvider( 'provide_get_items_capabilities' )]
	public function test_collection_permissions( string $type, array $capabilities, int $expected_status ): void {
		$this->mock_search( array() );

		wp_set_current_user( $this->create_user( 'subscriber', $capabilities ) );

		$response = $this->dispatch( 'GET', '/wp/v2/discover/repositories', array( 'type' => $type ) );

		$this->assertSame( $expected_status, $response->get_status() );
	}

	public function test_logged_out_users_are_unauthorized(): void {
		$this->mock_search( array() );

		wp_set_current_user( 0 );

		$response = $this->dispatch( 'GET', '/wp/v2/discover/repositories', array( 'type' => 'theme' ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_retraceur_discovery_cannot_view', $response->get_data()['code'] );
	}

	/*
	 * Repository (single).
	 */

	public function test_single_repository_reports_the_theme_type(): void {
		$this->mock_single_repository(
			self::INSTALLED_THEME,
			array(
				'type'     => 'theme',
				'requires' => array(
					'retraceur' => '5.0.0',
					'php'       => '8.3',
				),
			)
		);

		$response = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => self::INSTALLED_THEME,
				'type' => 'theme',
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'theme', $data['type'] );
		$this->assertTrue( $data['is_installed'] );
		$this->assertSame( '5.0.0', $data['requires_retraceur'] );
		$this->assertSame( '1.0.0', $data['version'] );
		$this->assertSame(
			'https://github.com/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			$data['download_url']
		);
		$this->assertSame( 'sha256:' . str_repeat( 'a', 64 ), $data['digest'] );
	}

	public function test_single_repository_exposes_the_version_tested_by_the_author(): void {
		$this->mock_single_repository(
			self::INSTALLED_THEME,
			array( 'type' => 'theme' ),
			"## 1.0.0\n\nBug fixes.\n\n**Tested up to Retraceur:** 5.0.0\n"
		);

		$data = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => self::INSTALLED_THEME,
				'type' => 'theme',
			)
		)->get_data();

		$this->assertSame( '5.0.0', $data['tested_retraceur'] );
	}

	public static function provide_notes_without_a_tested_version(): array {
		return array(
			'no declaration'    => array( 'Notes' ),
			'not a version'     => array( 'Tested up to Retraceur: the latest' ),
			'inside a sentence' => array( 'Not Tested up to Retraceur: 5.0.0' ),
		);
	}

	#[DataProvider( 'provide_notes_without_a_tested_version' )]
	public function test_single_repository_has_no_tested_version_unless_declared( string $note ): void {
		$this->mock_single_repository( self::INSTALLED_THEME, array( 'type' => 'theme' ), $note );

		$data = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => self::INSTALLED_THEME,
				'type' => 'theme',
			)
		)->get_data();

		$this->assertArrayHasKey( 'tested_retraceur', $data );
		$this->assertSame( '', $data['tested_retraceur'] );
	}

	public function test_single_repository_note_stays_a_plain_text(): void {
		$this->mock_single_repository(
			self::INSTALLED_THEME,
			array( 'type' => 'theme' ),
			'<b>Tested up to Retraceur: 5.0.0</b>'
		);

		$data = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => self::INSTALLED_THEME,
				'type' => 'theme',
			)
		)->get_data();

		$this->assertSame( '5.0.0', $data['tested_retraceur'] );
		$this->assertSame( 'Tested up to Retraceur: 5.0.0', $data['note'] );
	}

	public function test_single_repository_uses_the_manifest_type_for_the_installed_state(): void {
		$this->mock_single_repository( self::INSTALLED_THEME, array( 'type' => 'theme' ) );

		$response = $this->dispatch( 'GET', '/wp/v2/discover/repository', array( 'name' => self::INSTALLED_THEME, 'type' => 'theme' ) );
		$data     = $response->get_data();

		$this->assertSame( 'theme', $data['type'] );
		$this->assertTrue( $data['is_installed'] );
	}

	public static function provide_plugin_and_block(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'block'  => array( 'block' ),
		);
	}

	#[DataProvider( 'provide_plugin_and_block' )]
	public function test_single_repository_keeps_the_plugin_and_block_types( string $type ): void {
		$this->mock_single_repository( 'owner/some-repository', array( 'type' => $type ) );

		$response = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => 'owner/some-repository',
				'type' => $type,
			)
		);

		$this->assertSame( $type, $response->get_data()['type'] );
		$this->assertFalse( $response->get_data()['is_installed'] );
	}

	public static function provide_invalid_manifest_types(): array {
		return array(
			'unknown type' => array( 'malware' ),
			'array'        => array( array( 'theme' ) ),
			'number'       => array( 12 ),
		);
	}

	#[DataProvider( 'provide_invalid_manifest_types' )]
	public function test_single_repository_ignores_an_invalid_manifest_type( $manifest_type ): void {
		$this->mock_single_repository( 'owner/some-repository', array( 'type' => $manifest_type ) );

		$response = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => 'owner/some-repository',
				'type' => 'theme',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $response->get_data()['type'] );
	}

	public function test_single_repository_exposes_the_dependencies_of_a_theme(): void {
		$this->mock_single_repository(
			'owner/child-theme',
			array(
				'type'     => 'theme',
				'requires' => array(
					'retraceur'    => '5.0.0',
					'php'          => '8.3',
					'dependencies' => array(
						array(
							'type'    => 'theme',
							'repo'    => 'owner/parent-theme',
							'version' => '^1.0.0',
						),
						array(
							'type' => 'plugin',
							'repo' => 'owner/some-plugin',
						),
						array(
							'type' => 'plugin',
							'repo' => '../not-a-repository',
						),
						'owner/not-an-object',
					),
				),
			)
		);

		$response = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => 'owner/child-theme',
				'type' => 'theme',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'    => 'theme',
					'repo'    => 'owner/parent-theme',
					'version' => '^1.0.0',
				),
				array(
					'type'    => 'plugin',
					'repo'    => 'owner/some-plugin',
					'version' => '*',
				),
			),
			$response->get_data()['dependencies']
		);
	}

	public function test_single_repository_ignores_a_theme_dependency_of_a_plugin(): void {
		$this->mock_single_repository(
			'owner/some-plugin',
			array(
				'type'     => 'plugin',
				'requires' => array(
					'retraceur'    => '5.0.0',
					'php'          => '8.3',
					'dependencies' => array(
						array(
							'type' => 'theme',
							'repo' => 'owner/parent-theme',
						),
					),
				),
			)
		);

		$response = $this->dispatch(
			'GET',
			'/wp/v2/discover/repository',
			array(
				'name' => 'owner/some-plugin',
				'type' => 'plugin',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['dependencies'] );
	}

	public function test_single_repository_requires_a_valid_full_name(): void {
		$this->mock_http( array() );

		$response = $this->dispatch( 'GET', '/wp/v2/discover/repository', array( 'name' => 'not-a-full-name' ) );

		$this->assertSame( 400, $response->get_status() );
	}

	/*
	 * Install (validation only: the installation itself needs a package to download).
	 */

	public static function provide_repository_types(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'block'  => array( 'block' ),
			'theme'  => array( 'theme' ),
		);
	}

	#[DataProvider( 'provide_repository_types' )]
	private function get_install_params( string $type, array $extra = array() ): array {
		return array_merge(
			array(
				'full_name'    => self::INSTALLED_THEME,
				'version'      => '1.0.0',
				'download_url' => 'https://github.com/owner/github-theme/releases/download/1.0.0/github-theme.zip',
				'type'         => $type,
			),
			$extra
		);
	}

	public function test_logged_out_users_cannot_install(): void {
		$this->mock_http( array() );

		wp_set_current_user( 0 );

		$response = $this->dispatch( 'POST', '/wp/v2/discover/install', $this->get_install_params( 'plugin' ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( array(), $this->requested_urls, 'Nothing should be downloaded.' );
	}

	#[DataProvider( 'provide_repository_types' )]
	public function test_install_needs_a_digest( string $type ): void {
		$this->mock_http( array() );

		$response = $this->dispatch( 'POST', '/wp/v2/discover/install', $this->get_install_params( $type ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_retraceur_discovery_required_param', $response->get_data()['code'] );
		$this->assertSame( array(), $this->requested_urls, 'Nothing should be downloaded.' );
	}

	#[DataProvider( 'provide_repository_types' )]
	public function test_install_refuses_an_invalid_digest_format( string $type ): void {
		$this->mock_http( array() );

		$response = $this->dispatch( 'POST', '/wp/v2/discover/install', $this->get_install_params( $type, array( 'digest' => 'md5:abc' ) ) );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'retraceur_install_invalid_digest', $response->get_data()['code'] );
		$this->assertSame( array(), $this->requested_urls, 'Nothing should be downloaded.' );
	}

	#[DataProvider( 'provide_repository_types' )]
	public function test_install_refuses_a_package_which_does_not_match_the_digest( string $type ): void {
		$this->mock_http( array( '/releases/download/' => array( 200, 'a tampered package' ) ) );

		$response = $this->dispatch(
			'POST',
			'/wp/v2/discover/install',
			$this->get_install_params( $type, array( 'digest' => 'sha256:' . hash( 'sha256', 'the expected package' ) ) )
		);

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'retraceur_install_digest_mismatch', $response->get_data()['code'] );
		$this->assertSame(
			array( 'https://github.com/owner/github-theme/releases/download/1.0.0/github-theme.zip' ),
			$this->requested_urls
		);
	}

	public static function provide_invalid_package_urls(): array {
		$urls = array(
			'another host'                  => 'https://example.org/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			'a look-alike host'             => 'https://github.com.example.org/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			'a subdomain'                   => 'https://objects.github.com/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			'an insecure scheme'            => 'http://github.com/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			'credentials'                   => 'https://user:pass@github.com/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			'a custom port'                 => 'https://github.com:8443/owner/github-theme/releases/download/1.0.0/github-theme.zip',
			'another repository'            => 'https://github.com/owner/another-theme/releases/download/1.0.0/another-theme.zip',
			'another owner'                 => 'https://github.com/another/github-theme/releases/download/1.0.0/github-theme.zip',
			'a source archive'              => 'https://github.com/owner/github-theme/archive/refs/heads/main.zip',
			'a path traversal'              => 'https://github.com/owner/github-theme/releases/download/../../../../another/theme/releases/download/1.0.0/theme.zip',
			'an encoded path traversal'     => 'https://github.com/owner/github-theme/releases/download/%2e%2e/%2e%2e/%2e%2e/another/theme/archive/main.zip',
			'a release without asset'       => 'https://github.com/owner/github-theme/releases/download/',
		);

		$data = array();

		foreach ( array_keys( self::provide_repository_types() ) as $type ) {
			foreach ( $urls as $label => $url ) {
				$data[ "{$type}: {$label}" ] = array( $type, $url );
			}
		}

		return $data;
	}

	#[DataProvider( 'provide_invalid_package_urls' )]
	public function test_install_refuses_a_package_which_is_not_a_release_asset_of_the_repository( string $type, string $download_url ): void {
		$this->mock_http( array() );

		$response = $this->dispatch(
			'POST',
			'/wp/v2/discover/install',
			$this->get_install_params(
				$type,
				array(
					'download_url' => $download_url,
					'digest'       => 'sha256:' . str_repeat( 'a', 64 ),
				)
			)
		);

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'retraceur_install_invalid_package_url', $response->get_data()['code'] );
		$this->assertSame( array(), $this->requested_urls, 'Nothing should be downloaded.' );
	}

	#[DataProvider( 'provide_repository_types' )]
	public function test_install_accepts_a_release_asset_of_the_repository_whatever_its_case( string $type ): void {
		$this->mock_http( array( '/releases/download/' => array( 200, 'a tampered package' ) ) );

		$download_url = 'https://github.com/Owner/GitHub-Theme/releases/download/1.0.0/github-theme.zip';
		$response     = $this->dispatch(
			'POST',
			'/wp/v2/discover/install',
			$this->get_install_params(
				$type,
				array(
					'download_url' => $download_url,
					'digest'       => 'sha256:' . hash( 'sha256', 'the expected package' ),
				)
			)
		);

		// The URL is accepted: the package is downloaded, then refused because of its digest.
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'retraceur_install_digest_mismatch', $response->get_data()['code'] );
		$this->assertSame( array( $download_url ), $this->requested_urls );
	}

	#[DataProvider( 'provide_install_capabilities' )]
	public function test_install_permissions( string $type, array $capabilities, int $expected_status ): void {
		$this->mock_http( array() );

		wp_set_current_user( $this->create_user( 'subscriber', $capabilities ) );

		// Without a digest, an allowed user gets a 400 before anything is downloaded.
		$response = $this->dispatch( 'POST', '/wp/v2/discover/install', $this->get_install_params( $type ) );

		$this->assertSame( 200 === $expected_status ? 400 : $expected_status, $response->get_status() );
	}

	public static function provide_discovery_routes(): array {
		return array(
			'repositories' => array( '/wp/v2/discover/repositories' ),
			'repository'   => array( '/wp/v2/discover/repository' ),
			'releases'     => array( '/wp/v2/discover/releases' ),
			'changelog'    => array( '/wp/v2/discover/changelog' ),
			'install'      => array( '/wp/v2/discover/install' ),
		);
	}

	#[DataProvider( 'provide_discovery_routes' )]
	public function test_routes_expose_their_schema( string $route ): void {
		$response = $this->dispatch( 'OPTIONS', $route );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'schema', $data );
		$this->assertNotEmpty( $data['schema']['properties'] );
	}
}
