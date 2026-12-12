<?php
/**
 * Tests for the check of the packages of themes: only block themes can be installed.
 */

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'themes' )]
#[CoversMethod( Theme_Upgrader::class, 'check_block_theme' )]
final class retraceurThemeBlockPackage extends TestCase {

	/**
	 * Package directories created by the tests.
	 *
	 * @var string[]
	 */
	private array $directories = array();

	private $original_filesystem = null;

	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		// The check only needs to know where the content directory is.
		$this->original_filesystem = $GLOBALS['wp_filesystem'] ?? null;
		$GLOBALS['wp_filesystem'] = new class() {
			public function wp_content_dir() {
				return trailingslashit( WP_CONTENT_DIR );
			}
		};
	}

	protected function tearDown(): void {
		foreach ( $this->directories as $directory ) {
			$this->delete_directory( $directory );
		}

		$this->directories = array();

		if ( null === $this->original_filesystem ) {
			unset( $GLOBALS['wp_filesystem'] );
		} else {
			$GLOBALS['wp_filesystem'] = $this->original_filesystem;
		}

		parent::tearDown();
	}

	/*
	 * Helpers.
	 */

	/**
	 * Creates the directory of a package.
	 *
	 * @param string[] $files Relative path => content.
	 * @return string The package directory, with a trailing slash.
	 */
	private function create_package( array $files ): string {
		$directory = trailingslashit( sys_get_temp_dir() ) . 'retraceur-package-' . wp_generate_password( 8, false );

		foreach ( $files as $path => $content ) {
			wp_mkdir_p( dirname( "{$directory}/{$path}" ) );
			file_put_contents( "{$directory}/{$path}", $content );
		}

		$this->directories[] = $directory;

		return trailingslashit( $directory );
	}

	private function delete_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $directory );
	}

	private function get_upgrader(): Theme_Upgrader {
		$upgrader = new Theme_Upgrader( new WP_Upgrader_Skin() );
		$upgrader->init();
		$upgrader->install_strings();

		return $upgrader;
	}

	/*
	 * Tests.
	 */

	public function test_a_block_theme_package_is_accepted(): void {
		$source = $this->create_package(
			array(
				'style.css'            => "/*\nTheme Name: Block\n*/",
				'templates/index.html' => '<!-- wp:post-content /-->',
			)
		);

		$this->assertSame( $source, $this->get_upgrader()->check_block_theme( $source ) );
	}

	public function test_a_package_with_the_deprecated_block_templates_directory_is_accepted(): void {
		$source = $this->create_package(
			array(
				'style.css'                  => "/*\nTheme Name: Block\n*/",
				'block-templates/index.html' => '<!-- wp:post-content /-->',
			)
		);

		$this->assertSame( $source, $this->get_upgrader()->check_block_theme( $source ) );
	}

	public function test_a_classic_theme_package_is_refused(): void {
		$source = $this->create_package(
			array(
				'style.css' => "/*\nTheme Name: Classic\n*/",
				'index.php' => '<?php // Silence is golden.',
			)
		);

		$result = $this->get_upgrader()->check_block_theme( $source );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'incompatible_archive_theme_not_block', $result->get_error_code() );
		$this->assertStringContainsString( 'templates/index.html', $result->get_error_data() );
	}

	public function test_a_theme_json_file_alone_does_not_make_a_block_theme(): void {
		$source = $this->create_package(
			array(
				'style.css'  => "/*\nTheme Name: Classic\n*/",
				'index.php'  => '<?php // Silence is golden.',
				'theme.json' => '{"version":3}',
			)
		);

		$result = $this->get_upgrader()->check_block_theme( $source );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'incompatible_archive_theme_not_block', $result->get_error_code() );
	}

	public function test_a_child_theme_package_is_not_checked(): void {
		$source = $this->create_package(
			array(
				'style.css' => "/*\nTheme Name: Child\nTemplate: parent-theme\n*/",
			)
		);

		$this->assertSame( $source, $this->get_upgrader()->check_block_theme( $source ) );
	}

	public function test_a_package_without_stylesheet_is_left_to_the_package_check(): void {
		$source = $this->create_package( array( 'index.php' => '<?php // Silence is golden.' ) );

		$this->assertSame( $source, $this->get_upgrader()->check_block_theme( $source ) );
	}

	public function test_an_error_is_passed_through(): void {
		$error = new WP_Error( 'previous_error', 'A previous check failed.' );

		$this->assertSame( $error, $this->get_upgrader()->check_block_theme( $error ) );
	}
}
