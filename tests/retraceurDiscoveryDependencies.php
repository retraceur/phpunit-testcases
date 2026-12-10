<?php
/**
 * Tests for the dependencies and the package helpers of wp-admin/includes/discovery.php.
 *
 * Needs the `data/discovery-child-themes` fixtures: child themes, with or without a
 * `retraceur/manifest.json` file declaring their parent theme.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
final class retraceurDiscoveryDependencies extends TestCase {

	/**
	 * URLs requested through the HTTP API.
	 *
	 * @var string[]
	 */
	private array $requested_urls = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/discovery.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$this->requested_urls = array();
	}

	/*
	 * Helpers.
	 */

	/**
	 * Fakes the HTTP API: the first route whose key is found in the URL answers.
	 * Put the most specific routes first. Other requests get a 404.
	 *
	 * The body of a response is written in the file a download streams to.
	 *
	 * @param array $routes URL part => array( code, body (array or string) ).
	 */
	private function mock_http( array $routes, ?string &$streamed_file = null ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $routes, &$streamed_file ) {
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
					$streamed_file = $args['filename'];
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
	 * Fakes the requests made to get a repository, its manifest and its latest release.
	 *
	 * @param string $full_name Repository full name.
	 * @param array  $manifest  The manifest of the repository.
	 * @param array  $asset     Optional. The release asset. By default, the `<repo>.zip` asset.
	 */
	private function mock_repository( string $full_name, array $manifest, ?array $asset = null ): void {
		$slug = explode( '/', $full_name )[1];

		if ( null === $asset ) {
			$asset = array(
				'name'                 => $slug . '.zip',
				'browser_download_url' => "https://github.com/{$full_name}/releases/download/1.2.0/{$slug}.zip",
				'digest'               => 'sha256:' . str_repeat( 'a', 64 ),
			);
		}

		$this->mock_http(
			array(
				'/contents/retraceur/manifest.json' => array( 200, array( 'content' => base64_encode( wp_json_encode( $manifest ) ) ) ),
				'/releases/latest'                  => array(
					200,
					array(
						'tag_name' => 'v1.2.0',
						'assets'   => array( $asset ),
					),
				),
				'/repos/' . $full_name              => array(
					200,
					array(
						'name'      => $slug,
						'full_name' => $full_name,
					),
				),
			)
		);
	}

	/*
	 * Full names.
	 */

	public static function data_full_names_validity(): array {
		return array(
			'simple'                  => array( 'owner/repo', true ),
			'dots, dashes, underscore' => array( 'Owner_1/my-repo.theme', true ),
			'empty'                   => array( '', false ),
			'owner only'              => array( 'owner', false ),
			'too many segments'       => array( 'owner/repo/extra', false ),
			'parent directory'        => array( '../repo', false ),
			'dots only repository'    => array( 'owner/..', false ),
			'dots only owner'         => array( './repo', false ),
			'space'                   => array( 'owner/my repo', false ),
			'trailing new line'       => array( "owner/repo\n", false ),
			'query string'            => array( 'owner/repo?x=1', false ),
			'not a string'            => array( array( 'owner/repo' ), false ),
			'null'                    => array( null, false ),
		);
	}

	/**
	 * @covers ::retraceur_discovery_is_valid_full_name
	 */
	#[DataProvider( 'data_full_names_validity' )]
	public function test_is_valid_full_name( $full_name, bool $expected ): void {
		$this->assertSame( $expected, retraceur_discovery_is_valid_full_name( $full_name ) );
	}

	/*
	 * Dependencies.
	 */

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	public function test_sanitize_dependencies_needs_an_array(): void {
		$this->assertSame( array(), retraceur_discovery_sanitize_dependencies( 'owner/repo', 'plugin' ) );
		$this->assertSame( array(), retraceur_discovery_sanitize_dependencies( null, 'plugin' ) );
		$this->assertSame( array(), retraceur_discovery_sanitize_dependencies( array(), 'plugin' ) );
	}

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	public function test_sanitize_dependencies_returns_the_type_the_repository_and_the_version(): void {
		$this->assertSame(
			array(
				array(
					'type'    => 'plugin',
					'repo'    => 'owner/one',
					'version' => '>=1.2.0',
				),
				array(
					'type'    => 'block',
					'repo'    => 'owner/two',
					'version' => '*',
				),
			),
			retraceur_discovery_sanitize_dependencies(
				array(
					array(
						'type'    => 'plugin',
						'repo'    => 'owner/one',
						'version' => '>=1.2.0',
					),
					array(
						'type' => 'block',
						'repo' => 'owner/two',
					),
				),
				'plugin'
			)
		);
	}

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	public function test_sanitize_dependencies_defaults_an_empty_version_to_any_version(): void {
		$dependencies = retraceur_discovery_sanitize_dependencies(
			array(
				array(
					'type'    => 'plugin',
					'repo'    => 'owner/one',
					'version' => '  ',
				),
			),
			'plugin'
		);

		$this->assertSame( '*', $dependencies[0]['version'] );
	}

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	public function test_sanitize_dependencies_sanitizes_the_values(): void {
		$dependencies = retraceur_discovery_sanitize_dependencies(
			array(
				array(
					'type'    => 'plugin',
					'repo'    => 'owner/one',
					'version' => '<b>1.0.0</b>',
				),
			),
			'plugin'
		);

		$this->assertSame( '1.0.0', $dependencies[0]['version'] );
	}

	public static function data_invalid_dependencies(): array {
		return array(
			'not an array'          => array( 'owner/repo' ),
			'no type'               => array( array( 'repo' => 'owner/repo' ) ),
			'unknown type'          => array(
				array(
					'type' => 'library',
					'repo' => 'owner/repo',
				),
			),
			'no repository'         => array( array( 'type' => 'plugin' ) ),
			'invalid repository'    => array(
				array(
					'type' => 'plugin',
					'repo' => '../repo',
				),
			),
			'repository as an array' => array(
				array(
					'type' => 'plugin',
					'repo' => array( 'owner/repo' ),
				),
			),
		);
	}

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	#[DataProvider( 'data_invalid_dependencies' )]
	public function test_sanitize_dependencies_ignores_the_invalid_entries( $invalid ): void {
		$valid = array(
			'type' => 'plugin',
			'repo' => 'owner/valid',
		);

		$dependencies = retraceur_discovery_sanitize_dependencies( array( $invalid, $valid ), 'plugin' );

		$this->assertCount( 1, $dependencies );
		$this->assertSame( 'owner/valid', $dependencies[0]['repo'] );
	}

	public static function data_manifest_types(): array {
		return array(
			'theme'   => array( 'theme', 1 ),
			'plugin'  => array( 'plugin', 0 ),
			'block'   => array( 'block', 0 ),
			'unknown' => array( '', 0 ),
		);
	}

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	#[DataProvider( 'data_manifest_types' )]
	public function test_sanitize_dependencies_only_accepts_a_parent_theme_for_a_theme( string $manifest_type, int $expected_count ): void {
		$dependencies = retraceur_discovery_sanitize_dependencies(
			array(
				array(
					'type' => 'theme',
					'repo' => 'owner/parent-theme',
				),
			),
			$manifest_type
		);

		$this->assertCount( $expected_count, $dependencies );
	}

	/**
	 * @covers ::retraceur_discovery_sanitize_dependencies
	 */
	public function test_sanitize_dependencies_only_keeps_the_first_parent_theme(): void {
		$dependencies = retraceur_discovery_sanitize_dependencies(
			array(
				array(
					'type' => 'theme',
					'repo' => 'owner/parent-theme',
				),
				array(
					'type' => 'plugin',
					'repo' => 'owner/plugin',
				),
				array(
					'type' => 'theme',
					'repo' => 'owner/other-parent-theme',
				),
			),
			'theme'
		);

		$this->assertSame(
			array( 'owner/parent-theme', 'owner/plugin' ),
			wp_list_pluck( $dependencies, 'repo' )
		);
	}

	/*
	 * Versions.
	 */

	public static function data_version_constraints(): array {
		return array(
			'a bare version is a minimum'          => array( '1.2.0', '1.0.0', true ),
			'a bare version, too old'              => array( '0.9.0', '1.0.0', false ),
			'the same version'                     => array( '1.0.0', '1.0.0', true ),
			'greater or equal'                     => array( '1.2.0', '>=1.0.0', true ),
			'greater or equal, too old'            => array( '0.9.9', '>=1.0.0', false ),
			'greater'                              => array( '1.0.1', '>1.0.0', true ),
			'greater, same version'                => array( '1.0.0', '>1.0.0', false ),
			'lower or equal'                       => array( '1.0.0', '<=1.0.0', true ),
			'lower'                                => array( '1.2.0', '<1.2.0', false ),
			'equal'                                => array( '1.2.0', '=1.2.0', true ),
			'equal, other version'                 => array( '1.2.1', '=1.2.0', false ),
			'operator followed by a space'         => array( '1.2.0', '>= 1.0.0', true ),
			'caret range'                          => array( '1.9.9', '^1.0.0', true ),
			'caret range, next major'              => array( '2.0.0', '^1.0.0', false ),
			'caret range, too old'                 => array( '0.9.0', '^1.0.0', false ),
			'caret range of a 0.x version'         => array( '0.2.5', '^0.2.1', true ),
			'caret range of a 0.x version, next'   => array( '0.3.0', '^0.2.1', false ),
			'caret range of a 0.0.x version'       => array( '0.0.4', '^0.0.3', false ),
			'any version'                          => array( '1.0.0', '*', true ),
			'no constraint'                        => array( '1.0.0', '', true ),
			'a leading v is ignored (version)'     => array( 'v1.2.0', '^1.0.0', true ),
			'a leading v is ignored (constraint)'  => array( '1.2.0', '>=v1.0.0', true ),
			'a short version is padded'            => array( '1.0', '1.0.0', true ),
			'a pre-release is lower'               => array( '1.0.0-beta1', '1.0.0', false ),
			'an invalid version'                   => array( 'latest', '1.0.0', false ),
			'an empty version'                     => array( '', '1.0.0', false ),
			'an invalid constraint'                => array( '1.0.0', '>=banana', false ),
			'an invalid caret range'               => array( '1.0.0', '^banana', false ),
		);
	}

	/**
	 * @covers ::retraceur_discovery_version_satisfies
	 */
	#[DataProvider( 'data_version_constraints' )]
	public function test_version_satisfies( string $version, string $constraint, bool $expected ): void {
		$this->assertSame( $expected, retraceur_discovery_version_satisfies( $version, $constraint ) );
	}

	/*
	 * Release assets.
	 */

	/**
	 * @covers ::retraceur_discovery_get_release_asset
	 */
	public function test_get_release_asset_returns_the_package_named_after_the_repository(): void {
		$release = array(
			'assets' => array(
				array(
					'name'                 => 'source.zip',
					'browser_download_url' => 'https://github.com/owner/repo/releases/download/1.0.0/source.zip',
					'digest'               => 'sha256:' . str_repeat( 'b', 64 ),
				),
				array(
					'name'                 => 'repo.zip',
					'browser_download_url' => 'https://github.com/owner/repo/releases/download/1.0.0/repo.zip',
					'digest'               => 'sha256:' . str_repeat( 'a', 64 ),
				),
			),
		);

		$this->assertSame(
			array(
				'download_url' => 'https://github.com/owner/repo/releases/download/1.0.0/repo.zip',
				'digest'       => 'sha256:' . str_repeat( 'a', 64 ),
			),
			retraceur_discovery_get_release_asset( 'owner/repo', $release )
		);
	}

	public static function data_releases_without_a_package(): array {
		return array(
			'no release'          => array( array() ),
			'not an array'        => array( null ),
			'no assets'           => array( array( 'tag_name' => '1.0.0' ) ),
			'no matching asset'   => array( array( 'assets' => array( array( 'name' => 'other.zip' ) ) ) ),
			'an asset without a name' => array( array( 'assets' => array( array( 'digest' => 'sha256:abc' ) ) ) ),
		);
	}

	/**
	 * @covers ::retraceur_discovery_get_release_asset
	 */
	#[DataProvider( 'data_releases_without_a_package' )]
	public function test_get_release_asset_is_empty_without_a_matching_asset( $release ): void {
		$this->assertSame(
			array(
				'download_url' => '',
				'digest'       => '',
			),
			retraceur_discovery_get_release_asset( 'owner/repo', $release )
		);
	}

	/**
	 * @covers ::retraceur_discovery_get_release_asset
	 */
	public function test_get_release_asset_has_an_empty_digest_when_the_asset_has_none(): void {
		$release = array(
			'assets' => array(
				array(
					'name'                 => 'repo.zip',
					'browser_download_url' => 'https://github.com/owner/repo/releases/download/1.0.0/repo.zip',
				),
			),
		);

		$this->assertSame( '', retraceur_discovery_get_release_asset( 'owner/repo', $release )['digest'] );
	}

	/*
	 * Package resolution.
	 */

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_returns_the_package_of_the_latest_release(): void {
		$this->mock_repository( 'owner/parent-theme', array( 'type' => 'theme' ) );

		$package = retraceur_discovery_resolve_package( 'owner/parent-theme', 'theme' );

		$this->assertIsObject( $package );
		$this->assertSame( 'parent-theme', $package->slug );
		$this->assertSame( 'parent-theme', $package->name );
		$this->assertSame( 'owner/parent-theme', $package->full_name );
		$this->assertSame( 'v1.2.0', $package->version );
		$this->assertSame( 'https://github.com/owner/parent-theme/releases/download/1.2.0/parent-theme.zip', $package->download_link );
		$this->assertSame( 'sha256:' . str_repeat( 'a', 64 ), $package->digest );
		$this->assertSame( 'theme', $package->manifest['type'] );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_does_not_check_the_type_by_default(): void {
		$this->mock_repository( 'owner/some-plugin', array( 'type' => 'plugin' ) );

		$this->assertIsObject( retraceur_discovery_resolve_package( 'owner/some-plugin' ) );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_refuses_an_invalid_repository_name_without_any_request(): void {
		$this->mock_http( array() );

		$result = retraceur_discovery_resolve_package( '../parent-theme', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_discovery_invalid_repository', $result->get_error_code() );
		$this->assertSame( array(), $this->requested_urls );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_refuses_a_repository_of_another_type(): void {
		$this->mock_repository( 'owner/some-plugin', array( 'type' => 'plugin' ) );

		$result = retraceur_discovery_resolve_package( 'owner/some-plugin', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_discovery_type_mismatch', $result->get_error_code() );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_refuses_a_repository_without_manifest(): void {
		$this->mock_http(
			array(
				'/releases/latest'  => array( 200, array( 'tag_name' => '1.0.0' ) ),
				'/repos/owner/repo' => array( 200, array( 'name' => 'repo' ) ),
			)
		);

		$result = retraceur_discovery_resolve_package( 'owner/repo', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_discovery_type_mismatch', $result->get_error_code() );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_needs_a_release(): void {
		$this->mock_http(
			array(
				'/contents/retraceur/manifest.json' => array( 200, array( 'content' => base64_encode( wp_json_encode( array( 'type' => 'theme' ) ) ) ) ),
				'/releases/latest'                  => array( 404, array( 'message' => 'Not Found' ) ),
				'/repos/owner/repo'                 => array( 200, array( 'name' => 'repo' ) ),
			)
		);

		$result = retraceur_discovery_resolve_package( 'owner/repo', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_discovery_no_release', $result->get_error_code() );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_needs_a_package(): void {
		$this->mock_repository(
			'owner/repo',
			array( 'type' => 'theme' ),
			array( 'name' => 'source.zip' )
		);

		$result = retraceur_discovery_resolve_package( 'owner/repo', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_discovery_no_package', $result->get_error_code() );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_refuses_a_package_without_digest(): void {
		$this->mock_repository(
			'owner/repo',
			array( 'type' => 'theme' ),
			array(
				'name'                 => 'repo.zip',
				'browser_download_url' => 'https://github.com/owner/repo/releases/download/1.2.0/repo.zip',
			)
		);

		$result = retraceur_discovery_resolve_package( 'owner/repo', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_discovery_no_package', $result->get_error_code() );
	}

	/**
	 * @covers ::retraceur_discovery_resolve_package
	 */
	public function test_resolve_package_returns_the_provider_error(): void {
		$this->mock_http( array() );

		$result = retraceur_discovery_resolve_package( 'owner/unknown', 'theme' );

		$this->assertTrue( is_wp_error( $result ) );
	}

	/*
	 * Package download.
	 */

	/**
	 * @covers ::retraceur_discovery_download_package
	 */
	public function test_download_package_needs_a_digest(): void {
		$this->mock_http( array() );

		$result = retraceur_discovery_download_package( 'https://github.com/owner/repo/releases/download/1.0.0/repo.zip', '' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'rest_retraceur_discovery_required_param', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->requested_urls, 'Nothing should be downloaded.' );
	}

	/**
	 * @covers ::retraceur_discovery_download_package
	 */
	public function test_download_package_refuses_an_invalid_digest_format(): void {
		$this->mock_http( array() );

		$result = retraceur_discovery_download_package( 'https://github.com/owner/repo/releases/download/1.0.0/repo.zip', 'md5:abc' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_install_invalid_digest', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->requested_urls, 'Nothing should be downloaded.' );
	}

	/**
	 * @covers ::retraceur_discovery_download_package
	 */
	public function test_download_package_returns_the_checked_file(): void {
		$url = 'https://github.com/owner/repo/releases/download/1.0.0/repo.zip';

		$this->mock_http( array( '/releases/download/' => array( 200, 'package content' ) ) );

		$file = retraceur_discovery_download_package( $url, 'sha256:' . hash( 'sha256', 'package content' ) );

		$this->assertIsString( $file );
		$this->assertFileExists( $file );
		$this->assertSame( 'package content', file_get_contents( $file ) );
		$this->assertSame( array( $url ), $this->requested_urls );

		wp_delete_file( $file );
	}

	/**
	 * @covers ::retraceur_discovery_download_package
	 */
	public function test_download_package_deletes_a_file_which_does_not_match_the_digest(): void {
		$streamed_file = null;

		$this->mock_http( array( '/releases/download/' => array( 200, 'tampered content' ) ), $streamed_file );

		$result = retraceur_discovery_download_package(
			'https://github.com/owner/repo/releases/download/1.0.0/repo.zip',
			'sha256:' . hash( 'sha256', 'package content' )
		);

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_install_digest_mismatch', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertNotNull( $streamed_file );
		$this->assertFileDoesNotExist( $streamed_file );
	}

	/**
	 * @covers ::retraceur_discovery_download_package
	 */
	public function test_download_package_returns_the_download_error(): void {
		$this->mock_http( array() );

		$result = retraceur_discovery_download_package(
			'https://github.com/owner/repo/releases/download/1.0.0/repo.zip',
			'sha256:' . hash( 'sha256', 'package content' )
		);

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 500, $result->get_error_data()['status'] );
	}

	/*
	 * Parent theme declared by a theme.
	 */

	private function get_child_theme( string $stylesheet ): WP_Theme {
		return new WP_Theme( $stylesheet, DIR_TESTDATA . '/discovery-child-themes' );
	}

	/**
	 * @covers ::retraceur_discovery_get_parent_theme_dependency
	 */
	public function test_parent_theme_dependency_is_read_from_the_manifest_of_the_theme(): void {
		$this->assertSame(
			array(
				'type'    => 'theme',
				'repo'    => 'owner/parent-theme',
				'version' => '^1.0.0',
			),
			retraceur_discovery_get_parent_theme_dependency( $this->get_child_theme( 'child-theme' ) )
		);
	}

	/**
	 * @covers ::retraceur_discovery_get_parent_theme_dependency
	 */
	public function test_parent_theme_dependency_is_read_without_any_request(): void {
		$this->mock_http( array() );

		retraceur_discovery_get_parent_theme_dependency( $this->get_child_theme( 'child-theme' ) );

		$this->assertSame( array(), $this->requested_urls );
	}

	public static function data_themes_without_a_parent_dependency(): array {
		return array(
			'no manifest'                   => array( 'child-no-manifest' ),
			'a manifest which is not a theme' => array( 'child-plugin-manifest' ),
			'an invalid manifest'           => array( 'child-invalid-manifest' ),
		);
	}

	/**
	 * @covers ::retraceur_discovery_get_parent_theme_dependency
	 */
	#[DataProvider( 'data_themes_without_a_parent_dependency' )]
	public function test_parent_theme_dependency_is_null_when_the_theme_does_not_declare_one( string $stylesheet ): void {
		$this->assertNull( retraceur_discovery_get_parent_theme_dependency( $this->get_child_theme( $stylesheet ) ) );
	}
}
