<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Security Check Helper
function mukhlesur_check_ajax_security() {
    check_ajax_referer( 'mukhlesur_exporter_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( 'Unauthorized' );
    }
}

// Private Manifest Path Helper
function mukhlesur_get_private_batch_dir( $batch_id ) {
    $root = mukhlesur_get_private_exports_root();
    // Fail closed: never build a path relative to the filesystem root
    if ( $root === '' || $batch_id === '' ) {
        return '';
    }
    return $root . '/' . $batch_id;
}

// Locked + atomic read-modify-write of manifest.json.
// A separate lock file is used so the manifest itself can be replaced atomically via rename().
function mukhlesur_manifest_mutate( $batch_id, $callback ) {
    if ( empty( $batch_id ) ) return false;
    $batch_dir = mukhlesur_get_private_batch_dir( $batch_id );
    if ( empty( $batch_dir ) ) return false;
    $manifest_path = $batch_dir . '/manifest.json';
    if ( ! file_exists( $manifest_path ) ) return false;

    $lock_fp = @fopen( $batch_dir . '/manifest.lock', 'c' );
    if ( ! is_resource( $lock_fp ) ) return false;

    $ok = false;
    if ( @flock( $lock_fp, LOCK_EX ) ) {
        clearstatcache( true, $manifest_path );
        $raw  = @file_get_contents( $manifest_path );
        $data = $raw ? json_decode( $raw, true ) : null;
        if ( is_array( $data ) ) {
            $data = call_user_func( $callback, $data );
            if ( is_array( $data ) ) {
                $encoded = wp_json_encode( $data, JSON_PRETTY_PRINT );
                $ok = ( $encoded !== false && mukhlesur_write_file_atomically( $manifest_path, $encoded ) );
            }
        }
        @flock( $lock_fp, LOCK_UN );
    }
    @fclose( $lock_fp );
    return $ok;
}

// Centralized Manifest State Updater (locked, atomic)
function mukhlesur_update_manifest_state($batch_id, $item_key, $status, $extra_data = array()) {
    if (empty($batch_id) || empty($item_key)) return;
    mukhlesur_manifest_mutate( $batch_id, function( $manifest_data ) use ( $item_key, $status, $extra_data ) {
        if ( ! isset( $manifest_data['items'] ) || ! is_array( $manifest_data['items'] ) ) {
            $manifest_data['items'] = array();
        }
        if ( ! isset( $manifest_data['items'][$item_key] ) ) {
            $manifest_data['items'][$item_key] = array();
        }
        $manifest_data['items'][$item_key]['status'] = $status;
        $manifest_data['items'][$item_key]['updated_at'] = current_time('mysql');
        if ( ! empty( $extra_data ) ) {
            $manifest_data['items'][$item_key] = array_merge( $manifest_data['items'][$item_key], $extra_data );
        }
        return $manifest_data;
    } );
}

// Deprecated: Cache Users logic removed to prevent memory limit crash on Massive Enterprise sites

// 2. Process Media
add_action( 'wp_ajax_mukhlesur_process_media', 'mukhlesur_ajax_process_media' );
function mukhlesur_ajax_process_media() {
    mukhlesur_check_ajax_security();
    
    $offset = isset( $_POST['offset'] ) ? max( 0, intval( $_POST['offset'] ) ) : 0;
    $raw_comp = isset( $_POST['compression'] ) ? sanitize_text_field( wp_unslash( $_POST['compression'] ) ) : 'none';
    $compression = in_array( $raw_comp, array( 'none', 'webp', 'avif' ), true ) ? $raw_comp : 'none';
    $maxSize = isset( $_POST['maxSize'] ) ? min( max( 5, intval( $_POST['maxSize'] ) ), 2048 ) : 200;
    $extensions = isset( $_POST['extensions'] ) ? sanitize_text_field( wp_unslash( $_POST['extensions'] ) ) : '';
    $filterType = isset( $_POST['filterType'] ) ? sanitize_text_field( wp_unslash( $_POST['filterType'] ) ) : 'all';
    $filterVal = isset( $_POST['filterVal'] ) ? sanitize_text_field( wp_unslash( $_POST['filterVal'] ) ) : '';
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( wp_unslash( $_POST['batch_id'] ) ) : 'default';
    if ( empty($batch_id) ) $batch_id = 'default';
    
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/class-media-processor.php';
    
    if ( $offset === 0 ) {
        $item_key = ($filterType === 'all') ? 'media' : 'media/' . str_replace('-', '/', $filterVal);
        mukhlesur_update_manifest_state($batch_id, ltrim($item_key, '/'), 'processing');
    }
    
    $processor = new Mukhlesur_Media_Processor( $offset, $compression, $maxSize, $extensions, $filterType, $filterVal, $batch_id );
    $result = $processor->process();
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( $result->get_error_message() );
    }
    
    wp_send_json_success( $result );
}

