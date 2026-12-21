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

	/**
	 * Configures an active custom login slug option and common WordPress URL stubs.
	 */
	private function enableCustomSlug( string $slug = 'secret-portal' ): void {
		update_option(
			SettingsPage::OPTION_NAME,
			array(
				'login_slug'       => $slug,
				'max_attempts'     => 4,
				'lockout_duration' => 20,
				'disable_xmlrpc'   => false,
				'rescue_key'       => 'test-token',
			)
		);
		update_option( 'permalink_structure', '/%postname%/' );

		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'untrailingslashit' )->alias(
			function ( $str ) {
				return rtrim( $str, '/\\' );
			}
		);
	}

	public function test_detect_login_request_blocks_encoded_and_multi_slash_wp_login_urls(): void {
		$this->enableCustomSlug();
		Functions\when( 'is_admin' )->justReturn( false );

		$encoded_uris = array(
			'/%77p-login.php',
			'/wp-%6cogin.php',
			'/%57p-login.php',
			'/wp-login%2Ephp',
			'//wp-login.php',
		);

		foreach ( $encoded_uris as $uri ) {
			global $pagenow;
			$pagenow                = 'index.php';
			$_SERVER['REQUEST_URI'] = $uri;

			$handler = new LoginUrlHandler();
			$handler->detect_login_request();

			$this->assertTrue( $handler->is_intercepted_direct_login(), "Expected {$uri} to be intercepted." );
		}

		global $pagenow;
		$pagenow                = 'index.php';
		$_SERVER['REQUEST_URI'] = '/secret-portal/';
		$custom_handler         = new LoginUrlHandler();
		$custom_handler->detect_login_request();
		$this->assertFalse( $custom_handler->is_intercepted_direct_login() );

		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_handle_intercepted_request_returns_404_for_logged_out_wp_admin_and_disables_login_redirect(): void {
		$this->enableCustomSlug();

		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'status_header' )->justReturn( null );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\expect( 'remove_action' )
			->once()
			->with( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		Functions\when( 'wp_die' )->alias(
			function ( $message, $title, $args ) {
				throw new \RuntimeException( '404:' . ( $args['response'] ?? 0 ) );
			}
		);

		global $pagenow;
		$pagenow                = 'index.php';
		$_SERVER['SCRIPT_NAME'] = '/wp-admin/index.php';
		$_REQUEST['action']     = 'postpass';

		$handler = new LoginUrlHandler();
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( '404:404' );

		try {
			$handler->handle_intercepted_request();
		} finally {
			unset( $_SERVER['SCRIPT_NAME'], $_REQUEST['action'] );
		}
	}

	public function test_handle_intercepted_request_allows_logged_out_admin_ajax_and_admin_post(): void {
		$this->enableCustomSlug();

		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\expect( 'remove_action' )
			->twice()
			->with( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		Functions\expect( 'wp_die' )->never();

		global $pagenow;
		foreach ( array( 'admin-ajax.php', 'admin-post.php' ) as $endpoint ) {
			$pagenow                = $endpoint;
			$_SERVER['SCRIPT_NAME'] = '/wp-admin/' . $endpoint;

			$handler = new LoginUrlHandler();
			$handler->handle_intercepted_request();
		}

		unset( $_SERVER['SCRIPT_NAME'] );
		$this->assertTrue( true );
	}
}
