<?php
/**
 * Tests for the compatibility of the updates listed on the `wp-admin/update-core.php` screen.
 */

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use Retraceur\Tests\TestCase;

#[Group( 'discovery' )]
#[CoversFunction( 'retraceur_get_update_compatibility' )]
final class retraceurUpdateCompatibility extends TestCase {

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	public function test_update_without_requirements_is_compatible() {
		$compatibility = retraceur_get_update_compatibility( array() );

		$this->assertTrue( $compatibility['compatible'] );
		$this->assertTrue( $compatibility['is_compatible'] );
		$this->assertTrue( $compatibility['compatible_php'] );
		$this->assertSame( '', $compatibility['message'] );
	}

	public function test_update_with_empty_requirements_is_compatible() {
		// The Update API fills the requirements with empty strings when headers are missing.
		$compatibility = retraceur_get_update_compatibility(
			array(
				'requires'     => '',
				'requires_r'   => '',
				'requires_php' => '',
			)
		);

		$this->assertTrue( $compatibility['compatible'] );
	}

	public function test_update_requiring_a_newer_php_is_not_compatible() {
		$compatibility = retraceur_get_update_compatibility( array( 'requires_php' => '99.0' ) );

		$this->assertFalse( $compatibility['compatible'] );
		$this->assertTrue( $compatibility['is_compatible'] );
		$this->assertFalse( $compatibility['compatible_php'] );
		$this->assertStringContainsString( __( 'This update does not work with your version of PHP.' ), $compatibility['message'] );
	}

	public function test_update_requiring_a_newer_retraceur_is_not_compatible() {
		$compatibility = retraceur_get_update_compatibility( array( 'requires_r' => '99.0.0' ) );

		$this->assertFalse( $compatibility['compatible'] );
		$this->assertFalse( $compatibility['is_compatible'] );
		$this->assertTrue( $compatibility['compatible_php'] );
		$this->assertStringContainsString( __( 'This update does not work with your version of Retraceur.' ), $compatibility['message'] );
	}

	public function test_update_requiring_a_newer_wp_is_not_compatible() {
		$compatibility = retraceur_get_update_compatibility( array( 'requires' => '99.0' ) );

		$this->assertFalse( $compatibility['compatible'] );
		$this->assertFalse( $compatibility['is_compatible'] );
	}

	public function test_update_requiring_a_newer_retraceur_and_php_is_not_compatible() {
		$compatibility = retraceur_get_update_compatibility(
			array(
				'requires_r'   => '99.0.0',
				'requires_php' => '99.0',
			)
		);

		$this->assertFalse( $compatibility['compatible'] );
		$this->assertStringContainsString( __( 'This update does not work with your versions of Retraceur and PHP.' ), $compatibility['message'] );
	}

	public function test_update_can_be_an_object() {
		// Plugins updates are objects in the `update_plugins` site transient.
		$compatibility = retraceur_get_update_compatibility( (object) array( 'requires_php' => '99.0' ) );

		$this->assertFalse( $compatibility['compatible'] );
	}

	public function test_link_to_update_retraceur_needs_the_update_core_capability() {
		$update = array( 'requires_r' => '99.0.0' );

		wp_set_current_user( 0 );
		$this->assertStringNotContainsString( 'update-core.php', retraceur_get_update_compatibility( $update )['message'] );

		$user_id = wp_insert_user(
			array(
				'user_login' => 'update-core-admin',
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $user_id );

		$this->assertStringContainsString( 'update-core.php', retraceur_get_update_compatibility( $update )['message'] );
	}
}
