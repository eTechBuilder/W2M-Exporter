<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Mukhlesur_TipTap_Converter {
    
    public static function html_to_tiptap( $html ) {
        if ( empty( trim( $html ) ) ) {
            return array( 'type' => 'doc', 'content' => array() );
        }
        
        // Remove document-level tags that legacy/pasted content may carry (a stray </body> or </html>
        // would otherwise close the wrapper early and silently drop the rest of the post)
        $html = preg_replace( '#<head\b[^>]*>.*?</head>#is', '', $html );
        $html = preg_replace( '#<!DOCTYPE[^>]*>#i', '', $html );
        $html = preg_replace( '#</?(?:html|body|head)\b[^>]*>#i', '', $html );

        // Wrap in <body> so stray closing </div> tags in legacy WP posts never truncate remaining content
        $wrapped_html = '<?xml encoding="utf-8" ?><html><body>' . $html . '</body></html>';
        
        $dom = new DOMDocument();
        libxml_use_internal_errors( true );
        $dom->loadHTML( $wrapped_html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
        libxml_clear_errors();
        
        $bodies = $dom->getElementsByTagName('body');
        if ( $bodies->length === 0 ) {
            return array( 'type' => 'doc', 'content' => array() );
        }
        
        $wrapper = $bodies->item(0);
        $content = self::parse_node( $wrapper );
        
        $clean_content = self::normalize_blocks( $content );
        
        return array(
            'type' => 'doc',
            'content' => $clean_content
        );
    }

    private static function sanitize_url( $url, $allowed_schemes = array( 'http', 'https' ) ) {
        // Browsers ignore tabs/newlines/control chars inside a URL (e.g. "java\nscript:"), so strip them first
        $url = trim( preg_replace( '/[\x00-\x1f\x7f]+/', '', (string) $url ) );
        if ( $url === '' ) {
            return '';
        }
        // A leading backslash is treated like "//" by browsers
        if ( $url[0] === '\\' ) {
            return '';
        }
        // Preserve Mukhlesur media token paths (e.g. MUKHLESUR_R2_URL/media/...)
        if ( defined( 'MUKHLESUR_MEDIA_TOKEN' ) && strpos( $url, MUKHLESUR_MEDIA_TOKEN . '/' ) === 0 ) {
            return $url;
        }
        // Allow safe relative paths and anchor links
        if ( $url[0] === '/' || $url[0] === '#' ) {
            if ( strpos( $url, '//' ) === 0 ) {
                return esc_url_raw( 'https:' . $url, $allowed_schemes );
            }
            return $url;
        }
        // Anything with a scheme (javascript:, data:, vbscript:, ...) must be in the allowed list
        if ( preg_match( '/^[a-zA-Z][a-zA-Z0-9+\-.]*:/', $url ) ) {
            return esc_url_raw( $url, $allowed_schemes );
        }
        // Scheme-less relative URL (wp-content/uploads/x.jpg, post-slug/, ?p=12): safe, keep it
        return $url;
    }

    /**
     * Pick the real image URL: lazy-load plugins keep it in data-src / data-lazy-src / data-original
     * (src is then a data: placeholder), and srcset is the last resort.
     */
    private static function resolve_image_src( $img ) {
        $candidates = array( 'data-src', 'data-lazy-src', 'data-original', 'src' );
        foreach ( $candidates as $attr ) {
            $val = self::sanitize_url( $img->getAttribute( $attr ), array( 'http', 'https' ) );
            if ( $val !== '' ) {
                return $val;
            }
        }
        foreach ( array( 'srcset', 'data-srcset', 'data-lazy-srcset' ) as $attr ) {
            $set = trim( (string) $img->getAttribute( $attr ) );
            if ( $set !== '' ) {
                $first = preg_split( '/\s+/', trim( explode( ',', $set )[0] ) );
                $val   = self::sanitize_url( $first[0] ?? '', array( 'http', 'https' ) );
                if ( $val !== '' ) {
                    return $val;
                }
            }
        }
        return '';
    }
    
    private static function normalize_blocks( $children ) {
        $clean_content = array();
        $current_paragraph = null;
        $inline_types = array('text', 'hardBreak', 'link', 'bold', 'italic', 'underline', 'strike');

        // Flatten any block-level nodes (like image, youtube, socialEmbed) trapped inside <p> by wpautop()
        $flattened = array();
        foreach ( $children as $node ) {
            if ( $node['type'] === 'paragraph' && ! empty( $node['content'] ) && is_array( $node['content'] ) ) {
                $inline_buf = array();
                foreach ( $node['content'] as $p_child ) {
                    if ( in_array( $p_child['type'], $inline_types, true ) ) {
                        $inline_buf[] = $p_child;
                    } else {
                        if ( ! empty( $inline_buf ) ) {
                            $flattened[] = array( 'type' => 'paragraph', 'content' => $inline_buf );
                            $inline_buf = array();
                        }
                        $flattened[] = $p_child;
                    }
                }
                if ( ! empty( $inline_buf ) ) {
                    $flattened[] = array( 'type' => 'paragraph', 'content' => $inline_buf );
                }
            } else {
                $flattened[] = $node;
            }
        }
        
        foreach ( $flattened as $node ) {
            // Text nodes, marks (inline), or hardBreaks MUST be inside a paragraph
            if ( in_array($node['type'], $inline_types, true) ) {
                if ( $current_paragraph === null ) {
                    $current_paragraph = array( 'type' => 'paragraph', 'content' => array() );
                }
                $current_paragraph['content'][] = $node;
            } else {
                // If it's already a block node (heading, paragraph, bulletList, etc)
                if ( $current_paragraph !== null ) {
                    $clean_content[] = $current_paragraph;
                    $current_paragraph = null;
                }
                $clean_content[] = $node;
            }
        }
        if ( $current_paragraph !== null ) {
            $clean_content[] = $current_paragraph;
        }
        
        // If completely empty but block is required, enforce empty paragraph
        if ( empty($clean_content) ) {
            $clean_content[] = array('type' => 'paragraph');
        }
        
        return $clean_content;
    }

    private static function trim_inline_nodes( $children ) {
        while ( ! empty( $children ) && isset( $children[0]['type'] ) && $children[0]['type'] === 'text' ) {
            $trimmed = ltrim( $children[0]['text'] );
            if ( $trimmed === '' ) {
                array_shift( $children );
            } else {
                $children[0]['text'] = $trimmed;
                break;
            }
        }
        while ( ! empty( $children ) ) {
            $last_idx = count( $children ) - 1;
            if ( isset( $children[ $last_idx ]['type'] ) && $children[ $last_idx ]['type'] === 'text' ) {
                $trimmed = rtrim( $children[ $last_idx ]['text'] );
                if ( $trimmed === '' ) {
                    array_pop( $children );
                } else {
                    $children[ $last_idx ]['text'] = $trimmed;
                    break;
                }
            } else {
                break;
            }
        }
        return $children;
    }
    
    private static function parse_node( $node, $active_marks = array(), $in_inline_context = false ) {
        $content = array();
        
        foreach ( $node->childNodes as $child ) {
            if ( $child->nodeType === XML_TEXT_NODE ) {
                $text = $child->textContent;
                
                // Skip empty formatting newlines between block elements, but preserve space within inline contexts
                if ( trim($text) === '' ) {
                    if ( $in_inline_context ) {
                        $text = ' ';
                    } elseif ( strpos($text, "\n") !== false ) {
                        continue;
                    }
                }
                
                if ( $text !== '' ) {
                    $text_node = array(
                        'type' => 'text',
                        'text' => $text
                    );
                    if ( ! empty( $active_marks ) ) {
                        $text_node['marks'] = $active_marks;
                    }
                    $content[] = $text_node;
                }
            } elseif ( $child->nodeType === XML_ELEMENT_NODE ) {
                $tag = strtolower( $child->nodeName );
                $node_data = null;
                $new_marks = $active_marks;
                
                switch ( $tag ) {
                    // Block nodes
                    case 'p':
                        $node_data = array( 'type' => 'paragraph' );
                        $children = self::trim_inline_nodes( self::parse_node( $child, $active_marks, true ) );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        }
                        break;
                    case 'h1':
                    case 'h2':
                    case 'h3':
                    case 'h4':
                    case 'h5':
                    case 'h6':
                        $level = (int) substr( $tag, 1 );
                        $node_data = array( 'type' => 'heading', 'attrs' => array( 'level' => $level ) );
                        $children = self::trim_inline_nodes( self::parse_node( $child, $active_marks, true ) );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        }
                        break;
                    case 'blockquote':
                        $node_data = array( 'type' => 'blockquote' );
                        $children = self::parse_node( $child, $active_marks );
                        $node_data['content'] = self::normalize_blocks( $children );
                        break;
                    case 'ul':
                        $node_data = array( 'type' => 'bulletList' );
                        $children = array_values( array_filter( self::parse_node( $child, $active_marks ), function( $n ) {
                            return isset( $n['type'] ) && $n['type'] === 'listItem';
                        } ) );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        } else {
                            $node_data = null;
                        }
                        break;
                    case 'ol':
                        $node_data = array( 'type' => 'orderedList' );
                        $children = array_values( array_filter( self::parse_node( $child, $active_marks ), function( $n ) {
                            return isset( $n['type'] ) && $n['type'] === 'listItem';
                        } ) );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        } else {
                            $node_data = null;
                        }
                        break;
                    case 'li':
                        $node_data = array( 'type' => 'listItem' );
                        $children = self::parse_node( $child, $active_marks );
                        $node_data['content'] = self::normalize_blocks( $children );
                        break;
                    case 'hr':
                        $node_data = array( 'type' => 'horizontalRule' );
                        break;
                    case 'img':
                        $src = self::resolve_image_src( $child );
                        if ( $src !== '' ) {
                            $node_data = array(
                                'type' => 'image',
                                'attrs' => array(
                                    'src' => $src,
                                    'alt' => $child->getAttribute('alt') ?: null,
                                    'title' => $child->getAttribute('title') ?: null
                                )
                            );
                        }
                        break;
                    case 'figure':
                    case 'div':
                    case 'tbody':
                    case 'thead':
                    case 'tfoot':
                        // Transparent wrappers
                        $children = self::parse_node( $child, $active_marks );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'table':
                        $node_data = array( 'type' => 'table' );
                        $children = self::parse_node( $child, $active_marks );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        }
                        break;
                    case 'tr':
                        $node_data = array( 'type' => 'tableRow' );
                        $children = self::parse_node( $child, $active_marks );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        }
                        break;
                    case 'td':
                    case 'th':
                        $node_data = array( 'type' => ($tag === 'th') ? 'tableHeader' : 'tableCell' );
                        $colspan = $child->getAttribute('colspan');
                        $rowspan = $child->getAttribute('rowspan');
                        if ($colspan || $rowspan) {
                            $node_data['attrs'] = array();
                            if ($colspan) $node_data['attrs']['colspan'] = (int) $colspan;
                            if ($rowspan) $node_data['attrs']['rowspan'] = (int) $rowspan;
                        }
                        $children = self::parse_node( $child, $active_marks );
                        $node_data['content'] = self::normalize_blocks( $children );
                        break;
                    case 'iframe':
                        $src = self::sanitize_url( $child->getAttribute('src'), array('http', 'https') );
                        if ( $src === '' ) {
                            break;
                        }
                        $host = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );
                        $is_allowed = false;
                        $allowed_domains = array('youtube.com', 'youtu.be', 'vimeo.com', 'twitter.com', 'x.com', 'facebook.com', 'spotify.com', 'threads.net', 'linkedin.com', 'instagram.com', 'mahfil.net', 'dailymotion.com', 'pinterest.com');
                        if ( $host !== '' ) {
                            foreach ($allowed_domains as $domain) {
                                if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
                                    $is_allowed = true;
                                    break;
                                }
                            }
                        }

                        if ( $is_allowed && ( $host === 'youtube.com' || substr( $host, -12 ) === '.youtube.com' || $host === 'youtu.be' ) ) {
                            $node_data = array(
                                'type' => 'youtube',
                                'attrs' => array( 'src' => $src )
                            );
                        } elseif ($is_allowed) {
                            $node_data = array(
                                'type' => 'socialEmbed',
                                'attrs' => array( 'url' => $src, 'provider' => 'iframe' )
                            );
                        } else {
                            // Fallback to text link for non-allowed iframes
                            $node_data = array(
                                'type' => 'paragraph',
                                'content' => array(
                                    array(
                                        'type' => 'text',
                                        'text' => $src,
                                        'marks' => array(
                                            array(
                                                'type' => 'link',
                                                'attrs' => array( 'href' => $src, 'target' => '_blank' )
                                            )
                                        )
                                    )
                                )
                            );
                        }
                        break;
                    case 'figcaption':
                        $node_data = array( 'type' => 'paragraph' );
                        $caption_marks = $active_marks;
                        $caption_marks[] = array( 'type' => 'italic' );
                        $children = self::trim_inline_nodes( self::parse_node( $child, $caption_marks, true ) );
                        if ( ! empty( $children ) ) {
                            $node_data['content'] = $children;
                        }
                        break;
                        
                    case 'pre':
                        $node_data = array( 'type' => 'codeBlock' );
                        $text = $child->textContent;
                        if ( $text !== '' ) {
                            $node_data['content'] = array(
                                array( 'type' => 'text', 'text' => $text )
                            );
                        }
                        break;
                        
                    // Inline nodes (Marks)
                    case 'code':
                        $new_marks[] = array( 'type' => 'code' );
                        $children = self::parse_node( $child, $new_marks, true );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'strong':
                    case 'b':
                        $new_marks[] = array( 'type' => 'bold' );
                        $children = self::parse_node( $child, $new_marks, true );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'em':
                    case 'i':
                        $new_marks[] = array( 'type' => 'italic' );
                        $children = self::parse_node( $child, $new_marks, true );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'u':
                        $new_marks[] = array( 'type' => 'underline' );
                        $children = self::parse_node( $child, $new_marks, true );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'strike':
                    case 's':
                    case 'del':
                        $new_marks[] = array( 'type' => 'strike' );
                        $children = self::parse_node( $child, $new_marks, true );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'a':
                        $href = self::sanitize_url( $child->getAttribute('href'), array('http', 'https', 'mailto', 'tel') );
                        $raw_target = $child->getAttribute('target');
                        $target = in_array( $raw_target, array( '_blank', '_self' ), true ) ? $raw_target : '_blank';
                        if ( $href !== '' ) {
                            $new_marks[] = array(
                                'type' => 'link',
                                'attrs' => array(
                                    'href'   => $href,
                                    'target' => $target,
                                    'rel'    => 'noopener noreferrer',
                                )
                            );
                        }
                        $children = self::parse_node( $child, $new_marks, true );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                    case 'br':
                        $node_data = array( 'type' => 'hardBreak' );
                        break;
                    default:
                        $children = self::parse_node( $child, $active_marks, $in_inline_context );
                        if ( ! empty( $children ) ) {
                            $content = array_merge( $content, $children );
                        }
                        break;
                }
                
                if ( $node_data !== null ) {
                    $content[] = $node_data;
                }
            }
        }
        
        return $content;
    }
}
