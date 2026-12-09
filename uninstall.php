<?php

// Deleted from the Plugins screen: the settings go (the secret key with them), and the scheduled work.
// Orders keep their notes and Orboni's session ids, which are the store's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

$orboni_edd_settings = get_option('edd_settings');
if (is_array($orboni_edd_settings)) {
    foreach (['orboni_secret_key', 'orboni_webhook_secret', 'orboni_checkout_label', 'orboni_debug'] as $orboni_edd_key) {
        unset($orboni_edd_settings[$orboni_edd_key]);
    }
    if (isset($orboni_edd_settings['gateways']) && is_array($orboni_edd_settings['gateways'])) {
        unset($orboni_edd_settings['gateways']['orboni']);
    }
    if (($orboni_edd_settings['default_gateway'] ?? '') === 'orboni') {
        unset($orboni_edd_settings['default_gateway']);
    }
    update_option('edd_settings', $orboni_edd_settings);
}

if (function_exists('as_unschedule_all_actions')) {
    // By the hook alone: with a group and no arguments only checks without arguments would go.
    as_unschedule_all_actions('orboni_edd_check_order');
    as_unschedule_all_actions('orboni_edd_close_kept');
}
wp_unschedule_hook('orboni_edd_check_order');
wp_unschedule_hook('orboni_edd_close_kept');

// What a request kept for the queued action or a read-back to close, and the locks an interrupted one left.
// The orders keep their other meta. This site's only: on a multisite network, each site has its own.
global $wpdb;
$orboni_edd_meta = $wpdb->prefix.'edd_ordermeta';
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Easy Digital Downloads may be inactive by now, and the locks are kept outside the options' cache.
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orboni_edd_meta))) === $orboni_edd_meta) {
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key = %s', $orboni_edd_meta, '_orboni_close'));
}
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_edd_lock_').'%'));
// phpcs:enable WordPress.DB.DirectDatabaseQuery