// 2.5 Get Media Stats
add_action( 'wp_ajax_mukhlesur_get_media_stats', 'mukhlesur_ajax_get_media_stats' );
function mukhlesur_ajax_get_media_stats() {
    mukhlesur_check_ajax_security();
    
    global $wpdb;
    $filter = isset($_POST['filter']) ? sanitize_text_field($_POST['filter']) : 'all';
    $extensions = isset($_POST['extensions']) ? sanitize_text_field($_POST['extensions']) : '';
    
    $mime_clause = "post_mime_type LIKE 'image/%'";
    if (!empty($extensions)) {
        $exts = array_map('trim', explode(',', strtolower($extensions)));
        $mime_additions = array();
        foreach ($exts as $ext) {
            $ext = ltrim($ext, '.');
            $check = wp_check_filetype('dummy.' . $ext);
            if (!empty($check['type'])) {
                $mime_additions[] = $wpdb->prepare("post_mime_type = %s", $check['type']);
            }
        }
        if (!empty($mime_additions)) {
            $mime_clause = "(" . $mime_clause . " OR " . implode(' OR ', $mime_additions) . ")";
        }
    }
    
    $results = array();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : 'default';
    if ( empty($batch_id) ) $batch_id = 'default';
    
    $vault_root = mukhlesur_get_private_exports_root();
    $zips_dir = $vault_root !== '' ? $vault_root . '/zips' : '';
    
    // Helper to check for zips
    $check_zips = function($target_folder) use ($zips_dir, $batch_id) {
        if ($zips_dir === '') {
            return array('is_zipped' => false, 'zip_urls' => array());
        }
        $safe_name = empty($target_folder) ? 'full' : preg_replace('/[^a-zA-Z0-9]+/', '_', trim($target_folder, '/'));
        $glob_dir = str_replace('\\', '/', $zips_dir);
        $zip_files = glob($glob_dir . '/' . $batch_id . '_' . $safe_name . '_part*.zip');
        
        if (!empty($zip_files)) {
            natsort($zip_files);
            $urls = array();
            foreach ($zip_files as $file) {
                $dl_nonce = wp_create_nonce('mukhlesur_dl_' . $batch_id . '_' . basename($file));
                $urls[] = array(
                    'url' => admin_url('admin-ajax.php?action=mukhlesur_download_zip&batch_id=' . $batch_id . '&file=' . basename($file) . '&_wpnonce=' . $dl_nonce)
                );
            }
            return array('is_zipped' => true, 'zip_urls' => $urls);
        }
        return array('is_zipped' => false, 'zip_urls' => array());
    };
    
    if ($filter === 'all') {
        $count = $wpdb->get_var("SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND $mime_clause");
        $zip_info = $check_zips('media');
        $results[] = array_merge(array('label' => 'Total', 'year' => '', 'count' => $count, 'value' => 'all'), $zip_info);
    } elseif ($filter === 'year') {
        $years = $wpdb->get_results("
            SELECT YEAR(post_date) as year, COUNT(ID) as count 
            FROM {$wpdb->posts} 
            WHERE post_type = 'attachment' AND $mime_clause 
            GROUP BY YEAR(post_date) 
            ORDER BY year DESC
        ");
        foreach ($years as $y) {
            $zip_info = $check_zips('media/' . $y->year);
            $results[] = array_merge(array('label' => $y->year, 'year' => $y->year, 'count' => $y->count, 'value' => $y->year), $zip_info);
        }
    } elseif ($filter === 'month') {
        $months = $wpdb->get_results("
            SELECT YEAR(post_date) as year, MONTH(post_date) as month, COUNT(ID) as count 
            FROM {$wpdb->posts} 
            WHERE post_type = 'attachment' AND $mime_clause 
            GROUP BY YEAR(post_date), MONTH(post_date) 
            ORDER BY year DESC, month DESC
        ");
        foreach ($months as $m) {
            $dateObj = DateTime::createFromFormat('!m', $m->month);
            $monthName = $dateObj->format('F');
            $val = $m->year . '-' . sprintf('%02d', $m->month);
            $zip_info = $check_zips('media/' . str_replace('-', '/', $val));
            $results[] = array_merge(array('label' => $monthName, 'year' => $m->year, 'count' => $m->count, 'value' => $val), $zip_info);
        }
    }
    
    wp_send_json_success( $results );
}

// 3. Process Posts
add_action( 'wp_ajax_mukhlesur_process_posts', 'mukhlesur_ajax_process_posts' );
function mukhlesur_ajax_process_posts() {
    mukhlesur_check_ajax_security();
    
    $offset = isset( $_POST['offset'] ) ? max( 0, intval( $_POST['offset'] ) ) : 0;
    $limit  = isset( $_POST['limit'] ) ? min( max( 1, intval( $_POST['limit'] ) ), 200 ) : 50;
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( wp_unslash( $_POST['batch_id'] ) ) : 'default';
    $mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'all';
    $is_custom_range = ($mode === 'custom' || $mode === 'date_range');
    $raw_start = ($is_custom_range && !empty($_POST['startDate'])) ? sanitize_text_field( wp_unslash( $_POST['startDate'] ) ) : '';
    $raw_end = ($is_custom_range && !empty($_POST['endDate'])) ? sanitize_text_field( wp_unslash( $_POST['endDate'] ) ) : '';
    $start_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_start) ? $raw_start : '';
    $end_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_end) ? $raw_end : '';
    if ( empty($batch_id) ) $batch_id = 'default';
    
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/class-tiptap-converter.php';
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/class-json-converter.php';
    
    if ( $offset === 0 ) {
        mukhlesur_update_manifest_state($batch_id, 'posts', 'processing');
    }
    
    $converter = new Mukhlesur_JSON_Converter( $offset, $limit, $start_date, $end_date, $batch_id );
    $result = $converter->process();
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( $result->get_error_message() );
    }
    
    wp_send_json_success( $result );
}

