<?php
/**
 * Settings page view for Intent Prefetch.
 *
 * Expected variables:
 * - none (values read via Intent_Prefetch::get_settings()).
 *
 * @package Intent_Prefetch
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="wrap">
	<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

	<form action="options.php" method="post">
		<?php
		settings_fields( Intent_Prefetch_Admin::GROUP );
		do_settings_sections( Intent_Prefetch_Admin::SLUG );
		// The "Images that can be cached" box lives inside the form so its
		// include checkboxes are submitted with the rest of the settings.
		$this->render_images_box();
		submit_button( __( 'Save Settings', 'projectstudios-intent-prefetch' ) );
		?>
	</form>

	<hr />

	<h2><?php esc_html_e( 'What it warms — and what it leaves alone', 'projectstudios-intent-prefetch' ); ?></h2>
	<p>
		<?php
		esc_html_e(
			'It warms one internal page per hovered or tapped link. Everything below is deliberately left alone, and these rules cannot be switched off from this page:',
			'projectstudios-intent-prefetch'
		);
		?>
	</p>
	<ul class="ul-disc">
		<li><?php esc_html_e( 'External origins are never prefetched (same-origin only).', 'projectstudios-intent-prefetch' ); ?></li>
		<li><?php esc_html_e( 'Non-HTTP schemes (mailto:, tel:, javascript:, #anchors) are never prefetched.', 'projectstudios-intent-prefetch' ); ?></li>
		<li><?php esc_html_e( 'Links with a download attribute are never prefetched.', 'projectstudios-intent-prefetch' ); ?></li>
		<li>
			<?php
			esc_html_e(
				'Admin, login, logout, JSON, cron, feed and trackback URLs are never prefetched.',
				'projectstudios-intent-prefetch'
			);
			?>
		</li>
		<li>
			<?php
			esc_html_e(
				'State-changing query parameters (action=, add-to-cart=, _wpnonce=, rest_route=, wc-ajax=, …) are never prefetched.',
				'projectstudios-intent-prefetch'
			);
			?>
		</li>
		<li>
			<?php
			esc_html_e(
				'Redirects are never followed: a redirect target never receives a prefetch request.',
				'projectstudios-intent-prefetch'
			);
			?>
		</li>		<li>
			<?php
			esc_html_e(
				'The prefetched response is streamed for cache warming only; its scripts are never executed.',
				'projectstudios-intent-prefetch'
			);
			?>
		</li>
		<li>
			<?php
			esc_html_e(
				'Per-link opt-out: add data-intent-prefetch="off" to any link (or an ancestor) to exclude it without touching code.',
				'projectstudios-intent-prefetch'
			);
			?>
		</li>
	</ul>
</div>
