<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Mukhlesur_DB_Exporter {
    private $export_dir;
    private $mode;
    private $start_date;
    private $end_date;
    private $current_table;
    private $offset;
    private $limit = 500;

    private $extensions;
    
    public function __construct( $mode, $start_date, $end_date, $current_table = '', $offset = 0, $batch_id = 'default', $extensions = '' ) {
        $this->mode = $mode;
        $this->start_date = $start_date;
        $this->end_date = $end_date;
        $this->current_table = $current_table;
        $this->offset = intval($offset);

        $this->extensions = $extensions;
        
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
        
        // SECURITY: Protect exported JSON files from public access (Apache, IIS & PHP)
        if ( !empty($this->export_dir) ) {
            mukhlesur_protect_directory( $this->export_dir );
        }
    }
    
    /**
     * Redirect targets must be http(s) URLs or scheme-less paths. javascript:, data:, vbscript: etc. are dropped.
     */
    private static function safe_redirect_target( $target ) {
        $target = trim( preg_replace( '/[\x00-\x1f\x7f]+/', '', (string) $target ) );
        if ( $target === '' || $target[0] === '\\' ) {
            return '';
        }
        if ( preg_match( '/^[a-zA-Z][a-zA-Z0-9+\-.]*:/', $target ) && ! preg_match( '#^https?://#i', $target ) ) {
            return '';
        }
        return $target;
    }
    
    public function process() {
        global $wpdb;

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 0 );
        }
        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            @wp_raise_memory_limit( 'admin' );
        }

        if ( empty( $this->export_dir ) ) {
            return new WP_Error( 'invalid_export_dir', 'Invalid or unwritable export directory.' );
        }
        
        $db_folder = $this->export_dir . '/db';
        if ( !file_exists($db_folder) ) {
            wp_mkdir_p($db_folder);
        }
        
        $db_json = array();
        $is_done = true;
        
        // 1. Export Users (Chunked)
        if ( $this->current_table === 'users' ) {
            $users_data = array();
            
            $wp_users = $wpdb->get_results( $wpdb->prepare("SELECT ID, user_login, user_email, display_name FROM {$wpdb->users} ORDER BY ID ASC LIMIT %d OFFSET %d", $this->limit, $this->offset) );
            
            if (!empty($wp_users)) {
                $user_ids = array_map(function($u) { return $u->ID; }, $wp_users);
                $ids_placeholder = implode(',', array_fill(0, count($user_ids), '%d'));
                
                $authors_in_use = $wpdb->get_col("SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_status IN ('publish', 'draft')");
                
                $user_meta_map = array();
                $meta_rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta}
                     WHERE meta_key IN ('description', 'job_title', 'twitter', 'twitter_url', 'linkedin', 'linkedin_url', 'facebook', 'facebook_url', 'instagram', 'instagram_url')
                     AND user_id IN ($ids_placeholder)",
                    ...$user_ids
                ) );
                foreach ($meta_rows as $mr) {
                    $user_meta_map[$mr->user_id][$mr->meta_key] = $mr->meta_value;
                }
                
                $site_url = get_bloginfo('url');
                foreach ($wp_users as $u) {
                    $user_obj = new WP_User($u->ID);
                    $roles = $user_obj->roles;
                    
                    if (in_array('administrator', $roles)) {
                        $mapped_role = 'admin';
                    } elseif (array_intersect(['editor', 'author', 'contributor'], $roles) || in_array($u->ID, $authors_in_use)) {
                        $mapped_role = 'reporter';
                    } else {
                        continue; // Skip this non-writing subscriber
                    }

                    $um = isset($user_meta_map[$u->ID]) ? $user_meta_map[$u->ID] : array();
                    $twitterRaw = $um['twitter_url'] ?? ($um['twitter'] ?? '');
                    if ($twitterRaw && strpos($twitterRaw, 'http') !== 0) {
                        $twitterRaw = 'https://x.com/' . ltrim($twitterRaw, '@');
                    }
                    
                    if ( function_exists( 'mb_substr' ) ) {
                        $safe_username = mb_substr( $u->user_login, 0, 48 );
                    } else {
                        $chars = @preg_split( '//u', $u->user_login, -1, PREG_SPLIT_NO_EMPTY );
                        $safe_username = is_array( $chars ) ? implode( '', array_slice( $chars, 0, 48 ) ) : substr( $u->user_login, 0, 48 );
                    }

                    $users_data[] = array(
                        'wp_original_id' => $u->ID,
                        'source_site' => $site_url,
                        'username' => rtrim( $safe_username ),
                        'email' => $u->user_email,
                        'display_name' => $u->display_name,
                        'role' => $mapped_role,
                        'job_title' => $um['job_title'] ?? '',
                        'bio' => $um['description'] ?? '',
                        'avatar_url' => get_avatar_url($u->ID),
                        'twitter_url' => $twitterRaw,
                        'linkedin_url' => $um['linkedin_url'] ?? ($um['linkedin'] ?? ''),
                        'facebook_url' => $um['facebook_url'] ?? ($um['facebook'] ?? ''),
                        'instagram_url' => $um['instagram_url'] ?? ($um['instagram'] ?? ''),
                        'is_legacy_wordpress' => 1
                    );
                }
                
                $db_json['users'] = $users_data;
                if ( ! mukhlesur_write_file_atomically( $db_folder . '/users_part' . $this->offset . '.json', json_encode($db_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ) ) {
                    return new WP_Error( 'disk_write_failed', 'Failed to write users export file (disk may be full).' );
                }
                
                // Optimize roundtrips: If we got fewer results than the limit, this is the last chunk
                if (count($wp_users) < $this->limit) {
                    $is_done = true;
                } else {
                    $is_done = false;
                }
                
                $total_users = (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->users}" );
                $processed = $this->offset + count($wp_users);
                
                return array(
                    'is_done' => $is_done,
                    'next_offset' => $this->offset + $this->limit,
                    'processed' => $processed,
                    'total' => $total_users
                );
            } else {
                return array(
                    'is_done' => true,
                    'next_offset' => $this->offset + $this->limit,
                    'processed' => $this->offset,
                    'total' => $this->offset
                );
            }
        }
        
        // 2. Export Terms (Categories & Tags with SEO metadata)
        elseif ( $this->current_table === 'terms' ) {
            $terms_data = array();
            $terms = $wpdb->get_results( "
                SELECT t.term_id, t.name, t.slug, tt.taxonomy, tt.parent, tt.description
                FROM {$wpdb->terms} t
                JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
                WHERE tt.taxonomy IN ('category', 'post_tag')
            " );

            $yoast_tax_meta = get_option('wpseo_taxonomy_meta', array());
            if (!is_array($yoast_tax_meta)) $yoast_tax_meta = array();

            $term_meta_map = array();
            if (!empty($terms)) {
                $t_meta_rows = $wpdb->get_results("
                    SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta}
                    WHERE meta_key IN ('rank_math_title', 'rank_math_description')
                ");
                foreach ($t_meta_rows as $tm) {
                    $term_meta_map[$tm->term_id][$tm->meta_key] = $tm->meta_value;
                }
            }
            
            $site_name = get_bloginfo('name');
            $site_desc = get_bloginfo('description');
            foreach ($terms as $t) {
                $yoast_cat = isset($yoast_tax_meta[$t->taxonomy][$t->term_id]) ? $yoast_tax_meta[$t->taxonomy][$t->term_id] : array();
                $rm_meta = isset($term_meta_map[$t->term_id]) ? $term_meta_map[$t->term_id] : array();
                $raw_seo_title = $rm_meta['rank_math_title'] ?? ($yoast_cat['wpseo_title'] ?? '');
                $raw_seo_desc = $rm_meta['rank_math_description'] ?? ($yoast_cat['wpseo_desc'] ?? ($t->description ?? ''));
                $seo_replacements = array(
                    '%%term_title%%'  => $t->name,
                    '%term%'          => $t->name,
                    '%%title%%'       => $t->name,
                    '%title%'         => $t->name,
                    '%%sitename%%'    => $site_name,
                    '%sitename%'      => $site_name,
                    '%%sitedesc%%'    => $site_desc,
                    '%sitedesc%'      => $site_desc,
                    '%%sep%%'         => '-',
                    '%sep%'           => '-',
                    '%%page%%'        => '',
                    '%page%'          => '',
                );
                $seo_title = ( strpos( $raw_seo_title, '%' ) !== false ) ? trim( preg_replace( '/\s+/', ' ', strtr( $raw_seo_title, $seo_replacements ) ) ) : $raw_seo_title;
                $seo_desc = ( strpos( $raw_seo_desc, '%' ) !== false ) ? trim( preg_replace( '/\s+/', ' ', strtr( $raw_seo_desc, $seo_replacements ) ) ) : $raw_seo_desc;

                $terms_data[] = array(
                    'wp_original_id' => $t->term_id,
                    'source_site' => get_bloginfo('url'),
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'taxonomy' => $t->taxonomy === 'post_tag' ? 'tag' : $t->taxonomy,
                    'parent_id' => $t->parent > 0 ? $t->parent : null,
                    'seo_title' => $seo_title,
                    'seo_description' => $seo_desc
                );
            }
            $db_json['terms'] = $terms_data;
            if ( ! mukhlesur_write_file_atomically( $db_folder . '/terms.json', json_encode($db_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ) ) {
                return new WP_Error( 'disk_write_failed', 'Failed to write terms export file (disk may be full).' );
            }
            
            return array(
                'is_done' => true,
                'next_offset' => 0,
                'processed' => count($terms_data),
                'total' => count($terms_data)
            );
        }
        
        // 3. Export Settings (supports both 'settings' and 'options' checkbox values)
        elseif ( $this->current_table === 'settings' || $this->current_table === 'options' ) {
            $settings_data = array();
            $options_to_fetch = array('blogname', 'blogdescription', 'timezone_string');
            $placeholders = implode(',', array_fill(0, count($options_to_fetch), '%s'));
            
            $options = $wpdb->get_results( $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($placeholders)",
                ...$options_to_fetch
            ) );
            
            $opt_map = array();
            foreach ($options as $o) {
                $opt_map[$o->option_name] = $o->option_value;
            }
            
            $settings_data = array(
                array('key' => 'site_name', 'value' => $opt_map['blogname'] ?? ''),
                array('key' => 'site_tagline', 'value' => $opt_map['blogdescription'] ?? ''),
                array('key' => 'timezone', 'value' => $opt_map['timezone_string'] ?? 'UTC')
            );
            $db_json['settings'] = $settings_data;
            if ( ! mukhlesur_write_file_atomically( $db_folder . '/settings.json', json_encode($db_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ) ) {
                return new WP_Error( 'disk_write_failed', 'Failed to write settings export file (disk may be full).' );
            }
            
            return array(
                'is_done' => true,
                'next_offset' => 0,
                'processed' => count($settings_data),
                'total' => count($settings_data)
            );
        }
        
        // 4. Export Menus
        elseif ( $this->current_table === 'menus' ) {
            $menus_data = array();
            $nav_menus = wp_get_nav_menus();
            $locations = get_nav_menu_locations();
            
            foreach ($nav_menus as $menu) {
                $menu_locations = array();
                foreach ($locations as $loc_name => $loc_menu_id) {
                    if ($loc_menu_id == $menu->term_id) {
                        $menu_locations[] = $loc_name;
                    }
                }
                
                $items = wp_get_nav_menu_items($menu->term_id);
                $items_data = array();
                if ($items) {
                    foreach ($items as $item) {
                        $items_data[] = array(
                            'wp_original_id' => $item->ID,
                            'title' => $item->title,
                            'url' => $item->url,
                            'menu_order' => $item->menu_order,
                            'parent_id' => $item->menu_item_parent > 0 ? $item->menu_item_parent : null
                        );
                    }
                }
                
                $menus_data[] = array(
                    'wp_original_id' => $menu->term_id,
                    'name' => $menu->name,
                    'locations' => empty($menu_locations) ? null : json_encode($menu_locations),
                    'items' => $items_data
                );
            }
            $db_json['menus'] = $menus_data;
            if ( ! mukhlesur_write_file_atomically( $db_folder . '/menus.json', json_encode($db_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ) ) {
                return new WP_Error( 'disk_write_failed', 'Failed to write menus export file (disk may be full).' );
            }
            
            return array(
                'is_done' => true,
                'next_offset' => 0,
                'processed' => count($menus_data),
                'total' => count($menus_data)
            );
        }
        
        // 5. Export Media Meta (Chunked)
        elseif ( $this->current_table === 'media' ) {
            $media_data = array();
            
            $mime_clause = "p.post_mime_type LIKE 'image/%'";
            if (!empty($this->extensions)) {
                $exts = array_map('trim', explode(',', strtolower($this->extensions)));
                $mime_additions = array();
                foreach ($exts as $ext) {
                    $ext = ltrim($ext, '.');
                    $check = wp_check_filetype('dummy.' . $ext);
                    if (!empty($check['type'])) {
                        $mime_additions[] = $wpdb->prepare("p.post_mime_type = %s", $check['type']);
                    }
                }
                if (!empty($mime_additions)) {
                    $mime_clause = "(" . $mime_clause . " OR " . implode(' OR ', $mime_additions) . ")";
                }
            }
            
            $where_media = "p.post_type = 'attachment' AND " . $mime_clause;
            if ( $this->mode === 'custom' && !empty($this->start_date) && !empty($this->end_date) ) {
                $where_media .= $wpdb->prepare(" AND p.post_date >= %s AND p.post_date <= %s", $this->start_date . ' 00:00:00', $this->end_date . ' 23:59:59');
            }
            
            // Load translation map safely including any pending maps
            $media_url_map = function_exists('mukhlesur_get_merged_media_map') 
                ? mukhlesur_get_merged_media_map( $this->export_dir ) 
                : array();
            if (!is_array($media_url_map)) $media_url_map = array();
            
            $upload_url = wp_upload_dir()['baseurl'];
            $upload_url_no_proto = preg_replace('/^https?:\/\//i', '', $upload_url);
            
            $attachments = $wpdb->get_results( $wpdb->prepare("
                SELECT p.ID, p.post_title, p.post_mime_type, p.guid, p.post_date,
                       pm1.meta_value AS alt_text,
                       pm2.meta_value AS metadata
                FROM {$wpdb->posts} p
                LEFT JOIN {$wpdb->postmeta} pm1 ON p.ID = pm1.post_id AND pm1.meta_key = '_wp_attachment_image_alt'
                LEFT JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_wp_attachment_metadata'
                WHERE {$where_media}
                ORDER BY p.ID ASC
                LIMIT %d OFFSET %d
            ", $this->limit, $this->offset) );
            
            if (!empty($attachments)) {
                $site_url = get_bloginfo('url');
                foreach ( $attachments as $att ) {
                    $alt_text = $att->alt_text ?? '';
                    
                    $dimensions = '';
                    $filesize = 0;
                    if (!empty($att->metadata)) {
                        $meta_unserialized = @unserialize($att->metadata, ['allowed_classes' => false]);
                        if (is_array($meta_unserialized)) {
                            if (isset($meta_unserialized['width']) && isset($meta_unserialized['height'])) {
                                $dimensions = $meta_unserialized['width'] . 'x' . $meta_unserialized['height'];
                            }
                            if (isset($meta_unserialized['filesize'])) {
                                $filesize = $meta_unserialized['filesize'];
                            }
                        }
                    }
                    
                    $attached_url = wp_get_attachment_url($att->ID);
                    if ( $attached_url ) {
                        $attached_url_no_proto = preg_replace('/^https?:\/\//i', '', $attached_url);
                        $old_relative = ltrim(str_replace($upload_url_no_proto, '', $attached_url_no_proto), '/');
                        
                        if (isset($media_url_map[$old_relative])) {
                            $prefix = MUKHLESUR_MEDIA_TOKEN;
                            $new_url = rtrim($prefix, '/') . '/' . ltrim($media_url_map[$old_relative], '/');
                        } else {
                            $new_url = $attached_url;
                        }
                    } else {
                        $new_url = $att->guid;
                    }
                    
                    $file_ext = strtolower(pathinfo(basename($new_url), PATHINFO_EXTENSION));
                    if ($file_ext === 'webp') {
                        $mime_type = 'image/webp';
                    } elseif ($file_ext === 'avif') {
                        $mime_type = 'image/avif';
                    } else {
                        $mime_type = $att->post_mime_type;
                    }
                    
                    $media_data[] = array(
                        'wp_original_id' => $att->ID,
                        'source_site' => $site_url,
                        'title' => $att->post_title,
                        'url' => $new_url,
                        'filename' => basename($new_url),
                        'file_size' => $filesize,
                        'mime_type' => $mime_type,
                        'alt_text' => $alt_text,
                        'dimensions' => $dimensions,
                        'created_at' => $att->post_date
                    );
                }
                
                $db_json['media'] = $media_data;
                if ( ! mukhlesur_write_file_atomically( $db_folder . '/media_part' . $this->offset . '.json', json_encode($db_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ) ) {
                    return new WP_Error( 'disk_write_failed', 'Failed to write media meta export file (disk may be full).' );
                }
                
                // Optimize roundtrips: If we got fewer results than the limit, this is the last chunk
                if (count($attachments) < $this->limit) {
                    $is_done = true;
                } else {
                    $is_done = false;
                }
                
                $total_media = (int) $wpdb->get_var( "SELECT COUNT(p.ID) FROM {$wpdb->posts} p WHERE {$where_media}" );
                $processed = $this->offset + count($attachments);
                
                return array(
                    'is_done' => $is_done,
                    'next_offset' => $this->offset + $this->limit,
                    'processed' => $processed,
                    'total' => $total_media
                );
            } else {
                return array(
                    'is_done' => true,
                    'next_offset' => $this->offset + $this->limit,
                    'processed' => $this->offset,
                    'total' => $this->offset
                );
            }
        }
        
        // 6. Export Redirects (Incremental JSON streaming to keep memory constant on large sites)
        elseif ( $this->current_table === 'redirects' ) {
            $seen_sources   = array();
            $redirect_count = 0;
            $final_path     = $db_folder . '/redirects.json';
            $tmp_path       = $final_path . '.tmp.' . uniqid( '', true );
            $fp             = @fopen( $tmp_path, 'wb' );
            if ( ! is_resource( $fp ) ) {
                return new WP_Error( 'disk_write_failed', 'Failed to open redirects export file for writing.' );
            }

            $stream_write = function( $chunk ) use ( $fp ) {
                $len = strlen( $chunk );
                $written = 0;
                while ( $written < $len ) {
                    $b = @fwrite( $fp, substr( $chunk, $written ) );
                    if ( $b === false || $b === 0 ) {
                        return false;
                    }
                    $written += $b;
                }
                return true;
            };

            if ( ! $stream_write( '{"redirects":[' ) ) {
                @fclose( $fp );
                @unlink( $tmp_path );
                return new WP_Error( 'disk_write_failed', 'Failed to write redirects export header.' );
            }

            $write_item = function( $item ) use ( $stream_write, &$redirect_count ) {
                $encoded = json_encode( $item, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
                if ( $encoded === false ) {
                    return true;
                }
                $prefix = ( $redirect_count > 0 ) ? ',' : '';
                if ( ! $stream_write( $prefix . $encoded ) ) {
                    return false;
                }
                $redirect_count++;
                return true;
            };

            $redirection_table = $wpdb->prefix . 'redirection_items';
            if ( $wpdb->get_var( $wpdb->prepare("SHOW TABLES LIKE %s", $redirection_table) ) === $redirection_table ) {
                $r_offset = 0;
                $r_limit  = 5000;
                do {
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT url, action_data, action_code FROM {$redirection_table} WHERE status = 'enabled' AND action_type = 'url' ORDER BY id ASC LIMIT %d OFFSET %d",
                        $r_limit, $r_offset
                    ) );
                    if ( empty($rows) ) break;
                    foreach ($rows as $r) {
                        $src = '/' . ltrim(trim((string)$r->url), '/');
                        $tgt = self::safe_redirect_target( $r->action_data );
                        $key = md5($src);
                        if ($src && $tgt && !isset($seen_sources[$key])) {
                            $seen_sources[$key] = true;
                            $ok = $write_item( array(
                                'source_path' => $src,
                                'target_path' => $tgt,
                                'status_code' => in_array((int)$r->action_code, array(301, 302, 307, 308)) ? (int)$r->action_code : 301
                            ) );
                            if ( ! $ok ) {
                                @fclose( $fp );
                                @unlink( $tmp_path );
                                return new WP_Error( 'disk_write_failed', 'Failed while streaming redirects export (disk may be full).' );
                            }
                        }
                    }
                    $wpdb->flush();
                    $r_offset += $r_limit;
                } while ( count($rows) === $r_limit );
            }

            $rm_table = $wpdb->prefix . 'rank_math_redirections';
            if ( $wpdb->get_var( $wpdb->prepare("SHOW TABLES LIKE %s", $rm_table) ) === $rm_table ) {
                $r_offset = 0;
                $r_limit  = 5000;
                do {
                    $rows = $wpdb->get_results( $wpdb->prepare(
                        "SELECT sources, url_to, header_code FROM {$rm_table} WHERE status = 'active' ORDER BY id ASC LIMIT %d OFFSET %d",
                        $r_limit, $r_offset
                    ) );
                    if ( empty($rows) ) break;
                    foreach ($rows as $r) {
                        $tgt = self::safe_redirect_target( $r->url_to );
                        if (empty($tgt)) continue;
                        $sources = @unserialize($r->sources, ['allowed_classes' => false]);
                        if (is_array($sources)) {
                            foreach ($sources as $s) {
                                $pat = is_array($s) ? ($s['pattern'] ?? '') : '';
                                $src = '/' . ltrim(trim((string)$pat), '/');
                                $key = md5($src);
                                if ($src !== '/' && !isset($seen_sources[$key])) {
                                    $seen_sources[$key] = true;
                                    $ok = $write_item( array(
                                        'source_path' => $src,
                                        'target_path' => $tgt,
                                        'status_code' => in_array((int)$r->header_code, array(301, 302, 307, 308)) ? (int)$r->header_code : 301
                                    ) );
                                    if ( ! $ok ) {
                                        @fclose( $fp );
                                        @unlink( $tmp_path );
                                        return new WP_Error( 'disk_write_failed', 'Failed while streaming RankMath redirects (disk may be full).' );
                                    }
                                }
                            }
                        }
                    }
                    $wpdb->flush();
                    $r_offset += $r_limit;
                } while ( count($rows) === $r_limit );
            }

            if ( ! $stream_write( ']}' ) ) {
                @fclose( $fp );
                @unlink( $tmp_path );
                return new WP_Error( 'disk_write_failed', 'Failed to finalize redirects export file.' );
            }
            @fflush( $fp );
            @fclose( $fp );
            if ( ! @rename( $tmp_path, $final_path ) ) {
                @unlink( $tmp_path );
                return new WP_Error( 'disk_write_failed', 'Failed to rename redirects export file.' );
            }
            @chmod( $final_path, 0640 );

            return array(
                'is_done' => true,
                'next_offset' => 0,
                'processed' => $redirect_count,
                'total' => $redirect_count
            );
        }

        return array(
            'is_done' => $is_done,
            'next_offset' => $this->offset + $this->limit,
            'processed' => 0,
            'total' => 0
        );
    }
}