// 4. Export DB
add_action( 'wp_ajax_mukhlesur_export_db', 'mukhlesur_ajax_export_db' );
function mukhlesur_ajax_export_db() {
    mukhlesur_check_ajax_security();
    
    $mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'all';
    $raw_start = ($mode === 'custom' && !empty($_POST['startDate'])) ? sanitize_text_field( wp_unslash( $_POST['startDate'] ) ) : '';
    $raw_end = ($mode === 'custom' && !empty($_POST['endDate'])) ? sanitize_text_field( wp_unslash( $_POST['endDate'] ) ) : '';
    $start_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_start) ? $raw_start : '';
    $end_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_end) ? $raw_end : '';
    
    $current_table = isset( $_POST['current_table'] ) ? sanitize_text_field( wp_unslash( $_POST['current_table'] ) ) : '';
    $offset = isset( $_POST['offset'] ) ? max( 0, intval( $_POST['offset'] ) ) : 0;
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( wp_unslash( $_POST['batch_id'] ) ) : 'default';
    if ( empty($batch_id) ) $batch_id = 'default';
    $extensions = isset( $_POST['extensions'] ) ? sanitize_text_field( wp_unslash( $_POST['extensions'] ) ) : '';
    
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/class-db-exporter.php';
    
    if ( $offset === 0 ) {
        mukhlesur_update_manifest_state($batch_id, 'db', 'processing');
    }
    
    $exporter = new Mukhlesur_DB_Exporter( $mode, $start_date, $end_date, $current_table, $offset, $batch_id, $extensions );
    $result = $exporter->process();
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( $result->get_error_message() );
    }
    
    wp_send_json_success( $result );
}

