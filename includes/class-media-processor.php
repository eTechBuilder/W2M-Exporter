<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Mukhlesur_Media_Processor {
    private $offset;
    private $compression;
    private $maxSize;
    private $extensions;
    private $filterType;
    private $filterVal;
    private $export_dir;
    
    public function __construct( $offset, $compression, $maxSize, $extensions, $filterType, $filterVal, $batch_id = 'default' ) {
        $this->offset = $offset;
        $this->compression = $compression;
        $this->maxSize = $maxSize;
        $this->extensions = $extensions;
        $this->filterType = $filterType;
        $this->filterVal = $filterVal;
        
        $private_export_dir = mukhlesur_get_private_exports_root();
        if ( empty( $private_export_dir ) ) {
            $this->export_dir = '';
            return;
        }
        $this->export_dir = $private_export_dir . '/' . $batch_id;
        
        if ( ! file_exists( $this->export_dir ) ) {
            wp_mkdir_p( $this->export_dir );
        }
        
        if ( !mukhlesur_validate_path_containment($this->export_dir, $private_export_dir) ) {
            $this->export_dir = ''; // Prevent writing if invalid
        }
    }
    
    public function process() {
        global $wpdb;

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 );
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            @wp_raise_memory_limit( 'image' );
        }

        if ( empty( $this->export_dir ) ) {
            return new WP_Error( 'invalid_export_dir', 'Invalid or unwritable export directory.' );
        }
        
        $mime_clause = "post_mime_type LIKE 'image/%'";
        if (!empty($this->extensions)) {
            $exts = array_map('trim', explode(',', strtolower($this->extensions)));
            $mime_additions = array();
            foreach ($exts as $ext) {
                $ext = ltrim($ext, '.'); // handle if user typed ".zip"
                $check = wp_check_filetype('dummy.' . $ext);
                if (!empty($check['type'])) {
                    $mime_additions[] = $wpdb->prepare("post_mime_type = %s", $check['type']);
                }
            }
            if (!empty($mime_additions)) {
                $mime_clause = "(" . $mime_clause . " OR " . implode(' OR ', $mime_additions) . ")";
            }
        }
        
        $filter_clause = "";
        if ($this->filterType === 'year') {
            $year = intval($this->filterVal);
            $filter_clause = $wpdb->prepare(" AND post_date >= %s AND post_date < %s", sprintf('%04d-01-01 00:00:00', $year), sprintf('%04d-01-01 00:00:00', $year + 1));
        } elseif ($this->filterType === 'month') {
            $parts = explode('-', $this->filterVal);
            if (count($parts) === 2) {
                $y = intval($parts[0]);
                $m = intval($parts[1]);
                if ($m >= 1 && $m <= 12) {
                    $start = sprintf('%04d-%02d-01 00:00:00', $y, $m);
                    $next_y = ($m === 12) ? $y + 1 : $y;
                    $next_m = ($m === 12) ? 1 : $m + 1;
                    $end = sprintf('%04d-%02d-01 00:00:00', $next_y, $next_m);
                    $filter_clause = $wpdb->prepare(" AND post_date >= %s AND post_date < %s", $start, $end);
                }
            }
        }
        
        // Count total attachments for progress bar
        $total = $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND {$mime_clause} {$filter_clause}" );
        
        // Dynamic batch size based on CPU cost so ultra-cheap shared hosting never hits 30s timeouts
        if ( $this->compression === 'avif' ) {
            $limit = 4;
        } elseif ( $this->compression === 'webp' ) {
            $limit = 8;
        } else {
            $limit = 25;
        }
        
        // Get chunk
        $attachments = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_date FROM {$wpdb->posts} WHERE post_type = 'attachment' AND {$mime_clause} {$filter_clause} ORDER BY ID ASC LIMIT %d OFFSET %d",
            $limit, $this->offset
        ) );
        
        // Load existing translation map (not used during processing, handled at the end)
        $map_file = $this->export_dir . '/media_map.json';
        $new_media_map_entries = array();
        
        $skipped = 0;
        $upload_dir_info = wp_upload_dir();
        $uploads_basedir = ! empty( $upload_dir_info['basedir'] ) ? $upload_dir_info['basedir'] : '';

        foreach ( $attachments as $attachment ) {
            $file_path = get_attached_file( $attachment->ID ); // Gets the original size only, skips thumbnails
            
            if ( $file_path && file_exists( $file_path ) && $uploads_basedir && mukhlesur_validate_path_containment( $file_path, $uploads_basedir ) ) {
                $file_info = pathinfo( $file_path );
                $ext = isset( $file_info['extension'] ) ? strtolower( $file_info['extension'] ) : '';
                $base_name = $file_info['filename'];
                
                // Mukhlesur Requirement: Append ID to prevent duplicates (Duplicate Image Prevention)
                $new_name = $base_name . '-' . $attachment->ID;
                $is_image = wp_attachment_is_image( $attachment->ID );
                
                // Compression logic (Only compress actual images, never PDFs/videos)
                if ( $is_image && $this->compression === 'webp' ) {
                    $new_name .= '.webp';
                } elseif ( $is_image && $this->compression === 'avif' ) {
                    $new_name .= '.avif';
                } else {
                    $new_name .= ( $ext !== '' ? '.' . $ext : '' );
                }
                
                // Mukhlesur Requirement: YYYY/MM/DD structure
                $post_date = ($attachment->post_date === '0000-00-00 00:00:00' || empty($attachment->post_date)) ? '1970-01-01 00:00:00' : $attachment->post_date;
                $date_time = new DateTime( $post_date );
                $folder_path = 'media/' . $date_time->format('Y/m/d');
                $full_dest_dir = $this->export_dir . '/' . $folder_path;
                
                if ( ! file_exists( $full_dest_dir ) ) {
                    wp_mkdir_p( $full_dest_dir );
                }
                
                // Copy/Compress file to export directory
                $file_saved = false;
                if ( $is_image && ( $this->compression === 'webp' || $this->compression === 'avif' ) ) {
                    $editor = wp_get_image_editor( $file_path );
                    if ( ! is_wp_error( $editor ) ) {
                        $saved = $editor->save( $full_dest_dir . '/' . $new_name, 'image/' . $this->compression );
                        if ( is_wp_error( $saved ) ) {
                            // Fallback to original if editor save fails
                            $new_name = $base_name . '-' . $attachment->ID . ( $ext !== '' ? '.' . $ext : '' );
                            $file_saved = @copy( $file_path, $full_dest_dir . '/' . $new_name );
                        } else {
                            $file_saved = true;
                        }
                    } else {
                        // Fallback to original if editor initialization fails
                        $new_name = $base_name . '-' . $attachment->ID . ( $ext !== '' ? '.' . $ext : '' );
                        $file_saved = @copy( $file_path, $full_dest_dir . '/' . $new_name );
                    }
                } else {
                    $file_saved = @copy( $file_path, $full_dest_dir . '/' . $new_name );
                }

                if ( ! $file_saved ) {
                    $skipped++;
                    continue; // Do not add missing/failed files to media_map.json
                }
                
                // Save translation map for JSON Converter, securely ignoring http/https mismatches
                $upload_dir = wp_upload_dir();
                $upload_url_no_proto = preg_replace('/^https?:\/\//i', '', $upload_dir['baseurl']);
                
                $attached_url = wp_get_attachment_url( $attachment->ID );
                if ( $attached_url ) {
                    $attached_url_no_proto = preg_replace('/^https?:\/\//i', '', $attached_url);
                    $relative_wp_url = ltrim(str_replace( $upload_url_no_proto, '', $attached_url_no_proto ), '/');
                    
                    // Map: 2023/10/hero.jpg => media/2023/10/15/hero-1045.webp
                    $new_media_map_entries[$relative_wp_url] = $folder_path . '/' . $new_name;
                    
                    // WordPress 5.3+ auto-scaling support (if filename ends with -scaled.ext)
                    $unscaled_url = preg_replace('/-scaled(?=\.[a-zA-Z0-9]+$)/i', '', $relative_wp_url);
                    if ($unscaled_url !== $relative_wp_url) {
                        $new_media_map_entries[$unscaled_url] = $folder_path . '/' . $new_name;
                    }
                }
            } else {
                $skipped++; // missing on disk, or outside the uploads folder
            }
        }
        
        // Save Map securely with file lock to prevent race conditions
        // Process any existing pending files FIRST if we can get a lock
        $pending_files = glob($this->export_dir . '/media_map.pending.*.json');
        
        if (!empty($new_media_map_entries) || !empty($pending_files)) {
            $fp = fopen($map_file, file_exists($map_file) ? 'r+' : 'c+');
            if ($fp) {
                $locked = false;
                for ($i = 0; $i < 5; $i++) {
                    if (flock($fp, LOCK_EX)) {
                        $locked = true;
                        break;
                    }
                    usleep(100000); // 100ms retry delay
                }
                
                if ($locked) {
                    fseek($fp, 0);
                    $content = stream_get_contents($fp);
                    $latest_map = $content ? json_decode($content, true) : array();
                    if (!is_array($latest_map)) $latest_map = array();
                    
                    // Merge new entries
                    if (!empty($new_media_map_entries)) {
                        $latest_map = array_merge($latest_map, $new_media_map_entries);
                    }
                    
                    // Merge pending files
                    if (!empty($pending_files)) {
                        foreach ($pending_files as $p_file) {
                            $p_content = @file_get_contents($p_file);
                            if ($p_content) {
                                $p_map = json_decode($p_content, true);
                                if (is_array($p_map)) {
                                    $latest_map = array_merge($latest_map, $p_map);
                                }
                            }
                            @unlink($p_file); // Remove pending file after merging
                        }
                    }
                    
                    $encoded_map = json_encode($latest_map, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                    if ($encoded_map === false) {
                        flock($fp, LOCK_UN);
                        fclose($fp);
                        return new WP_Error( 'json_encode_failed', 'Failed to encode media_map.json.' );
                    }
                    ftruncate($fp, 0);
                    fseek($fp, 0);
                    $expected_len = strlen($encoded_map);
                    $written = fwrite($fp, $encoded_map);
                    if ( $written === false || $written !== $expected_len ) {
                        flock($fp, LOCK_UN);
                        fclose($fp);
                        return new WP_Error( 'disk_write_failed', 'Failed to write full media_map.json (disk may be full).' );
                    }
                    @fflush($fp);
                    
                    flock($fp, LOCK_UN);
                } else {
                    // Lock failed (NFS/Shared hosting)! Save to a pending file atomically instead of forcing overwrite.
                    if (!empty($new_media_map_entries)) {
                        $unique_id = uniqid('', true);
                        $pending_file = $this->export_dir . '/media_map.pending.' . time() . '_' . $unique_id . '.json';
                        $pending_json = json_encode($new_media_map_entries, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                        if ( $pending_json === false || ! mukhlesur_write_file_atomically( $pending_file, $pending_json ) ) {
                            fclose($fp);
                            return new WP_Error( 'disk_write_failed', 'Failed to write pending media map file (disk may be full).' );
                        }
                    }
                }
                fclose($fp);
            }
        }
        
        $processed = $this->offset + count( $attachments );
        $is_done = $processed >= $total;
        
        // Finalizer: If this is the absolute last chunk, do one aggressive sweep to merge any remaining pending files
        if ($is_done) {
            $final_pending_files = glob($this->export_dir . '/media_map.pending.*.json');
            if (!empty($final_pending_files)) {
                $fp = fopen($map_file, file_exists($map_file) ? 'r+' : 'c+');
                if ($fp) {
                    $locked = false;
                    for ($i = 0; $i < 20; $i++) { // Try for up to 2 seconds
                        if (flock($fp, LOCK_EX)) {
                            $locked = true;
                            break;
                        }
                        usleep(100000);
                    }
                    if ($locked) {
                        fseek($fp, 0);
                        $content = stream_get_contents($fp);
                        $latest_map = $content ? json_decode($content, true) : array();
                        if (!is_array($latest_map)) $latest_map = array();
                        
                        // Re-fetch pending files just in case another process deleted them while we waited for lock
                        $final_pending_files = glob($this->export_dir . '/media_map.pending.*.json');
                        if (!empty($final_pending_files)) {
                            foreach ($final_pending_files as $p_file) {
                                $p_content = @file_get_contents($p_file);
                                if ($p_content) {
                                    $p_map = json_decode($p_content, true);
                                    if (is_array($p_map)) {
                                        $latest_map = array_merge($latest_map, $p_map);
                                    }
                                }
                                @unlink($p_file);
                            }
                            $encoded_map = json_encode($latest_map, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                            if ($encoded_map === false) {
                                flock($fp, LOCK_UN);
                                fclose($fp);
                                return new WP_Error( 'json_encode_failed', 'Failed to encode final media_map.json.' );
                            }
                            ftruncate($fp, 0);
                            fseek($fp, 0);
                            $expected_len = strlen($encoded_map);
                            $written = fwrite($fp, $encoded_map);
                            if ( $written === false || $written !== $expected_len ) {
                                flock($fp, LOCK_UN);
                                fclose($fp);
                                return new WP_Error( 'disk_write_failed', 'Failed to finalize full media_map.json (disk may be full).' );
                            }
                            @fflush($fp);
                        }
                        flock($fp, LOCK_UN);
                    }
                    fclose($fp);
                }
            }
        }
        
        return array(
            'processed' => $processed,
            'total'     => intval( $total ),
            'is_done'   => $is_done,
            'skipped'   => $skipped
        );
    }
}
