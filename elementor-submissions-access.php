<?php
/**
 * Plugin Name: Elementor Role-Based Access (Grant-Then-Restrict MU-Plugin)
 * Description: Gives Editors full Elementor + Theme Builder + HTML widget access while locking core WP Settings/Plugins/Users/Themes. Restricts Authors to Elementor Form Submissions only.
 * Version: 2.0.0
 * Author: Avinash P
 * Update URI: https://github.com/avinashpudota/elementor-submissions-access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Role_Access_MU {

	/**
	 * Set to true to allow Editors to access Appearance -> Menus (nav-menus.php).
	 */
	private const ALLOW_EDITOR_MENUS = true;

	/**
	 * Set to true to allow Authors to delete form submissions.
	 */
	private const ALLOW_AUTHOR_DELETE = false;

	/**
	 * Core wp-admin files blocked for Editors even while manage_options is active.
	 */
	private const BLOCKED_EDITOR_PAGES = array(
		'options-general.php',
		'options-writing.php',
		'options-reading.php',
		'options-discussion.php',
		'options-media.php',
		'options-permalink.php',
		'options-privacy.php',
		'plugins.php',
		'plugin-install.php',
		'plugin-editor.php',
		'update-core.php',
		'update.php',
		'themes.php',
		'theme-install.php',
		'theme-editor.php',
		'customize.php',
		'widgets.php',
		'site-editor.php',
		'users.php',
		'user-new.php',
		'user-edit.php',
		'tools.php',
		'import.php',
		'export.php',
		'site-health.php',
		'export-personal-data.php',
		'erase-personal-data.php',
	);

	/**
	 * Admin ?page= slug prefixes blocked for Editors (activity logs, security, backups, user/role tools).
	 */
	private const BLOCKED_EDITOR_SLUG_PREFIXES = array(
		'wsal-',
		'simple_history',
		'activity_log',
		'wordfence',
		'itsec',
		'updraftplus',
		'users-user-role-editor',
		'menu_editor',
	);

	public function __construct() {
		add_filter( 'user_has_cap', array( $this, 'filter_capabilities' ), 10, 4 );
		add_action( 'admin_menu', array( $this, 'adjust_admin_menus' ), 9999 );
		add_action( 'admin_init', array( $this, 'block_restricted_editor_screens' ), 1 );
		add_filter( 'rest_pre_dispatch', array( $this, 'block_restricted_editor_rest' ), 10, 3 );

		// Enable Elementor HTML widget for Editors automatically.
		add_filter( 'default_option_elementor_role-manager_html-widget', array( $this, 'enable_editor_html_widget' ) );
		add_filter( 'option_elementor_role-manager_html-widget', array( $this, 'enable_editor_html_widget' ) );
	}

	/**
	 * Identify role tier. Never alters true Administrators.
	 */
	private function get_tier( WP_User $user ): string {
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
	 * Grant Elementor-required capabilities natively to Editors, and scoped
	 * Submissions capability to Authors.
	 */
	public function filter_capabilities( array $allcaps, array $caps, array $args, WP_User $user ): array {
		$tier = $this->get_tier( $user );

		if ( 'editor' === $tier ) {
			$allcaps['manage_options']     = true;
			$allcaps['edit_theme_options'] = true;
			$allcaps['unfiltered_html']    = true;
			return $allcaps;
		}

		if ( 'author' === $tier && in_array( 'manage_options', $caps, true ) && empty( $allcaps['manage_options'] ) ) {
			if ( $this->is_author_submissions_request() ) {
				$allcaps['manage_options'] = true;
			}
		}

		return $allcaps;
	}

	/**
	 * Ensure 'editor' is always enabled in Elementor's HTML widget option.
	 *
	 * @param mixed $roles Existing option value.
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
	 * Clean up sidebar menus, add WordPress 7.2 fallback registration for elementor-app,
	 * and expose Submissions link for Authors.
	 */
	public function adjust_admin_menus(): void {
		$tier = $this->get_tier( wp_get_current_user() );

		// WordPress 7.2 wp_admin_page_exists() fallback for admin.php?page=elementor-app.
		if ( 'admin' === $tier || 'editor' === $tier ) {
			global $_registered_pages, $_parent_pages;
			if (
				empty( $_registered_pages['admin_page_elementor-app'] ) &&
				empty( $_parent_pages['elementor-app'] )
			) {
				add_submenu_page(
					'',
					'Elementor App',
					'Elementor App',
					'edit_others_posts',
					'elementor-app',
					'__return_empty_string'
				);
			}
		}

		if ( 'editor' === $tier ) {
			remove_menu_page( 'options-general.php' );
			remove_menu_page( 'plugins.php' );
			remove_menu_page( 'users.php' );
			remove_menu_page( 'tools.php' );

			if ( self::ALLOW_EDITOR_MENUS ) {
				remove_submenu_page( 'themes.php', 'themes.php' );
				remove_submenu_page( 'themes.php', 'theme-editor.php' );
				remove_submenu_page( 'themes.php', 'site-editor.php' );
				remove_submenu_page( 'themes.php', 'widgets.php' );
				global $submenu;
				if ( isset( $submenu['themes.php'] ) && is_array( $submenu['themes.php'] ) ) {
					foreach ( $submenu['themes.php'] as $key => $item ) {
						if ( isset( $item[2] ) && 'nav-menus.php' !== $item[2] ) {
							unset( $submenu['themes.php'][ $key ] );
						}
					}
				}
			} else {
				remove_menu_page( 'themes.php' );
			}

			// Hide security & activity-log top-level menus from Editors.
			global $menu;
			if ( is_array( $menu ) ) {
				foreach ( $menu as $item ) {
					if ( ! isset( $item[2] ) ) {
						continue;
					}
					foreach ( self::BLOCKED_EDITOR_SLUG_PREFIXES as $prefix ) {
						if ( 0 === strpos( $item[2], $prefix ) ) {
							remove_menu_page( $item[2] );
						}
					}
				}
			}

			return;
		}

		if ( 'author' === $tier ) {
			// Give Authors a clean sidebar entry pointing to admin.php?page=e-form-submissions.
			$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
			if ( 'e-form-submissions' !== $current_page ) {
				add_menu_page(
					'Submissions',
					'Submissions',
					'edit_posts',
					'e-form-submissions',
					'__return_empty_string',
					'dashicons-feedback',
					58
				);
			}
		}
	}

	/**
	 * Block direct URL access to restricted wp-admin screens and non-Elementor options.php saves for Editors.
	 */
	public function block_restricted_editor_screens(): void {
		if ( wp_doing_ajax() || 'editor' !== $this->get_tier( wp_get_current_user() ) ) {
			return;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';

		// Allow saving Elementor settings via options.php; block all other WordPress options.
		if ( 'options.php' === $pagenow ) {
			$option_page = isset( $_POST['option_page'] ) ? sanitize_key( wp_unslash( $_POST['option_page'] ) ) : '';
			if ( '' === $option_page || 0 !== strpos( $option_page, 'elementor' ) ) {
				$this->deny_access();
			}
			return;
		}

		if ( ! self::ALLOW_EDITOR_MENUS && 'nav-menus.php' === $pagenow ) {
			$this->deny_access();
		}

		if ( in_array( $pagenow, self::BLOCKED_EDITOR_PAGES, true ) ) {
			$this->deny_access();
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( '' !== $page ) {
			foreach ( self::BLOCKED_EDITOR_SLUG_PREFIXES as $prefix ) {
				if ( 0 === strpos( $page, $prefix ) ) {
					$this->deny_access();
				}
			}
		}
	}

	/**
	 * Block Editors from modifying core WP settings, plugins, themes, or users via REST API.
	 */
	public function block_restricted_editor_rest( $result, WP_REST_Server $server, WP_REST_Request $request ) {
		if ( 'editor' !== $this->get_tier( wp_get_current_user() ) ) {
			return $result;
		}

		$route  = $request->get_route();
		$method = $request->get_method();

		if ( preg_match( '#^/wp/v2/(settings|plugins|themes)(/|$)#', $route ) ) {
			return new WP_Error( 'rest_forbidden', 'You are not allowed to access this endpoint.', array( 'status' => 403 ) );
		}

		if ( 'GET' !== $method && preg_match( '#^/wp/v2/users(/|$)#', $route ) ) {
			return new WP_Error( 'rest_forbidden', 'You are not allowed to modify users.', array( 'status' => 403 ) );
		}

		return $result;
	}

	/**
	 * Check whether the current request is an Author accessing Elementor Submissions.
	 */
	private function is_author_submissions_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] )
				? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
				: 'GET';

			if ( ! self::ALLOW_AUTHOR_DELETE && 'DELETE' === $method ) {
				return false;
			}

			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$rest_route  = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';

			return (bool) preg_match( '#/elementor(?:-pro)?/v\d+/forms(?:/|$)#', $request_uri . ' ' . $rest_route );
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			return false;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 'e-form-submissions' === $page;
	}

	private function deny_access(): void {
		wp_die(
			esc_html__( 'Sorry, you are not allowed to access this page.', 'default' ),
			'',
			array( 'response' => 403 )
		);
	}
}

new Elementor_Role_Access_MU();

require_once __DIR__ . '/includes/class-github-updater.php';
new Elementor_Role_Access_GitHub_Updater(
	__FILE__,
	'avinashpudota/elementor-submissions-access',
	'main'
);