// 5. Generate ZIP
add_action( 'wp_ajax_mukhlesur_generate_zip', 'mukhlesur_ajax_generate_zip' );
function mukhlesur_ajax_generate_zip() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( wp_unslash( $_POST['batch_id'] ) ) : 'default';
    if ( empty($batch_id) ) $batch_id = 'default';
    $maxSize = isset( $_POST['maxSize'] ) ? min( max( 5, intval( $_POST['maxSize'] ) ), 2048 ) : 200;
    $target_folder = isset( $_POST['target_folder'] ) ? mukhlesur_sanitize_target_folder( wp_unslash( $_POST['target_folder'] ) ) : '';
    $offset = isset( $_POST['offset'] ) ? max( 0, intval( $_POST['offset'] ) ) : 0;
    $part_num = isset( $_POST['part_num'] ) ? max( 1, intval( $_POST['part_num'] ) ) : 1;
    $current_raw_size = isset( $_POST['current_raw_size'] ) ? max( 0, intval( $_POST['current_raw_size'] ) ) : 0;
    
    require_once MUKHLESUR_EXPORTER_PLUGIN_DIR . 'includes/class-zip-maker.php';
    
    if ( $offset === 0 && $part_num === 1 ) {
        mukhlesur_update_manifest_state($batch_id, $target_folder, 'processing');
    }
    
    $zipper = new Mukhlesur_Zip_Maker( $batch_id, $maxSize, $target_folder, $offset, $part_num, $current_raw_size );
    $result = $zipper->create_zip();
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( $result->get_error_message() );
    }
    
    if ( is_array($result) ) {
        $status = ( !empty($result['is_done']) && !empty($result['zip_urls']) ) ? 'compressed' : ( !empty($result['is_done']) ? 'empty' : 'processing' );
        $new_raw_files = !empty($result['raw_files']) ? $result['raw_files'] : array();
        $new_chunks    = !empty($result['zip_urls']) ? $result['zip_urls'] : null;

        // Deep-merge raw_files inside the manifest lock to prevent lost updates and duplicates
        if ( $target_folder !== '' ) {
            mukhlesur_manifest_mutate( $batch_id, function( $manifest_data ) use ( $target_folder, $status, $new_raw_files, $new_chunks ) {
                if ( ! isset( $manifest_data['items'] ) || ! is_array( $manifest_data['items'] ) ) {
                    $manifest_data['items'] = array();
                }
                $item = isset( $manifest_data['items'][$target_folder] ) && is_array( $manifest_data['items'][$target_folder] ) ? $manifest_data['items'][$target_folder] : array();
                $merged_files = array();
                $existing = isset( $item['raw_files'] ) && is_array( $item['raw_files'] ) ? $item['raw_files'] : array();
                foreach ( $existing as $f ) {
                    if ( isset( $f['file'] ) ) {
                        $merged_files[$f['file']] = $f;
                    }
                }
                foreach ( $new_raw_files as $f ) {
                    if ( isset( $f['file'] ) ) {
                        $merged_files[$f['file']] = $f;
                    }
                }
                $item['raw_files']  = array_values( $merged_files );
                $item['status']     = $status;
                $item['updated_at'] = current_time('mysql');
                if ( $new_chunks !== null ) {
                    $item['chunks'] = $new_chunks;
                }
                $manifest_data['items'][$target_folder] = $item;
                return $manifest_data;
            } );
        }
        
        wp_send_json_success( $result );
    } else {
        wp_send_json_error( 'Failed to create ZIP chunks' );
    }
}

// 6. Optimize DB (Add Index)
add_action( 'wp_ajax_mukhlesur_optimize_db', 'mukhlesur_ajax_optimize_db' );
function mukhlesur_ajax_optimize_db() {
    mukhlesur_check_ajax_security();
    
    global $wpdb;
    
    // Check if index exists
    $index_exists = $wpdb->get_row("SHOW INDEX FROM {$wpdb->posts} WHERE Key_name = 'idx_post_date'");
    
    if ( $index_exists ) {
        wp_send_json_success( 'Index already exists.' );
    } else {
        // Attempt to create index
        $result = $wpdb->query("ALTER TABLE {$wpdb->posts} ADD INDEX idx_post_date (post_date)");
        
        if ( $result !== false ) {
            wp_send_json_success( 'Index created successfully!' );
        } else {
            wp_send_json_error( 'Failed to create index. Your database user might not have ALTER privileges. Please run the SQL manually.' );
        }
    }
}

