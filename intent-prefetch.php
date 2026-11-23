<?php
/**
 * Plugin Name:       Project Studios Intent Prefetch
 * Description:       Warms internal links on hover or tap so the next page opens instantly. Never prerenders — so analytics never record a visit that did not happen. Vanilla JavaScript, no libraries, no tracking.
 * Version:           1.0.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Shaun Palmer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       projectstudios-intent-prefetch
 * Domain Path:       /languages
 *
 * @package Intent_Prefetch
 */

defined( 'ABSPATH' ) || exit;

define( 'INTENT_PREFETCH_VERSION', '1.0.1' );
define( 'INTENT_PREFETCH_FILE', __FILE__ );
define( 'INTENT_PREFETCH_PATH', plugin_dir_path( __FILE__ ) );
define( 'INTENT_PREFETCH_URL', plugin_dir_url( __FILE__ ) );
define( 'INTENT_PREFETCH_BASENAME', plugin_basename( __FILE__ ) );
define( 'INTENT_PREFETCH_OPTION', 'intent_prefetch_settings' );

require_once INTENT_PREFETCH_PATH . 'includes/class-intent-prefetch.php';
require_once INTENT_PREFETCH_PATH . 'admin/class-intent-prefetch-admin.php';

/**
 * Boot the plugin after all plugins are loaded.
 *
 * No activation/deactivation hooks are needed: nothing is stored on activation,
 * there are no tables or cron jobs, and settings are lazily created from defaults
 * on first read. Uninstall behaviour lives in uninstall.php.
 *
 * @return void
 */
function intent_prefetch_boot(): void {
	$plugin = new Intent_Prefetch();
	$plugin->run();
}
add_action( 'plugins_loaded', 'intent_prefetch_boot' );
