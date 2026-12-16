<?php
/**
 * Lightweight GitHub-based updater for WordPress plugins hosted on GitHub.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Role_Access_GitHub_Updater {

	/**
	 * Full path to the main plugin file.
	 */
	private string $plugin_file;

	/**
	 * Plugin basename (e.g. elementor-submissions-access/elementor-submissions-access.php).
	 */
	private string $plugin_basename;

	/**
	 * Plugin directory slug (e.g. elementor-submissions-access).
	 */
	private string $slug;

	/**
	 * GitHub repository in owner/repo format.
	 */
	private string $repo;

	/**
	 * GitHub branch to track for updates.
	 */
	private string $branch;

	/**
	 * Transient key for caching remote metadata.
	 */
	private string $cache_key;

	/**
	 * Cache lifetime in seconds.
	 */
	private int $cache_ttl;

	public function __construct(
		string $plugin_file,
		string $repo,
		string $branch = 'main',
		int $cache_ttl = 21600
	) {
		$this->plugin_file     = $plugin_file;
		$this->plugin_basename = plugin_basename( $plugin_file );
		$this->slug            = dirname( $this->plugin_basename );
		$this->repo            = trim( $repo, '/' );
		$this->branch          = $branch;
		$this->cache_key       = 'esa_gh_update_' . md5( $this->plugin_basename );
		$this->cache_ttl       = $cache_ttl;

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_source_directory' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache_after_update' ), 10, 2 );
	}

	/**
	 * Inject update info into WordPress's update_plugins transient.
	 *
	 * @param mixed $transient Update transient object.
	 * @return mixed
	 */
	public function check_for_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$local_headers = $this->get_local_headers();
		$local_version = $transient->checked[ $this->plugin_basename ] ?? $local_headers['Version'];
		if ( '' === $local_version ) {
			return $transient;
		}

		$force_check = is_admin() && isset( $_GET['force-check'] );
		$remote      = $this->get_remote_metadata( $force_check );
		if ( null === $remote ) {
			return $transient;
		}

		$payload = (object) array(
			'id'            => $this->get_repo_url(),
			'slug'          => $this->slug,
			'plugin'        => $this->plugin_basename,
			'new_version'   => $remote['version'],
			'url'           => $this->get_repo_url(),
			'package'       => $this->get_zip_url(),
			'requires'      => $remote['requires'],
			'tested'        => $remote['tested'],
			'requires_php'  => $remote['requires_php'],
		);

		if ( version_compare( $remote['version'], $local_version, '>' ) ) {
			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}
			$transient->response[ $this->plugin_basename ] = $payload;
			if ( isset( $transient->no_update[ $this->plugin_basename ] ) ) {
				unset( $transient->no_update[ $this->plugin_basename ] );
			}
		} else {
			if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
				$transient->no_update = array();
			}
			$transient->no_update[ $this->plugin_basename ] = $payload;
			if ( isset( $transient->response[ $this->plugin_basename ] ) ) {
				unset( $transient->response[ $this->plugin_basename ] );
			}
		}

		return $transient;
	}

	/**
	 * Provide plugin details for the "View version details" modal in wp-admin.
	 *
	 * @param mixed  $result Existing result.
	 * @param string $action Requested API action.
	 * @param object $args   Request arguments.
	 * @return mixed
	 */
	public function plugin_info( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( empty( $args->slug ) || $this->slug !== $args->slug ) {
			return $result;
		}

		$local_headers = $this->get_local_headers();
		$remote        = $this->get_remote_metadata( false );
		$version       = $remote['version'] ?? $local_headers['Version'];
		$description   = $remote['description'] ?? $local_headers['Description'];
		$author        = $remote['author'] ?? $local_headers['Author'];

		return (object) array(
			'name'          => $remote['name'] ?? $local_headers['Name'],
			'slug'          => $this->slug,
			'version'       => $version,
			'author'        => $author,
			'homepage'      => $this->get_repo_url(),
			'download_link' => $this->get_zip_url(),
			'requires'      => $remote['requires'] ?? '',
			'tested'        => $remote['tested'] ?? '',
			'requires_php'  => $remote['requires_php'] ?? '',
			'sections'      => array(
				'description' => esc_html( $description ),
				'changelog'   => sprintf(
					'<p>Latest version on GitHub (<code>%s</code> branch): <strong>%s</strong>.</p><p><a href="%s" target="_blank" rel="noopener noreferrer">View repository on GitHub</a></p>',
					esc_html( $this->branch ),
					esc_html( $version ),
					esc_url( $this->get_repo_url() )
				),
			),
		);
	}

	/**
	 * Rename GitHub's extracted "<slug>-<branch>" folder to "<slug>" during upgrade.
	 *
	 * @param string|\WP_Error $source        Extracted source directory.
	 * @param string           $remote_source Temporary upgrade root directory.
	 * @param object           $upgrader      Upgrader instance.
	 * @param array            $hook_extra    Extra arguments passed to the upgrader.
	 * @return string|\WP_Error
	 */
	public function fix_source_directory( $source, string $remote_source, object $upgrader, array $hook_extra ) {
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		if ( ! ( $upgrader instanceof Plugin_Upgrader ) ) {
			return $source;
		}

		$is_target = isset( $hook_extra['plugin'] ) && $this->plugin_basename === $hook_extra['plugin'];
		if ( ! $is_target ) {
			return $source;
		}

		$current_dir = basename( untrailingslashit( $source ) );
		if ( $current_dir === $this->slug ) {
			return $source;
		}

		$corrected = trailingslashit( $remote_source ) . $this->slug;

		global $wp_filesystem;
		if ( $wp_filesystem && method_exists( $wp_filesystem, 'move' ) ) {
			if ( $wp_filesystem->move( untrailingslashit( $source ), $corrected, true ) ) {
				return trailingslashit( $corrected );
			}
		} elseif ( @rename( untrailingslashit( $source ), $corrected ) ) {
			return trailingslashit( $corrected );
		}

		return new WP_Error(
			'esa_rename_failed',
			'Unable to rename extracted GitHub plugin directory to ' . $this->slug . '.'
		);
	}

	/**
	 * Clear cached remote metadata after this plugin is updated.
	 */
	public function clear_cache_after_update( object $upgrader, array $options ): void {
		if ( ! isset( $options['action'], $options['type'] ) ) {
			return;
		}

		if ( 'update' !== $options['action'] || 'plugin' !== $options['type'] ) {
			return;
		}

		$updated_plugins = array();
		if ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			$updated_plugins = $options['plugins'];
		} elseif ( ! empty( $options['plugin'] ) ) {
			$updated_plugins = array( $options['plugin'] );
		}

		if ( in_array( $this->plugin_basename, $updated_plugins, true ) ) {
			delete_site_transient( $this->cache_key );
		}
	}

	/**
	 * Fetch and parse remote plugin headers from GitHub raw content.
	 *
	 * @return array<string,string>|null
	 */
	private function get_remote_metadata( bool $force_refresh ): ?array {
		if ( ! $force_refresh ) {
			$cached = get_site_transient( $this->cache_key );
			if ( is_array( $cached ) && ! empty( $cached['version'] ) ) {
				return $cached;
			}
			if ( 'error' === $cached ) {
				return null;
			}
		}

		$url = $this->get_raw_plugin_url();
		if ( $force_refresh ) {
			$url = add_query_arg( 'cb', (string) time(), $url );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => 'WordPress/' . ( $GLOBALS['wp_version'] ?? '6.0' ) . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( $this->cache_key, 'error', 900 );
			return null;
		}

		$body   = (string) wp_remote_retrieve_body( $response );
		$parsed = $this->parse_plugin_headers( $body );
		if ( null === $parsed ) {
			set_site_transient( $this->cache_key, 'error', 900 );
			return null;
		}

		set_site_transient( $this->cache_key, $parsed, $this->cache_ttl );
		return $parsed;
	}

	/**
	 * Parse standard WordPress plugin header tags from raw PHP source.
	 *
	 * @return array<string,string>|null
	 */
	public function parse_plugin_headers( string $contents ): ?array {
		$header_block = substr( $contents, 0, 8192 );
		$headers      = array(
			'name'         => $this->extract_header_value( $header_block, 'Plugin Name' ),
			'description'  => $this->extract_header_value( $header_block, 'Description' ),
			'version'      => $this->extract_header_value( $header_block, 'Version' ),
			'author'       => $this->extract_header_value( $header_block, 'Author' ),
			'requires'     => $this->extract_header_value( $header_block, 'Requires at least' ),
			'tested'       => $this->extract_header_value( $header_block, 'Tested up to' ),
			'requires_php' => $this->extract_header_value( $header_block, 'Requires PHP' ),
		);

		if ( '' === $headers['version'] || ! preg_match( '/^\d+(?:\.\d+)+/', $headers['version'] ) ) {
			return null;
		}

		return $headers;
	}

	private function extract_header_value( string $header_block, string $field ): string {
		$pattern = '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi';
		if ( preg_match( $pattern, $header_block, $matches ) ) {
			return trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $matches[1] ) );
		}
		return '';
	}

	/**
	 * @return array<string,string>
	 */
	private function get_local_headers(): array {
		if ( function_exists( 'get_file_data' ) ) {
			return get_file_data(
				$this->plugin_file,
				array(
					'Name'        => 'Plugin Name',
					'Description' => 'Description',
					'Version'     => 'Version',
					'Author'      => 'Author',
				)
			);
		}

		$contents = @file_get_contents( $this->plugin_file );
		$parsed   = is_string( $contents ) ? $this->parse_plugin_headers( $contents ) : null;
		return array(
			'Name'        => $parsed['name'] ?? '',
			'Description' => $parsed['description'] ?? '',
			'Version'     => $parsed['version'] ?? '',
			'Author'      => $parsed['author'] ?? '',
		);
	}

	private function get_repo_url(): string {
		return 'https://github.com/' . $this->repo;
	}

	private function get_zip_url(): string {
		return $this->get_repo_url() . '/archive/refs/heads/' . rawurlencode( $this->branch ) . '.zip';
	}

	private function get_raw_plugin_url(): string {
		return 'https://raw.githubusercontent.com/' . $this->repo . '/' . rawurlencode( $this->branch ) . '/' . basename( $this->plugin_file );
	}
}