// 7. Check Existing Zips for State Persistence
add_action( 'wp_ajax_mukhlesur_check_existing_zips', 'mukhlesur_ajax_check_existing_zips' );
function mukhlesur_ajax_check_existing_zips() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : 'default';
    if ( empty($batch_id) ) $batch_id = 'default';
    
    $upload_dir = wp_upload_dir();
    $vault_root = mukhlesur_get_private_exports_root();
    $base_export_dir = $vault_root !== '' ? $vault_root . '/zips' : '';
    
    $check_zips = function($target_folder) use ($base_export_dir, $batch_id) {
        if ($base_export_dir === '') {
            return array('is_zipped' => false, 'zip_urls' => array());
        }
        $safe_name = empty($target_folder) ? 'full' : preg_replace('/[^a-zA-Z0-9]+/', '_', trim($target_folder, '/'));
        $glob_dir = str_replace('\\', '/', $base_export_dir);
        clearstatcache();
        $zip_files = glob($glob_dir . '/' . $batch_id . '_' . $safe_name . '_part*.zip');
        
        if (!empty($zip_files)) {
            natsort($zip_files);
            $urls = array();
            foreach ($zip_files as $z) {
                $dl_nonce = wp_create_nonce('mukhlesur_dl_' . $batch_id . '_' . basename($z));
                $urls[] = array(
                    'file' => basename($z),
                    'url' => admin_url('admin-ajax.php?action=mukhlesur_download_zip&batch_id=' . $batch_id . '&file=' . basename($z) . '&_wpnonce=' . $dl_nonce)
                );
            }
            return array('is_zipped' => true, 'zip_urls' => $urls);
        }
        return array('is_zipped' => false, 'zip_urls' => array());
    };
    
    $db_info = $check_zips('db');
    $posts_info = $check_zips('posts');
    
    wp_send_json_success( array(
        'db' => $db_info,
        'posts' => $posts_info
    ) );
}

// 8. Init Manifest (Atomic Write)
add_action( 'wp_ajax_mukhlesur_init_manifest', 'mukhlesur_ajax_init_manifest' );
function mukhlesur_ajax_init_manifest() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : '';
    $config_json = isset( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : '{}';
    $config = ( is_string( $config_json ) && strlen( $config_json ) <= 20000 ) ? json_decode( $config_json, true ) : null;
    if ( ! is_array( $config ) ) {
        $config = array();
    }
    
    if ( empty( $batch_id ) ) {
        wp_send_json_error( 'No batch ID' );
    }
    
    $private_root = mukhlesur_get_private_exports_root();
    if ( empty( $private_root ) ) {
        wp_send_json_error( 'Export vault directory is not writable.' );
    }
    $batch_dir = $private_root . '/' . $batch_id;
    
    if ( ! file_exists( $batch_dir ) && ! wp_mkdir_p( $batch_dir ) ) {
        wp_send_json_error( 'Failed to create batch directory.' );
    }
    if ( ! mukhlesur_protect_directory( $batch_dir ) ) {
        wp_send_json_error( 'Failed to write directory protection files.' );
    }
    
    $manifest_path = $batch_dir . '/manifest.json';
    
    // Only init if it doesn't exist to prevent overwriting progress
    if ( ! file_exists( $manifest_path ) ) {
        $initial_state = array(
            'batch_id' => $batch_id,
            'config' => $config,
            'created_at' => current_time('mysql'),
            'status' => 'pending',
            'items' => array()
        );
        
        $encoded = wp_json_encode( $initial_state, JSON_PRETTY_PRINT );
        if ( $encoded === false || ! mukhlesur_write_file_atomically( $manifest_path, $encoded ) ) {
            wp_send_json_error( 'Failed to initialize manifest.json (disk may be full).' );
        }
    }
    
    wp_send_json_success( 'Manifest initialized' );
}

// 9. Get Batch History
add_action( 'wp_ajax_mukhlesur_get_batch_history', 'mukhlesur_ajax_get_batch_history' );
function mukhlesur_ajax_get_batch_history() {
    mukhlesur_check_ajax_security();
    
    $private_dir = mukhlesur_get_private_exports_root();
    $history = array();
    
    if ( file_exists( $private_dir ) ) {
        $glob_dir = str_replace('\\', '/', $private_dir);
        $directories = glob( $glob_dir . '/*', GLOB_ONLYDIR );
        if ( $directories ) {
            foreach ( $directories as $dir ) {
                $batch_id = basename( $dir );
                if ( $batch_id === 'zips' ) continue;
                $manifest_path = $dir . '/manifest.json';
                if ( ! file_exists( $manifest_path ) ) continue;
                
                $date_str = date( 'Y-m-d H:i:s', filemtime( $dir ) );
                $manifest = json_decode( file_get_contents( $manifest_path ), true );
                if ( isset( $manifest['created_at'] ) ) {
                    $date_str = $manifest['created_at'];
                }
                
                $history[] = array(
                    'id' => $batch_id,
                    'date' => $date_str
                );
            }
        }
    }
    
    // Sort by date desc
    usort($history, function($a, $b) {
        return strtotime($b['date']) - strtotime($a['date']);
    });
    
    wp_send_json_success( $history );
}

