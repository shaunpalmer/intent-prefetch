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
			'intent_prefetch_images',
			__( 'Image prefetch', 'projectstudios-intent-prefetch' ),
			array( $this, 'render_images_enabled' ),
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

		if ( isset( $_GET['ip-rescan'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer( 'ip_rescan' );
			delete_transient( 'intent_prefetch_image_candidates' );
			delete_transient( 'intent_prefetch_image_verdicts' );
			$this->run_verdict_checks();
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

		// Image prefetch (default off; capped; include list = attachment IDs).
		$clean['images_enabled'] = $this->to_bool( $input['images_enabled'] ?? false );
		$clean['images_max']     = $this->clamp( $input['images_max'] ?? $defaults['images_max'], 1, 5 );
		$clean['images_bytes']   = $this->clamp( $input['images_bytes'] ?? $defaults['images_bytes'], 0, 2000 );
		$clean['images_include'] = $this->sanitize_ids( $input['images_include'] ?? array() );

		return $clean;
	}

	/**
	 * Sanitise a list of attachment IDs.
	 *
	 * @param mixed $raw Raw array or scalar.
	 * @return int[]
	 */
	private function sanitize_ids( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$ids = array_filter( array_map( 'absint', $raw ) );
		return array_slice( array_values( array_unique( $ids ) ), 0, 200 );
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

	/**
	 * Render the image-prefetch controls. Off by default, so the label says
	 * exactly what off and on do (spec section 10: no text below 14px).
	 *
	 * @return void
	 */
	public function render_images_enabled(): void {
		$settings = Intent_Prefetch::get_settings();
		$on       = ! empty( $settings['images_enabled'] );
		$max      = absint( $settings['images_max'] ?? 3 );
		$bytes    = absint( $settings['images_bytes'] ?? 300 );
		$option   = esc_attr( Intent_Prefetch::OPTION );

		echo '<p style="font-size:14px;line-height:1.6;margin:0 0 6px;"><label><input type="checkbox" name="' . $option . '[images_enabled]" value="1" ' . checked( $on, true, false ) . ' /> <strong>' . esc_html__( 'Image prefetch: fetch images for the next page on intent', 'projectstudios-intent-prefetch' ) . '</strong></label></p>';
		echo '<p style="font-size:14px;line-height:1.6;margin:0 0 8px;">';
		printf(
			/* translators: 1: max images, 2: max kilobytes */
			esc_html__( 'OFF — nothing extra is fetched. Hovering a link loads the page only. ON — hovering a link also fetches up to %1$d images (about %2$d KB) from the next page.', 'projectstudios-intent-prefetch' ),
			$max,
			$bytes
		);
		echo '</p>';
		echo '<p style="font-size:14px;line-height:1.6;margin:0 0 8px;">';
		echo esc_html__( 'Most images per link:', 'projectstudios-intent-prefetch' ) . ' ';
		echo '<input type="number" name="' . $option . '[images_max]" value="' . $max . '" min="1" max="5" step="1" class="small-text" style="font-size:14px;" /> ';
		echo esc_html__( 'KB per link:', 'projectstudios-intent-prefetch' ) . ' ';
		echo '<input type="number" name="' . $option . '[images_bytes]" value="' . $bytes . '" min="0" max="2000" step="10" class="small-text" style="font-size:14px;" />';
		echo '</p>';
	}

	/**
	 * Render the "Images that can be cached" box (spec section 4).
	 * Shown inside the settings form so the include checkboxes save.
	 *
	 * @return void
	 */
	public function render_images_box(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings   = Intent_Prefetch::get_settings();
		$on         = ! empty( $settings['images_enabled'] );
		$candidates = $this->image_candidates();
		$include    = is_array( $settings['images_include'] ?? null ) ? array_map( 'absint', $settings['images_include'] ) : array();

		echo '<div class="ip-images-box" style="font-size:14px;line-height:1.6;margin:16px 0 8px;padding:14px 16px;border:1px solid #c3c4c7;border-radius:4px;background:#fff;max-width:1100px;">';
		echo '<h2 style="font-size:18px;margin:0 0 4px;">' . esc_html__( 'Images that can be cached', 'projectstudios-intent-prefetch' ) . '</h2>';
		if ( ! $on ) {
			echo '<p style="font-size:14px;font-weight:600;margin:0 0 2px;">' . esc_html__( 'Image prefetch is OFF', 'projectstudios-intent-prefetch' ) . '</p>';
			echo '<p style="font-size:14px;margin:0 0 8px;">' . esc_html__( 'This is what would be cached if you turned it on.', 'projectstudios-intent-prefetch' ) . '</p>';
		}
		echo '<p style="font-size:14px;margin:0 0 8px;">' . esc_html__( 'An image can only be warmed when the server lets the browser cache it. "Cacheable?" says what the server sends for each one.', 'projectstudios-intent-prefetch' ) . '</p>';

		if ( empty( $candidates ) ) {
			echo '<p style="font-size:14px;">' . esc_html__( 'No images found in the newest published posts and pages.', 'projectstudios-intent-prefetch' ) . '</p></div>';
			return;
		}

		echo '<table class="widefat striped" style="font-size:14px;"><thead><tr>';
		foreach ( array( 'Image', 'URL', 'Size', 'Cacheable?', 'Where it is used', 'Include' ) as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $candidates as $c ) {
			$checked = empty( $include ) || in_array( (int) $c['id'], $include, true );
			echo '<tr>';
			echo '<td>' . wp_get_attachment_image( (int) $c['id'], array( 64, 64 ), false, array( 'loading' => 'lazy' ) ) . '</td>';
			echo '<td style="word-break:break-all;"><code>' . esc_html( $c['url'] ) . '</code></td>';
			echo '<td>' . esc_html( $c['size'] ) . '</td>';
			echo '<td>' . esc_html( $c['verdict'] ) . '</td>';
			echo '<td>' . esc_html( $c['where'] ) . '</td>';
			echo '<td><input type="checkbox" name="' . esc_attr( Intent_Prefetch::OPTION ) . '[images_include][]" value="' . absint( $c['id'] ) . '" ' . checked( $checked, true, false ) . ' /></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		$rescan = wp_nonce_url( admin_url( 'options-general.php?page=' . self::SLUG . '&ip-rescan=1' ), 'ip_rescan' );
		echo '<p style="font-size:14px;margin:8px 0 0;"><a href="' . esc_url( $rescan ) . '">' . esc_html__( 'Refresh this list', 'projectstudios-intent-prefetch' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * The candidate images: featured image plus in-content images of the newest
	 * published posts and pages. Cached for 12 hours; Refresh clears it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function image_candidates(): array {
		$cached = get_transient( 'intent_prefetch_image_candidates' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$out   = array();
		$posts = get_posts(
			array(
				'numberposts' => 12,
				'post_status' => 'publish',
				'post_type'   => array( 'post', 'page' ),
			)
		);

		foreach ( $posts as $p ) {
			$ids       = array();
			$thumb_id  = has_post_thumbnail( $p ) ? (int) get_post_thumbnail_id( $p ) : 0;
			if ( $thumb_id ) {
				$ids[] = $thumb_id;
			}
			if ( preg_match_all( '/wp-image-([0-9]+)/', (string) $p->post_content, $m ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $m[1] ) );
			}
			foreach ( array_unique( $ids ) as $id ) {
				if ( isset( $out[ $id ] ) ) {
					continue;
				}
				if ( count( $out ) >= 50 ) {
					break 2;
				}
				$url = wp_get_attachment_image_url( $id, 'large' );
				if ( ! $url ) {
					$url = wp_get_attachment_url( $id );
				}
				if ( ! $url ) {
					continue;
				}
				$meta  = wp_get_attachment_metadata( $id );
				$file  = get_attached_file( $id );
				$bytes = ( $file && file_exists( $file ) ) ? (int) filesize( $file ) : 0;
				$size  = '';
				if ( ! empty( $meta['width'] ) ) {
					$size = $meta['width'] . ' × ' . $meta['height'] . ' px';
				}
				if ( $bytes ) {
					$size .= ( '' !== $size ? ' · ' : '' ) . size_format( $bytes );
				}
				$out[ $id ] = array(
					'id'      => (int) $id,
					'url'     => $url,
					'size'    => $size,
					'verdict' => $this->verdict_for( (int) $id ),
					'where'   => ( $thumb_id === (int) $id ? __( 'Featured image', 'projectstudios-intent-prefetch' ) : __( 'In content', 'projectstudios-intent-prefetch' ) ) . ' — ' . get_the_title( $p ),
				);
			}
		}

		set_transient( 'intent_prefetch_image_candidates', $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * The cached verdict for one image, or the honest "not checked yet".
	 * Never makes a request on page load (rule 11: no admin overhead).
	 *
	 * @param string $url Image URL.
	 * @return string
	 */
	private function verdict_for( int $id ): string {
		$verdicts = get_transient( 'intent_prefetch_image_verdicts' );
		if ( is_array( $verdicts ) && isset( $verdicts[ $id ] ) ) {
			return (string) $verdicts[ $id ];
		}
		return __( 'not checked yet — press Refresh this list', 'projectstudios-intent-prefetch' );
	}

	/**
	 * Run the Cache-Control checks: at most 10 images, 2 seconds each, cached.
	 * Called only by an explicit Refresh, never on a normal page load.
	 *
	 * @return void
	 */
	private function run_verdict_checks(): void {
		$candidates = $this->image_candidates();
		$verdicts   = array();
		$checked    = 0;
		foreach ( $candidates as $c ) {
			if ( $checked >= 5 ) {
				break; // Intentional synchronous cap: at most 5 checks, 1 s each (~5 s worst case).
			}
			$verdicts[ (int) $c['id'] ] = $this->cache_verdict( $c['url'] );
			$checked++;
		}
		set_transient( 'intent_prefetch_image_verdicts', $verdicts, 12 * HOUR_IN_SECONDS );
	}

	/**
	 * What the server sends for one image, in words (never colour alone).
	 *
	 * @param string $url Image URL.
	 * @return string
	 */
	private function cache_verdict( string $url ): string {
		$res = wp_remote_head( $url, array( 'timeout' => 1, 'redirection' => 2 ) );
		if ( is_wp_error( $res ) ) {
			return __( 'unknown — the check could not reach the server', 'projectstudios-intent-prefetch' );
		}
		$cc = wp_remote_retrieve_header( $res, 'cache-control' );
		$cc = is_array( $cc ) ? implode( ', ', $cc ) : (string) $cc;
		if ( '' === $cc ) {
			return __( 'unknown — no Cache-Control header', 'projectstudios-intent-prefetch' );
		}
		$lower = strtolower( $cc );
		if ( false !== strpos( $lower, 'no-store' ) ) {
			return __( 'no — the server sends no-store', 'projectstudios-intent-prefetch' );
		}
		if ( false !== strpos( $lower, 'no-cache' ) ) {
			return __( 'no — the server sends no-cache', 'projectstudios-intent-prefetch' );
		}
		if ( preg_match( '/(s-maxage|max-age)=([0-9]+)/', $lower, $mm ) && (int) $mm[2] > 0 ) {
			return __( 'yes — cacheable', 'projectstudios-intent-prefetch' );
		}
		return sprintf( /* translators: %s: the raw Cache-Control header */ __( 'unknown — %s', 'projectstudios-intent-prefetch' ), $cc );
	}
}
