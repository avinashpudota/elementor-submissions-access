<?php
/**
 * Plugin Name: Elementor Submissions Access for Editors & Authors
 * Description: Grants Editor and Author roles access to Elementor Form Submissions without granting full manage_options.
 * Version: 1.0.0
 * Author: Avinash P
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Submissions_Role_Access {

	/**
	 * Roles allowed to access Elementor Form Submissions.
	 */
	private const ALLOWED_ROLES = array( 'editor', 'author' );

	/**
	 * Set to false to prevent Editors/Authors from deleting submissions.
	 */
	private const ALLOW_DELETE = false;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'expose_submissions_menu' ), 999 );
		add_filter( 'user_has_cap', array( $this, 'grant_scoped_submissions_cap' ), 10, 4 );
	}

	/**
	 * Check if the user has one of the allowed non-admin roles.
	 */
	private function is_allowed_team_user( WP_User $user ): bool {
		if ( ! $user->exists() || empty( $user->roles ) ) {
			return false;
		}

		// Leave true administrators untouched.
		if ( in_array( 'administrator', (array) $user->roles, true ) ) {
			return false;
		}

		return (bool) array_intersect( self::ALLOWED_ROLES, (array) $user->roles );
	}

	/**
	 * Lower the required capability on the Elementor top-level menu and
	 * e-form-submissions submenu so Editors/Authors can see it in wp-admin.
	 * Other Elementor submenus (Settings, Tools, etc.) remain hidden.
	 */
	public function expose_submissions_menu(): void {
		$user = wp_get_current_user();
		if ( ! $this->is_allowed_team_user( $user ) ) {
			return;
		}

		global $menu, $submenu;

		if ( is_array( $menu ) ) {
			foreach ( $menu as $key => $item ) {
				if ( isset( $item[2] ) && 'elementor' === $item[2] ) {
					$menu[ $key ][1] = 'edit_posts';
					break;
				}
			}
		}

		if ( isset( $submenu['elementor'] ) && is_array( $submenu['elementor'] ) ) {
			foreach ( $submenu['elementor'] as $key => $sub_item ) {
				if ( isset( $sub_item[2] ) && 'e-form-submissions' === $sub_item[2] ) {
					$submenu['elementor'][ $key ][1] = 'edit_posts';
					break;
				}
			}
		}
	}

	/**
	 * Temporarily satisfy Elementor Pro's manage_options check ONLY when
	 * viewing admin.php?page=e-form-submissions or querying its REST API.
	 */
	public function grant_scoped_submissions_cap( array $allcaps, array $caps, array $args, WP_User $user ): array {
		if ( ! in_array( 'manage_options', $caps, true ) ) {
			return $allcaps;
		}

		if ( ! empty( $allcaps['manage_options'] ) || ! $this->is_allowed_team_user( $user ) ) {
			return $allcaps;
		}

		if ( $this->is_submissions_admin_page() || $this->is_submissions_rest_request() ) {
			$allcaps['manage_options'] = true;
		}

		return $allcaps;
	}

	/**
	 * Detect admin.php?page=e-form-submissions.
	 */
	private function is_submissions_admin_page(): bool {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return false;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'e-form-submissions' === $page;
	}

	/**
	 * Detect REST API calls made by the Elementor Submissions React interface.
	 */
	private function is_submissions_rest_request(): bool {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! self::ALLOW_DELETE && 'DELETE' === $method ) {
			return false;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$rest_route  = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
		$target      = $request_uri . ' ' . $rest_route;

		// Matches /elementor/v1/forms, /elementor/v1/forms/submissions, and export endpoints.
		return (bool) preg_match( '#/elementor(?:-pro)?/v1/forms(?:/|$)#', $target );
	}
}

new Elementor_Submissions_Role_Access();