// 10. Delete Zip (Soft Delete in manifest)
add_action( 'wp_ajax_mukhlesur_delete_zip', 'mukhlesur_ajax_delete_zip' );
function mukhlesur_ajax_delete_zip() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : '';
    $target_folder = isset( $_POST['target_folder'] ) ? mukhlesur_sanitize_target_folder( $_POST['target_folder'] ) : '';
    
    if ( empty( $batch_id ) || empty( $target_folder ) ) {
        wp_send_json_error( 'Invalid request' );
    }
    
    $vault_root = mukhlesur_get_private_exports_root();
    if ( $vault_root === '' ) {
        wp_send_json_error( 'Export vault directory is not available.' );
    }
    $base_export_dir = $vault_root . '/zips';
    $safe_name = preg_replace('/[^a-zA-Z0-9]+/', '_', trim($target_folder, '/'));
    
    // Delete actual files
    $glob_dir = str_replace('\\', '/', $base_export_dir);
    $zip_files = glob($glob_dir . '/' . $batch_id . '_' . $safe_name . '_part*.zip');
    if ( !empty($zip_files) ) {
        foreach ( $zip_files as $file ) {
            @unlink($file);
        }
    }
    
    // Update manifest.json (Soft Delete)
    // Update manifest.json (Soft Delete)
    // Key must match generate_zip()'s manifest key ($target_folder) for state consistency
    mukhlesur_update_manifest_state($batch_id, $target_folder, 'deleted');
    
    wp_send_json_success( 'Deleted successfully' );
}

// 11. Delete Entire Batch
add_action( 'wp_ajax_mukhlesur_delete_entire_batch', 'mukhlesur_ajax_delete_entire_batch' );
function mukhlesur_ajax_delete_entire_batch() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : '';
    
    if ( empty( $batch_id ) ) {
        wp_send_json_error( 'Invalid request' );
    }
    
    $vault_root = mukhlesur_get_private_exports_root();
    $private_batch_dir = mukhlesur_get_private_batch_dir( $batch_id );
    if ( $vault_root === '' || $private_batch_dir === '' ) {
        // Fail closed: without a valid vault root no path may be built
        wp_send_json_error( 'Export vault directory is not available.' );
    }
    $upload_dir = wp_upload_dir();
    $batch_dir = $upload_dir['basedir'] . '/mukhlesur_export/' . $batch_id;
    
    if ( function_exists('mukhlesur_delete_dir_safely') ) {
        mukhlesur_delete_dir_safely( $batch_dir );
        mukhlesur_delete_dir_safely( $private_batch_dir );
    }
    
    // Delete all zips for this batch
    $zips_dir = $vault_root . '/zips';
    $glob_dir = str_replace('\\', '/', $zips_dir);
    $zip_files = glob($glob_dir . '/' . $batch_id . '_*.zip');
    if ( !empty($zip_files) ) {
        foreach ( $zip_files as $file ) {
            @unlink($file);
        }
    }
    
    wp_send_json_success( 'Entire batch deleted successfully' );
}

