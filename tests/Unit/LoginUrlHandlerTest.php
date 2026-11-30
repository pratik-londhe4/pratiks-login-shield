<?php
/**
 * Tests for LoginUrlHandler.
 *
 * @package PratikLondhe\PratiksLoginGatekeeper
 */

namespace PratikLondhe\PratiksLoginGatekeeper\Tests\Unit;

use Brain\Monkey\Functions;
use PratikLondhe\PratiksLoginGatekeeper\Auth\LoginUrlHandler;
use PratikLondhe\PratiksLoginGatekeeper\Settings\SettingsPage;

/**
 * Validates login URL interception, postpass bypass, and rescue checks.
 */
class LoginUrlHandlerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_parse_args' )->alias(
			function ( $args, $defaults ) {
				return array_merge( $defaults, (array) $args );
			}
		);
		Functions\when( 'site_url' )->alias(
			function ( $path = '', $scheme = null ) {
				unset( $scheme );
				return 'http://example.com/' . ltrim( $path, '/' );
			}
		);
		Functions\when( 'home_url' )->alias(
			function ( $path = '' ) {
				return 'http://example.com/' . ltrim( $path, '/' );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			function ( $key, $value = null, $url = '' ) {
				if ( is_array( $key ) ) {
					$url = $value;
					return $url . '?' . http_build_query( $key );
				}
				return $url . '?' . $key . '=' . $value;
			}
		);
		Functions\when( 'trailingslashit' )->alias(
			function ( $str ) {
				return rtrim( $str, '/\\' ) . '/';
			}
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
	}

	public function test_postpass_requests_are_detected(): void {
		$_REQUEST['action'] = 'postpass';
		$this->assertTrue( LoginUrlHandler::is_postpass_request() );

		unset( $_REQUEST['action'] );
		$this->assertFalse( LoginUrlHandler::is_postpass_request() );
	}

	public function test_rescue_requests_bypass_with_valid_token(): void {
		update_option(
			SettingsPage::OPTION_NAME,
			array(
				'login_slug'       => 'secret',
				'max_attempts'     => 4,
				'lockout_duration' => 20,
				'disable_xmlrpc'   => false,
				'rescue_key'       => 'valid-rescue-token',
			)
		);

		$_GET['gatekeeper_rescue'] = 'valid-rescue-token';
		$this->assertTrue( LoginUrlHandler::is_rescue_request() );

		$_GET['gatekeeper_rescue'] = 'invalid-token';
		$this->assertFalse( LoginUrlHandler::is_rescue_request() );

		unset( $_GET['gatekeeper_rescue'] );
		$_GET['shield_rescue'] = 'valid-rescue-token';
		$this->assertTrue( LoginUrlHandler::is_rescue_request() );
		unset( $_GET['shield_rescue'] );
	}

	public function test_filter_site_url_does_not_rewrite_postpass(): void {
		update_option(
			SettingsPage::OPTION_NAME,
			array(
				'login_slug'       => 'secret',
				'max_attempts'     => 4,
				'lockout_duration' => 20,
				'disable_xmlrpc'   => false,
				'rescue_key'       => 'test-token',
			)
		);

		$handler = new LoginUrlHandler();
		$postpass_url = 'http://example.com/wp-login.php?action=postpass';
		$filtered     = $handler->filter_site_url( $postpass_url, 'wp-login.php?action=postpass' );

		$this->assertSame( $postpass_url, $filtered );
	}

	public function test_filter_site_url_rewrites_standard_login_to_slug(): void {
		update_option(
			SettingsPage::OPTION_NAME,
			array(
				'login_slug'       => 'secret-portal',
				'max_attempts'     => 4,
				'lockout_duration' => 20,
				'disable_xmlrpc'   => false,
				'rescue_key'       => 'test-token',
			)
		);
		update_option( 'permalink_structure', '/%postname%/' );

		$handler = new LoginUrlHandler();
		$login_url = 'http://example.com/wp-login.php';
		$filtered  = $handler->filter_site_url( $login_url, 'wp-login.php' );

		$this->assertSame( 'http://example.com/secret-portal/', $filtered );
	}
}
