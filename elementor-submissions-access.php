<?php
/**
 * Plugin Name: Elementor Role-Based Access (Editors & Authors)
 * Description: Gives Editors full access to Elementor settings, Theme Builder, and HTML widget; restricts Authors to Elementor Form Submissions only.
 * Version: 1.3.0
 * Author: Avinash P
 * Update URI: https://github.com/avinashpudota/elementor-submissions-access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Role_Based_Access {

	/**
	 * Set to true if Authors should also be allowed to delete form submissions.
	 */
	private const ALLOW_AUTHOR_DELETE = false;

	/**
	 * Elementor custom post types that Editors should be able to manage.
	 */
	private const ELEMENTOR_POST_TYPES = array(
		'elementor_library',
		'elementor_font',
		'elementor_icons',
		'elementor_snippet',
		'e-landing-page',
		'e-floating-buttons',
	);

	/**
	 * Capabilities temporarily granted to Editors strictly inside Elementor contexts.
	 */
	private const EDITOR_SCOPED_CAPS = array(
		'manage_options',
		'edit_theme_options',
		'unfiltered_html',
	);

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'configure_elementor_menus' ), 999 );
		add_filter( 'user_has_cap', array( $this, 'grant_scoped_elementor_caps' ), 10, 4 );

		// Automatically enable Elementor's HTML widget permission for Editors.
		add_filter( 'default_option_elementor_role-manager_html-widget', array( $this, 'enable_editor_html_widget' ) );
		add_filter( 'option_elementor_role-manager_html-widget', array( $this, 'enable_editor_html_widget' ) );
	}

	/**
	 * Ensure 'editor' is always included in Elementor's HTML widget allowed roles option.
	 *
	 * @param mixed $roles Existing option value from wp_options.
	 * @return array
	 */
	public function enable_editor_html_widget( $roles ): array {
		if ( ! is_array( $roles ) ) {
			$roles = array();
		}

		if ( ! in_array( 'editor', $roles, true ) ) {
			$roles[] = 'editor';
		}

		return $roles;
	}

	/**
	 * Identify the user's access tier.
	 */
	private function get_user_tier( WP_User $user ): string {
		if ( ! $user->exists() || empty( $user->roles ) ) {
			return 'none';
		}

		$roles = (array) $user->roles;

		if ( in_array( 'administrator', $roles, true ) ) {
			return 'admin';
		}

		if ( in_array( 'editor', $roles, true ) ) {
			return 'editor';
		}

		if ( in_array( 'author', $roles, true ) ) {
			return 'author';
		}

		return 'none';
	}

	/**
	 * Adjust wp-admin sidebar visibility for Elementor menus by role.
	 */
	public function configure_elementor_menus(): void {
		$tier = $this->get_user_tier( wp_get_current_user() );

		if ( 'editor' !== $tier && 'author' !== $tier ) {
			return;
		}

		global $menu, $submenu;

		if ( 'editor' === $tier ) {
			$restricted_caps = array( 'manage_options', 'edit_theme_options' );

			// Expose top-level Elementor menu and any Elementor CPT menus.
			if ( is_array( $menu ) ) {
				foreach ( $menu as $key => $item ) {
					if ( ! isset( $item[1], $item[2] ) || ! in_array( $item[1], $restricted_caps, true ) ) {
						continue;
					}

					if ( 'elementor' === $item[2] || $this->is_elementor_cpt_slug( $item[2] ) ) {
						$menu[ $key ][1] = 'edit_others_posts';
					}
				}
			}

			// Expose all submenus under Elementor (Settings, Tools, Role Manager, Submissions, Custom Code, etc.).
			if ( isset( $submenu['elementor'] ) && is_array( $submenu['elementor'] ) ) {
				foreach ( $submenu['elementor'] as $key => $sub_item ) {
					if ( isset( $sub_item[1] ) && in_array( $sub_item[1], $restricted_caps, true ) ) {
						$submenu['elementor'][ $key ][1] = 'edit_others_posts';
					}
				}
			}

			// Expose any restricted submenus under Templates (Theme Builder, Kit Library, etc.).
			$templates_parent = 'edit.php?post_type=elementor_library';
			if ( isset( $submenu[ $templates_parent ] ) && is_array( $submenu[ $templates_parent ] ) ) {
				foreach ( $submenu[ $templates_parent ] as $key => $sub_item ) {
					if ( isset( $sub_item[1] ) && in_array( $sub_item[1], $restricted_caps, true ) ) {
						$submenu[ $templates_parent ][ $key ][1] = 'edit_others_posts';
					}
				}
			}

			return;
		}

		// Author tier: expose top-level Elementor menu + Submissions submenu ONLY.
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
	 * Satisfy Elementor's capability checks strictly within allowed contexts.
	 */
	public function grant_scoped_elementor_caps( array $allcaps, array $caps, array $args, WP_User $user ): array {
		$tier = $this->get_user_tier( $user );

		if ( 'editor' === $tier ) {
			$needed = array_intersect( $caps, self::EDITOR_SCOPED_CAPS );
			if ( empty( $needed ) ) {
				return $allcaps;
			}

			if ( $this->is_editor_elementor_context() ) {
				foreach ( $needed as $cap ) {
					$allcaps[ $cap ] = true;
				}
			}

			return $allcaps;
		}

		if ( 'author' === $tier && in_array( 'manage_options', $caps, true ) && empty( $allcaps['manage_options'] ) ) {
			if ( $this->is_author_submissions_context() ) {
				$allcaps['manage_options'] = true;
			}
		}

		return $allcaps;
	}

	/**
	 * Check whether the current request belongs to Elementor settings, Theme Builder, editor, CPTs, AJAX, or REST API.
	 */
	private function is_editor_elementor_context(): bool {
		// 1. Elementor, Elementor Pro, and Elementor CPT REST API endpoints.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$target = $this->get_request_target();
			if ( preg_match( '#/elementor(?:-pro)?/v1/#', $target ) ) {
				return true;
			}
			foreach ( self::ELEMENTOR_POST_TYPES as $cpt ) {
				if ( false !== strpos( $target, '/wp/v2/' . $cpt ) ) {
					return true;
				}
			}
			return false;
		}

		// 2. Elementor AJAX actions (Theme Builder, Conditions, Regenerate CSS, Sync Library, etc.).
		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			return ( '' !== $action && 0 === strpos( $action, 'elementor' ) );
		}

		if ( ! is_admin() ) {
			return false;
		}

		// 3. Saving Elementor Settings via wp-admin/options.php.
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( 'options.php' === $pagenow ) {
			$option_page = isset( $_POST['option_page'] ) ? sanitize_key( wp_unslash( $_POST['option_page'] ) ) : '';
			return ( '' !== $option_page && 0 === strpos( $option_page, 'elementor' ) );
		}

		// 4. Elementor admin pages (Settings, Theme Builder / elementor-app, Tools, Role Manager, Submissions).
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( '' !== $page && ( 0 === strpos( $page, 'elementor' ) || 'e-form-submissions' === $page ) ) {
			return true;
		}

		// 5. Active Elementor live editor session (post.php?post=123&action=elementor).
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'elementor' === $action ) {
			return true;
		}

		// 6. Elementor custom post type screens (Templates, Custom Fonts/Icons/Code, Landing Pages, Floating Elements).
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		if ( in_array( $post_type, self::ELEMENTOR_POST_TYPES, true ) ) {
			return true;
		}

		$posted_type = isset( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';
		if ( in_array( $posted_type, self::ELEMENTOR_POST_TYPES, true ) ) {
			return true;
		}

		if ( isset( $_GET['post'] ) ) {
			$edit_post_type = get_post_type( absint( $_GET['post'] ) );
			if ( $edit_post_type && in_array( $edit_post_type, self::ELEMENTOR_POST_TYPES, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether the current request is strictly the Elementor Submissions screen or its REST endpoints.
	 */
	private function is_author_submissions_context(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] )
				? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
				: 'GET';

			if ( ! self::ALLOW_AUTHOR_DELETE && 'DELETE' === $method ) {
				return false;
			}

			return (bool) preg_match( '#/elementor(?:-pro)?/v1/forms(?:/|$)#', $this->get_request_target() );
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			return false;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'e-form-submissions' === $page;
	}

	/**
	 * Build a normalized string containing REQUEST_URI and rest_route for REST matching.
	 */
	private function get_request_target(): string {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$rest_route  = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
		return $request_uri . ' ' . $rest_route;
	}

	/**
	 * Check if a top-level menu slug corresponds to an Elementor CPT list screen.
	 */
	private function is_elementor_cpt_slug( string $slug ): bool {
		foreach ( self::ELEMENTOR_POST_TYPES as $cpt ) {
			if ( 'edit.php?post_type=' . $cpt === $slug ) {
				return true;
			}
		}
		return false;
	}
}

new Elementor_Role_Based_Access();

require_once __DIR__ . '/includes/class-github-updater.php';
new Elementor_Role_Access_GitHub_Updater(
	__FILE__,
	'avinashpudota/elementor-submissions-access',
	'main'
);
