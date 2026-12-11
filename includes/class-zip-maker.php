<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Mukhlesur_Zip_Maker {
    private $base_export_dir;
    private $batch_id;
    private $max_size_bytes;
    private $target_folder;
    private $target_dir;
    private $offset;
    private $part_num;
    private $current_raw_size;
    private $private_batch_dir;
    
    public function __construct($batch_id = 'default', $maxSize = 200, $target_folder = '', $offset = 0, $part_num = 1, $current_raw_size = 0) {
        $this->batch_id = $batch_id;
        $this->max_size_bytes = $maxSize * 1024 * 1024; // MB to Bytes
        $this->target_folder = $target_folder;
        $this->offset = $offset;
        $this->part_num = $part_num;
        $this->current_raw_size = $current_raw_size;
        
        $private_export_dir = mukhlesur_get_private_exports_root();
        if ( empty( $private_export_dir ) ) {
            $this->target_dir = '';
            return;
        }
        $this->base_export_dir = $private_export_dir . '/zips';
        
        if ( !file_exists($this->base_export_dir) ) {
            wp_mkdir_p($this->base_export_dir);
        }
        mukhlesur_protect_directory( $this->base_export_dir );
        
        $this->private_batch_dir = $private_export_dir . '/' . $this->batch_id;
        
        if ( !empty($this->target_folder) ) {
            $this->target_dir = $this->private_batch_dir . '/' . ltrim($this->target_folder, '/');
        } else {
            $this->target_dir = $this->private_batch_dir;
        }
        
        if ( file_exists( $this->target_dir ) ) {
            if ( !mukhlesur_validate_path_containment($this->target_dir, $private_export_dir) ) {
                $this->target_dir = ''; // Invalid path, prevent further action
            }
        } elseif ( strpos( $this->target_folder, '..' ) !== false || strpos( $this->batch_id, '..' ) !== false ) {
            // Target already zipped and removed: realpath() cannot be used, so only reject traversal
            $this->target_dir = '';
        }
    }
    
    /**
     * Public entry point. Serializes concurrent / retried requests for the same batch+target
     * with a lock so two requests can never write the same ZIP at once.
     */
    public function create_zip() {
        if ( empty( $this->target_dir ) ) {
            return new WP_Error( 'invalid_target_dir', 'Invalid ZIP target directory.' );
        }
        $safe_name = empty($this->target_folder) ? 'full' : preg_replace('/[^a-zA-Z0-9]+/', '_', trim($this->target_folder, '/'));
        $lock_path = $this->base_export_dir . '/' . $this->batch_id . '_' . $safe_name . '.lock';
        $lock_fp   = @fopen( $lock_path, 'c' );
        if ( is_resource( $lock_fp ) ) {
            @flock( $lock_fp, LOCK_EX );
        }
        try {
            $result = $this->create_zip_locked( $safe_name );
        } finally {
            if ( is_resource( $lock_fp ) ) {
                @flock( $lock_fp, LOCK_UN );
                @fclose( $lock_fp );
            }
        }
        return $result;
    }

    /**
     * Returns download info for ZIP parts that already exist for this batch+target.
     */
    private function collect_existing_zip_urls( $safe_name ) {
        $urls  = array();
        $parts = glob( str_replace( '\\', '/', $this->base_export_dir ) . '/' . $this->batch_id . '_' . $safe_name . '_part*.zip' );
        if ( empty( $parts ) ) {
            return $urls;
        }
        natsort( $parts );
        foreach ( $parts as $zfile ) {
            if ( ! is_file( $zfile ) || is_link( $zfile ) ) continue;
            $hash = hash_file( 'sha256', $zfile );
            $size = filesize( $zfile );
            if ( $hash === false || $size === false ) continue;
            $dl_nonce = wp_create_nonce( 'mukhlesur_dl_' . $this->batch_id . '_' . basename( $zfile ) );
            $urls[] = array(
                'url' => admin_url( 'admin-ajax.php?action=mukhlesur_download_zip&batch_id=' . $this->batch_id . '&file=' . basename( $zfile ) . '&_wpnonce=' . $dl_nonce ),
                'hash' => $hash,
                'size_bytes' => $size
            );
        }
        return $urls;
    }

    private function create_zip_locked( $safe_name ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return false;
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 );
        }
        
        if ( empty( $this->target_dir ) ) {
            return new WP_Error( 'invalid_target_dir', 'Invalid ZIP target directory.' );
        }
        if ( ! file_exists( $this->target_dir ) ) {
            // Already zipped (e.g. a retried request after the final chunk finished): return existing parts
            return array('is_done' => true, 'zip_urls' => $this->collect_existing_zip_urls( $safe_name ));
        }
        
        $zip_urls = array();
        $part_num = $this->part_num;
        $current_raw_size = $this->current_raw_size;
        $offset = $this->offset;
        
        // Fresh run: remove stale parts of an older run so they never show up in the download list
        if ( $offset === 0 && $part_num === 1 ) {
            $old_parts = glob( str_replace( '\\', '/', $this->base_export_dir ) . '/' . $this->batch_id . '_' . $safe_name . '_part*.zip' );
            if ( ! empty( $old_parts ) ) {
                foreach ( $old_parts as $old_part ) {
                    if ( is_file( $old_part ) ) {
                        @unlink( $old_part );
                    }
                }
            }
        }
        
        $zip = new ZipArchive();
        $zip_filename = $this->base_export_dir . '/' . $this->batch_id . '_' . $safe_name . '_part' . $part_num . '.zip';
        
        // Open zip (overwrite on fresh offset=0 run; append on subsequent chunks)
        $zip_mode = (file_exists($zip_filename) && $offset > 0) ? 0 : (ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ( $zip->open( $zip_filename, $zip_mode ) !== true ) {
            return new WP_Error( 'zip_open_failed', 'Failed to open ZIP archive for writing: ' . basename( $zip_filename ) );
        }
        
        $file_list_json = $this->target_dir . '/.mukhlesur_zip_files.json';
        
        if ( $offset === 0 ) {
            $files_array = array();
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $this->target_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ( $files as $name => $file ) {
                if ( $file->isLink() ) continue;
                if ( ! $file->isDir() ) {
                    if ( $file->getFilename() === '.mukhlesur_zip_files.json' ) continue;
                    $real_file = $file->getRealPath();
                    if ( $real_file && mukhlesur_validate_path_containment( $real_file, $this->target_dir ) ) {
                        $files_array[] = $real_file;
                    }
                }
            }
            sort($files_array); // Ensure deterministic order across requests
            if ( ! mukhlesur_write_file_atomically($file_list_json, json_encode($files_array)) ) {
                $zip->close();
                return new WP_Error( 'zip_list_write_failed', 'Failed to write ZIP file list (disk may be full).' );
            }
        }
        
        if (!file_exists($file_list_json)) {
            return false;
        }
        
        $all_files = json_decode(file_get_contents($file_list_json), true);
        if (!is_array($all_files)) {
            return false;
        }
        
        $limit = 150; // Safe chunk size for shared hosting to avoid PHP timeouts
        $chunk_files = array_slice($all_files, $offset, $limit);
        
        $processed = 0;
        $raw_files = array();
        
        foreach ( $chunk_files as $file_path ) {
            if ( !file_exists($file_path) || is_link($file_path) || !mukhlesur_validate_path_containment($file_path, $this->target_dir) ) continue;
            
            $file_size = filesize($file_path);
            
            // If adding this file exceeds the max size (and the zip is not empty)
            if ( $current_raw_size > 0 && ($current_raw_size + $file_size) > $this->max_size_bytes ) {
                if ( ! $zip->close() ) {
                    return new WP_Error( 'zip_close_failed', 'Failed to finalize ZIP part (disk may be full).' );
                }
                
                // Start new zip
                $part_num++;
                $zip_filename = $this->base_export_dir . '/' . $this->batch_id . '_' . $safe_name . '_part' . $part_num . '.zip';
                $zip = new ZipArchive();
                if ( $zip->open( $zip_filename, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
                    return new WP_Error( 'zip_open_failed', 'Failed to create next ZIP part.' );
                }
                $current_raw_size = 0;
            }
            
            // Get path relative to the target directory so the zip structure is clean
            $real_target = realpath($this->target_dir);
            if ($real_target === false) {
                continue; // Skip if realpath fails to prevent crash
            }
            $relative_path = ltrim( str_replace('\\', '/', $this->target_folder . '/' . substr( $file_path, strlen( $real_target ) + 1 )), '/' );
            
            // Idempotent: a retried chunk must never add the same entry twice
            if ( $zip->locateName( $relative_path ) === false ) {
                if ( ! $zip->addFile( $file_path, $relative_path ) ) {
                    $zip->close();
                    return new WP_Error( 'zip_add_failed', 'Failed to add file to ZIP: ' . basename( $file_path ) );
                }
                // Skip wasteful DEFLATE re-compression on already-compressed media files
                $ext_lower = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
                if ( in_array( $ext_lower, array( 'webp', 'avif', 'jpg', 'jpeg', 'png', 'gif', 'mp4', 'webm', 'zip' ), true ) && method_exists( $zip, 'setCompressionName' ) ) {
                    $zip->setCompressionName( $relative_path, ZipArchive::CM_STORE );
                }
            }
            $current_raw_size += $file_size;
            
            // Collect hash incrementally
            $raw_files[] = array(
                'file' => str_replace('\\', '/', $relative_path),
                'hash' => hash_file('sha256', $file_path),
                'size_bytes' => $file_size
            );
            
            $processed++;
        }
        
        // Save the current state of zip
        if ( ! $zip->close() ) {
            return new WP_Error( 'zip_close_failed', 'Failed to write ZIP archive (disk may be full).' );
        }
        
        if ( ($this->offset + $limit) >= count($all_files) ) {
            // Processing is fully complete
            // Clear stat cache to ensure we get fresh filesize after ZipArchive close
            clearstatcache();
            usleep(200000); // 200ms delay to ensure Windows file lock is completely released

            $zip_urls = array();
            for ($i = 1; $i <= $part_num; $i++) {
                $zfile = $this->base_export_dir . '/' . $this->batch_id . '_' . $safe_name . '_part' . $i . '.zip';
                
                if ( ! file_exists($zfile) ) {
                    return new WP_Error( 'zip_missing', 'Generated ZIP file is missing: ' . basename($zfile) );
                }
                $hash = hash_file('sha256', $zfile);
                $size = filesize($zfile);
                if ( $hash === false || $size === false ) {
                    return new WP_Error( 'zip_stat_failed', 'Failed to compute checksum or size for ZIP: ' . basename($zfile) );
                }
                @chmod($zfile, 0640);
                
                $dl_nonce = wp_create_nonce('mukhlesur_dl_' . $this->batch_id . '_' . basename($zfile));
                $zip_urls[] = array(
                    'url' => admin_url('admin-ajax.php?action=mukhlesur_download_zip&batch_id=' . $this->batch_id . '&file=' . basename($zfile) . '&_wpnonce=' . $dl_nonce),
                    'hash' => $hash,
                    'size_bytes' => $size
                );
            }
            
            // Delete the target directory now that everything is zipped (symlink-safe)
            if ( $this->target_dir !== $this->private_batch_dir ) {
                @unlink($file_list_json);
                if ( function_exists('mukhlesur_delete_dir_safely') ) {
                    mukhlesur_delete_dir_safely( $this->target_dir );
                }
            }
            
            return array(
                'is_done' => true,
                'zip_urls' => $zip_urls,
                'raw_files' => $raw_files
            );
        } else {
            // Not done yet, need another chunk
            return array(
                'is_done' => false,
                'offset' => $this->offset + $limit,
                'part_num' => $part_num,
                'current_raw_size' => $current_raw_size,
                'raw_files' => $raw_files
            );
        }
    }
}
