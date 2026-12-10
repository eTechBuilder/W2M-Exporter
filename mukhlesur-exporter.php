<?php
/**
 * Plugin Name: W2M Exporter
 * Plugin URI: https://etechbuilder.com/
 * Description: Export WordPress posts, terms, and media directly to Mukhlesur CMS (D1 & R2) format. Optimized for shared hosting via AJAX chunking.
 * Version: 2.2.6
 * Requires at least: 5.6
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Author: eTech Builder
 * Author URI: https://etechbuilder.com/
 * Text Domain: mukhlesur-exporter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

define( 'MUKHLESUR_EXPORTER_VERSION', '2.2.6' );
define( 'MUKHLESUR_EXPORTER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MUKHLESUR_EXPORTER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MUKHLESUR_MEDIA_TOKEN', 'MUKHLESUR_R2_URL' );
// Set your Public GitHub repository (owner/repo) for automatic WordPress updates
if ( ! defined( 'MUKHLESUR_GITHUB_REPO' ) ) {
    define( 'MUKHLESUR_GITHUB_REPO', 'eTechBuilder/W2M-Exporter' );
}

// Enqueue scripts and styles for admin UI
add_action( 'admin_enqueue_scripts', 'mukhlesur_exporter_enqueue_scripts' );
function mukhlesur_exporter_enqueue_scripts( $hook ) {
    if ( $hook !== 'toplevel_page_mukhlesur-exporter' ) {
        return;
    }
    
    // Enqueue CSS for modern styling
    wp_enqueue_style( 'mukhlesur-exporter-css', MUKHLESUR_EXPORTER_PLUGIN_URL . 'assets/admin.css', array(), MUKHLESUR_EXPORTER_VERSION );
    
    // Enqueue JS
    wp_enqueue_script( 'mukhlesur-exporter-js', MUKHLESUR_EXPORTER_PLUGIN_URL . 'assets/admin.js', array( 'jquery' ), MUKHLESUR_EXPORTER_VERSION, true );
    
    // Pass AJAX URL and Nonce to JS
    wp_localize_script( 'mukhlesur-exporter-js', 'mukhlesur_ajax', array(
        'ajax_url' => admin_url( 'admin-ajax.php' ),
        'nonce'    => wp_create_nonce( 'mukhlesur_exporter_nonce' )
    ) );
}

// Register Admin Menu
add_action( 'admin_menu', 'mukhlesur_exporter_register_menu' );
function mukhlesur_exporter_register_menu() {
    add_menu_page(
        'W2M Exporter',
        'W2M Exporter',
        'manage_options',
        'mukhlesur-exporter',
        'mukhlesur_exporter_admin_page',
        'dashicons-cloud-upload',
        100
    );
}

// Load Admin UI
function mukhlesur_exporter_admin_page() {
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/admin-ui.php';
}

// Load AJAX Handlers
require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/ajax-handler.php';

// Load GitHub Auto-Updater in WP Admin and WP-Cron
if ( is_admin() || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/class-github-updater.php';
    new Mukhlesur_GitHub_Updater( __FILE__, MUKHLESUR_EXPORTER_VERSION, MUKHLESUR_GITHUB_REPO );
}

// --- Abandoned Folder Cleanup (WP-Cron) ---
register_activation_hook( __FILE__, 'mukhlesur_exporter_activate' );
function mukhlesur_exporter_activate() {
    if ( ! wp_next_scheduled( 'mukhlesur_cleanup_cron' ) ) {
        wp_schedule_event( time(), 'daily', 'mukhlesur_cleanup_cron' );
    }
}

register_deactivation_hook( __FILE__, 'mukhlesur_exporter_deactivate' );
function mukhlesur_exporter_deactivate() {
    wp_clear_scheduled_hook( 'mukhlesur_cleanup_cron' );
}

add_action( 'mukhlesur_cleanup_cron', 'mukhlesur_do_cleanup' );
function mukhlesur_do_cleanup() {
    $upload_dir = wp_upload_dir();
    $export_dir = $upload_dir['basedir'] . '/mukhlesur_export';
    $private_export_dir = mukhlesur_get_private_exports_root();
    $legacy_private_dir = WP_CONTENT_DIR . '/mukhlesur_private_exports';
    
    $now = time();
    $seventy_two_hours = 72 * 3600;
    
    // Symlink-safe recursive directory delete (never follows symlinks to external files)
    $delete_dir = 'mukhlesur_delete_dir_safely';

    $cleanup_dirs = array( $export_dir, $private_export_dir, $legacy_private_dir );
    foreach ( $cleanup_dirs as $scan_dir ) {
        if ( ! file_exists( $scan_dir ) ) continue;
        $directories = glob( $scan_dir . '/*', GLOB_ONLYDIR );
        if ( $directories ) {
            foreach ( $directories as $dir ) {
                $batch_id = basename($dir);
                if ( $batch_id === 'zips' ) continue;
                if ( $now - filemtime( $dir ) >= $seventy_two_hours ) {
                    $delete_dir($dir);
                    $delete_dir($export_dir . '/' . $batch_id);
                    $delete_dir($private_export_dir . '/' . $batch_id);
                    $delete_dir($legacy_private_dir . '/' . $batch_id);
                    
                    foreach ( array( $private_export_dir . '/zips', $legacy_private_dir . '/zips' ) as $zips_dir ) {
                        $glob_dir = str_replace('\\', '/', $zips_dir);
                        $zip_files = glob($glob_dir . '/' . $batch_id . '_*.zip');
                        if ( !empty($zip_files) ) {
                            foreach ( $zip_files as $file ) {
                                @unlink($file);
                            }
                        }
                    }
                }
            }
        }
    }

    // Independently clean up any orphan ZIPs older than 72 hours by their own filemtime
    foreach ( array( $private_export_dir . '/zips', $legacy_private_dir . '/zips' ) as $zips_dir ) {
        if ( file_exists( $zips_dir ) ) {
            $glob_dir = str_replace('\\', '/', $zips_dir);
            $all_zips = glob( $glob_dir . '/*.zip' );
            if ( ! empty( $all_zips ) ) {
                foreach ( $all_zips as $zip_file ) {
                    if ( is_file( $zip_file ) && ! is_link( $zip_file ) && ( $now - @filemtime( $zip_file ) >= $seventy_two_hours ) ) {
                        @unlink( $zip_file );
                    }
                }
            }
        }
    }
}

function mukhlesur_write_file_atomically( $target_path, $content ) {
    $dir = dirname( $target_path );
    if ( ! file_exists( $dir ) && ! wp_mkdir_p( $dir ) ) {
        return false;
    }
    $tmp_path = $target_path . '.tmp.' . uniqid( '', true );
    $fp = @fopen( $tmp_path, 'wb' );
    if ( ! is_resource( $fp ) ) {
        return false;
    }
    $expected_len = strlen( $content );
    $written      = 0;
    while ( $written < $expected_len ) {
        $bytes = @fwrite( $fp, substr( $content, $written ) );
        if ( $bytes === false || $bytes === 0 ) {
            @fclose( $fp );
            @unlink( $tmp_path );
            return false;
        }
        $written += $bytes;
    }
    @fflush( $fp );
    @fclose( $fp );
    if ( ! @rename( $tmp_path, $target_path ) ) {
        @unlink( $tmp_path );
        return false;
    }
    @chmod( $target_path, 0640 );
    return true;
}

function mukhlesur_protect_directory( $dir ) {
    if ( empty( $dir ) || ! file_exists( $dir ) ) {
        return false;
    }
    $ok = true;
    if ( ! file_exists( $dir . '/.htaccess' ) ) {
        $htaccess = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Deny,Allow\nDeny from all\n</IfModule>";
        if ( ! mukhlesur_write_file_atomically( $dir . '/.htaccess', $htaccess ) ) {
            $ok = false;
        }
    }
    if ( ! file_exists( $dir . '/web.config' ) ) {
        $web_config = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>";
        if ( ! mukhlesur_write_file_atomically( $dir . '/web.config', $web_config ) ) {
            $ok = false;
        }
    }
    if ( ! file_exists( $dir . '/index.php' ) ) {
        mukhlesur_write_file_atomically( $dir . '/index.php', '<?php // Silence is golden' );
    }
    return $ok;
}

function mukhlesur_is_outside_web_root( $dir ) {
    $real_dir = realpath( $dir );
    $doc_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : false;
    if ( $real_dir === false || $doc_root === false || $doc_root === '' ) {
        return false;
    }
    $clean_dir = rtrim( $real_dir, '/\\' );
    $clean_doc = rtrim( $doc_root, '/\\' );
    if ( $clean_dir === $clean_doc ) {
        return false;
    }
    return strpos( $clean_dir . DIRECTORY_SEPARATOR, $clean_doc . DIRECTORY_SEPARATOR ) !== 0;
}

function mukhlesur_get_private_exports_root() {
    $folder_name = get_option( 'mukhlesur_vault_dir_name', '' );
    if ( empty( $folder_name ) || ! preg_match( '/^mukhlesur_vault_[a-f0-9]{24}$/', $folder_name ) ) {
        try {
            $rand = bin2hex( random_bytes( 12 ) );
        } catch ( Exception $e ) {
            $rand = substr( md5( wp_generate_password( 32, true, true ) . microtime( true ) ), 0, 24 );
        }
        $folder_name = 'mukhlesur_vault_' . $rand;
        update_option( 'mukhlesur_vault_dir_name', $folder_name, false );
    }

    // Reuse persisted vault path to prevent orphaning existing batches if permissions fluctuate
    $persisted_path = get_option( 'mukhlesur_vault_base_path', '' );
    if ( ! empty( $persisted_path ) && basename( $persisted_path ) === $folder_name && @is_dir( $persisted_path ) && @is_writable( $persisted_path ) ) {
        mukhlesur_protect_directory( $persisted_path );
        return $persisted_path;
    }

    // Prefer outside web root only when genuinely outside DOCUMENT_ROOT
    $parent_root = dirname( rtrim( ABSPATH, '/\\' ) );
    if ( ! empty( $parent_root ) && @is_dir( $parent_root ) && @is_writable( $parent_root ) && mukhlesur_is_outside_web_root( $parent_root ) ) {
        $outside_vault = $parent_root . '/' . $folder_name;
        if ( ( file_exists( $outside_vault ) || @wp_mkdir_p( $outside_vault ) ) && @is_writable( $outside_vault ) ) {
            mukhlesur_protect_directory( $outside_vault );
            update_option( 'mukhlesur_vault_base_path', $outside_vault, false );
            return $outside_vault;
        }
    }

    // Fallback: cryptographically unguessable folder inside WP_CONTENT_DIR
    $vault_dir = WP_CONTENT_DIR . '/' . $folder_name;
    if ( ! file_exists( $vault_dir ) && ! @wp_mkdir_p( $vault_dir ) ) {
        return '';
    }
    if ( ! @is_writable( $vault_dir ) ) {
        return '';
    }
    mukhlesur_protect_directory( $vault_dir );
    update_option( 'mukhlesur_vault_base_path', $vault_dir, false );
    return $vault_dir;
}

function mukhlesur_delete_dir_safely( $dir ) {
    if ( ! file_exists( $dir ) && ! is_link( $dir ) ) return 0;
    if ( is_link( $dir ) ) {
        return @unlink( $dir ) ? 1 : 0;
    }
    $deleted = 0;
    $cleanup_files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $cleanup_files as $file ) {
        $path = $file->getPathname();
        if ( $file->isLink() ) {
            if ( @unlink( $path ) ) $deleted++;
        } elseif ( $file->isDir() ) {
            @rmdir( $path );
        } else {
            if ( @unlink( $path ) ) $deleted++;
        }
    }
    @rmdir( $dir );
    return $deleted;
}

// --- Security Helpers ---
function mukhlesur_sanitize_batch_id( $id ) {
    return preg_replace( '/[^a-zA-Z0-9_\-]/', '', $id );
}

function mukhlesur_sanitize_target_folder( $folder ) {
    return preg_replace( '/[^a-zA-Z0-9_\-\/]/', '', $folder );
}

function mukhlesur_validate_path_containment( $target_path, $base_path ) {
    $real_target = realpath( $target_path );
    $real_base   = realpath( $base_path );
    if ( $real_target === false || $real_base === false ) {
        return false;
    }
    $clean_base = rtrim( $real_base, '/\\' );
    $clean_target = rtrim( $real_target, '/\\' );
    if ( $clean_target === $clean_base ) {
        return true;
    }
    return strpos( $clean_target, $clean_base . DIRECTORY_SEPARATOR ) === 0;
}

function mukhlesur_get_merged_media_map( $export_dir ) {
    $merged_map = array();
    
    // 1. Read the main media_map.json
    $main_map_file = $export_dir . '/media_map.json';
    if ( file_exists( $main_map_file ) ) {
        $main_map = json_decode( file_get_contents( $main_map_file ), true );
        if ( is_array( $main_map ) ) {
            $merged_map = $main_map;
        }
    }
    
    // 2. Read all pending files and merge them in memory (Read-Only)
    $pending_files = glob( $export_dir . '/media_map.pending.*.json' );
    if ( !empty( $pending_files ) ) {
        foreach ( $pending_files as $p_file ) {
            $p_content = @file_get_contents( $p_file );
            if ( $p_content ) {
                $p_map = json_decode( $p_content, true );
                if ( is_array( $p_map ) ) {
                    $merged_map = array_merge( $merged_map, $p_map );
                }
            }
        }
    }
    
    return $merged_map;
}
