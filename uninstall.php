<?php
/**
 * Uninstall handler for Intent Prefetch.
 *
 * Removes only the plugin's own option. No tables, files, or cron events exist.
 *
 * @package Intent_Prefetch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'intent_prefetch_settings' );
