<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Mukhlesur_JSON_Converter {
    private $offset;
    private $limit;

    private $export_dir;
    
    // Additional parameters for Date Range (if implemented by AJAX)
    private $start_date;
    private $end_date;
    
    public function __construct( $offset, $limit, $start_date = '', $end_date = '', $batch_id = 'default' ) {
        $this->offset = $offset;
        $this->limit = $limit;

        $this->start_date = $start_date;
        $this->end_date = $end_date;
        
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
            @wp_raise_memory_limit( 'admin' );
        }

        if ( empty( $this->export_dir ) ) {
            return new WP_Error( 'invalid_export_dir', 'Invalid or unwritable export directory.' );
        }
        
        $where = "post_type IN ('post', 'page') AND post_status IN ('publish', 'draft')";
        if ( !empty($this->start_date) && !empty($this->end_date) ) {
            $where .= $wpdb->prepare(" AND post_date >= %s AND post_date <= %s", $this->start_date . ' 00:00:00', $this->end_date . ' 23:59:59');
        }
        
        $total = $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE {$where}" );
        
        $posts = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_author, post_title, post_name, post_content, post_excerpt, post_date, post_date_gmt, post_modified, post_modified_gmt, post_status, post_type FROM {$wpdb->posts} WHERE {$where} ORDER BY ID ASC LIMIT %d OFFSET %d",
            $this->limit, $this->offset
        ) );
        
        if ( empty($posts) ) {
            return array( 'processed' => $this->offset, 'total' => intval( $total ), 'is_done' => true );
        }
        
        // Load translation map safely including any pending maps
        $media_url_map = function_exists('mukhlesur_get_merged_media_map') 
            ? mukhlesur_get_merged_media_map( $this->export_dir ) 
            : array();
        
        $batch_metadata = array();
        
        $upload_url = wp_upload_dir()['baseurl'];
        
        // Pre-fetch all postmeta for these posts to avoid N+1 queries
        $post_ids = array_map(function($p) { return $p->ID; }, $posts);
        $ids_placeholder = implode(',', array_fill(0, count($post_ids), '%d'));
        
        $meta_results = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($ids_placeholder) AND meta_key IN (
                '_thumbnail_id', '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw',
                '_yoast_wpseo_meta-robots-noindex', '_yoast_wpseo_canonical',
                'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword',
                'rank_math_robots', 'rank_math_canonical_url',
                '_aioseo_title', '_aioseo_description', '_aioseo_keyphrases',
                '_aioseo_noindex', '_aioseo_canonical_url',
                'td_subtitle', 'tie_post_sub_title', '_subtitle', 'td_post_video', 'tie_video_url',
                'post_views_count', 'views'
            )",
            ...$post_ids
        ) );
        
        $meta_data = array();
        foreach ( $meta_results as $m ) {
            $meta_data[$m->post_id][$m->meta_key] = $m->meta_value;
        }

        // Dynamic Author Query (Zero Memory Cache Bug Fix)
        $author_ids = array_unique(array_map(function($p) { return $p->post_author; }, $posts));
        $user_map = array();
        if ( !empty($author_ids) ) {
            $a_ids_placeholder = implode(',', array_fill(0, count($author_ids), '%d'));
            $authors = $wpdb->get_results( $wpdb->prepare(
                "SELECT ID, display_name FROM {$wpdb->users} WHERE ID IN ($a_ids_placeholder)",
                ...$author_ids
            ) );
            foreach ($authors as $a) {
                $user_map[$a->ID] = $a->display_name;
            }
        }

        // Fetch Thumbnail URLs (guid) for the thumbnail IDs
        $thumbnail_ids = array();
        foreach ($meta_data as $pid => $meta) {
            if (!empty($meta['_thumbnail_id'])) {
                $thumbnail_ids[] = $meta['_thumbnail_id'];
            }
        }
        $thumb_urls = array();
        if (!empty($thumbnail_ids)) {
            $t_ids_placeholder = implode(',', array_fill(0, count($thumbnail_ids), '%d'));
            $thumbs = $wpdb->get_results( $wpdb->prepare(
                "SELECT ID, guid, post_excerpt FROM {$wpdb->posts} WHERE ID IN ($t_ids_placeholder)",
                ...$thumbnail_ids
            ) );
            $upload_url_no_proto = preg_replace('/^https?:\/\//i', '', $upload_url);
            
            $thumb_captions = array();
            foreach ($thumbs as $t) {
                $thumb_captions[$t->ID] = $t->post_excerpt;
                // Determine new relative path from media map if exists, securely ignoring http/https
                $attached_url = wp_get_attachment_url($t->ID);
                if ( ! $attached_url ) {
                    // Fallback if media is corrupt or missing from DB
                    $thumb_urls[$t->ID] = $t->guid;
                    continue;
                }
                
                $attached_url_no_proto = preg_replace('/^https?:\/\//i', '', $attached_url);
                $old_relative = ltrim(str_replace($upload_url_no_proto, '', $attached_url_no_proto), '/');
                
                $prefix = MUKHLESUR_MEDIA_TOKEN;
                $prefix = rtrim($prefix, '/');
                if (isset($media_url_map[$old_relative])) {
                    $thumb_urls[$t->ID] = $prefix . '/' . ltrim($media_url_map[$old_relative], '/');
                } else {
                    $thumb_urls[$t->ID] = $attached_url ?: $t->guid; // Fallback
                }
            }
        }

        // Pre-fetch terms (categories, tags, and post_format) for these posts
        $terms_results = $wpdb->get_results( $wpdb->prepare(
            "SELECT tr.object_id, t.name, t.slug, tt.taxonomy 
             FROM {$wpdb->term_relationships} tr
             JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
             JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
             WHERE tr.object_id IN ($ids_placeholder) AND tt.taxonomy IN ('category', 'post_tag', 'post_format')",
            ...$post_ids
        ) );
        
        $terms_data = array();
        foreach ( $terms_results as $t ) {
            if (!isset($terms_data[$t->object_id])) {
                $terms_data[$t->object_id] = array('category' => array(), 'post_tag' => array(), 'post_format' => array());
            }
            // Use category/tag name so MukhlesurCMS editor checkboxes & displays match cleanly
            $terms_data[$t->object_id][$t->taxonomy][] = ($t->taxonomy === 'post_format') ? $t->slug : $t->name;
        }
        
        foreach ( $posts as $p ) {
            $content = $p->post_content;
            
            // 1. Clean Gutenberg Blocks (Supports multi-line JSON attributes)
            $content = preg_replace( '/<!--\s*\/?wp:.*?-->/s', '', $content );
            
            // 2. Process shortcodes into HTML (e.g. [caption] becomes <figure>), 
            // because strip_shortcodes() deletes the images inside enclosing shortcodes!
            global $post;
            $post = get_post($p->ID);
            if ( $post ) {
                setup_postdata($post);
            }
            $content = do_shortcode( $content );
            if ( $post ) {
                wp_reset_postdata();
            }

            // 2.2 Clean only known leftover builder/theme shortcodes (preserves normal [brackets] in Bengali/news text)
            $content = preg_replace('/\[\/?(?:vc_|td_|et_pb_|elementor-template|fusion_|av_|su_|caption|embed)[^\]]*\]/i', '', $content);
            
            // 2.5 Apply wpautop so TipTap can parse paragraphs correctly!
            $content = wpautop( $content );
            
            // 3. Replace Image URLs using the translation map (Whitelist Regex approach)
            $prefix = MUKHLESUR_MEDIA_TOKEN;
            $prefix = rtrim($prefix, '/');
            
            if ( !empty($upload_url) ) {
                $upload_url_no_proto = preg_replace('/^https?:\/\//i', '', $upload_url);
                $upload_url_escaped = preg_quote($upload_url_no_proto, '/');
                
                $content = preg_replace_callback( '/(?:https?:)?\/\/' . $upload_url_escaped . '\/([^"\'\s<>\)]+)/i', function($matches) use ($media_url_map, $prefix) {
                    $relative_path = $matches[1];
                    
                    // 1. Try exact match first (e.g. my-image-150x150.jpg)
                    if (isset($media_url_map[$relative_path])) {
                        return $prefix . '/' . ltrim($media_url_map[$relative_path], '/');
                    }
                    
                    // 2. Try stripping dimensions (e.g. my-image-150x150-150x150.jpg -> my-image-150x150.jpg)
                    $stripped = preg_replace('/-\d+x\d+(?=\.[a-zA-Z0-9]+$)/', '', $relative_path);
                    if ($stripped !== $relative_path && isset($media_url_map[$stripped])) {
                        return $prefix . '/' . ltrim($media_url_map[$stripped], '/');
                    }
                    
                    // 3. If not found in map, leave URL intact
                    return $matches[0];
                }, $content );
            }
            
            // Metadata parsing
            $pm = isset($meta_data[$p->ID]) ? $meta_data[$p->ID] : array();
            
            // Thumbnail
            $image_url = '';
            $featured_image_caption = '';
            if (!empty($pm['_thumbnail_id']) && isset($thumb_urls[$pm['_thumbnail_id']])) {
                $image_url = $thumb_urls[$pm['_thumbnail_id']];
                $featured_image_caption = $thumb_captions[$pm['_thumbnail_id']] ?? '';
            }
            
            // SEO & Extra (resolve common Yoast / RankMath template variables)
            $site_name = get_bloginfo('name');
            $site_desc = get_bloginfo('description');
            $resolve_seo_vars = function( $val ) use ( $p, $site_name, $site_desc ) {
                if ( $val === '' || ( strpos( $val, '%' ) === false ) ) return $val;
                $replacements = array(
                    '%%title%%'       => $p->post_title,
                    '%title%'         => $p->post_title,
                    '%%sitename%%'    => $site_name,
                    '%sitename%'      => $site_name,
                    '%%sitedesc%%'    => $site_desc,
                    '%sitedesc%'      => $site_desc,
                    '%%sep%%'         => '-',
                    '%sep%'           => '-',
                    '%%page%%'        => '',
                    '%page%'          => '',
                    '%%currentyear%%' => gmdate('Y'),
                    '%currentyear%'   => gmdate('Y'),
                );
                return trim( preg_replace( '/\s+/', ' ', strtr( $val, $replacements ) ) );
            };

            $seo_title = $resolve_seo_vars( trim((string)($pm['_yoast_wpseo_title'] ?? $pm['rank_math_title'] ?? $pm['_aioseo_title'] ?? '')) );
            $seo_desc = $resolve_seo_vars( trim((string)($pm['_yoast_wpseo_metadesc'] ?? $pm['rank_math_description'] ?? $pm['_aioseo_description'] ?? '')) );
            $focus_keyword = trim((string)($pm['_yoast_wpseo_focuskw'] ?? $pm['rank_math_focus_keyword'] ?? $pm['_aioseo_keyphrases'] ?? ''));
            $seo_canonical_url = trim((string)($pm['_yoast_wpseo_canonical'] ?? $pm['rank_math_canonical_url'] ?? $pm['_aioseo_canonical_url'] ?? ''));

            // Noindex detection across Yoast, RankMath, and AIOSEO
            $seo_noindex = 0;
            if (!empty($pm['_yoast_wpseo_meta-robots-noindex']) && intval($pm['_yoast_wpseo_meta-robots-noindex']) === 1) {
                $seo_noindex = 1;
            } elseif (!empty($pm['_aioseo_noindex']) && intval($pm['_aioseo_noindex']) === 1) {
                $seo_noindex = 1;
            } elseif (!empty($pm['rank_math_robots'])) {
                $rm_robots = @unserialize($pm['rank_math_robots'], ['allowed_classes' => false]);
                if (is_array($rm_robots) && in_array('noindex', $rm_robots)) {
                    $seo_noindex = 1;
                } elseif (is_string($pm['rank_math_robots']) && strpos($pm['rank_math_robots'], 'noindex') !== false) {
                    $seo_noindex = 1;
                }
            }

            // Subtitle & News Theme Meta
            $sub_title = trim((string)($pm['td_subtitle'] ?? $pm['tie_post_sub_title'] ?? $pm['_subtitle'] ?? $p->post_excerpt ?? ''));

            // Post format mapping
            $format = 'standard';
            $wp_formats = $terms_data[$p->ID]['post_format'] ?? array();
            if (!empty($pm['td_post_video']) || !empty($pm['tie_video_url']) || in_array('post-format-video', $wp_formats)) {
                $format = 'video';
            } elseif (in_array('post-format-gallery', $wp_formats) || in_array('post-format-image', $wp_formats)) {
                $format = 'photo';
            }

            $view_count = intval($pm['post_views_count'] ?? $pm['views'] ?? 0);
            
            // Terms
            $categories = $terms_data[$p->ID]['category'] ?? array();
            $tags = $terms_data[$p->ID]['post_tag'] ?? array();

            // Word/Char count & 6-bit Content Health flags + SEO score
            $stripped_text = wp_strip_all_tags($content);
            $normalized_text = preg_replace('/\s+/u', ' ', $stripped_text);
            $plain_text = trim($normalized_text !== null ? $normalized_text : $stripped_text);
            $words = $plain_text !== '' ? preg_split('/\s+/u', $plain_text) : array();
            $word_count = is_array($words) ? count($words) : 0;
            if ( function_exists( 'mb_strlen' ) ) {
                $char_count = mb_strlen( $plain_text );
            } else {
                $matches = array();
                $cnt = @preg_match_all( '/./us', $plain_text, $matches );
                $char_count = ( $cnt !== false ) ? $cnt : strlen( $plain_text );
            }

            $flags = 0;
            if ($sub_title !== '') $flags |= 1;
            if ($focus_keyword !== '') $flags |= 2;
            if ($seo_title !== '') $flags |= 4;
            if ($seo_desc !== '') $flags |= 8;
            if ($featured_image_caption !== '') $flags |= 16;

            $seo_score = 0;
            if ($focus_keyword !== '') $seo_score += 20;
            if ($seo_title !== '') $seo_score += 20;
            if ($seo_desc !== '') $seo_score += 20;
            if (!empty($image_url)) $seo_score += 15;
            if ($word_count >= 150) $seo_score += 15;
            if (!empty($categories) && !empty($tags)) $seo_score += 10;

            // UTC ISO 8601 date formatting
            $to_utc_iso = function($gmt_val, $local_val) {
                $raw = (!empty($gmt_val) && $gmt_val !== '0000-00-00 00:00:00') ? $gmt_val : $local_val;
                if (empty($raw) || $raw === '0000-00-00 00:00:00') return gmdate('Y-m-d\TH:i:s\Z');
                try {
                    $dt = new DateTime($raw, new DateTimeZone('UTC'));
                    return $dt->format('Y-m-d\TH:i:s\Z');
                } catch (Exception $e) {
                    return gmdate('Y-m-d\TH:i:s\Z');
                }
            };

            $created_iso = $to_utc_iso($p->post_date_gmt, $p->post_date);
            $updated_iso = $to_utc_iso($p->post_modified_gmt, $p->post_modified);
            $legacy_path = wp_parse_url(get_permalink($p->ID), PHP_URL_PATH) ?: '';
            
            $post_date = ($p->post_date === '0000-00-00 00:00:00' || empty($p->post_date)) ? '1970-01-01 00:00:00' : $p->post_date;
            $date_time = new DateTime( $post_date );
            $folder_path = 'posts/' . $date_time->format('Y/m/d');
            $full_dest_dir = $this->export_dir . '/' . $folder_path;
            
            if ( ! file_exists( $full_dest_dir ) ) {
                wp_mkdir_p( $full_dest_dir );
            }
            
            $file_name = ($p->post_name ?: 'post') . '-' . $p->ID . '.json';
            $relative_json_url = $folder_path . '/' . $file_name;
            
            // 1. Generate Metadata Structure for D1 Database
            $meta_json = array(
                // Core Data
                'wp_original_id' => $p->ID,
                'source_site'    => get_bloginfo('url'),
                'post_type'      => $p->post_type,
                'title'          => $p->post_title,
                'sub_title'      => $sub_title,
                'slug'           => $p->post_name ?: 'post-' . $p->ID,
                'legacy_path'    => $legacy_path,
                'content'        => wp_kses_post( $content ),
                'format'         => $format,
                'created_at'     => $created_iso,
                'published_at'   => $created_iso,
                'updated_at'     => $updated_iso,
                'status'         => $p->post_status,
                'author_id'      => isset($user_map[$p->post_author]) ? $p->post_author : null,
                'author_name'    => $user_map[$p->post_author] ?? 'Unknown Author',
                
                // Content Reference
                'json_url'       => $relative_json_url,
                
                // Media & SEO
                'image_url'              => $image_url,
                'featured_image_caption' => $featured_image_caption,
                'seo_title'              => $seo_title,
                'seo_description'        => $seo_desc,
                'focus_keyword'          => $focus_keyword,
                'seo_noindex'            => $seo_noindex,
                'seo_canonical_url'      => $seo_canonical_url,
                'word_count'             => $word_count,
                'char_count'             => $char_count,
                'flags'                  => $flags,
                'seo_score'              => $seo_score,
                'view_count'             => $view_count,
                
                // Taxonomies
                'categories'      => $categories,
                'tags'            => $tags,
            );
            $batch_metadata[] = $meta_json;
            
            // 2. Generate TipTap JSON Structure for R2 Object Storage
            $tiptap_json = array(
                'tiptap_content' => Mukhlesur_TipTap_Converter::html_to_tiptap( $content )
            );
            
            // JSON_INVALID_UTF8_SUBSTITUTE prevents json_encode from returning false on broken Bengali strings
            if ( ! mukhlesur_write_file_atomically( $full_dest_dir . '/' . $file_name, json_encode( $tiptap_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) ) ) {
                return new WP_Error( 'disk_write_failed', 'Failed to write post TipTap JSON file (disk may be full).' );
            }
        }
        
        // Save the accumulated metadata for this batch
        if (!empty($batch_metadata)) {
            $meta_folder = $this->export_dir . '/db';
            if ( ! file_exists( $meta_folder ) ) {
                wp_mkdir_p( $meta_folder );
            }
            // Use offset in filename if custom so we don't mix up exports
            $batch_file_name = 'posts_batch_' . $this->offset . '.json';
            $db_json = array('posts' => $batch_metadata);
            if ( ! mukhlesur_write_file_atomically( $meta_folder . '/' . $batch_file_name, json_encode( $db_json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) ) ) {
                return new WP_Error( 'disk_write_failed', 'Failed to write post metadata batch file (disk may be full).' );
            }
        }
        
        $processed = $this->offset + count( $posts );
        $is_done = $processed >= $total;
        
        return array(
            'processed' => $processed,
            'total'     => intval( $total ),
            'is_done'   => $is_done
        );
    }
}
