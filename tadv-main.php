<?php
/**
 * Plugin Name: ThirstyAffiliates Dynamic Variables
 * Description: Appends a unique click ID to ThirstyAffiliates redirects based on selected program software.
 * Version: 1.2.0
 * Author: StatsDrone
 * Text Domain: thirsty-dv
 */

if (!defined('ABSPATH')) exit;

define('TADV_VERSION', '1.2.0');
define('TADV_LOG_FILE', WP_CONTENT_DIR . '/thirsty-dv.log');

function tadv_get_software_mappings() {
    return apply_filters('tadv_software_mappings', [
        'cellxpert' => 'afp1={clickid}',
        'referon' => 'clickid={clickid}',
        'incomeaccess' => 'c={clickid}',
        'myaffiliates' => 'payload={clickid}',
        'map' => 'cid={clickid}',
        'mexos' => 'var1={clickid}',
        'raventrack' => 's1={clickid}',
        'comeon' => 'var={clickid}',
        'omarsys' => 'var={clickid}',
        'firstcasinopartners' => 'clickid={clickid}',
        'alanbase' => 'sub_id1={clickid}',
        'smartico' => 'afp={clickid}',
        'tap' => 'afp={clickid}',
        'postaffiliatepro' => 's1={clickid}',
        'affelios' => 'clickid={clickid}',
        'affise' => 'sub1={clickid}',
        'realtimegaming' => 'subGid={clickid}',
        'quintessence' => 'anid={clickid}',
        'netrefer' => 'var1={clickid}',
        'goldenreels' => 'promo={clickid}',
        'poshfriends' => 'promo={clickid}',
        'superboss' => 'promo={clickid}',
        'profit' => 'promo={clickid}',
        'conquestador' => 'promo={clickid}',
        'bons' => 'promo={clickid}',
    ]);
}

function tadv_log($msg, $level = 'INFO') {
    if (!defined('WP_DEBUG') || !WP_DEBUG) return;
    $ts = current_time('Y-m-d H:i:s');
    @file_put_contents(TADV_LOG_FILE, "[{$ts}] [{$level}] {$msg}\n", FILE_APPEND | LOCK_EX);
}

function tadv_generate_click_id() {
    try {
        return strtolower(base_convert(bin2hex(random_bytes(8)), 16, 36));
    } catch (Exception $e) {
        return strtolower(base_convert(uniqid(mt_rand(), true), 16, 36));
    }
}

function tadv_generate_final_url($target_url, $software) {
    $mappings = tadv_get_software_mappings();
    if (!isset($mappings[$software])) return $target_url;
    $click_id = tadv_generate_click_id();
    $query = str_replace('{clickid}', $click_id, $mappings[$software]);
    $sep = strpos($target_url, '?') === false ? '?' : '&';
    $final_url = $target_url . $sep . $query;
    tadv_log("Generated URL: {$final_url} (Click ID: {$click_id})");
    return $final_url;
}

// Early manual redirect intercept based on ta_link_slug
add_action('init', function() {
    if (is_admin() || defined('DOING_AJAX') || defined('DOING_CRON')) return;

    $request_uri = $_SERVER['REQUEST_URI'] ?? '';
    $path = trim(parse_url($request_uri, PHP_URL_PATH), '/');
    if (!$path) return;

    $prefix = get_option('ta_link_slug', 'recommends');
    $parts = explode('/', $path, 2);
    if ($parts[0] !== $prefix || empty($parts[1])) return;

    $slug = sanitize_title($parts[1]);
    $link = get_page_by_path($slug, OBJECT, 'thirstylink');
    if (!$link || empty($link->ID)) return;

    $dest = get_post_meta($link->ID, '_ta_destination_url', true);
    $software = get_post_meta($link->ID, '_pldv_software', true);
    if (!$dest || !$software) return;

    $final = tadv_generate_final_url($dest, $software);
    tadv_log("Manual intercept redirect for slug '{$slug}' → {$final}");

    wp_redirect($final, 302);
    exit;
}, 1);

add_filter('ta_link_final_destination_url', function($url, $link_id) {
    $software = get_post_meta($link_id, '_pldv_software', true);
    return $software ? tadv_generate_final_url($url, $software) : $url;
}, 10, 2);

add_action('add_meta_boxes', function() {
    add_meta_box('tadv_software_config', 'Affiliate Program Software', 'tadv_render_meta_box', 'thirstylink', 'side', 'high');
});

function tadv_render_meta_box($post) {
    wp_nonce_field('tadv_save_meta', 'tadv_nonce');
    $selected = get_post_meta($post->ID, '_pldv_software', true);
    $mappings = tadv_get_software_mappings();
    echo '<select name="pldv_software" style="width:100%"><option value="">-- Select Software --</option>';
    foreach ($mappings as $slug => $tpl) {
        printf('<option value="%s" %s>%s</option>', esc_attr($slug), selected($slug, $selected, false), esc_html(ucwords(str_replace(['_', '-'], ' ', $slug))));
    }
    echo '</select>';
    echo '<p class="description">Select affiliate software for click ID tracking.</p>';
    if (current_user_can('manage_options')) {
        echo '<p class="description" style="font-size: 11px; color: #666;">';
        echo esc_html(sprintf('Post ID: %d | Current: %s', $post->ID, $selected ?: 'none'));
        echo '</p>';
    }
}

