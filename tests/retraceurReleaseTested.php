<?php
/**
 * Tests for the Retraceur version tested by the author of a plugin, a block or a theme.
 *
 * The author declares it in the release note (`Tested up to Retraceur: 5.0.0`). It is displayed on the
 * `wp-admin/update-core.php` screen.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
#[CoversFunction( 'retraceur_get_release_header' )]
#[CoversFunction( 'retraceur_get_versions_to_compare' )]
#[CoversFunction( 'retraceur_get_tested_messages' )]
final class retraceurReleaseTested extends TestCase {

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	protected function setUp(): void {
		parent::setUp();

		delete_site_transient( 'update_coeur' );
	}

	/*
	 * retraceur_get_release_header().
	 */

	public static function release_notes(): array {
		return array(
			'plain paragraph'            => array( '<p>Tested up to Retraceur: 5.0.0</p>', '5.0.0' ),
			'bold header'                => array( '<p><strong>Tested up to Retraceur:</strong> 5.0.0</p>', '5.0.0' ),
			'after a line break'         => array( "<p>Bug fixes.<br>\nTested up to Retraceur: 5.0.1</p>", '5.0.1' ),
			'list item'                  => array( '<ul><li>Tested up to Retraceur: 4.7.0</li></ul>', '4.7.0' ),
			'case and spaces'            => array( '<p>tested UP TO RETRACEUR: 5.0</p>', '5.0' ),
			'pre-release version'        => array( '<p>Tested up to Retraceur: 5.0.0-beta1</p>', '5.0.0-beta1' ),
			'non breaking space'         => array( '<p>Tested up to Retraceur:&nbsp;5.0.0</p>', '5.0.0' ),
			'carriage returns'           => array( "<p>Tested up to Retraceur: 5.0.0</p>\r\n<p>Other</p>", '5.0.0' ),
			'first occurrence wins'      => array( '<p>Tested up to Retraceur: 5.0.0</p><p>Tested up to Retraceur: 4.0.0</p>', '5.0.0' ),
			'no header'                  => array( '<p>Bug fixes.</p>', '' ),
			'empty note'                 => array( '', '' ),
			'not a version'              => array( '<p>Tested up to Retraceur: the latest</p>', '' ),
			'text after the version'     => array( '<p>Tested up to Retraceur: 5.0.0 and more</p>', '' ),
			'header inside a sentence'   => array( '<p>Not Tested up to Retraceur: 5.0.0</p>', '' ),
			'header without a version'   => array( '<p>Tested up to Retraceur:</p>', '' ),
			'tags are not part of it'    => array( '<p>Tested up to Retraceur: <script>alert(1)</script>5.0.0</p>', '5.0.0' ),
			'without Retraceur'          => array( '<p>Tested up to: 5.0.0</p>', '' ),
			'markdown bold'              => array( '**Tested up to Retraceur:** 5.0.0', '5.0.0' ),
			'markdown bullet'            => array( '- Tested up to Retraceur: 5.0.0', '5.0.0' ),
			'markdown star'              => array( '* Tested up to Retraceur: 5.0.0', '5.0.0' ),
			'markdown quote'             => array( '> Tested up to Retraceur: 5.0.0', '5.0.0' ),
			'inline code'                => array( '`Tested up to Retraceur: 5.0.0`', '5.0.0' ),
			'underscores'                => array( '__Tested up to Retraceur__: 5.0.0', '5.0.0' ),
			'markdown CRLF'              => array( "## 5.0.0\r\n\r\nFixes.\r\n\r\nTested up to Retraceur: 5.0.0-beta1\r\n", '5.0.0-beta1' ),
			'markdown no value'          => array( 'Tested up to Retraceur: **latest**', '' ),
			'sentence in markdown'       => array( 'See Tested up to Retraceur: 5.0.0', '' ),
		);
	}

	#[DataProvider( 'release_notes' )]
	public function test_get_release_header( string $note, string $expected ) {
		$this->assertSame( $expected, retraceur_get_release_header( $note, 'Tested up to Retraceur' ) );
	}

	public function test_get_release_header_accepts_a_null_note() {
		$this->assertSame( '', retraceur_get_release_header( null, 'Tested up to Retraceur' ) );
	}

	public function test_get_release_header_looks_for_the_requested_header() {
		$note = '<p>Tested up to Retraceur: 5.0.0<br>Requires at least: 4.0.0</p>';

		$this->assertSame( '4.0.0', retraceur_get_release_header( $note, 'Requires at least' ) );
		$this->assertSame( '', retraceur_get_release_header( $note, 'Requires PHP' ) );
	}

	public function test_get_release_header_escapes_the_header_name() {
		$this->assertSame( '', retraceur_get_release_header( '<p>Tested up to Retraceur: 5.0.0</p>', '.*' ) );
	}

	/*
	 * retraceur_get_versions_to_compare().
	 */

	private function get_running_version(): string {
		return preg_replace( '/-.*$/', '', retraceur_get_version() );
	}

	private function set_core_updates( array $updates ): void {
		set_site_transient( 'update_coeur', (object) array( 'updates' => $updates ) );
	}

	public function test_tested_versions_is_the_running_version_without_core_update() {
		$this->assertSame( array( $this->get_running_version() ), retraceur_get_versions_to_compare() );
	}

	public function test_tested_versions_adds_the_available_stable_core_update() {
		$this->set_core_updates(
			array(
				array(
					'version' => '99.0.0',
					'stable'  => true,
					'date'    => time(),
				),
			)
		);

		$this->assertSame( array( $this->get_running_version(), '99.0.0' ), retraceur_get_versions_to_compare() );
	}

	public function test_tested_versions_ignores_a_pre_release_core_update() {
		$this->set_core_updates(
			array(
				array(
					'version' => '99.0.0-beta1',
					'stable'  => false,
					'date'    => time(),
				),
			)
		);

		$this->assertSame( array( $this->get_running_version() ), retraceur_get_versions_to_compare() );
	}

	public function test_tested_versions_ignores_a_core_update_having_the_running_version() {
		$this->set_core_updates(
			array(
				array(
					'version' => $this->get_running_version(),
					'stable'  => true,
					'date'    => time(),
				),
			)
		);

		$this->assertSame( array( $this->get_running_version() ), retraceur_get_versions_to_compare() );
	}

	/*
	 * retraceur_get_tested_messages().
	 */

	public function test_tested_messages_for_a_version_tested_by_the_author() {
		$messages = retraceur_get_tested_messages( array( 'tested' => '5.0.0' ), array( '5.0.0', '4.7.0' ) );

		$this->assertSame(
			'<br />' . sprintf( __( 'Compatibility with Retraceur %s: Yes (according to its author)' ), '5.0.0' ) .
			'<br />' . sprintf( __( 'Compatibility with Retraceur %s: Yes (according to its author)' ), '4.7.0' ),
			$messages
		);
	}

	public function test_tested_messages_for_a_version_the_author_did_not_test() {
		$messages = retraceur_get_tested_messages( array( 'tested' => '5.0.0' ), array( '5.0.0', '5.1.0' ) );

		$this->assertStringContainsString( sprintf( __( 'Compatibility with Retraceur %s: Yes (according to its author)' ), '5.0.0' ), $messages );
		$this->assertStringContainsString( sprintf( __( 'Compatibility with Retraceur %s: Not tested' ), '5.1.0' ), $messages );
	}

	public function test_tested_messages_without_information() {
		$expected = '<br />' . sprintf( __( 'Compatibility with Retraceur %s: No information provided' ), '5.0.0' );

		// Missing, empty (as built by the Update API) or null.
		$this->assertSame( $expected, retraceur_get_tested_messages( array(), array( '5.0.0' ) ) );
		$this->assertSame( $expected, retraceur_get_tested_messages( array( 'tested' => '' ), array( '5.0.0' ) ) );
		$this->assertSame( $expected, retraceur_get_tested_messages( array( 'tested' => null ), array( '5.0.0' ) ) );
	}

	public function test_tested_messages_accepts_an_object() {
		// Plugins updates are objects in the `update_plugins` site transient.
		$messages = retraceur_get_tested_messages( (object) array( 'tested' => '5.0.0' ), array( '5.0.0' ) );

		$this->assertStringContainsString( sprintf( __( 'Compatibility with Retraceur %s: Yes (according to its author)' ), '5.0.0' ), $messages );
	}

	public function test_tested_messages_compares_versions_as_versions() {
		$this->assertStringContainsString( sprintf( __( 'Compatibility with Retraceur %s: Not tested' ), '5.10.0' ), retraceur_get_tested_messages( array( 'tested' => '5.0.0' ), array( '5.10.0' ) ) );
		$this->assertStringContainsString( sprintf( __( 'Compatibility with Retraceur %s: Yes (according to its author)' ), '5.9.0' ), retraceur_get_tested_messages( array( 'tested' => '5.10.0' ), array( '5.9.0' ) ) );
	}

	public function test_tested_messages_without_version_is_empty() {
		$this->assertSame( '', retraceur_get_tested_messages( array( 'tested' => '5.0.0' ), array() ) );
	}
}
