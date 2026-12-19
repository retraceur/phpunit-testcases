<?php
/**
 * Tests for the Update API of the themes hosted on GitHub.
 *
 * Needs the fixtures of `data/discovery-themes`:
 * - `github-theme` (1.0.0) declares its repository with the `GitHub Theme URI` header,
 * - `plain-theme` (1.0.0) only has a `Theme URI` header pointing to github.com.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
#[CoversFunction( 'retraceur_get_latest_stable_release' )]
#[CoversFunction( 'retraceur_get_repository_update' )]
#[CoversFunction( 'wp_update_themes' )]
final class retraceurThemeUpdates extends TestCase {

	/**
	 * URLs requested through the HTTP API.
	 *
	 * @var string[]
	 */
	private array $requested_urls = array();

	private array $original_theme_directories = array();

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/discovery.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	protected function setUp(): void {
		parent::setUp();

		$this->requested_urls = array();

		$this->original_theme_directories = $GLOBALS['wp_theme_directories'] ?? array( WP_CONTENT_DIR . '/themes' );
		$this->set_theme_directories( array( DIR_TESTDATA . '/discovery-themes' ) );

		retraceur_discovery_flush_installed_map();
		delete_site_transient( 'update_themes' );
	}

	protected function tearDown(): void {
		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;

		wp_clean_themes_cache( false );
		unset( $GLOBALS['wp_themes'] );

		parent::tearDown();
	}

	/*
	 * Helpers.
	 */

	private function set_theme_directories( array $directories ): void {
		$GLOBALS['wp_theme_directories'] = array_merge( array( WP_CONTENT_DIR . '/themes' ), $directories );

		wp_clean_themes_cache( false );
		unset( $GLOBALS['wp_themes'] );
	}

	/**
	 * Builds the `releases.atom` feed of a repository.
	 *
	 * Entries are dated from the newest to the oldest, in the order of the tags.
	 *
	 * @param string   $owner_repo The GitHub full name of the repository.
	 * @param string[] $tags       The release tags, newest first.
	 * @param string[] $notes      Optional. The HTML release notes, keyed by tag.
	 */
	private function get_atom( string $owner_repo, array $tags, array $notes = array() ): string {
		$entries = '';

		foreach ( $tags as $index => $tag ) {
			$content = '';

			if ( isset( $notes[ $tag ] ) ) {
				$content = '<content type="html">' . htmlspecialchars( $notes[ $tag ], ENT_XML1 ) . '</content>';
			}

			$entries .= sprintf(
				'<entry><id>tag:github.com,2008:Repository/123/%1$s</id><updated>2026-12-%2$02dT10:00:00Z</updated><link rel="alternate" type="text/html" href="https://github.com/%3$s/releases/tag/%1$s"/><title>%1$s</title>%4$s</entry>',
				$tag,
				20 - $index,
				$owner_repo,
				$content
			);
		}

		return sprintf(
			'<?xml version="1.0" encoding="UTF-8"?><feed xmlns="http://www.w3.org/2005/Atom"><id>tag:github.com,2008:/%1$s/releases</id><title>Release notes from %1$s</title><updated>2026-12-20T10:00:00Z</updated>%2$s</feed>',
			$owner_repo,
			$entries
		);
	}

	/**
	 * Fakes the HTTP API: the first route whose key is found in the URL answers.
	 * Other requests get a 404.
	 *
	 * @param array $routes URL part => array( code, body ).
	 */
	private function mock_http( array $routes ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $routes ) {
				$this->requested_urls[] = $url;

				$code = 404;
				$body = '';

				foreach ( $routes as $url_part => $response ) {
					if ( str_contains( $url, $url_part ) ) {
						$code = $response[0];
						$body = $response[1];
						break;
					}
				}

				return array(
					'headers'  => array( 'content-type' => 'application/atom+xml' ),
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

	/**
	 * Fakes the releases feed of a repository.
	 *
	 * @param string   $owner_repo The GitHub full name of the repository.
	 * @param string[] $tags       The release tags, newest first.
	 * @param string[] $notes      Optional. The HTML release notes, keyed by tag.
	 * @return array The route to use with `mock_http()`.
	 */
	private function get_feed_route( string $owner_repo, array $tags, array $notes = array() ): array {
		return array( "github.com/{$owner_repo}/releases.atom" => array( 200, $this->get_atom( $owner_repo, $tags, $notes ) ) );
	}

	private function count_requests( string $url_part ): int {
		return count(
			array_filter(
				$this->requested_urls,
				static fn( $url ) => str_contains( $url, $url_part )
			)
		);
	}

	/*
	 * retraceur_get_latest_stable_release().
	 */

	public function test_latest_stable_release_skips_pre_releases() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v2.0.0-beta1', 'v1.2.0', '1.1.0' ) ) );

		$release = retraceur_get_latest_stable_release( 'owner/github-theme' );

		$this->assertIsArray( $release );
		$this->assertSame( 'v1.2.0', $release['tag'] );
		$this->assertSame( '1.2.0', $release['version'] );
		$this->assertStringEndsWith( '/owner/github-theme/releases/tag/v1.2.0', $release['url'] );
		$this->assertSame( '', $release['description'] );
	}

	public function test_latest_stable_release_provides_the_release_note() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ), array( 'v1.2.0' => '<p>Tested up to Retraceur: 5.0.0</p>' ) ) );

		$release = retraceur_get_latest_stable_release( 'owner/github-theme' );

		$this->assertStringContainsString( 'Tested up to Retraceur: 5.0.0', $release['description'] );
	}

	public function test_latest_stable_release_is_false_when_there_are_only_pre_releases() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( '2.0.0-rc1', 'v1.0.0-beta1' ) ) );

		$this->assertFalse( retraceur_get_latest_stable_release( 'owner/github-theme' ) );
	}

	public function test_latest_stable_release_is_false_when_the_feed_is_not_available() {
		$this->mock_http( array() );

		$this->assertFalse( retraceur_get_latest_stable_release( 'owner/github-theme' ) );
	}

	/*
	 * retraceur_get_repository_update().
	 */

	public function test_repository_update_of_a_theme() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ) ) );

		$update = retraceur_get_repository_update(
			'owner/github-theme',
			'theme',
			'github-theme',
			array(
				'RequiresPHP' => '8.1',
				'RequiresR'   => '5.0.0',
				'RequiresWP'  => '7.0',
			)
		);

		$this->assertSame(
			array(
				'id'           => 'owner/github-theme',
				'slug'         => 'github-theme',
				'theme'        => 'github-theme',
				'version'      => '1.2.0',
				'package'      => 'https://github.com/owner/github-theme/releases/download/v1.2.0/github-theme.zip',
				'url'          => 'https://github.com/owner/github-theme/releases/tag/v1.2.0',
				'requires_php' => '8.1',
				'requires_r'   => '5.0.0',
				'requires'     => '7.0',
				'tested'       => '',
			),
			$update
		);
	}

	public function test_repository_update_of_a_theme_has_the_version_tested_by_its_author() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ), array( 'v1.2.0' => '<p><strong>Tested up to Retraceur:</strong> 5.0.0</p>' ) ) );

		$update = retraceur_get_repository_update( 'owner/github-theme', 'theme', 'github-theme' );

		$this->assertSame( '5.0.0', $update['tested'] );
	}

	public function test_repository_update_of_a_plugin_has_the_version_tested_by_its_author() {
		$this->mock_http( $this->get_feed_route( 'owner/my-plugin', array( '1.2.0' ), array( '1.2.0' => "<p>Fixes.<br>\nTested up to Retraceur: 5.0.0</p>" ) ) );

		$update = retraceur_get_repository_update( 'owner/my-plugin', 'plugin', 'my-plugin/my-plugin.php' );

		$this->assertSame( '5.0.0', $update['tested'] );
	}

	public function test_repository_update_ignores_an_invalid_tested_version() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ), array( 'v1.2.0' => '<p>Tested up to Retraceur: the latest</p>' ) ) );

		$update = retraceur_get_repository_update( 'owner/github-theme', 'theme', 'github-theme' );

		$this->assertSame( '', $update['tested'] );
	}

	public function test_repository_update_of_a_plugin_uses_the_directory_as_slug() {
		$this->mock_http( $this->get_feed_route( 'owner/my-plugin', array( '1.2.0' ) ) );

		$update = retraceur_get_repository_update( 'owner/my-plugin', 'plugin', 'my-plugin/my-plugin.php' );

		$this->assertSame( 'my-plugin', $update['slug'] );
		$this->assertSame( 'my-plugin/my-plugin.php', $update['plugin'] );
		$this->assertArrayNotHasKey( 'theme', $update );
		$this->assertSame( 'https://github.com/owner/my-plugin/releases/download/1.2.0/my-plugin.zip', $update['package'] );
		$this->assertSame( '', $update['requires_php'] );
	}

	public function test_repository_update_is_false_without_stable_release() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( '1.0.0-beta1' ) ) );

		$this->assertFalse( retraceur_get_repository_update( 'owner/github-theme', 'theme', 'github-theme' ) );
	}

	/*
	 * wp_update_themes().
	 */

	public function test_update_themes_offers_a_newer_release() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0', '1.0.0' ) ) );

		wp_update_themes();

		$transient = get_site_transient( 'update_themes' );

		$this->assertIsObject( $transient );
		$this->assertArrayHasKey( 'github-theme', $transient->response );
		$this->assertArrayNotHasKey( 'github-theme', $transient->no_update );
		$this->assertSame( '1.0.0', $transient->checked['github-theme'] );

		// Themes updates are arrays, as expected by the updater and the Updates screen.
		$update = $transient->response['github-theme'];

		$this->assertIsArray( $update );
		$this->assertSame( 'github-theme', $update['theme'] );
		$this->assertSame( '1.2.0', $update['new_version'] );
		$this->assertSame( 'https://github.com/owner/github-theme/releases/download/v1.2.0/github-theme.zip', $update['package'] );
		$this->assertSame( 'https://github.com/owner/github-theme/releases/tag/v1.2.0', $update['url'] );
	}

	public function test_update_themes_keeps_the_version_tested_by_the_author() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ), array( 'v1.2.0' => '<p>Tested up to Retraceur: 5.0.0</p>' ) ) );

		wp_update_themes();

		$transient = get_site_transient( 'update_themes' );

		$this->assertSame( '5.0.0', $transient->response['github-theme']['tested'] );
		$this->assertSame( '5.0.0', get_theme_updates()['github-theme']->update['tested'] );
	}

	public function test_update_themes_resolves_the_repository_from_the_theme_uri_header() {
		$this->mock_http( $this->get_feed_route( 'owner/plain-theme', array( '1.1.0' ) ) );

		wp_update_themes();

		$transient = get_site_transient( 'update_themes' );

		$this->assertArrayHasKey( 'plain-theme', $transient->response );
		$this->assertSame( '1.1.0', $transient->response['plain-theme']['new_version'] );
	}

	public function test_update_themes_does_not_offer_the_installed_version() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.0.0' ) ) );

		wp_update_themes();

		$transient = get_site_transient( 'update_themes' );

		$this->assertArrayNotHasKey( 'github-theme', $transient->response );
		$this->assertArrayHasKey( 'github-theme', $transient->no_update );
	}

	public function test_update_themes_ignores_pre_releases() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.1.0-rc1', '1.0.0' ) ) );

		wp_update_themes();

		$transient = get_site_transient( 'update_themes' );

		$this->assertArrayNotHasKey( 'github-theme', $transient->response );
		$this->assertSame( '1.0.0', $transient->no_update['github-theme']['new_version'] );
	}

	public function test_update_themes_does_not_offer_anything_when_the_feed_is_not_available() {
		$this->mock_http( array() );

		wp_update_themes();

		$transient = get_site_transient( 'update_themes' );

		$this->assertArrayNotHasKey( 'github-theme', $transient->response );
		$this->assertArrayNotHasKey( 'github-theme', $transient->no_update );
	}

	public function test_update_themes_requests_the_feed_of_a_theme_only_once() {
		$this->mock_http(
			array_merge(
				$this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ) ),
				$this->get_feed_route( 'owner/plain-theme', array( '1.1.0' ) )
			)
		);

		wp_update_themes();

		$this->assertSame( 1, $this->count_requests( 'owner/github-theme/releases.atom' ) );
		$this->assertSame( 1, $this->count_requests( 'owner/plain-theme/releases.atom' ) );
	}

	public function test_update_themes_reuses_the_cache_when_nothing_changed() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ) ) );

		wp_update_themes();
		$requests = count( $this->requested_urls );

		wp_update_themes();

		$this->assertSame( $requests, count( $this->requested_urls ) );
	}

	public function test_update_themes_does_nothing_while_installing() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ) ) );

		wp_installing( true );
		wp_update_themes();
		wp_installing( false );

		$this->assertSame( array(), $this->requested_urls );
		$this->assertFalse( get_site_transient( 'update_themes' ) );
	}

	public function test_get_theme_updates_returns_themes_with_an_update() {
		$this->mock_http( $this->get_feed_route( 'owner/github-theme', array( 'v1.2.0' ) ) );

		wp_update_themes();

		$updates = get_theme_updates();

		$this->assertArrayHasKey( 'github-theme', $updates );
		$this->assertInstanceOf( WP_Theme::class, $updates['github-theme'] );
		$this->assertSame( '1.2.0', $updates['github-theme']->update['new_version'] );
	}
}