// 14. Download ZIP File
add_action( 'wp_ajax_mukhlesur_download_zip', 'mukhlesur_ajax_download_zip' );
function mukhlesur_ajax_download_zip() {
    // Basic capabilities check (Nonce not strictly needed for a direct GET download link, but good for security)
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Unauthorized' );
    }
    
    // We expect batch_id and file in the GET request
    $batch_id = isset( $_GET['batch_id'] ) ? mukhlesur_sanitize_batch_id( wp_unslash( $_GET['batch_id'] ) ) : '';
    $file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
    
    if ( empty( $batch_id ) || empty( $file ) || strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) !== 'zip' ) {
        wp_die( 'Invalid request' );
    }

    // File-specific CSRF protection for download links
    check_ajax_referer( 'mukhlesur_dl_' . $batch_id . '_' . $file, '_wpnonce' );
    
    $vault_root = mukhlesur_get_private_exports_root();
    if ( $vault_root === '' ) {
        wp_die( 'Export vault directory is not available.' );
    }
    $zips_dir = $vault_root . '/zips';
    $file_path = $zips_dir . '/' . $file;
    
    // Ensure the requested file actually belongs to the specified batch_id
    if ( strpos( $file, $batch_id . '_' ) !== 0 ) {
        wp_die( 'Access denied' );
    }
    
    if ( !file_exists( $file_path ) ) {
        wp_die( 'File not found' );
    }
    
    // Verify path containment
    if ( !mukhlesur_validate_path_containment( $file_path, $zips_dir ) ) {
        wp_die( 'Invalid file path' );
    }
    
    // Serve the file
    header('Content-Description: File Transfer');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($file_path) . '"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($file_path));
    
    // Clean all output buffers before sending file to prevent memory exhaustion
    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 0 );
    }
    if (ob_get_level()) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }
    
    readfile($file_path);
    exit;
}

// 12. Report Failure
add_action( 'wp_ajax_mukhlesur_report_failure', 'mukhlesur_ajax_report_failure' );
function mukhlesur_ajax_report_failure() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : '';
    $item_key = isset( $_POST['item_key'] ) ? mukhlesur_sanitize_target_folder( $_POST['item_key'] ) : '';
    $error_msg = isset( $_POST['error_msg'] ) ? sanitize_textarea_field( $_POST['error_msg'] ) : 'Unknown error';
    
    if ( !empty($batch_id) && !empty($item_key) ) {
        mukhlesur_update_manifest_state($batch_id, $item_key, 'failed', array('error' => $error_msg));
        wp_send_json_success('Failure reported');
    }
    wp_send_json_error('Invalid parameters');
}

// 13. Mark Downloaded
add_action( 'wp_ajax_mukhlesur_mark_downloaded', 'mukhlesur_ajax_mark_downloaded' );
function mukhlesur_ajax_mark_downloaded() {
    mukhlesur_check_ajax_security();
    
    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : '';
    $item_key = isset( $_POST['item_key'] ) ? mukhlesur_sanitize_target_folder( $_POST['item_key'] ) : '';
    
    if ( !empty($batch_id) && !empty($item_key) ) {
        mukhlesur_update_manifest_state($batch_id, $item_key, 'downloaded');
        wp_send_json_success('Marked as downloaded');
    }
    wp_send_json_error('Invalid parameters');
}

// 15. Manual Clean All Staging Files (Shared Hosting Disk Cleanup)
add_action( 'wp_ajax_mukhlesur_clean_all_staging', 'mukhlesur_ajax_clean_all_staging' );
function mukhlesur_ajax_clean_all_staging() {
    mukhlesur_check_ajax_security();

    $upload_dir = wp_upload_dir();
    $dirs = array(
        $upload_dir['basedir'] . '/mukhlesur_export',
        mukhlesur_get_private_exports_root(),
        WP_CONTENT_DIR . '/mukhlesur_private_exports'
    );

    $deleted_files = 0;
    if ( function_exists('mukhlesur_delete_dir_safely') ) {
        foreach ( $dirs as $dir ) {
            $deleted_files += mukhlesur_delete_dir_safely( $dir );
        }
    }

    wp_send_json_success( array( 'deleted_files' => $deleted_files ) );
}

// 16. Check if media_map.json exists for batch before Content/DB export
add_action( 'wp_ajax_mukhlesur_check_media_map', 'mukhlesur_ajax_check_media_map' );
function mukhlesur_ajax_check_media_map() {
    mukhlesur_check_ajax_security();

    $batch_id = isset( $_POST['batch_id'] ) ? mukhlesur_sanitize_batch_id( $_POST['batch_id'] ) : '';
    if ( empty( $batch_id ) ) {
        wp_send_json_success( array( 'has_media_map' => false ) );
    }

    $batch_dir = mukhlesur_get_private_batch_dir( $batch_id );
    if ( $batch_dir === '' ) {
        wp_send_json_success( array( 'has_media_map' => false ) );
    }
    $has_map = file_exists( $batch_dir . '/media_map.json' ) || ! empty( glob( $batch_dir . '/media_map.pending.*.json' ) );
    wp_send_json_success( array( 'has_media_map' => $has_map ) );
}
