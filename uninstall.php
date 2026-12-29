<?php
/**
 * Uninstall handler for Intent Prefetch.
 *
 * Removes the plugin's own option and its two image-scan transients.
 * No tables, files, or cron events exist.
 *
 * @package Intent_Prefetch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'intent_prefetch_settings' );
delete_transient( 'intent_prefetch_image_candidates' );
delete_transient( 'intent_prefetch_image_verdicts' );
