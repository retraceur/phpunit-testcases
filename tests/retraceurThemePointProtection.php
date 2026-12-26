<?php
/**
 * Tests for the protection of the Point theme against deletion.
 *
 * Needs the bundled Point theme.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'themes' )]
#[CoversFunction( 'retraceur_is_theme_deletion_protected' )]
#[CoversFunction( 'delete_theme' )]
final class retraceurThemePointProtection extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/theme.php';
	}

	public function test_only_point_is_protected(): void {
		$this->assertTrue( retraceur_is_theme_deletion_protected( 'point' ) );
		$this->assertFalse( retraceur_is_theme_deletion_protected( 'another-theme' ) );
	}

	public function test_point_cannot_be_deleted(): void {
		$result = delete_theme( 'point' );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'retraceur_theme_deletion_protected', $result->get_error_code() );
		$this->assertTrue( wp_get_theme( 'point' )->exists() );
	}
}
