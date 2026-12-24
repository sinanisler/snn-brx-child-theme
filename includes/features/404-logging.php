<?php

function snn_register_404_logs_post_type() {
    register_post_type('snn_404_logs', array(
        'public'  => false,
        'show_ui' => false
    ));
}
add_action('init', 'snn_register_404_logs_post_type');

function snn_add_404_logs_page() {
    add_submenu_page(
        'snn-settings',
        __('404 Logs', 'snn'),
        __('404 Logs', 'snn'),
        'manage_options',
        'snn-404-logs',
        'snn_render_404_logs_page'
    );
}
add_action('admin_menu', 'snn_add_404_logs_page');

function snn_handle_404_logs_actions() {
    if (!current_user_can('manage_options')) {
        return;
    }

    if (isset($_POST['snn_404_logging_submit'])) {
        if (isset($_POST['snn_404_logging_enabled'])) {
            update_option('snn_404_logging_enabled', '1');
        } else {
            update_option('snn_404_logging_enabled', '0');
        }

        // Handle disable bot/crawler logging option
        if (isset($_POST['snn_disable_bot_logging'])) {
            update_option('snn_disable_bot_logging', '1');
        } else {
            update_option('snn_disable_bot_logging', '0');
        }

        // Save bot blocklist from textarea
        if (isset($_POST['snn_bot_blocklist'])) {
            $bot_blocklist = sanitize_textarea_field($_POST['snn_bot_blocklist']);
            update_option('snn_bot_logging_blocklist', $bot_blocklist);
        }
    }

    if (isset($_POST['snn_404_log_size_limit'])) {
        $size_limit = intval($_POST['snn_404_log_size_limit']);
        if ($size_limit < 1) {
            $size_limit = 100;
        }
        update_option('snn_404_log_size_limit', $size_limit);
    }

    if (isset($_POST['snn_clear_404_logs'])) {
        global $wpdb;
        snn_delete_404_logs_by_ids($wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'snn_404_logs'"));
    }

    // Delete logs based on IP or User Agent match
    if (isset($_POST['snn_delete_logs']) && !empty($_POST['snn_delete_logs_value'])) {
        $delete_value = sanitize_text_field($_POST['snn_delete_logs_value']);
        $args = array(
            'post_type'      => 'snn_404_logs',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => array(
                'relation' => 'OR',
                array(
                    'key'     => 'ip_address',
                    'value'   => $delete_value,
                    'compare' => '='
                ),
                array(
                    'key'     => 'user_agent',
                    'value'   => $delete_value,
                    'compare' => 'LIKE'
                )
            )
        );
        snn_delete_404_logs_by_ids(get_posts($args));
    }
}
add_action('admin_init', 'snn_handle_404_logs_actions');

function snn_404_normalize_path($url) {
    $url = preg_replace('/^https?:\/\/[^\/]+/i', '', $url);

    if (substr($url, 0, 1) !== '/') {
        $url = '/' . $url;
    }

    if ($url !== '/' && substr($url, -1) === '/') {
        $url = rtrim($url, '/');
    }
    return strtolower($url);
}

function snn_has_301_redirect($request_uri) {
    $normalized_path = snn_404_normalize_path($request_uri);
    $path_without_query = strtok($normalized_path, '?');

    $redirects = get_posts(array(
        'post_type'      => 'snn_301_redirects',
        'posts_per_page' => 1,
        'meta_query'     => array(
            array(
                'key'     => 'redirect_from',
                'value'   => $path_without_query,
                'compare' => '='
            )
        )
    ));

    return !empty($redirects);
}

function snn_cleanup_old_logs($limit) {
    global $wpdb;

    $limit = max(1, (int) $limit);

    // Query the table directly instead of get_posts(). With a persistent object cache, WP_Query
    // can serve a cached ID list whose logs a concurrent 404 request already deleted; get_post()
    // then resolves those IDs to null or to the global $post, and wp_delete_post() permanently
    // deleted whatever real post was being rendered.
    $total_logs = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s",
        'snn_404_logs'
    ));

    if ($total_logs < $limit) {
        return;
    }

    $post_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY post_date ASC, ID ASC LIMIT %d",
        'snn_404_logs',
        $total_logs - $limit + 1
    ));

    snn_delete_404_logs_by_ids($post_ids);
}

