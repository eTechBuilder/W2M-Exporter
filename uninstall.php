<?php
/**
 * Uninstall handler for W2M Exporter.
 * Removes temporary staging directories, scheduled cron events, and update transients.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Clear scheduled cleanup cron
wp_clear_scheduled_hook( 'mukhlesur_cleanup_cron' );

// Delete GitHub updater transients
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_mukhlesur_gh_upd_%' OR option_name LIKE '_transient_timeout_mukhlesur_gh_upd_%'" );

// Symlink-safe helper to recursively remove a directory
$mukhlesur_rmdir = function( $dir ) {
    if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
        return;
    }
    if ( is_link( $dir ) ) {
        @unlink( $dir );
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $it as $file ) {
        $path = $file->getPathname();
        if ( $file->isLink() ) {
            @unlink( $path );
        } elseif ( $file->isDir() ) {
            @rmdir( $path );
        } else {
            @unlink( $path );
        }
    }
    @rmdir( $dir );
};

$upload_dir = wp_upload_dir();
if ( ! empty( $upload_dir['basedir'] ) ) {
    $mukhlesur_rmdir( $upload_dir['basedir'] . '/mukhlesur_export' );
}
$mukhlesur_rmdir( WP_CONTENT_DIR . '/mukhlesur_private_exports' );

$vault_dir_name = get_option( 'mukhlesur_vault_dir_name', '' );
if ( ! empty( $vault_dir_name ) && preg_match( '/^mukhlesur_vault_[a-f0-9]{24}$/', $vault_dir_name ) ) {
    $mukhlesur_rmdir( WP_CONTENT_DIR . '/' . $vault_dir_name );
    $parent_root = dirname( rtrim( ABSPATH, '/\\' ) );
    if ( ! empty( $parent_root ) && @is_dir( $parent_root ) ) {
        $mukhlesur_rmdir( $parent_root . '/' . $vault_dir_name );
    }
}
$persisted_vault = get_option( 'mukhlesur_vault_base_path', '' );
$vault_base      = ! empty( $persisted_vault ) ? basename( $persisted_vault ) : '';
if ( ! empty( $vault_base ) && preg_match( '/^mukhlesur_vault_[a-f0-9]{24}$/', $vault_base ) && $vault_base === $vault_dir_name ) {
    $real_parent  = realpath( dirname( $persisted_vault ) );
    $allowed_parents = array_filter( array(
        realpath( WP_CONTENT_DIR ),
        realpath( dirname( rtrim( ABSPATH, '/\\' ) ) ),
    ) );
    if ( $real_parent !== false && in_array( $real_parent, $allowed_parents, true ) ) {
        $mukhlesur_rmdir( $persisted_vault );
    }
}
delete_option( 'mukhlesur_vault_dir_name' );
delete_option( 'mukhlesur_vault_base_path' );
