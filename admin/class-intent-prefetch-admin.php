<?php
/**
 * Admin settings: menu, Settings API registration, sanitisation.
 *
 * @package Intent_Prefetch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin class for Intent Prefetch.
 */
class Intent_Prefetch_Admin {

	/**
	 * Settings group used by the Settings API.
	 *
	 * @var string
	 */
	const GROUP = 'intent_prefetch_group';

	/**
	 * Page slug.
	 *
	 * @var string
	 */
	const SLUG = 'intent-prefetch';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter(
			'plugin_action_links_' . INTENT_PREFETCH_BASENAME,
			array( $this, 'add_action_link' )
		);
	}

	/**
	 * Add the settings page under Settings.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_options_page(
			__( 'Project Studios Intent Prefetch', 'projectstudios-intent-prefetch' ),
			__( 'Project Studios Intent Prefetch', 'projectstudios-intent-prefetch' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option and its sanitise callback with the Settings API.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Intent_Prefetch::OPTION,
			array(
				'type'              => 'array',
				'capability'        => 'manage_options',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => Intent_Prefetch::defaults(),
			)
		);

		add_settings_section(
			'intent_prefetch_main',
			__( 'Prefetch behaviour', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_section_intro' ),
			self::SLUG
		);

		add_settings_field(
			'intent_prefetch_enabled',
			__( 'Enable prefetching', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_enabled' ),
			self::SLUG,
			'intent_prefetch_main'
		);

		add_settings_field(
			'intent_prefetch_delay',
			__( 'Intent delay (ms)', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_delay' ),
			self::SLUG,
			'intent_prefetch_main'
		);

		add_settings_field(
			'intent_prefetch_concurrency',
			__( 'Max concurrent prefetches', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_concurrency' ),
			self::SLUG,
			'intent_prefetch_main'
		);

		add_settings_field(
			'intent_prefetch_mobile',
			__( 'Prefetch on mobile / touch', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_mobile' ),
			self::SLUG,
			'intent_prefetch_main'
		);

		add_settings_field(
			'intent_prefetch_save_data',
			__( 'Respect Save-Data', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_save_data' ),
			self::SLUG,
			'intent_prefetch_main'
		);

		add_settings_field(
			'intent_prefetch_slow_network',
			__( 'Skip slow networks', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_slow_network' ),
			self::SLUG,
			'intent_prefetch_main'
		);

		add_settings_field(
			'intent_prefetch_exclusions',
			__( 'URL / path exclusions', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_exclusions' ),
			self::SLUG,
			'intent_prefetch_main'
		);
	}

	/**
	 * Render the settings page view.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'projectstudios-intent-prefetch' ) );
		}

		require INTENT_PREFETCH_PATH . 'admin/views/settings-page.php';
	}

	/**
	 * Section intro text.
	 *
	 * @return void
	 */
	public function render_section_intro(): void {
		echo '<p>';
		esc_html_e(
			'Project Studios Intent Prefetch warms the browser cache for internal pages a visitor is about to open. It never touches external sites, never runs the fetched page\'s scripts, and never sends data anywhere.',
			'projectstudios-intent-prefetch'
		);
		echo '</p>';
	}

	/**
	 * Render the master enable checkbox.
	 *
	 * @return void
	 */
	public function render_enabled(): void {
		$settings = Intent_Prefetch::get_settings();
		printf(
			'<label><input type="checkbox" name="%1$s[enabled]" value="1" %2$s /> %3$s</label>',
			esc_attr( Intent_Prefetch::OPTION ),
			checked( ! empty( $settings['enabled'] ), true, false ),
			esc_html__( 'Prefetch internal links when the visitor shows intent (hover or tap).', 'projectstudios-intent-prefetch' )
		);
	}

	/**
	 * Render the intent-delay number input.
	 *
	 * @return void
	 */
	public function render_delay(): void {
		$settings = Intent_Prefetch::get_settings();
		printf(
			'<input type="number" name="%1$s[delay]" value="%2$d" min="0" max="3000" step="10" class="small-text" />',
			esc_attr( Intent_Prefetch::OPTION ),
			absint( $settings['delay'] )
		);
		echo '<p class="description">';
		esc_html_e(
			'Milliseconds the pointer must stay on a link before the prefetch starts. 0 prefetches as soon as the link is entered; higher values are more conservative.',
			'projectstudios-intent-prefetch'
		);
		echo '</p>';
	}

	/**
	 * Render the concurrency number input.
	 *
	 * @return void
	 */
	public function render_concurrency(): void {
		$settings = Intent_Prefetch::get_settings();
		printf(
			'<input type="number" name="%1$s[max_concurrent]" value="%2$d" min="1" max="8" step="1" class="small-text" />',
			esc_attr( Intent_Prefetch::OPTION ),
			absint( $settings['max_concurrent'] )
		);
		echo '<p class="description">';
		esc_html_e(
			'Maximum simultaneous prefetch requests. When the cap is reached, the newest hovered link is remembered and started as soon as a slot frees (never more than one waiting).',
			'projectstudios-intent-prefetch'
		);
		echo '</p>';
	}

	/**
	 * Render the mobile/touch checkbox.
	 *
	 * @return void
	 */
	public function render_mobile(): void {
		$settings = Intent_Prefetch::get_settings();
		printf(
			'<label><input type="checkbox" name="%1$s[mobile_enabled]" value="1" %2$s /> %3$s</label>',
			esc_attr( Intent_Prefetch::OPTION ),
			checked( ! empty( $settings['mobile_enabled'] ), true, false ),
			esc_html__( 'Allow prefetch on touch devices (fires on pointerdown/touch, since there is no hover).', 'projectstudios-intent-prefetch' )
		);
	}

	/**
	 * Render the Save-Data checkbox.
	 *
	 * @return void
	 */
	public function render_save_data(): void {
		$settings = Intent_Prefetch::get_settings();
		printf(
			'<label><input type="checkbox" name="%1$s[respect_save_data]" value="1" %2$s /> %3$s</label>',
			esc_attr( Intent_Prefetch::OPTION ),
			checked( ! empty( $settings['respect_save_data'] ), true, false ),
			esc_html__( 'Never prefetch when the browser reports Save-Data mode.', 'projectstudios-intent-prefetch' )
		);
	}

	/**
	 * Render the slow-network checkbox.
	 *
	 * @return void
	 */
	public function render_slow_network(): void {
		$settings = Intent_Prefetch::get_settings();
		printf(
			'<label><input type="checkbox" name="%1$s[skip_slow_network]" value="1" %2$s /> %3$s</label>',
			esc_attr( Intent_Prefetch::OPTION ),
			checked( ! empty( $settings['skip_slow_network'] ), true, false ),
			esc_html__( 'Never prefetch when the connection reports slow-2g or 2g.', 'projectstudios-intent-prefetch' )
		);
	}

	/**
	 * Render the exclusions textarea.
	 *
	 * @return void
	 */
	public function render_exclusions(): void {
		$settings = Intent_Prefetch::get_settings();
		$list     = is_array( $settings['exclusions'] ) ? $settings['exclusions'] : array();
		$value    = implode( "\n", array_map( 'sanitize_text_field', $list ) );

		printf(
			'<textarea name="%1$s[exclusions]" rows="6" class="large-text code">%2$s</textarea>',
			esc_attr( Intent_Prefetch::OPTION ),
			esc_textarea( $value )
		);
		echo '<p class="description">';
		esc_html_e(
			'One URL fragment or path per line. Any link whose address contains one of these is never prefetched (case-insensitive). Core exclusions such as wp-admin, wp-login.php, logout, wp-json and feeds are always enforced.',
			'projectstudios-intent-prefetch'
		);
		echo '</p>';
		echo '<p class="description">';
		esc_html_e(
			'Example: /cart/ or ?add-to-cart= or /member/',
			'projectstudios-intent-prefetch'
		);
		echo '</p>';
	}

	/**
	 * Sanitise the whole settings array.
	 *
	 * Idempotent: WordPress may run a registered sanitise callback more than once
	 * when creating an option (raw form input, then again on the array just
	 * produced). Every branch below therefore accepts both the raw form value and
	 * an already-sanitised value so exclusions can never be wiped on first save.
	 *
	 * @param mixed $input Raw input from the form (or a prior sanitise pass).
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ): array {
		$defaults = Intent_Prefetch::defaults();
		$input    = is_array( $input ) ? $input : array();

		$clean = $defaults;

		$clean['enabled']           = $this->to_bool( $input['enabled'] ?? false );
		$clean['delay']             = $this->clamp( $input['delay'] ?? $defaults['delay'], 0, 3000 );
		$clean['max_concurrent']    = $this->clamp( $input['max_concurrent'] ?? $defaults['max_concurrent'], 1, 8 );
		$clean['mobile_enabled']    = $this->to_bool( $input['mobile_enabled'] ?? false );
		$clean['respect_save_data'] = $this->to_bool( $input['respect_save_data'] ?? false );
		$clean['skip_slow_network'] = $this->to_bool( $input['skip_slow_network'] ?? false );

		$clean['exclusions'] = $this->sanitize_exclusions( $input['exclusions'] ?? '' );

		return $clean;
	}

	/**
	 * Interpret a checkbox-ish value as boolean on every sanitise pass.
	 *
	 * Accepts the raw form ('1', absent) and already-sanitised values (true/false).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( $value, array( true, 1, '1', 'on', 'yes' ), true );
	}

	/**
	 * Clamp an int-ish value, tolerating raw strings and already-sanitised ints.
	 *
	 * @param mixed $value Value.
	 * @param int   $min   Min.
	 * @param int   $max   Max.
	 * @return int
	 */
	private function clamp( $value, int $min, int $max ): int {
		$value = is_numeric( $value ) ? (int) $value : $min;
		return max( $min, min( $max, $value ) );
	}

	/**
	 * Sanitise the exclusion list.
	 *
	 * Accepts either the raw textarea string (lines separated by newlines) or an
	 * array that a previous sanitise pass already produced. Each entry is trimmed
	 * via sanitize_text_field, empties are dropped, entries are deduplicated, and
	 * the list is capped. Never stores an empty list when valid input was given.
	 *
	 * @param mixed $raw Raw textarea value or array.
	 * @return string[]
	 */
	private function sanitize_exclusions( $raw ): array {
		if ( is_string( $raw ) ) {
			$lines = preg_split( '/[\r\n]+/', $raw );
			if ( false === $lines ) {
				$lines = array();
			}
		} elseif ( is_array( $raw ) ) {
			$lines = $raw;
		} else {
			return array();
		}

		$clean = array();
		foreach ( $lines as $line ) {
			if ( ! is_scalar( $line ) ) {
				continue;
			}
			$line = sanitize_text_field( (string) $line );
			if ( '' !== $line ) {
				$clean[] = $line;
			}
		}

		return array_slice( array_values( array_unique( $clean ) ), 0, 200 );
	}

	/**
	 * Add a Settings shortcut on the Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function add_action_link( array $links ): array {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );

		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $url ),
				esc_html__( 'Settings', 'projectstudios-intent-prefetch' )
			)
		);

		return $links;
	}
}