/**
 * Delete 404 log rows by ID. Only rows whose post_type is snn_404_logs are touched,
 * so a wrong or stale ID can never remove any other content.
 */
function snn_delete_404_logs_by_ids($post_ids) {
    global $wpdb;

    $post_ids = array_values(array_filter(array_map('intval', (array) $post_ids)));
    if (empty($post_ids)) {
        return;
    }

    $ids_placeholder = implode(',', $post_ids);
    $post_ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE ID IN ($ids_placeholder) AND post_type = %s",
        'snn_404_logs'
    )));
    if (empty($post_ids)) {
        return;
    }

    $ids_placeholder = implode(',', $post_ids);
    $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($ids_placeholder)");
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->posts} WHERE ID IN ($ids_placeholder) AND post_type = %s",
        'snn_404_logs'
    ));

    foreach ($post_ids as $post_id) {
        wp_cache_delete($post_id, 'posts');
        wp_cache_delete($post_id, 'post_meta');
    }
    wp_cache_set_posts_last_changed();
}

function snn_log_404_error() {
    if (is_404() && get_option('snn_404_logging_enabled') === '1') {

        if (snn_has_301_redirect($_SERVER['REQUEST_URI'])) {
            return;
        }

        if (get_option('snn_disable_bot_logging') === '1' && isset($_SERVER['HTTP_USER_AGENT'])) {
            $user_agent = strtolower($_SERVER['HTTP_USER_AGENT']);

            // Retrieve bot blocklist from option or use default list if not set
            $bot_blocklist = get_option('snn_bot_logging_blocklist', '');
            if (empty($bot_blocklist)) {
                $bot_blocklist = "gptbot\ngooglebot\nyandexbot\nbytespider\nspider\nanthill\npetalbot\nsemrushbot\nahrefsbot\nbingbot\nimagesiftbot\nbarkrowler\nawariosmartbot\nsogou\ntimpibot\nseznambot\ntwitterbot\nxbot\ndataforseobot\nmeta-externalagent\nfacebook";
            }
            $bots = array_filter(array_map('trim', explode("\n", $bot_blocklist)));

            foreach ($bots as $bot) {
                if (!empty($bot) && strpos($user_agent, strtolower($bot)) !== false) {
                    return;
                }
            }
        }

        $size_limit = get_option('snn_404_log_size_limit', 100);
        snn_cleanup_old_logs($size_limit);

        $post_data = array(
            'post_type'   => 'snn_404_logs',
            'post_status' => 'private',
            'post_title'  => __('404 Error', 'snn') . ' - ' . date('Y-m-d H:i:s')
        );

        $post_id = wp_insert_post($post_data);

        if ($post_id) {
            update_post_meta($post_id, 'url', $_SERVER['REQUEST_URI']);
            update_post_meta($post_id, 'date_time', date('Y-m-d H:i:s'));
            update_post_meta($post_id, 'referrer', isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'n/a');
            if (snn_ip_for_logs() !== '') {
                update_post_meta($post_id, 'ip_address', snn_ip_for_logs());
            }
            // Check if HTTP_USER_AGENT is set before using it
            update_post_meta($post_id, 'user_agent', isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : 'n/a');
            update_post_meta($post_id, 'http_accept', isset($_SERVER['HTTP_ACCEPT']) ? $_SERVER['HTTP_ACCEPT'] : 'n/a');
            update_post_meta($post_id, 'http_accept_language', isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : 'n/a');
            update_post_meta($post_id, 'http_accept_encoding', isset($_SERVER['HTTP_ACCEPT_ENCODING']) ? $_SERVER['HTTP_ACCEPT_ENCODING'] : 'n/a');
            update_post_meta($post_id, 'request_method', isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'n/a');
        }
    }
}
add_action('template_redirect', 'snn_log_404_error');

