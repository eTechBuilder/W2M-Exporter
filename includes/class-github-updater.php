<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Lightweight GitHub Releases Auto-Updater for WordPress Plugins.
 * Enables native "Update Now" and "View version details" in WP Admin.
 */
class Mukhlesur_GitHub_Updater {
    private $plugin_file;
    private $plugin_basename;
    private $plugin_slug;
    private $version;
    private $github_repo;
    private $transient_key;

    public function __construct( $plugin_file, $version, $github_repo ) {
        $this->plugin_file     = $plugin_file;
        $this->plugin_basename = plugin_basename( $plugin_file );
        $this->plugin_slug     = dirname( $this->plugin_basename );
        $this->version         = $version;
        $this->github_repo     = trim( $github_repo, '/' );
        $this->transient_key   = 'mukhlesur_gh_upd_' . md5( $this->github_repo );

        add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
        add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
        add_filter( 'upgrader_source_selection', array( $this, 'fix_source_folder_name' ), 10, 4 );
        add_filter( 'upgrader_pre_download', array( $this, 'verify_download_host' ), 10, 3 );
        add_action( 'upgrader_process_complete', array( $this, 'clear_cache' ), 10, 2 );
    }

    /**
     * Restrict download URLs to trusted GitHub hosts over HTTPS.
     */
    private function is_allowed_github_url( $url ) {
        $parsed = wp_parse_url( $url );
        if ( empty( $parsed['scheme'] ) || strtolower( $parsed['scheme'] ) !== 'https' || empty( $parsed['host'] ) ) {
            return false;
        }
        $host = strtolower( $parsed['host'] );
        $allowed_hosts = array( 'github.com', 'api.github.com', 'objects.githubusercontent.com', 'codeload.github.com' );
        return in_array( $host, $allowed_hosts, true );
    }

    /**
     * Enforce trusted GitHub host and verify SHA-256 checksum (when published) before extracting update.
     */
    public function verify_download_host( $reply, $package, $upgrader ) {
        if ( empty( $package ) || strpos( $package, $this->github_repo ) === false ) {
            return $reply;
        }
        if ( ! $this->is_allowed_github_url( $package ) ) {
            return new WP_Error( 'untrusted_update_source', 'Update package URL is not from an allowed GitHub host.' );
        }

        $release = $this->get_latest_release();
        if ( $release && ! empty( $release->sha256 ) && $package === $release->download_url && function_exists( 'download_url' ) ) {
            $tmp_file = download_url( $package );
            if ( is_wp_error( $tmp_file ) ) {
                return $tmp_file;
            }
            $actual_hash = hash_file( 'sha256', $tmp_file );
            if ( $actual_hash === false || ! hash_equals( strtolower( $release->sha256 ), strtolower( $actual_hash ) ) ) {
                @unlink( $tmp_file );
                return new WP_Error( 'checksum_mismatch', 'Plugin update package SHA-256 checksum verification failed.' );
            }
            return $tmp_file;
        }

        return $reply;
    }

