<?php
/**
 * Abilities API declarations.
 *
 * @package PratikLondhe\PratiksLoginGatekeeper
 */

namespace PratikLondhe\PratiksLoginGatekeeper;

defined( 'ABSPATH' ) || exit;

use PratikLondhe\PratiksLoginGatekeeper\Auth\RateLimiter;
use PratikLondhe\PratiksLoginGatekeeper\Settings\SettingsPage;

/**
 * Registers AI / agent abilities with WordPress.
 */
class Abilities implements Service {

	/**
	 * Registers abilities if supported.
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers Login Gatekeeper abilities with WordPress.
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'pratiks-login-gatekeeper/get-status',
			array(
				'label'               => esc_html__( 'Get Login Gatekeeper Status', 'pratiks-login-gatekeeper' ),
				'description'         => esc_html__( 'Returns current custom login URL, brute force settings, and list of locked out IPs.', 'pratiks-login-gatekeeper' ),
				'category'            => 'security',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'execute_callback'    => static function () {
					return array(
						'settings' => SettingsPage::get_settings(),
						'lockouts' => RateLimiter::get_active_lockouts(),
					);
				},
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'settings' => array( 'type' => 'object' ),
						'lockouts' => array( 'type' => 'object' ),
					),
				),
			)
		);

		wp_register_ability(
			'pratiks-login-gatekeeper/unlock-ip',
			array(
				'label'               => esc_html__( 'Unlock IP Address', 'pratiks-login-gatekeeper' ),
				'description'         => esc_html__( 'Removes temporary lockout for a specific IP address.', 'pratiks-login-gatekeeper' ),
				'category'            => 'security',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'execute_callback'    => static function ( array $args ) {
					$ip = isset( $args['ip'] ) ? sanitize_text_field( $args['ip'] ) : '';
					if ( empty( $ip ) ) {
						return array(
							'success' => false,
							'message' => esc_html__( 'IP is required.', 'pratiks-login-gatekeeper' ),
						);
					}
					$unlocked = RateLimiter::unlock_ip( $ip );
					return array( 'success' => $unlocked );
				},
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'ip' => array(
							'type'        => 'string',
							'description' => esc_html__( 'The IP address to unlock.', 'pratiks-login-gatekeeper' ),
						),
					),
					'required'   => array( 'ip' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'message' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}
}