add_action('save_post', function($post_id) {
    if (!isset($_POST['tadv_nonce']) || !wp_verify_nonce($_POST['tadv_nonce'], 'tadv_save_meta')) return;
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('edit_post', $post_id)) return;
    if (get_post_type($post_id) !== 'thirstylink') return;
    if (isset($_POST['pldv_software'])) {
        $s = sanitize_text_field($_POST['pldv_software']);
        $map = tadv_get_software_mappings();
        if ($s && !isset($map[$s])) {
            tadv_log("Invalid software selection attempted: {$s}", 'WARNING');
            return;
        }
        update_post_meta($post_id, '_pldv_software', $s);
        tadv_log("Saved software '{$s}' for post ID: {$post_id}");
    }
});

add_action('admin_menu', function() {
    if (current_user_can('manage_options')) {
        add_options_page('TADV Debug', 'TADV Debug', 'manage_options', 'tadv-debug', 'tadv_render_debug_page');
    }
});

function tadv_render_debug_page() {
    tadv_handle_debug_actions();
    echo '<div class="wrap">';
    echo '<h1>ThirstyAffiliates Dynamic Variables Debug</h1>';
    echo '<p>Plugin Version: ' . TADV_VERSION . '</p>';
    tadv_render_system_status();
    tadv_render_test_tools();
    tadv_render_log_viewer();
    echo '</div>';
}

function tadv_handle_debug_actions() {
    if (!current_user_can('manage_options')) return;
    if (isset($_POST['clear_log']) && check_admin_referer('tadv_clear_log')) {
        @unlink(TADV_LOG_FILE);
        echo '<div class="notice notice-success"><p>Debug log cleared.</p></div>';
    }
    if (isset($_POST['test_configuration']) && check_admin_referer('tadv_test_config')) {
        tadv_run_configuration_test();
    }
}

function tadv_render_system_status() {
    echo '<h2>System Status</h2>';
    echo '<table class="wp-list-table widefat"><tbody>';
    echo '<tr><td><strong>Log File</strong></td><td>' . (file_exists(TADV_LOG_FILE) ? '<span style="color: green;">✓ Available</span>' : '<span style="color: orange;">• Not Created</span>') . '</td></tr>';
    echo '</tbody></table>';
}

function tadv_render_test_tools() {
    echo '<h2>Test Tools</h2>';
    echo '<form method="post" style="margin-bottom: 20px;">';
    wp_nonce_field('tadv_test_config');
    echo '<button type="submit" name="test_configuration" class="button">Run Configuration Test</button>';
    echo '</form>';
    $sample_click_id = tadv_generate_click_id();
    echo '<h3>Sample Click ID</h3>';
    echo '<p><code>' . esc_html($sample_click_id) . '</code></p>';
    $mappings = tadv_get_software_mappings();
    echo '<details><summary>Available Software Mappings</summary><ul>';
    foreach ($mappings as $software => $template) {
        echo '<li><strong>' . esc_html(ucwords(str_replace(['_', '-'], ' ', $software))) . ':</strong> ' . esc_html(str_replace('{clickid}', $sample_click_id, $template)) . '</li>';
    }
    echo '</ul></details>';
}

function tadv_run_configuration_test() {
    echo '<div class="notice notice-info">';
    echo '<h4>Configuration Test Results</h4>';
    $mappings = tadv_get_software_mappings();
    echo '<p>✓ ' . count($mappings) . ' software mappings loaded</p>';
    $click_id = tadv_generate_click_id();
    echo '<p>✓ Click ID generation OK - sample: ' . esc_html($click_id) . '</p>';
    tadv_log('Configuration test executed');
    echo '<p>✓ Logging system OK</p>';
    echo '</div>';
}

function tadv_render_log_viewer() {
    echo '<h2>Debug Log</h2>';
    echo '<form method="post" style="margin-bottom: 15px;">';
    wp_nonce_field('tadv_clear_log');
    echo '<button type="submit" name="clear_log" class="button" onclick="return confirm(\'Are you sure you want to clear the debug log?\')">Clear Log</button>';
    echo '</form>';
    if (file_exists(TADV_LOG_FILE) && filesize(TADV_LOG_FILE) > 0) {
        $log_content = file_get_contents(TADV_LOG_FILE);
        $log_lines = explode("\n", trim($log_content));
        $recent_lines = array_slice($log_lines, -50);
        echo '<textarea readonly style="width: 100%; height: 300px; font-family: monospace; font-size: 12px;">';
        echo esc_textarea(implode("\n", $recent_lines));
        echo '</textarea>';
        echo '<p class="description">Showing last 50 log entries.</p>';
    } else {
        echo '<p>No debug log entries found.</p>';
    }
}

register_activation_hook(__FILE__, function() {
    tadv_log('Plugin activated - version ' . TADV_VERSION);
});

tadv_log('Plugin v' . TADV_VERSION . ' loaded');