    /**
     * Fetch latest release metadata from GitHub Releases API with 6-hour transient cache.
     */
    private function get_latest_release() {
        if ( empty( $this->github_repo ) || strpos( $this->github_repo, '/' ) === false ) {
            return false;
        }

        // Bypass cache when user clicks "Check again" on Dashboard -> Updates
        $force_check = isset( $_GET['force-check'] ) && $_GET['force-check'] === '1';
        if ( ! $force_check ) {
            $cached = get_transient( $this->transient_key );
            if ( $cached !== false ) {
                return $cached === 'none' ? false : $cached;
            }
        }

        $api_url = 'https://api.github.com/repos/' . $this->github_repo . '/releases/latest';
        $response = wp_remote_get( $api_url, array(
            'timeout' => 10,
            'headers' => array(
                'Accept'     => 'application/vnd.github.v3+json',
                'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
            ),
        ) );

        if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
            // Cache negative result briefly (30 mins) to avoid hammering GitHub on errors
            set_transient( $this->transient_key, 'none', 30 * MINUTE_IN_SECONDS );
            return false;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ) );
        if ( empty( $body ) || empty( $body->tag_name ) ) {
            set_transient( $this->transient_key, 'none', 30 * MINUTE_IN_SECONDS );
            return false;
        }

        $remote_version = ltrim( $body->tag_name, 'vV' );

        // Prefer an attached .zip release asset; fall back to GitHub zipball
        $download_url = ! empty( $body->zipball_url ) ? $body->zipball_url : '';
        $sha256_hash  = '';
        $sha256_url   = '';
        if ( ! empty( $body->assets ) && is_array( $body->assets ) ) {
            foreach ( $body->assets as $asset ) {
                if ( ! empty( $asset->browser_download_url ) ) {
                    $asset_name = strtolower( $asset->name );
                    if ( substr( $asset_name, -4 ) === '.zip' ) {
                        $download_url = $asset->browser_download_url;
                    } elseif ( substr( $asset_name, -7 ) === '.sha256' ) {
                        $sha256_url = $asset->browser_download_url;
                    }
                }
            }
        }

        if ( empty( $download_url ) || ! $this->is_allowed_github_url( $download_url ) ) {
            set_transient( $this->transient_key, 'none', 30 * MINUTE_IN_SECONDS );
            return false;
        }

        if ( ! empty( $sha256_url ) && $this->is_allowed_github_url( $sha256_url ) ) {
            $sha_resp = wp_remote_get( $sha256_url, array( 'timeout' => 5 ) );
            if ( ! is_wp_error( $sha_resp ) && wp_remote_retrieve_response_code( $sha_resp ) === 200 ) {
                $candidate = trim( strtok( wp_remote_retrieve_body( $sha_resp ), " \r\n\t" ) );
                if ( preg_match( '/^[a-f0-9]{64}$/i', $candidate ) ) {
                    $sha256_hash = strtolower( $candidate );
                }
            }
        }

        $release_data = (object) array(
            'version'      => $remote_version,
            'download_url' => $download_url,
            'sha256'       => $sha256_hash,
            'homepage'     => ! empty( $body->html_url ) ? $body->html_url : 'https://github.com/' . $this->github_repo,
            'published_at' => ! empty( $body->published_at ) ? $body->published_at : '',
            'changelog'    => ! empty( $body->body ) ? $body->body : 'Bug fixes and improvements.',
        );

        set_transient( $this->transient_key, $release_data, 6 * HOUR_IN_SECONDS );
        return $release_data;
    }

    /**
     * Inject update info into WordPress update transient when a newer version is found.
     */
    public function check_for_update( $transient ) {
        if ( empty( $transient->checked ) ) {
            return $transient;
        }

        $release = $this->get_latest_release();
        if ( ! $release ) {
            return $transient;
        }

        if ( version_compare( $this->version, $release->version, '<' ) ) {
            $icon_url     = plugins_url( 'assets/logo.png', $this->plugin_file );
            $tested_up_to = version_compare( get_bloginfo( 'version' ), '7.2', '>' ) ? get_bloginfo( 'version' ) : '7.2';

            $plugin_data = (object) array(
                'slug'        => $this->plugin_slug,
                'plugin'      => $this->plugin_basename,
                'new_version' => $release->version,
                'url'         => $release->homepage,
                'package'     => $release->download_url,
                'tested'      => $tested_up_to,
                'icons'       => array(
                    '1x'      => $icon_url,
                    '2x'      => $icon_url,
                    'default' => $icon_url,
                ),
                'banners'     => array(),
            );
            $transient->response[ $this->plugin_basename ] = $plugin_data;
        } else {
            unset( $transient->response[ $this->plugin_basename ] );
        }

        return $transient;
    }

    /**
     * Provide plugin details for the "View version details" modal in WP Admin.
     */
    public function plugin_info( $result, $action, $args ) {
        if ( $action !== 'plugin_information' ) {
            return $result;
        }
        if ( empty( $args->slug ) || $args->slug !== $this->plugin_slug ) {
            return $result;
        }

        $release = $this->get_latest_release();
        if ( ! $release ) {
            return $result;
        }

        if ( ! function_exists( 'get_plugin_data' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $local_data = get_plugin_data( $this->plugin_file );

        $icon_url     = plugins_url( 'assets/logo.png', $this->plugin_file );
        $tested_up_to = version_compare( get_bloginfo( 'version' ), '7.2', '>' ) ? get_bloginfo( 'version' ) : '7.2';

        return (object) array(
            'name'          => $local_data['Name'] ?: 'W2M Exporter',
            'slug'          => $this->plugin_slug,
            'version'       => $release->version,
            'author'        => $local_data['Author'] ?: 'eTech Builder',
            'homepage'      => $release->homepage,
            'requires'      => '5.6',
            'tested'        => $tested_up_to,
            'requires_php'  => '7.4',
            'last_updated'  => $release->published_at,
            'download_link' => $release->download_url,
            'icons'         => array(
                '1x'      => $icon_url,
                '2x'      => $icon_url,
                'default' => $icon_url,
            ),
            'sections'      => array(
                'description' => $local_data['Description'] ?: '',
                'changelog'   => nl2br( esc_html( $release->changelog ) ),
            ),
        );
    }

    /**
     * Ensure extracted GitHub folder matches the installed plugin directory slug.
     */
    public function fix_source_folder_name( $source, $remote_source, $upgrader, $hook_extra = array() ) {
        global $wp_filesystem;

        if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->plugin_basename ) {
            return $source;
        }

        // Handle single-file plugin installed directly in wp-content/plugins/
        if ( $this->plugin_slug === '.' || empty( $this->plugin_slug ) ) {
            return $source;
        }

        $corrected_source = trailingslashit( $remote_source ) . $this->plugin_slug . '/';
        if ( trailingslashit( $source ) === $corrected_source ) {
            return $source;
        }

        if ( $wp_filesystem && $wp_filesystem->move( $source, $corrected_source, true ) ) {
            return $corrected_source;
        }

        return $source;
    }

    /**
     * Clear update cache after plugin upgrade completes.
     */
    public function clear_cache( $upgrader, $options ) {
        if ( isset( $options['action'], $options['type'] ) && $options['action'] === 'update' && $options['type'] === 'plugin' ) {
            delete_transient( $this->transient_key );
        }
    }
}
