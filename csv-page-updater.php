<?php
/**
 * Plugin Name: Bulk Meta Title & Description Uploader
 * Description: Upload CSV file to update meta titles and meta descriptions with improved export functionality 
 * Version: 1.0.0
 * Author: Marcel Tech
 * License: GPL v2 or later
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class CSV_Page_Updater_Pro {
 
    private $upload_dir;
    private $files_table;
    private $usage_table;
    private $payments_table;
    private $subscriptions_table;
 
    private $pricing = array(
        'starter'   => array('name' => 'Starter Tier',       'urls' => 25,  'price' => 4.99,  'type' => 'subscription'),
        'business'  => array('name' => 'Business Tier',      'urls' => 50,  'price' => 9.99,  'type' => 'subscription'),
        'pro'       => array('name' => 'Pro Tier',            'urls' => 100, 'price' => 14.99, 'type' => 'subscription'),
        'extra_25'  => array('name' => '25 Extra URLs',  'urls' => 25,  'price' => 4.99,  'type' => 'one-time'),
        'extra_50'  => array('name' => '50 Extra URLs',  'urls' => 50,  'price' => 9.99,  'type' => 'one-time'),
        'extra_100' => array('name' => '100 Extra URLs', 'urls' => 100, 'price' => 14.99, 'type' => 'one-time'),
    );

    public function __construct() {
        global $wpdb;
        $this->files_table         = $wpdb->prefix . 'csv_updater_files';
        $this->usage_table         = $wpdb->prefix . 'csv_updater_usage';
        $this->payments_table      = $wpdb->prefix . 'csv_updater_payments';
        $this->subscriptions_table = $wpdb->prefix . 'csv_updater_subscriptions';
 

 
        add_action('admin_menu',               array($this, 'add_admin_menu'));
        add_action('admin_init',               array($this, 'handle_csv_upload'));
        add_action('admin_enqueue_scripts',    array($this, 'enqueue_admin_scripts'));
        add_action('admin_post_download_csv_file', array($this, 'handle_file_download'));
        add_action('admin_post_delete_csv_file',   array($this, 'handle_file_delete'));
        add_action('admin_post_export_all_pages',  array($this, 'handle_export_all_pages'));
        add_action('admin_post_export_single_page',  array($this, 'handle_export_single_page'));
 
        add_action('admin_post_nopriv_laravel_payment_webhook', array($this, 'handle_laravel_payment_webhook'));
        add_action('admin_post_laravel_payment_webhook',        array($this, 'handle_laravel_payment_webhook'));
        add_action('wp_ajax_cancel_subscription',     array($this, 'handle_cancel_subscription_api'));
        add_action('wp_ajax_check_page_meta',         array($this, 'handle_check_page_meta'));
 
        add_action('wp',                              array($this, 'schedule_cron_events'));
        add_action('csv_updater_reset_monthly_usage', array($this, 'reset_monthly_usage'));
 
        $upload = wp_upload_dir();
        $this->upload_dir = $upload['basedir'] . '/csv-page-updater/';
 
        register_activation_hook(__FILE__, array($this, 'activate_plugin'));
        add_action('init',    array($this, 'create_upload_directory'));
        add_action('wp_head', array($this, 'force_meta_tags_output'), 0);
    }
 

    // =========================================================================
    // PLUGIN ACTIVATION / SETUP
    // =========================================================================

    public function activate_plugin() {
        $this->create_tables();
        $this->create_upload_directory();
        $this->schedule_cron_events();
    }
 
    public function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
 
        $sql1 = "CREATE TABLE IF NOT EXISTS {$this->files_table} (
            id int(11) NOT NULL AUTO_INCREMENT,
            user_id int(11) NOT NULL,
            file_name varchar(255) NOT NULL,
            original_name varchar(255) NOT NULL,
            file_path text NOT NULL,
            file_size int(11) NOT NULL,
            upload_date datetime NOT NULL,
            processed_rows int(11) DEFAULT 0,
            successful_updates int(11) DEFAULT 0,
            failed_updates int(11) DEFAULT 0,
            PRIMARY KEY (id),
            KEY user_id (user_id)
        ) $charset_collate;";
 
        $sql2 = "CREATE TABLE IF NOT EXISTS {$this->usage_table} (
            id int(11) NOT NULL AUTO_INCREMENT,
            user_id int(11) NOT NULL,
            month_year varchar(7) NOT NULL,
            urls_used int(11) DEFAULT 0,
            extra_urls int(11) DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY user_month (user_id, month_year)
        ) $charset_collate;";
 
        $sql3 = "CREATE TABLE IF NOT EXISTS {$this->payments_table} (
            id int(11) NOT NULL AUTO_INCREMENT,
            user_id int(11) NOT NULL,
            payment_id varchar(255) NOT NULL,
            amount decimal(10,2) NOT NULL,
            payment_type varchar(50) NOT NULL,
            urls_added int(11) DEFAULT 0,
            status varchar(50) DEFAULT 'pending',
            created_at datetime NOT NULL,
            completed_at datetime NULL,
            stripe_subscription_id varchar(255) NULL,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY payment_id (payment_id),
            KEY idx_status (status),
            KEY idx_created (created_at)
        ) $charset_collate;";
 
        $sql4 = "CREATE TABLE IF NOT EXISTS {$this->subscriptions_table} (
            id int(11) NOT NULL AUTO_INCREMENT,
            user_id int(11) NOT NULL,
            subscription_id varchar(255) NOT NULL,
            plan_type varchar(50) NOT NULL,
            urls_per_month int(11) NOT NULL,
            status varchar(50) DEFAULT 'active',
            current_period_end datetime NOT NULL,
            created_at datetime NOT NULL,
            cancelled_at datetime NULL,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY subscription_id (subscription_id)
        ) $charset_collate;";
 
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql1);
        dbDelta($sql2);
        dbDelta($sql3);
        dbDelta($sql4);
 
        $this->initialize_user_usage();
    }
 
    private function initialize_user_usage() {
        global $wpdb;
        $current_month = date('Y-m');
        $users         = get_users(array('fields' => 'ID'));
 
        foreach ($users as $user_id) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->usage_table} WHERE user_id = %d AND month_year = %s",
                $user_id, $current_month
            ));
 
            if (!$exists) {
                $wpdb->insert($this->usage_table, array(
                    'user_id'    => $user_id,
                    'month_year' => $current_month,
                    'urls_used'  => 0,
                    'extra_urls' => 0,
                ));
            }
        }
    }
 
    public function schedule_cron_events() {
        if (!wp_next_scheduled('csv_updater_reset_monthly_usage')) {
            wp_schedule_event(strtotime('first day of next month midnight'), 'daily', 'csv_updater_reset_monthly_usage');
        }
    }
 
    public function reset_monthly_usage() {
        global $wpdb;
        $users = get_users(array('fields' => 'ID'));
        foreach ($users as $user_id) {
            // Re-evaluating get_user_usage will automatically perform the rollover calculation 
            // for the new month if it hasn't been created yet.
            $this->get_user_usage($user_id);
        }
    }
 
    // =========================================================================
    // USAGE / LIMITS
    // =========================================================================
 
    public function get_user_usage($user_id = null) {
        global $wpdb;
        if (!$user_id) $user_id = get_current_user_id();
        $current_month = date('Y-m');
 
        $usage = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->usage_table} WHERE user_id = %d AND month_year = %s",
            $user_id, $current_month
        ));
 
        if (!$usage) {
            // If new month, rollover unused balance and add free + subscription
            $last_usage = $wpdb->get_row($wpdb->prepare(
                "SELECT urls_used, extra_urls, month_year FROM {$this->usage_table} WHERE user_id = %d ORDER BY month_year DESC LIMIT 1",
                $user_id
            ));
 
            $new_extra_urls = 5; // Every month user gets 5 free URLs
            
            $subscription = $this->get_active_subscription($user_id);
            if ($subscription) {
                $new_extra_urls += intval($subscription->urls_per_month); // Add subscription URLs
            }

            if ($last_usage) {
                $last_extra = intval($last_usage->extra_urls);
                $last_used  = intval($last_usage->urls_used);
                $remaining_from_last_month = max(0, $last_extra - $last_used);
                $new_extra_urls += $remaining_from_last_month; // Rollover unused URLs
            }

            $wpdb->insert($this->usage_table, array(
                'user_id'    => $user_id,
                'month_year' => $current_month,
                'urls_used'  => 0,
                'extra_urls' => $new_extra_urls,
            ));
            
            $usage = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->usage_table} WHERE user_id = %d AND month_year = %s",
                $user_id, $current_month
            ));
        }
 
        return $usage;
    }
 
    public function get_active_subscription($user_id = null) {
        if (!$user_id) $user_id = get_current_user_id();
 
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->subscriptions_table}
             WHERE user_id = %d AND status = 'active'
             AND current_period_end > NOW()
             ORDER BY id DESC LIMIT 1",
            $user_id
        ));
    }
 
    public function get_user_limit() {
        $usage = $this->get_user_usage();
        return $usage ? intval($usage->extra_urls) : 5;
    }
 
    public function add_extra_urls($urls, $user_id = null) {
        global $wpdb;
        $usage     = $this->get_user_usage($user_id);
        $new_extra = intval($usage->extra_urls) + $urls;
        $wpdb->update(
            $this->usage_table,
            array('extra_urls' => $new_extra),
            array('id' => $usage->id)
        );
    }
 
    public function create_subscription_record($plan_type, $subscription_id, $current_period_end) {
        global $wpdb;
        $user_id = get_current_user_id();
        $plan    = $this->pricing[$plan_type];
 
        // Cancel any existing active subscription
        $wpdb->update(
            $this->subscriptions_table,
            array('status' => 'cancelled', 'cancelled_at' => current_time('mysql')),
            array('user_id' => $user_id, 'status' => 'active')
        );
 
        $wpdb->insert($this->subscriptions_table, array(
            'user_id'            => $user_id,
            'subscription_id'    => $subscription_id,
            'plan_type'          => $plan_type,
            'urls_per_month'     => $plan['urls'],
            'status'             => 'active',
            'current_period_end' => date('Y-m-d H:i:s', $current_period_end),
            'created_at'         => current_time('mysql'),
        ));
 
        // Reset current month usage
        $wpdb->update(
            $this->usage_table,
            array('urls_used' => 0),
            array('user_id' => $user_id, 'month_year' => date('Y-m'))
        );
    }
 
    // =========================================================================
    // FILE SYSTEM
    // =========================================================================

    public function create_upload_directory() {
        if (!file_exists($this->upload_dir)) {
            wp_mkdir_p($this->upload_dir);
        }
    }
 
    // =========================================================================
    // ADMIN MENUS
    // =========================================================================

    public function add_admin_menu() {
        add_menu_page('CSV Updater', 'Bulk Meta Title & Description Uploader', 'read', 'csv-updater',      array($this, 'dashboard_page'),    'dashicons-update', 30);
        add_submenu_page('csv-updater', 'Plugin Usage',     'Plugin Usage',     'read',           'csv-updater',      array($this, 'dashboard_page'));
        add_submenu_page('csv-updater', 'Upload CSV',       'Upload CSV',       'read',           'csv-upload',       array($this, 'upload_page'));
        add_submenu_page('csv-updater', 'File History',     'Export Site Meta Data',     'read',           'csv-history',      array($this, 'history_page'));
        add_submenu_page('csv-updater', 'Single URL Checker', 'Single URL Checker', 'manage_options', 'csv-debug', array($this, 'debug_page'));
        add_submenu_page('csv-updater', 'Buy URLs',         'Buy URLs',         'read',           'csv-buy',          array($this, 'buy_page'));
        add_submenu_page('csv-updater', 'My Subscription',  'My Subscription',  'read',           'csv-subscription', array($this, 'subscription_page'));
    }
 
    // =========================================================================
    // SINGLE URL CHECKER PAGE
    // =========================================================================
 
    public function debug_page() {
        if (!current_user_can('manage_options')) return;
 
        global $wpdb;
        $user_id = get_current_user_id();
        
        // Handle single URL check
        $single_url_meta = null;
        if (isset($_POST['check_single_url']) && isset($_POST['single_url'])) {
            $url = sanitize_text_field($_POST['single_url']);
            $single_url_meta = $this->get_meta_from_url_direct($url);
        }
        
        echo '<div class="wrap">';
        echo '<h1>Single URL Checker</h1>';
        
        // Single URL Checker Tool
        echo '<div style="background:#fff; padding:20px; margin:20px 0; border:1px solid #ccd0d4; border-radius:8px;">';
        echo '<h2>🔍 Single URL Meta Checker</h2>';
        echo '<p>Enter a URL to check its current meta title and description (Works with Any Website).</p>';
        echo '<form method="post" style="margin:20px 0;">';
        wp_nonce_field('check_single_url_action', 'single_url_nonce');
        echo '<input type="url" name="single_url" style="width:70%; padding:8px; margin-right:10px;" placeholder="https://example.com/page" required>';
        echo '<input type="submit" name="check_single_url" class="button button-primary" value="Check Meta Data">';
        echo '</form>';
        
        if ($single_url_meta) {
            echo '<div style="background:#f0f8ff; padding:15px; border-left:4px solid #0073aa; margin-top:15px;">';
            echo '<h3>Results for: ' . esc_html($single_url_meta['url']) . '</h3>';
            echo '<p><strong>📝 Meta Title:</strong><br><code style="background:#f1f1f1; padding:5px; display:block;">' . esc_html($single_url_meta['title']) . '</code></p>';
            echo '<p><strong>📄 Meta Description:</strong><br><code style="background:#f1f1f1; padding:5px; display:block;">' . esc_html($single_url_meta['description']) . '</code></p>';
            echo '<p><strong>🔗 Page Title (H1/H2):</strong><br><code style="background:#f1f1f1; padding:5px; display:block;">' . esc_html($single_url_meta['page_title']) . '</code></p>';
            echo '<p><strong>Method used:</strong> ' . esc_html($single_url_meta['method']) . '</p>';
            
            // Export single row button
            echo '<button id="export-single-row" class="button button-secondary" style="margin-top:10px;" onclick="exportSingleRow()">📥 Export This Row to CSV</button>';
            ?>
            <script>
            function exportSingleRow() {
                var csvContent = "Page URL,Meta Title,Meta Description\n";
                var url = "<?php echo esc_js($single_url_meta['url']); ?>";
                var title = "<?php echo esc_js(str_replace('"', '""', $single_url_meta['title'])); ?>";
                var desc = "<?php echo esc_js(str_replace('"', '""', $single_url_meta['description'])); ?>";
                csvContent += `"${url}","${title}","${desc}"`;
                
                var blob = new Blob(["\uFEFF" + csvContent], { type: "text/csv;charset=utf-8;" });
                var link = document.createElement("a");
                var url = URL.createObjectURL(blob);
                link.href = url;
                link.setAttribute("download", "single_page_meta_export.csv");
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
                URL.revokeObjectURL(url);
            }
            </script>
            <?php
            echo '</div>';
        }
        echo '</div>';
    }
    
    // =========================================================================
    // NEW: DIRECT META EXTRACTION FROM ANY URL (Works on ANY website)
    // =========================================================================
    
    private function get_meta_from_url_direct($url) {
        $result = array(
            'url' => $url,
            'title' => '',
            'description' => '',
            'page_title' => '',
            'method' => ''
        );
        
        // First try: Check if it's a local WordPress page
        $post_id = url_to_postid($url);
        if ($post_id) {
            $result['title'] = $this->get_meta_title_from_post($post_id);
            $result['description'] = $this->get_meta_description_from_post($post_id);
            $result['page_title'] = get_the_title($post_id);
            $result['method'] = 'Local WordPress Database';
            
            if (!empty($result['title']) || !empty($result['description'])) {
                return $result;
            }
        }
        
        // Second try: Fetch the page HTML and extract meta tags
        $response = wp_remote_get($url, array(
            'timeout' => 30,
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'
        ));
        
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $html = wp_remote_retrieve_body($response);
            
            // Extract title
            if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches)) {
                $result['page_title'] = trim($matches[1]);
            }
            
            // Extract meta title (og:title)
            if (preg_match('/<meta[^>]*property=["\']og:title["\'][^>]*content=["\']([^"\']*)["\']/is', $html, $matches)) {
                $result['title'] = trim($matches[1]);
            } elseif (preg_match('/<meta[^>]*name=["\']twitter:title["\'][^>]*content=["\']([^"\']*)["\']/is', $html, $matches)) {
                $result['title'] = trim($matches[1]);
            } elseif (preg_match('/<meta[^>]*name=["\']title["\'][^>]*content=["\']([^"\']*)["\']/is', $html, $matches)) {
                $result['title'] = trim($matches[1]);
            }
            
            // Extract meta description
            if (preg_match('/<meta[^>]*name=["\']description["\'][^>]*content=["\']([^"\']*)["\']/is', $html, $matches)) {
                $result['description'] = trim($matches[1]);
            } elseif (preg_match('/<meta[^>]*property=["\']og:description["\'][^>]*content=["\']([^"\']*)["\']/is', $html, $matches)) {
                $result['description'] = trim($matches[1]);
            } elseif (preg_match('/<meta[^>]*name=["\']twitter:description["\'][^>]*content=["\']([^"\']*)["\']/is', $html, $matches)) {
                $result['description'] = trim($matches[1]);
            }
            
            $result['method'] = 'Remote HTTP Fetch';
        } else {
            $result['method'] = 'Failed: ' . (is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response));
        }
        
        return $result;
    }
    
    // =========================================================================
    // ADVANCED META EXTRACTION FROM POST (Updated - More Comprehensive)
    // =========================================================================
    
    /**
     * Get meta title from post - Checks ALL possible sources
     */
    private function get_meta_title_from_post($post_id) {
        $meta_title = '';
        
        // Get post object
        $post = get_post($post_id);
        if (!$post) return '';
        
        // Comprehensive list of meta keys for meta title
        $title_meta_keys = array(
            // Yoast SEO
            '_yoast_wpseo_title',
            // Rank Math
            'rank_math_title',
            // All in One SEO
            '_aioseop_title',
            '_aioseo_title',
            // SEOPress
            '_seopress_titles_title',
            // The SEO Framework
            '_genesis_title',
            // Custom fields from this plugin
            '_csv_updater_title',
            // Other SEO plugins
            '_metaseo_metatitle',
            '_wpseo_title',
            'meta_title',
            'seo_title',
            'opengraph_title',
            'yoast_wpseo_title',
            // WooCommerce specific
            '_yoast_wpseo_product_title',
            'rank_math_product_title',
        );
        
        foreach ($title_meta_keys as $meta_key) {
            $value = get_post_meta($post_id, $meta_key, true);
            if (!empty($value) && trim($value) !== '') {
                $meta_title = trim($value);
                break;
            }
        }
        
        // If no meta title found, use post title as fallback
        if (empty($meta_title)) {
            $meta_title = $post->post_title;
        }
        
        return $meta_title;
    }
    
    /**
     * Get meta description from post - Checks ALL possible sources
     */
    private function get_meta_description_from_post($post_id) {
        $meta_description = '';
        
        // Get post object
        $post = get_post($post_id);
        if (!$post) return '';
        
        // Comprehensive list of meta keys for meta description
        $desc_meta_keys = array(
            // Yoast SEO
            '_yoast_wpseo_metadesc',
            // Rank Math
            'rank_math_description',
            // All in One SEO
            '_aioseop_description',
            '_aioseo_description',
            // SEOPress
            '_seopress_titles_description',
            // The SEO Framework
            '_genesis_description',
            // Custom fields from this plugin
            '_csv_updater_description',
            // Other SEO plugins
            '_metaseo_metadesc',
            '_wpseo_metadesc',
            'meta_description',
            'seo_description',
            'opengraph_description',
            'yoast_wpseo_metadesc',
            // WooCommerce specific
            '_yoast_wpseo_product_metadesc',
            'rank_math_product_description',
        );
        
        foreach ($desc_meta_keys as $meta_key) {
            $value = get_post_meta($post_id, $meta_key, true);
            if (!empty($value) && trim($value) !== '') {
                $meta_description = trim($value);
                break;
            }
        }
        
        // If no meta description found, try to use excerpt
        if (empty($meta_description)) {
            $excerpt = $post->post_excerpt;
            if (empty($excerpt)) {
                // Generate excerpt from content
                $excerpt = wp_trim_words(strip_shortcodes($post->post_content), 25, '...');
            }
            $meta_description = $excerpt;
        }
        
        return $meta_description;
    }
    
    // =========================================================================
    // EXPORT HANDLER - FIXED TO GET ALL META DATA PROPERLY
    // =========================================================================
    
    public function handle_export_all_pages() {
        // Verify nonce
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'export_all_pages')) {
            wp_die('Security check failed. Please go back and try again.', 'Security Error', array('response' => 403));
        }
        
        // Check user permission
        if (!is_user_logged_in()) {
            wp_die('You must be logged in to export data.', 'Permission Denied', array('response' => 403));
        }
        
        if (!current_user_can('edit_pages')) {
            wp_die('You do not have permission to export page data.', 'Permission Denied', array('response' => 403));
        }
        
        global $wpdb;
        
        // Get ALL published content types (including WooCommerce products)
        $post_types = get_post_types(array('public' => true, 'exclude_from_search' => false), 'names');
        
        // Make sure we include pages, posts, products
        $default_types = array('page', 'post', 'product');
        foreach ($default_types as $type) {
            if (!in_array($type, $post_types)) {
                $post_types[] = $type;
            }
        }
        
        // Allow other post types to be filtered
        $post_types = apply_filters('csv_updater_export_post_types', $post_types);
        
        $all_content = array();
        
        foreach ($post_types as $post_type) {
            $posts = get_posts(array(
                'post_type'      => $post_type,
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                'orderby'        => 'title',
                'order'          => 'ASC'
            ));
            $all_content = array_merge($all_content, $posts);
        }
        
        // Prepare CSV data
        $csv_data = array();
        $csv_data[] = array('Page URL', 'Meta Title', 'Meta Description');
        
        $processed = 0;
        $found_meta = 0;
        
        foreach ($all_content as $content) {
            $url = get_permalink($content->ID);
            
            // Use our enhanced functions to get existing meta data
            $meta_title = $this->get_meta_title_from_post($content->ID);
            $meta_description = $this->get_meta_description_from_post($content->ID);
            
            if (!empty($meta_title) || !empty($meta_description)) {
                $found_meta++;
            }
            
            // Add to CSV - ALWAYS add the row
            $csv_data[] = array($url, $meta_title, $meta_description);
            $processed++;
        }
        
        // Log for debugging
        error_log(sprintf(
            '[CSV Export] Exported %d items, %d have meta data',
            $processed, $found_meta
        ));
        
        // Generate CSV filename
        $filename = 'all_pages_meta_export_' . date('Y-m-d_H-i-s') . '.csv';
        
        // Clear any output buffers to prevent corruption
        while (ob_get_level()) {
            ob_end_clean();
        }
        
        // Set headers for CSV download
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        // Create output stream
        $output = fopen('php://output', 'w');
        
        // Add BOM for UTF-8 (helps with Excel)
        fputs($output, "\xEF\xBB\xBF");
        
        // Write data to CSV
        foreach ($csv_data as $row) {
            fputcsv($output, $row);
        }
        
        fclose($output);
        exit;
    }
    
    // =========================================================================
    // NEW: EXPORT SINGLE PAGE META
    // =========================================================================
    
    public function handle_export_single_page() {
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'export_single_page')) {
            wp_die('Security check failed.');
        }
        
        if (!isset($_GET['url'])) {
            wp_die('No URL provided.');
        }
        
        $url = sanitize_text_field($_GET['url']);
        
        // Check if it's a local page
        $post_id = url_to_postid($url);
        
        if ($post_id) {
            $meta_title = $this->get_meta_title_from_post($post_id);
            $meta_description = $this->get_meta_description_from_post($post_id);
        } else {
            // Try to fetch from remote
            $meta_data = $this->get_meta_from_url_direct($url);
            $meta_title = $meta_data['title'];
            $meta_description = $meta_data['description'];
        }
        
        $filename = 'single_page_export.csv';
        
        while (ob_get_level()) {
            ob_end_clean();
        }
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        
        $output = fopen('php://output', 'w');
        fputs($output, "\xEF\xBB\xBF");
        fputcsv($output, array('Page URL', 'Meta Title', 'Meta Description'));
        fputcsv($output, array($url, $meta_title, $meta_description));
        fclose($output);
        exit;
    }
    
    // =========================================================================
    // AJAX: CHECK PAGE META
    // =========================================================================
    
    public function handle_check_page_meta() {
        if (!check_ajax_referer('csv_updater_nonce', 'nonce', false)) {
            wp_send_json_error('Invalid security token');
            return;
        }
        
        $url = sanitize_text_field($_POST['url']);
        
        $result = $this->get_meta_from_url_direct($url);
        
        wp_send_json_success($result);
    }
 

    // =========================================================================
    // DASHBOARD PAGE
    // =========================================================================

    public function dashboard_page() {
        $usage        = $this->get_user_usage();
        $limit        = $this->get_user_limit();
        $used         = $usage ? intval($usage->urls_used) : 0;
        $remaining    = $limit - $used;
        $subscription = $this->get_active_subscription();
        ?>
        <div class="wrap">
            <h1>Export Site Meta Data Dashboard</h1>
 
            <?php if (isset($_GET['payment_success'])): ?>
                <div class="notice notice-success"><p>✅ Payment successful! Your URLs have been added.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['subscription_success'])): ?>
                <div class="notice notice-success"><p>🎉 Subscription activated! You now have <?php echo $limit; ?> URLs per month.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['subscription_cancelled'])): ?>
                <div class="notice notice-info"><p>Subscription cancelled. You'll have access until the end of your billing period.</p></div>
            <?php endif; ?>
 
            <div style="background:#fff; padding:20px; margin:20px 0; border:1px solid #ccd0d4;">
                <h2>Your Usage</h2>
                <?php if ($subscription): ?>
                    <p><strong>🎉 <?php echo esc_html($this->pricing[$subscription->plan_type]['name']); ?> Plan Active!</strong> <?php echo $limit; ?> URLs per month</p>
                    <p>Valid until: <?php echo date('F j, Y', strtotime($subscription->current_period_end)); ?></p>
                    <div style="background:#f0f0f0; height:30px; width:100%; margin:10px 0;">
                        <div style="background:#46b450; height:30px; width:<?php echo ($limit > 0) ? min(($used / $limit * 100), 100) : 0; ?>%; text-align:center; color:white; line-height:30px;">
                            <?php echo $used; ?> / <?php echo $limit; ?>
                        </div>
                    </div>
                    <p><strong><?php echo $limit - $used; ?></strong> URLs remaining this month</p>
                <?php else: ?>
                    <p><strong>Free Tier:</strong> 5 URLs per month</p>
                    <div style="background:#f0f0f0; height:30px; width:100%; margin:10px 0;">
                        <div style="background:#0073aa; height:30px; width:<?php echo ($limit > 0) ? min(($used / $limit * 100), 100) : 0; ?>%; text-align:center; color:white; line-height:30px;">
                            <?php echo $used; ?> / <?php echo $limit; ?>
                        </div>
                    </div>
                    <p><strong><?php echo $remaining; ?></strong> URLs remaining</p>
                    <?php if ($usage && $usage->extra_urls > 0): ?>
                        <p>📦 You have <?php echo $usage->extra_urls; ?> extra URLs purchased (never expire)</p>
                    <?php endif; ?>
                <?php endif; ?>
                <p>
                    <a href="<?php echo admin_url('admin.php?page=csv-upload'); ?>" class="button button-primary">Upload CSV</a>
                    <a href="<?php echo admin_url('admin.php?page=csv-buy'); ?>"    class="button">Buy More URLs</a>
                    <a href="<?php echo admin_url('admin.php?page=csv-debug'); ?>" class="button">Single URL Checker</a>
                    <a href="<?php echo admin_url('admin.php?page=csv-history'); ?>" class="button">Export Site Meta Data</a>
                </p>
            </div>
 
            <div style="background:#fff; padding:20px; border:1px solid #ccd0d4;">
                <h2>Recent Uploads</h2>
                <?php $this->display_recent_files(); ?>
            </div>
        </div>
        <?php
    }
 
    // =========================================================================
    // UPLOAD PAGE
    // =========================================================================

    public function upload_page() {
        $usage        = $this->get_user_usage();
        $limit        = $this->get_user_limit();
        $used         = $usage ? intval($usage->urls_used) : 0;
        $remaining    = $limit - $used;
        $subscription = $this->get_active_subscription();
        ?>
        <div class="wrap">
            <h1>Upload CSV File</h1>
 
            <?php if ($remaining <= 0 && !$subscription): ?>
                <div class="notice notice-warning">
                    <p>⚠️ You've reached your limit! <a href="<?php echo admin_url('admin.php?page=csv-buy'); ?>">Buy more URLs or subscribe</a> to continue updating pages.</p>
                </div>
            <?php else: ?>
                <div style="background:#fff; padding:20px; margin:20px 0; border:1px solid #ccd0d4;">
                    <p>You have <strong><?php echo $remaining; ?></strong> URL updates remaining.</p>
 
                    <form method="post" enctype="multipart/form-data">
                        <?php wp_nonce_field('csv_upload', 'csv_nonce'); ?>
                        <p>
                            <input type="file" name="csv_file" accept=".csv" required>
                        </p>
                        <p class="description">
                            <strong>CSV Format:</strong> Page URL, Meta Title, Meta Description<br>
                            <strong>Example:</strong> https://yoursite.com/page, My New Meta Title, This is the meta description<br>
                            <strong>Note:</strong> Only meta title and meta description will be updated.
                        </p>
                        <?php submit_button('Upload & Update Pages', 'primary', 'upload_csv'); ?>
                    </form>
                </div>
            <?php endif; ?>
 
            <?php $this->display_results(); ?>
        </div>
        <?php
    }
 
    // =========================================================================
    // HISTORY PAGE
    // =========================================================================

    public function history_page() {
        global $wpdb;
        $files = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->files_table} WHERE user_id = %d ORDER BY upload_date DESC",
            get_current_user_id()
        ));
        ?>
        <div class="wrap">
            <h1>Export Site Meta Data</h1>
 
            <?php if (isset($_GET['deleted'])): ?>
                <div class="notice notice-success"><p>File deleted successfully.</p></div>
            <?php endif; ?>
            
            <!-- EXPORT BUTTONS -->
            <div style="margin: 20px 0; padding: 15px; background: #f5f5f5; border: 1px solid #ddd; border-radius: 4px;">
                <h3>Export Options</h3>
                <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=export_all_pages'), 'export_all_pages'); ?>" 
                   class="button button-primary" 
                   style="background: #46b450; border-color: #46b450; text-decoration: none; display: inline-block; margin-right: 10px;">
                    📥 Export All Pages & Posts (CSV)
                </a>
                <span style="color: #666; font-size: 13px;">
                    Exports all published content with their current meta titles and descriptions
                </span>
            </div>
            
            <div style="margin: 20px 0; padding: 15px; background: #f0f8ff; border: 1px solid #0073aa; border-radius: 4px;">
                <h3>🔧 Need to check a specific URL?</h3>
                <p>Go to <strong>Export Site Meta Data → Single URL Checker</strong> to test any URL and see its meta data before exporting.</p>
            </div>
 
            <h2>Previous Uploads</h2>
            <?php if (empty($files)): ?>
                <p>No files uploaded yet. <a href="<?php echo admin_url('admin.php?page=csv-upload'); ?>">Upload your first CSV file</a></p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th>File Name</th>
                            <th>Upload Date</th>
                            <th>Size</th>
                            <th>Processed</th>
                            <th>Success</th>
                            <th>Failed</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($files as $file): ?>
                        <tr>
                            <td><?php echo esc_html($file->original_name); ?></td>
                            <td><?php echo date('Y-m-d H:i', strtotime($file->upload_date)); ?></td>
                            <td><?php echo size_format($file->file_size); ?></td>
                            <td><?php echo intval($file->processed_rows); ?></td>
                            <td style="color:green;"><?php echo intval($file->successful_updates); ?></td>
                            <td style="color:red;"><?php echo intval($file->failed_updates); ?></td>
                            <td>
                                <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=download_csv_file&file_id=' . $file->id), 'download_' . $file->id); ?>" class="button button-small">Download</a>
                                <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=delete_csv_file&file_id='   . $file->id), 'delete_'   . $file->id); ?>" class="button button-small" style="color:red;" onclick="return confirm('Delete this file?')">Delete</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
    
    // =========================================================================
    // SUBSCRIPTION PAGE
    // =========================================================================

    public function subscription_page() {
        $subscription = $this->get_active_subscription();
        ?>
        <div class="wrap">
            <h1>My Subscription</h1>
 
            <?php if ($subscription): ?>
                <div style="background:#fff; padding:20px; margin:20px 0; border:1px solid #ccd0d4;">
                    <h2>Active Subscription</h2>
                    <p><strong>Plan:</strong> <?php echo esc_html($this->pricing[$subscription->plan_type]['name']); ?></p>
                    <p><strong>URLs per month:</strong> <?php echo intval($subscription->urls_per_month); ?></p>
                    <p><strong>Current Period:</strong> <?php echo date('F j, Y', strtotime($subscription->created_at)); ?> – <?php echo date('F j, Y', strtotime($subscription->current_period_end)); ?></p>
                    <p><strong>Status:</strong> <span style="color:green;">Active</span></p>
                    <p><a href="#" class="button" id="cancel-subscription" data-subscription-id="<?php echo esc_attr($subscription->subscription_id); ?>">Cancel Subscription</a></p>
                    <p class="description">⚠️ Cancelling will stop future renewals. You'll have access until the end of your current billing period.</p>
                </div>
 
                <script>
                jQuery(document).ready(function($) {
                    $('#cancel-subscription').on('click', function(e) {
                        e.preventDefault();
                        if (!confirm('Are you sure you want to cancel your subscription?')) return;
 
                        $.ajax({
                            url: ajaxurl,
                            type: 'POST',
                            data: {
                                action: 'cancel_subscription',
                                subscription_id: $(this).data('subscription-id'),
                                nonce: '<?php echo wp_create_nonce("csv_updater_nonce"); ?>'
                            },
                            success: function(res) {
                                if (res.success) {
                                    window.location.href = '<?php echo admin_url('admin.php?page=csv-updater&subscription_cancelled=1'); ?>';
                                } else {
                                    alert('Error: ' + res.data);
                                }
                            }
                        });
                    });
                });
                </script>
            <?php else: ?>
                <div style="background:#fff; padding:20px; margin:20px 0; border:1px solid #ccd0d4; text-align:center;">
                    <p>You don't have an active subscription.</p>
                    <p><a href="<?php echo admin_url('admin.php?page=csv-buy'); ?>" class="button button-primary">View Subscription Plans</a></p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
 
    // =========================================================================
    // BUY PAGE
    // =========================================================================

    public function buy_page() {
        if (!defined('CSV_UPDATER_SECRET')) {
            define('CSV_UPDATER_SECRET', 'your_super_secret_key_123');
        }
        $user_id = get_current_user_id();
        $user = wp_get_current_user();
        $email = $user->user_email;
        $wp_url = site_url();
        $signature = hash_hmac('sha256', $user_id . '|' . $email . '|' . $wp_url, CSV_UPDATER_SECRET);
        
        $laravel_url = 'https://meta-field-uploader-37454fa656cd.herokuapp.com/pricing';
        $redirect_url = add_query_arg(array(
            'user_id' => $user_id,
            'email' => urlencode($email),
            'wp_url' => urlencode($wp_url),
            'signature' => $signature
        ), $laravel_url);
        ?>
        <div class="wrap">
            <h1>Purchase Options</h1>
            <div style="background:#fff; border:1px solid #ccd0d4; padding:40px; text-align:center; border-radius:8px; margin-top:20px;">
                <h2 style="font-size:24px; margin-bottom:15px;">Upgrade Your Account</h2>
                <p style="font-size:16px; color:#555; margin-bottom:25px;">We've moved our secure checkout to a new dedicated platform.</p>
                <a href="<?php echo esc_url($redirect_url); ?>" class="button button-primary button-hero" style="padding:10px 30px; font-size:18px;">View Packages & Subscribe</a>
            </div>
        </div>
        <?php
    }
 
    // =========================================================================
    // AJAX PAYMENT HANDLERS (Keep your existing ones - they work fine)
    // =========================================================================
    
    public function handle_laravel_payment_webhook() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            status_header(405);
            exit('Method not allowed');
        }

        if (!defined('CSV_UPDATER_SECRET')) {
            define('CSV_UPDATER_SECRET', 'your_super_secret_key_123');
        }

        $signature = isset($_SERVER['HTTP_X_SIGNATURE']) ? $_SERVER['HTTP_X_SIGNATURE'] : '';
        $payload = file_get_contents('php://input');
        
        $expected = hash_hmac('sha256', $payload, CSV_UPDATER_SECRET);
        if (!hash_equals($expected, $signature)) {
            status_header(403);
            exit('Invalid signature');
        }

        $data = json_decode($payload, true);
        if (!$data || !isset($data['user_id']) || !isset($data['id'])) {
            status_header(400);
            exit('Invalid payload');
        }

        $user_id = intval($data['user_id']);
        $payment_id = sanitize_text_field($data['id']);
        $is_subscription = ($data['type'] === 'subscription');
        $status = sanitize_text_field($data['status']);
        $plan_id = sanitize_text_field($data['plan_id']);

        if (in_array($status, ['active', 'succeeded'])) {
            global $wpdb;
            $payment = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->payments_table} WHERE payment_id = %s",
                $payment_id
            ));

            if (!$payment) {
                $plan = $this->pricing[$plan_id];
                if ($is_subscription) {
                    $wpdb->insert($this->payments_table, array(
                        'user_id'                => $user_id,
                        'payment_id'             => $payment_id,
                        'amount'                 => $plan['price'],
                        'payment_type'           => $plan_id,
                        'urls_added'             => 0,
                        'status'                 => 'completed',
                        'created_at'             => current_time('mysql'),
                        'stripe_subscription_id' => $payment_id,
                    ));

                    $wpdb->insert($this->subscriptions_table, array(
                        'user_id'            => $user_id,
                        'subscription_id'    => $payment_id,
                        'plan_type'          => $plan_id,
                        'urls_per_month'     => $plan['urls'],
                        'status'             => 'active',
                        'current_period_end' => date('Y-m-d H:i:s', strtotime('+1 month')),
                        'created_at'         => current_time('mysql'),
                    ));
                    
                    // Immediately add subscription URLs to the current month's limit
                    $this->add_extra_urls($plan['urls'], $user_id);
                } else {
                    $wpdb->insert($this->payments_table, array(
                        'user_id'      => $user_id,
                        'payment_id'   => $payment_id,
                        'amount'       => $plan['price'],
                        'payment_type' => $plan_id,
                        'urls_added'   => $plan['urls'],
                        'status'       => 'completed',
                        'created_at'   => current_time('mysql'),
                    ));
                    
                    $this->add_extra_urls($plan['urls'], $user_id);
                }
            } else {
                $this->mark_payment_complete($payment_id, $is_subscription, $user_id);
            }
        }
        
        status_header(200);
        exit(json_encode(['success' => true]));
    }

    private function mark_payment_complete($id, $is_subscription, $user_id) {
        global $wpdb;

        $payment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->payments_table} WHERE payment_id = %s AND user_id = %d",
            $id, $user_id
        ));

        if ($payment && $payment->status !== 'completed') {
            $wpdb->update(
                $this->payments_table,
                array('status' => 'completed', 'completed_at' => current_time('mysql')),
                array('id' => $payment->id)
            );

            if (!$is_subscription && $payment->urls_added > 0) {
                $this->add_extra_urls($payment->urls_added, $user_id);
            }
        }

        if ($is_subscription) {
            $subscription = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->subscriptions_table} WHERE subscription_id = %s AND user_id = %d",
                $id, $user_id
            ));

            if ($subscription && $subscription->status !== 'active') {
                $wpdb->update(
                    $this->subscriptions_table,
                    array('status' => 'cancelled', 'cancelled_at' => current_time('mysql')),
                    array('user_id' => $user_id, 'status' => 'active')
                );

                $wpdb->update(
                    $this->subscriptions_table,
                    array('status' => 'active'),
                    array('id' => $subscription->id)
                );

                $wpdb->update(
                    $this->usage_table,
                    array('urls_used' => 0),
                    array('user_id' => $user_id, 'month_year' => date('Y-m'))
                );
            }
        }
    }

    public function handle_cancel_subscription_api() {
        if (!check_ajax_referer('csv_updater_nonce', 'nonce', false)) {
            wp_send_json_error('Invalid security token');
            return;
        }

        $subscription_id = sanitize_text_field($_POST['subscription_id']);

        $response = wp_remote_post('https://meta-field-uploader-37454fa656cd.herokuapp.com/api/cancel-subscription', array(
            'body' => array(
                'subscription_id' => $subscription_id,
            ),
            'timeout' => 45,
            'sslverify' => false,
        ));

        if (is_wp_error($response)) {
            wp_send_json_error('API request failed: ' . $response->get_error_message());
            return;
        }

        global $wpdb;
        $wpdb->update(
            $this->subscriptions_table,
            array('status' => 'cancelled', 'cancelled_at' => current_time('mysql')),
            array('subscription_id' => $subscription_id)
        );

        wp_send_json_success('Subscription cancelled.');
    }
 
    // =========================================================================
    // CSV UPLOAD HANDLER
    // =========================================================================

    public function handle_csv_upload() {
        if (!isset($_POST['upload_csv']) || !isset($_POST['csv_nonce'])) return;
        if (!wp_verify_nonce($_POST['csv_nonce'], 'csv_upload')) {
            set_transient('csv_updater_error', 'Security check failed', 60);
            return;
        }
 
        if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            set_transient('csv_updater_error', 'Upload failed.', 60);
            return;
        }
 
        $file      = $_FILES['csv_file'];
        $file_type = wp_check_filetype($file['name']);
 
        if ($file_type['ext'] !== 'csv') {
            set_transient('csv_updater_error', 'Only CSV files are allowed.', 60);
            return;
        }
 
        $valid_rows = array();
        
        if (($handle = fopen($file['tmp_name'], 'r')) !== false) {
            $first_row = fgetcsv($handle);
            $has_header = false;
            
            if ($first_row && count($first_row) >= 3) {
                $header_check = implode(' ', $first_row);
                if (stripos($header_check, 'url') !== false || 
                    stripos($header_check, 'title') !== false || 
                    stripos($header_check, 'description') !== false) {
                    $has_header = true;
                } else {
                    if (!empty(trim($first_row[0]))) {
                        $valid_rows[] = $first_row;
                    }
                }
            }
            
            while (($data = fgetcsv($handle)) !== false) {
                if (count($data) >= 3 && !empty(trim($data[0]))) {
                    $valid_rows[] = $data;
                }
            }
            fclose($handle);
        }
        
        $row_count = count($valid_rows);
 
        if ($row_count === 0) {
            set_transient('csv_updater_error', 'CSV file has no valid rows.', 60);
            return;
        }
 
        $subscription  = $this->get_active_subscription();
        $usage         = $this->get_user_usage();
        $limit         = $this->get_user_limit();
        $used          = $usage ? intval($usage->urls_used) : 0;
        $remaining     = $limit - $used;
        $process_limit = $subscription ? $row_count : min($row_count, $remaining);
 
        if ($row_count > $remaining && !$subscription) {
            set_transient('csv_updater_error',
                "⚠️ You have $remaining URLs left this month, but your file has $row_count URLs. Only the first $remaining will be updated.",
                60
            );
        }
 
        $this->create_upload_directory();
        $unique_filename = uniqid() . '_' . date('Y-m-d_H-i-s') . '.csv';
        $file_path       = $this->upload_dir . $unique_filename;
 
        $out = fopen($file_path, 'w');
        fputcsv($out, array('URL', 'Meta Title', 'Meta Description'));
 
        $processed     = 0;
        $success_count = 0;
        $failed_count  = 0;
 
        foreach ($valid_rows as $data) {
            if ($processed >= $process_limit) break;
            fputcsv($out, $data);
            $processed++;
 
            if ($this->update_page_meta_only(trim($data[0]), trim($data[1]), trim($data[2]))) {
                $success_count++;
            } else {
                $failed_count++;
            }
        }
        fclose($out);
 
        global $wpdb;
        $wpdb->insert($this->files_table, array(
            'user_id'            => get_current_user_id(),
            'file_name'          => $unique_filename,
            'original_name'      => $file['name'],
            'file_path'          => $file_path,
            'file_size'          => $file['size'],
            'upload_date'        => current_time('mysql'),
            'processed_rows'     => $processed,
            'successful_updates' => $success_count,
            'failed_updates'     => $failed_count,
        ));
 
        $wpdb->update(
            $this->usage_table,
            array('urls_used' => $used + $processed),
            array('id' => $usage->id)
        );
 
        set_transient('csv_updater_results', array(
            'total_processed' => $processed,
            'success_count'   => $success_count,
            'failed_count'    => $failed_count,
            'skipped'         => $row_count - $processed,
        ), 60);
    }
 
    // =========================================================================
    // PAGE UPDATER - META ONLY
    // =========================================================================

    private function update_page_meta_only($url, $meta_title, $meta_description) {
        $post_id = url_to_postid($url);
 
        if (!$post_id) {
            $slug = basename(parse_url($url, PHP_URL_PATH));
            global $wpdb;
            $post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish'",
                $slug
            ));
        }
 
        if (!$post_id) return false;
 
        // Update all possible meta title fields
        if (!empty($meta_title)) {
            $title_fields = array(
                '_yoast_wpseo_title',
                'rank_math_title',
                '_aioseop_title',
                '_seopress_titles_title',
                '_csv_updater_title',
            );
            foreach ($title_fields as $field) {
                update_post_meta($post_id, $field, $meta_title);
            }
        }
 
        // Update all possible meta description fields
        if (!empty($meta_description)) {
            $desc_fields = array(
                '_yoast_wpseo_metadesc',
                'rank_math_description',
                '_aioseop_description',
                '_seopress_titles_description',
                '_csv_updater_description',
            );
            foreach ($desc_fields as $field) {
                update_post_meta($post_id, $field, $meta_description);
            }
        }
 
        return true;
    }
 
    public function force_meta_tags_output() {
        if (!is_singular()) return;
 
        $post_id     = get_the_ID();
        $meta_title  = $this->get_meta_title_from_post($post_id);
        $description = $this->get_meta_description_from_post($post_id);
 
        if ($description) {
            echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
            echo '<meta property="og:description" content="' . esc_attr($description) . '" />' . "\n";
        }
        
        if ($meta_title) {
            echo '<meta property="og:title" content="' . esc_attr($meta_title) . '" />' . "\n";
            echo '<meta name="twitter:title" content="' . esc_attr($meta_title) . '" />' . "\n";
        }
    }
 
    // =========================================================================
    // FILE DOWNLOAD / DELETE
    // =========================================================================

    public function handle_file_download() {
        if (!isset($_GET['file_id'], $_GET['_wpnonce'])) {
            wp_die('Invalid request');
        }
 
        $file_id = intval($_GET['file_id']);
 
        if (!wp_verify_nonce($_GET['_wpnonce'], 'download_' . $file_id)) {
            wp_die('Security check failed');
        }
 
        global $wpdb;
        $file = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->files_table} WHERE id = %d AND user_id = %d",
            $file_id, get_current_user_id()
        ));
 
        if (!$file || !file_exists($file->file_path)) {
            wp_die('File not found');
        }
 
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $file->original_name . '"');
        header('Content-Length: ' . filesize($file->file_path));
        readfile($file->file_path);
        exit;
    }
 
    public function handle_file_delete() {
        if (!isset($_GET['file_id'], $_GET['_wpnonce'])) {
            wp_die('Invalid request');
        }
 
        $file_id = intval($_GET['file_id']);
 
        if (!wp_verify_nonce($_GET['_wpnonce'], 'delete_' . $file_id)) {
            wp_die('Security check failed');
        }
 
        global $wpdb;
        $file = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->files_table} WHERE id = %d AND user_id = %d",
            $file_id, get_current_user_id()
        ));
 
        if ($file) {
            if (file_exists($file->file_path)) {
                unlink($file->file_path);
            }
            $wpdb->delete($this->files_table, array('id' => $file_id));
        }
 
        wp_redirect(admin_url('admin.php?page=csv-history&deleted=1'));
        exit;
    }
 
    // =========================================================================
    // SCRIPTS
    // =========================================================================

    public function enqueue_admin_scripts($hook) {
        if (strpos($hook, 'csv-') !== false) {

            wp_enqueue_script('jquery');
        }
    }
 
    // =========================================================================
    // DISPLAY HELPERS
    // =========================================================================

    private function display_recent_files() {
        global $wpdb;
        $files = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->files_table} WHERE user_id = %d ORDER BY upload_date DESC LIMIT 5",
            get_current_user_id()
        ));
 
        if (empty($files)) {
            echo '<p>No files uploaded yet.</p>';
            return;
        }
        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr><th>File</th><th>Date</th><th>Processed</th><th>Actions</th> </tr>
            </thead>
            <tbody>
                <?php foreach ($files as $file): ?>
                  <tr>
                      <td><?php echo esc_html($file->original_name); ?></td>
                      <td><?php echo date('Y-m-d H:i', strtotime($file->upload_date)); ?></td>
                      <td><?php echo intval($file->processed_rows); ?> URLs</td>
                      <td>
                        <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=download_csv_file&file_id=' . $file->id), 'download_' . $file->id); ?>" class="button button-small">Download</a>
                      </td>
                  </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
 
    private function display_results() {
        $error = get_transient('csv_updater_error');
        if ($error) {
            echo '<div class="notice notice-error"><p>' . $error . '</p></div>';
            delete_transient('csv_updater_error');
        }
 
        $results = get_transient('csv_updater_results');
        if ($results) {
            $msg = '✅ Updated: ' . $results['success_count'] . ' pages. ';
            if ($results['failed_count'] > 0) {
                $msg .= '❌ Failed: ' . $results['failed_count'] . '. ';
            }
            if (!empty($results['skipped'])) {
                $msg .= '⏭️ Skipped: ' . $results['skipped'] . ' (limit reached). ';
            }
            echo '<div class="notice notice-success"><p>' . $msg . '</p></div>';
            delete_transient('csv_updater_results');
        }
    }
}

// Boot the plugin
new CSV_Page_Updater_Pro();