<?php
/**
 * @package Voceador
 */

use Voceador\Admin\SettingsPage;
use Voceador\ChannelRepository;
use Voceador\Crypto;
use Voceador\Schema;
use Voceador\Settings;

/**
 * @package Voceador
 * @group ms-required
 */
class SettingsMultisiteTest extends WP_UnitTestCase {

	public function test_network_defaults_sit_between_site_and_code(): void {
		$settings = new Settings();
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		update_site_option( VOCEADOR_PREFIX . 'network_defaults', array( 'execution' => array( 'delay' => 10 ) ) );

		$this->assertSame( 10, $settings->get( 'execution.delay' ) );

		$settings->update( array( 'execution' => array( 'delay' => 3 ) ) );
		$this->assertSame( 3, $settings->get( 'execution.delay' ) );

		delete_site_option( VOCEADOR_PREFIX . 'network_defaults' );
	}

	public function test_settings_page_term_fields_read_the_whole_include_map_like_rules(): void {
		global $wpdb;
		$cat = self::factory()->category->create( array( 'name' => 'Solo red' ) );
		$tag = self::factory()->tag->create( array( 'name' => 'Del sitio' ) );
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		update_site_option( VOCEADOR_PREFIX . Settings::NETWORK_OPTION, array( 'rules' => array( 'include' => array( 'category' => array( $cat ) ) ) ) );
		$settings = new Settings();
		$settings->update( array( 'rules' => array( 'include' => array( 'post_tag' => array( $tag ) ) ) ) );

		$channels = new ChannelRepository( $wpdb, new Schema( $wpdb ), new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$page     = new SettingsPage( $settings, $channels );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		delete_site_option( VOCEADOR_PREFIX . Settings::NETWORK_OPTION );

		// Rules usa el mapa del sitio entero ({post_tag}); la categoría de la red no aplica.
		$this->assertMatchesRegularExpression( '/value="' . $tag . '" selected=\'selected\'>Del sitio/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="' . $cat . '" selected=\'selected\'>Solo red/', $html );
	}
}
