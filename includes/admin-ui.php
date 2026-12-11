<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$mukhlesur_has_gd_avif = function_exists('imageavif');
$mukhlesur_has_imagick_avif = false;
if ( class_exists('Imagick') ) {
    try {
        $formats = \Imagick::queryFormats('AVIF');
        $mukhlesur_has_imagick_avif = !empty($formats);
    } catch (Exception $e) {}
}
$mukhlesur_avif_supported = $mukhlesur_has_gd_avif || $mukhlesur_has_imagick_avif;
$mukhlesur_vault_root = function_exists( 'mukhlesur_get_private_exports_root' ) ? mukhlesur_get_private_exports_root() : '';
$mukhlesur_is_nginx = isset( $_SERVER['SERVER_SOFTWARE'] ) && stripos( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ), 'nginx' ) !== false;
$mukhlesur_show_nginx_notice = $mukhlesur_is_nginx && ! empty( $mukhlesur_vault_root ) && function_exists( 'mukhlesur_is_outside_web_root' ) && ! mukhlesur_is_outside_web_root( $mukhlesur_vault_root );
?>
<div class="wrap mukhlesur-wrap">
    <h1>🚀 W2M Exporter</h1>
    <p>Export your WordPress data seamlessly to the Mukhlesur ecosystem. Optimized for low-end shared hosting.</p>
    <?php if ( $mukhlesur_show_nginx_notice ) : ?>
        <div class="notice notice-warning" style="margin: 10px 0 15px;">
            <p><strong>Nginx Security Notice:</strong> Your server uses Nginx (where <code>.htaccess</code> does not apply) and the export vault is inside the web root. Add this rule to your Nginx server block for full HTTP protection:<br>
            <code><?php echo esc_html( 'location ^~ ' . rtrim( (string) wp_parse_url( content_url(), PHP_URL_PATH ), '/' ) . '/mukhlesur_vault_ { deny all; return 403; }' ); ?></code></p>
        </div>
    <?php endif; ?>

    <!-- 1. Global Settings Modal -->
    <div id="mukhlesur-global-modal" class="mukhlesur-modal-overlay">
        <div class="mukhlesur-modal-content">
            <h2>⚙️ Global Settings</h2>
            <p>Please configure the core settings for your export.</p>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="global_img_compression">Image Conversion Option</label></th>
                    <td>
                        <select id="global_img_compression" name="global_img_compression">
                            <option value="none">None (Fastest)</option>
                            <option value="webp">WebP (Medium)</option>
                            <?php if ( $mukhlesur_avif_supported ) : ?>
                                <option value="avif">AVIF (Best compression, takes more CPU)</option>
                            <?php else : ?>
                                <option value="avif" disabled>AVIF (Unsupported on this host)</option>
                            <?php endif; ?>
                        </select>
                        <?php if ( ! $mukhlesur_avif_supported ) : ?>
                            <p class="description" style="color:#d63638;">⚠️ Your PHP GD/Imagick extension does not support AVIF. Please select WebP or None (MukhlesurCMS will optimize on upload if needed).</p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="global_max_size">Maximum Export Chunk Size</label></th>
                    <td>
                        <select id="global_max_size" name="global_max_size">
                            <option value="5">5mb (Free Hosting / InfinityFree)</option>
                            <option value="10">10mb (Free Hosting)</option>
                            <option value="25">25mb (Basic Shared)</option>
                            <option value="50">50mb (Shared Hosting)</option>
                            <option value="100">100mb</option>
                            <option value="200" selected>200mb (Recommended)</option>
                            <option value="300">300mb</option>
                            <option value="400">400mb</option>
                            <option value="500">500mb</option>
                            <option value="600">600mb</option>
                            <option value="700">700mb</option>
                            <option value="800">800mb</option>
                            <option value="900">900mb</option>
                            <option value="1024">1GB</option>
                        </select>
                        <p class="description">when you upload then Mukhlesur CMS use your local system Resource so if you have low system then select minimum file size and your system is top notch then big file size</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="global_extensions">Import Others File</label></th>
                    <td>
                        <input type="text" id="global_extensions" name="global_extensions" class="regular-text" placeholder="e.g. pdf,mp4">
                        <p class="description">we hard recommended image but user also write in input column for documents video etc</p>
                    </td>
                </tr>
            </table>
            <p style="text-align: right;">
                <button id="btn-save-global-settings" class="button button-primary button-large">Save & Continue</button>
            </p>
        </div>
    </div>

    <!-- 2. Main Dashboard (Tabs) -->
    <div id="mukhlesur-dashboard" style="display:none;">
        <div style="display: flex; justify-content: space-between; align-items: center; background: #fff; padding: 10px 15px; border: 1px solid #ccd0d4; margin-bottom: 15px; border-left: 4px solid #2271b1;">
            <div>
                <strong>Current Batch:</strong> <span id="current-batch-id-display" style="color: #2271b1; font-weight: bold; font-family: monospace;">Not Set</span>
                <button id="btn-delete-entire-batch" class="button" style="color: #d63638; border-color: #d63638; margin-left: 10px; display: none;">Delete Entire Batch 🗑️</button>
            </div>
            <div>
                <select id="mukhlesur-batch-history">
                    <option value="">-- Load Previous Batch --</option>
                </select>
                <button id="btn-load-batch" class="button">Load</button>
                <button id="btn-create-new-batch" class="button button-primary" style="margin-left: 10px;">Create New Batch ➕</button>
                <button id="btn-clean-staging" class="button" style="color: #b32d2e; border-color: #b32d2e; margin-left: 6px;" title="Delete all temporary staging folders and ZIPs to free disk space">Clean Staging Files 🧹</button>
            </div>
        </div>

        <h2 class="nav-tab-wrapper" id="mukhlesur-tabs">
            <a href="#" class="nav-tab nav-tab-active" data-tab="media">Media Files</a>
            <a href="#" class="nav-tab" data-tab="database">Content &amp; Database</a>
        </h2>

        <!-- Tab 1: Media Files -->
        <div id="tab-media" class="mukhlesur-tab-content active">
            <div class="mukhlesur-card">
                <h2>🖼️ Media Export</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="media_filter">Media Filter</label></th>
                        <td>
                            <select id="media_filter" name="media_filter">
                                <option value="all">ALL</option>
                                <option value="year">By Year</option>
                                <option value="month">By Months</option>
                            </select>
                        </td>
                    </tr>
                </table>
                <div id="media-list-container" style="margin-top:20px;">
                    <!-- Dynamically populated via AJAX -->
                    <p>Loading media stats...</p>
                </div>
            </div>
        </div>

        <!-- Tab 2: Database & Content -->
        <div id="tab-database" class="mukhlesur-tab-content" style="display:none;">
            
            <div class="mukhlesur-card" style="border-left: 4px solid #dba617; background: #fff8e5;">
                <h3 style="margin-top:0;">⚠️ Database Performance Notice</h3>
                <p>If querying media or counting files by Month/Year feels slow, your <code>wp_posts</code> table might be missing a date index.</p>
                <button id="btn-optimize-db" class="button button-secondary">Optimize Database (Add Index)</button>
                <span id="optimize-db-status" style="margin-left:10px; font-weight:bold;"></span>
                <p class="description">If the button fails (e.g. on Shared Hosting), run this SQL manually in phpMyAdmin:<br><code>ALTER TABLE wp_posts ADD INDEX idx_post_date (post_date);</code></p>
            </div>

            <div class="mukhlesur-card">
                <h2>🗄️ Content & Database Export</h2>
                <p class="description" style="background:#f0f6fc; border-left:3px solid #2271b1; padding:8px 12px; margin-bottom:12px;">
                    💡 <strong>Tip:</strong> To automatically rewrite post image URLs to your compressed WebP/AVIF paths (<code><?php echo esc_html( MUKHLESUR_MEDIA_TOKEN ); ?></code>), process the <strong>Media Files</strong> tab first before running Content &amp; Database Export.
                </p>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="db_time_range">Export Mode</label></th>
                        <td>
                            <select id="db_time_range" name="db_time_range">
                                <option value="all">ALL (Entire Site)</option>
                                <option value="custom">Custom Date Range</option>
                            </select>
                        </td>
                    </tr>
                    <tr id="db_date_picker_row" style="display:none;">
                        <th scope="row"><label>Date Range</label></th>
                        <td>
                            <input type="date" id="db_start_date" name="db_start_date"> to <input type="date" id="db_end_date" name="db_end_date">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label>Export Items</label></th>
                        <td>
                            <label><input type="checkbox" name="export_tables[]" value="posts" checked> <b>Posts (Content & Meta)</b></label><br>
                            <label><input type="checkbox" name="export_tables[]" value="users" checked> Users</label><br>
                            <label><input type="checkbox" name="export_tables[]" value="terms" checked> Categories & Tags (Terms)</label><br>
                            <label><input type="checkbox" name="export_tables[]" value="options" checked> Settings</label><br>
                            <label><input type="checkbox" name="export_tables[]" value="menus" checked> Menus</label><br>
                            <label><input type="checkbox" name="export_tables[]" value="media" checked> Media Meta</label><br>
                            <label><input type="checkbox" name="export_tables[]" value="redirects" checked> SEO Redirects (Redirection / RankMath)</label>
                        </td>
                    </tr>
                </table>
                <p><button id="btn-export-combined" class="button button-primary button-hero">🚀 Start Export & Compress</button></p>
                
                <!-- Unified Progress Area -->
                <div id="progress-combined-container" style="display:none; margin-top: 15px; padding: 15px; background: #f6f7f7; border-left: 4px solid #2271b1;">
                    <div style="margin-bottom: 10px;">
                        <strong id="progress-title">Posts Progress:</strong> <span class="count" id="count-posts">0 / 0</span>
                        <div class="progress-bar-wrapper" style="width: 100%; background-color: #e2e4e7; height: 10px; margin-top: 5px; border-radius: 3px;">
                            <div class="progress-bar" id="progress-posts" style="width:0%; background: #2271b1; height: 10px; border-radius: 3px; transition: width 0.3s;"></div>
                        </div>
                    </div>
                    <span class="status" id="status-combined" style="color: #00a32a; font-weight: bold; font-size: 14px;">Initializing...</span>
                    
                    <!-- Download buttons will be injected here -->
                    <div id="download-area-combined" style="margin-top: 15px; display: flex; gap: 10px; flex-wrap: wrap;"></div>
                </div>
            </div>
        </div>

    </div>
</div>
