<?php
/**
 * Main plugin class: wires hooks and owns the option contract.
 *
 * @package Intent_Prefetch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Core class for Intent Prefetch.
 */
class Intent_Prefetch {

	/**
	 * Option key.
	 *
	 * @var string
	 */
	const OPTION = INTENT_PREFETCH_OPTION;

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	const VERSION = INTENT_PREFETCH_VERSION;

	/**
	 * Run the plugin.
	 *
	 * @return void
	 */
	public function run(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_public_assets' ) );

		if ( is_admin() ) {
			$admin = new Intent_Prefetch_Admin();
			$admin->register();
		}
	}

	/**
	 * Load translations.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		// WordPress.org loads translations for a hosted plugin automatically;
		// load_plugin_textdomain has been discouraged since WP 4.6. Kept as a
		// no-op so the hook registration elsewhere needs no change.
	}

	/**
	 * Default settings. Single source of truth for the option shape.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'version'           => 1,     // OPTION SCHEMA version, not the plugin version (1.1.0).
			'enabled'           => true,
			'delay'             => 100,   // ms of hover before prefetch.
			'max_concurrent'    => 2,     // simultaneous prefetch requests.
			'respect_save_data' => true,  // honour navigator.connection.saveData.
			'skip_slow_network' => true,  // skip slow-2g/2g effectiveType.
			'mobile_enabled'    => true,  // allow touch/pointerdown intent.
			'exclusions'        => array(),
			// Image prefetch: opt-in (it spends bandwidth) and capped.
			'images_enabled'    => false,
			'images_max'        => 3,
			'images_bytes'      => 300,
			'images_include'    => array(),
		);
	}

	/**
	 * Basenames of the attachment images the operator allowed, when a list was
	 * chosen. An empty list means auto-discover from the target page.
	 *
	 * Size suffixes are stripped ("photo-1024x683.jpg" -> "photo.jpg") so the
	 * match works across every srcset candidate of the same image.
	 *
	 * @param mixed $ids Attachment IDs.
	 * @return string[]
	 */
	public static function included_image_basenames( $ids ): array {
		$ids   = is_array( $ids ) ? $ids : array();
		$names = array();
		foreach ( $ids as $id ) {
			$file = get_attached_file( absint( $id ) );
			if ( $file ) {
				$base = preg_replace( '/-[0-9]+x[0-9]+(\.[a-z0-9]+)$/i', '$1', basename( $file ) );
				if ( $base ) {
					$names[] = strtolower( $base );
				}
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Code-level exclusions that can never be disabled from the UI.
	 * Matched as case-insensitive substrings against the resolved href.
	 *
	 * @return string[]
	 */
	public static function core_exclusions(): array {
		return array(
			// Admin / auth / core endpoints.
			'/wp-admin',
			'/wp-login.php',
			'/wp-json',
			'/wp-cron.php',
			'/xmlrpc.php',
			'/wp-comments-post.php',
			// Feeds and trackbacks (always GET, but never navigations worth warming).
			'/feed',
			'feed=', // ?feed=rss2 / ?feed=atom etc.
			'/trackback',
			'comment-page-',
			// State-changing / unsafe query markers. A GET to any of these can act
			// before a click, so they are never prefetched. (The JS engine also
			// rejects these structurally, so they hold even without a config list.)
			'action=',
			'add-to-cart=',
			'add_to_cart=',
			'remove_item=',
			'wc-ajax=',
			'rest_route=',
			'doing_wp_cron=',
			'_wpnonce=',
			'nonce=',
		);
	}

	/**
	 * Read settings, merged over defaults and filtered.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$settings = wp_parse_args( $stored, self::defaults() );

		/**
		 * Filter the full settings array (e.g. force-disable per page).
		 *
		 * @param array $settings Settings.
		 */
		return apply_filters( 'intent_prefetch_settings', $settings );
	}

	/**
	 * Effective exclusion list = core + stored + filter additions.
	 *
	 * @return string[]
	 */
	public static function get_exclusions(): array {
		$settings   = self::get_settings();
		$exclusions = array_merge(
			self::core_exclusions(),
			is_array( $settings['exclusions'] ) ? $settings['exclusions'] : array()
		);

		/**
		 * Add code-level URL/path exclusion substrings.
		 *
		 * @param string[] $exclusions Existing list.
		 */
		$exclusions = apply_filters( 'intent_prefetch_extra_exclusions', $exclusions );

		return array_values( array_unique( array_filter( array_map( 'strval', $exclusions ) ) ) );
	}

	/**
	 * Register the public asset (footer, deferred) and inline its config.
	 *
	 * @return void
	 */
	public function register_public_assets(): void {
		if ( is_admin() || is_feed() || wp_doing_cron() ) {
			return;
		}

		$settings = self::get_settings();

		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		/**
		 * Allow sites to disable enqueuing entirely (e.g. on landing pages).
		 *
		 * @param bool $disable Whether to disable the public script.
		 */
		if ( apply_filters( 'intent_prefetch_disable', false ) ) {
			return;
		}

		$handle = 'intent-prefetch';
		$asset  = INTENT_PREFETCH_PATH . 'assets/js/intent-prefetch.js';
		$ver    = file_exists( $asset ) ? filemtime( $asset ) : self::VERSION;

		wp_enqueue_script(
			$handle,
			INTENT_PREFETCH_URL . 'assets/js/intent-prefetch.js',
			array(),
			$ver,
			true // Load in footer.
		);

		// WP 6.3+ generates the `defer` attribute from the `strategy` script data
		// (a data key named `defer` is not read by core). Footer + defer keeps this
		// tiny script from ever delaying first paint or interactivity.
		wp_script_add_data( $handle, 'strategy', 'defer' );

		wp_localize_script(
			$handle,
			'IntentPrefetchConfig',
			$this->build_public_config( $settings )
		);
	}

	/**
	 * Build the config object exposed to the front-end script.
	 * Public data only: no secrets, nonces, or admin URLs.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	private function build_public_config( array $settings ): array {
		$home = home_url( '/' );

		return array(
			'enabled'           => (bool) $settings['enabled'],
			'delay'             => $this->clamp_int( $settings['delay'] ?? 100, 0, 3000 ),
			'maxConcurrent'     => $this->clamp_int( $settings['max_concurrent'] ?? 2, 1, 8 ),
			'respectSaveData'   => (bool) $settings['respect_save_data'],
			'skipSlowNetwork'   => (bool) $settings['skip_slow_network'],
			'mobileEnabled'     => (bool) $settings['mobile_enabled'],
			'exclusions'        => self::get_exclusions(),
			'siteOrigin'        => esc_url_raw( $home ),
			'imagesEnabled'     => (bool) $settings['images_enabled'],
			'imagesMax'         => $this->clamp_int( $settings['images_max'] ?? 3, 1, 5 ),
			'imagesBytes'       => $this->clamp_int( $settings['images_bytes'] ?? 300, 0, 2000 ),
			'imagesInclude'     => self::included_image_basenames( $settings['images_include'] ?? array() ),
		);
	}

	/**
	 * Clamp a value into an integer range.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $min   Min.
	 * @param int   $max   Max.
	 * @return int
	 */
	private function clamp_int( $value, int $min, int $max ): int {
		$value = absint( $value );
		return max( $min, min( $max, $value ) );
	}
}