/** One line per address with the number of visits, most visited first. */
function snn_render_404_logs_grouped() {
    global $wpdb;
    $rows = $wpdb->get_results("SELECT m.meta_value AS url, COUNT(*) AS hits, MAX(p.post_date) AS last_hit FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'url' WHERE p.post_type = 'snn_404_logs' GROUP BY m.meta_value ORDER BY hits DESC, last_hit DESC LIMIT 500");
    ?>
    <table class="wp-list-table widefat fixed striped">
        <thead><tr><th style="width:90px"><?php esc_html_e('Visits', 'snn'); ?></th><th><?php esc_html_e('URL', 'snn'); ?></th><th style="width:200px"><?php esc_html_e('Last visit', 'snn'); ?></th></tr></thead>
        <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr><td><?php echo esc_html(number_format_i18n($row->hits)); ?></td><td><?php echo esc_html($row->url); ?></td><td><?php echo esc_html($row->last_hit); ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$rows) : ?><tr><td colspan="3"><?php esc_html_e('No logs found.', 'snn'); ?></td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php
}

function snn_render_404_logs_page() {
    $logging_enabled        = get_option('snn_404_logging_enabled') === '1';
    $log_size_limit         = get_option('snn_404_log_size_limit', 100);
    $disable_bot_logging = get_option('snn_disable_bot_logging') === '1';
    $bot_blocklist = get_option('snn_bot_logging_blocklist', '');
    if (empty($bot_blocklist)) {
        $bot_blocklist = "gptbot\ngooglebot\nyandexbot\nbytespider\nspider\nanthill\npetalbot\nsemrushbot\nahrefsbot\nbingbot\nimagesiftbot\nbarkrowler\nawariosmartbot\nsogou\ntimpibot\nseznambot\ntwitterbot\nxbot\ndataforseobot\nmeta-externalagent\nfacebook";
    }
    ?>
    <div class="wrap">
        <h1><?php _e('404 Logs', 'snn'); ?></h1>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px;">
            <div style="flex: 1; margin-right: 20px;">
                <form method="post" action="">
                    <p>
                        <label>
                            <input type="checkbox" name="snn_404_logging_enabled" <?php checked($logging_enabled); ?>>
                            <?php _e('Enable 404 Logging', 'snn'); ?>
                        </label>
                    </p>
                    <p>
                        <label>
                            <?php _e('Maximum number of logs to keep:', 'snn'); ?>
                            <input type="number" name="snn_404_log_size_limit" value="<?php echo esc_attr($log_size_limit); ?>" min="1" style="width: 100px;">
                        </label>
                    </p>
                    <p>
                        <label>
                            <input type="checkbox" name="snn_disable_bot_logging" <?php checked($disable_bot_logging); ?>>
                            <?php _e('Disable Bots/Robots Logging (Don\'t enable this if the website is new; collect some URLs first for SEO)', 'snn'); ?>
                        </label>
                    </p>
                    <p id="bot_blocklist_container" <?php if (!$disable_bot_logging) echo 'style="display:none;"'; ?>>
                        <label for="snn_bot_blocklist"><?php _e('Bot Logs Blocklist (one per line):', 'snn'); ?></label><br>
                        <textarea name="snn_bot_blocklist" id="snn_bot_blocklist" rows="4" cols="50"><?php echo esc_textarea($bot_blocklist); ?></textarea>
                    </p>
                    <?php submit_button(__('Save Changes', 'snn'), 'primary', 'snn_404_logging_submit', false); ?>
                </form>
                <br>
                <form method="post" action="">
                    <?php submit_button(__('Clear All Logs', 'snn'), 'delete', 'snn_clear_404_logs', false); ?>
                </form>
            </div>
            <div style="flex: 1;">
                <h2><?php _e('Delete Logs by IP or User Agent', 'snn'); ?></h2>
                <p><?php _e('Enter an IP address or a part of a user agent string (e.g. "bingbot") to remove all matching logs.', 'snn'); ?></p>
                <form method="post" action="">
                    <p>
                        <label for="snn_delete_logs_value"><?php _e('IP or User Agent:', 'snn'); ?></label>
                        <input type="text" name="snn_delete_logs_value" id="snn_delete_logs_value" placeholder="<?php esc_attr_e('Enter value', 'snn'); ?>">
                    </p>
                    <?php submit_button(__('Delete Logs', 'snn'), 'delete', 'snn_delete_logs', false); ?>
                </form>
            </div>
        </div>
        <?php if ($logging_enabled): ?>
            <?php $grouped = isset($_GET['view']) && 'grouped' === $_GET['view']; $base = admin_url('admin.php?page=snn-404-logs'); ?>
            <ul class="subsubsub" style="float:none;margin:0 0 8px;">
                <li><a href="<?php echo esc_url($base); ?>"<?php echo $grouped ? '' : ' class="current" aria-current="page"'; ?>><?php esc_html_e('Every visit', 'snn'); ?></a> |</li>
                <li><a href="<?php echo esc_url($base . '&view=grouped'); ?>"<?php echo $grouped ? ' class="current" aria-current="page"' : ''; ?>><?php esc_html_e('Grouped by URL', 'snn'); ?></a></li>
            </ul>
            <?php if ($grouped) { snn_render_404_logs_grouped(); echo '</div>'; return; } ?>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><?php _e('Date & Time', 'snn'); ?></th>
                        <th><?php _e('URL', 'snn'); ?></th>
                        <th><?php _e('Referrer', 'snn'); ?></th>
                        <th><?php _e('IP Address', 'snn'); ?></th>
                        <th><?php _e('User Agent', 'snn'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $args = array(
                        'post_type'      => 'snn_404_logs',
                        'post_status'    => 'any',
                        'posts_per_page' => $log_size_limit,
                        'orderby'        => 'date',
                        'order'          => 'DESC'
                    );
                    $logs = get_posts($args);
                    foreach ($logs as $log) {
                        $meta     = get_post_meta($log->ID);
                        $date_time = $meta['date_time'][0]            ?? 'n/a';
                        $url       = $meta['url'][0]                  ?? 'n/a';
                        $referrer  = $meta['referrer'][0]             ?? 'n/a';
                        $ip        = $meta['ip_address'][0]           ?? 'n/a';
                        $ua        = $meta['user_agent'][0]           ?? 'n/a';
                        $accept    = $meta['http_accept'][0]          ?? 'n/a';
                        $lang      = $meta['http_accept_language'][0] ?? 'n/a';
                        $encoding  = $meta['http_accept_encoding'][0] ?? 'n/a';
                        $method    = $meta['request_method'][0]       ?? 'n/a';
                        ?>
                        <tr>
                            <td><?php echo esc_html($date_time); ?></td>
                            <td><?php echo esc_html($url); ?></td>
                            <td><?php echo esc_html($referrer); ?></td>
                            <td>
                                <?php if ('n/a' === $ip) : ?>&mdash;<?php else : ?>
                                <a href="<?php echo esc_url('https://radar.cloudflare.com/ip/' . $ip); ?>" target="_blank">
                                    <?php echo esc_html($ip); ?>
                                </a>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?php echo esc_html($ua); ?></div>
                                <small style="color:#888;line-height:1.6;">
                                    <b>Accept:</b> <?php echo esc_html($accept); ?> -- 
                                    <b>Lang:</b> <?php echo esc_html($lang); ?> -- 
                                    <b>Encoding:</b> <?php echo esc_html($encoding); ?> -- 
                                    <b>Method:</b> <?php echo esc_html($method); ?>
                                </small>
                            </td>
                        </tr>
                        <?php
                    }
                    ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        var checkbox = document.querySelector('input[name="snn_disable_bot_logging"]');
        var botBlocklistContainer = document.getElementById('bot_blocklist_container');

        function toggleBotBlocklist() {
            if (checkbox.checked) {
                botBlocklistContainer.style.display = 'block';
            } else {
                botBlocklistContainer.style.display = 'none';
            }
        }

        if (checkbox && botBlocklistContainer) {
            checkbox.addEventListener('change', toggleBotBlocklist);
            toggleBotBlocklist();
        }
    });
    </script>
    <?php
}
?>
