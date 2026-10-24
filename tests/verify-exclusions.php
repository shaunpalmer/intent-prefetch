<?php
/**
 * Verifies HIGH finding 2 from the 5 September 2026 audit against the shipped
 * v1.0.1 admin sanitiser:
 *
 *   "Exclusions can vanish on first save — WordPress sanitises the option
 *    twice; the first pass makes an array, the second rejects it and empties
 *    the exclusions."
 *
 * WordPress core calls a registered sanitize_callback, then add_option() runs
 * sanitize_option() again when the option is first created. This harness stubs
 * only sanitize_text_field()/absint(), calls the shipped sanitiser twice in the
 * same order, and asserts the exclusion list survives.
 *
 * Usage:
 *   php tests/verify-exclusions.php
 *   php tests/verify-exclusions.php --negative-control
 *
 * --negative-control additionally runs a reconstruction of the string-only
 * sanitiser the audit describes and proves it empties the list on the second
 * pass. The historical 1.0.0 file is not on this machine; the reconstruction is
 * built from the audit's description and is labelled as such.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'INTENT_PREFETCH_OPTION', 'intent_prefetch_settings' );
define( 'INTENT_PREFETCH_VERSION', '1.0.1' );

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Minimal stand-in for WordPress's sanitiser, sufficient for these values.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Minimal stand-in for WordPress's absint().
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	function absint( $value ) {
		return abs( (int) $value );
	}
}

require dirname( __DIR__ ) . '/includes/class-intent-prefetch.php';
require dirname( __DIR__ ) . '/admin/class-intent-prefetch-admin.php';

$checks   = 0;
$failures = array();

/**
 * Record one check.
 *
 * @param bool   $ok   Whether the assertion holds.
 * @param string $name What is being asserted.
 * @return void
 */
function check( $ok, $name ) {
	global $checks, $failures;

	$checks++;
	if ( $ok ) {
		echo "PASS — {$name}\n";
		return;
	}

	$failures[] = $name;
	echo "FAIL — {$name}\n";
}

$admin = new Intent_Prefetch_Admin();

$raw = array(
	'enabled'           => '1',
	'delay'             => '150',
	'max_concurrent'    => '3',
	'mobile_enabled'    => '1',
	'respect_save_data' => '1',
	'skip_slow_network' => '1',
	'exclusions'        => "/cart/\n/member/\n?add-to-cart=\n",
);

// WordPress's first save: raw form input, then the array the first pass made.
$first  = $admin->sanitize_settings( $raw );
$second = $admin->sanitize_settings( $first );

check(
	array( '/cart/', '/member/', '?add-to-cart=' ) === $first['exclusions'],
	'first pass stores the three exclusions from the textarea'
);
check(
	$first['exclusions'] === $second['exclusions'],
	'second pass keeps the same three exclusions'
);
check(
	$first === $second,
	'the whole settings array is idempotent across the two passes'
);
check(
	150 === $second['delay'] && 3 === $second['max_concurrent'],
	'the numeric settings also survive the second pass'
);

// Deduplication must not turn a second pass into a different list.
$dedupe_first  = $admin->sanitize_settings( array( 'exclusions' => "/cart/\n/cart/\n/feed/\n" ) );
$dedupe_second = $admin->sanitize_settings( $dedupe_first );
check(
	array( '/cart/', '/feed/' ) === $dedupe_first['exclusions'],
	'duplicate exclusions are removed on the first pass'
);
check(
	$dedupe_first['exclusions'] === $dedupe_second['exclusions'],
	'deduplication is stable across the second pass'
);

// A deliberately empty list stays empty; the fix must not invent entries.
$empty_first  = $admin->sanitize_settings( array( 'exclusions' => '' ) );
$empty_second = $admin->sanitize_settings( $empty_first );
check(
	array() === $empty_first['exclusions'] && array() === $empty_second['exclusions'],
	'an empty exclusion list stays empty across both passes'
);

// Non-scalar entries are skipped rather than passed to sanitize_text_field().
$mixed_first  = $admin->sanitize_settings( array( 'exclusions' => array( '/cart/', array( 'nested' ), '/member/' ) ) );
$mixed_second = $admin->sanitize_settings( $mixed_first );
check(
	array( '/cart/', '/member/' ) === $mixed_second['exclusions'],
	'non-scalar entries are skipped and the rest survive the second pass'
);

if ( in_array( '--negative-control', $argv, true ) ) {
	/**
	 * Reconstruction of the string-only behaviour the audit describes.
	 * Returns an empty list when the second pass hands it an array.
	 *
	 * @param mixed $raw Raw textarea value or array.
	 * @return string[]
	 */
	function legacy_sanitize_exclusions( $raw ) {
		if ( ! is_string( $raw ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'trim', explode( "\n", $raw ) ),
				static function ( $line ) {
					return '' !== $line;
				}
			)
		);
	}

	/**
	 * Reconstruction of the pre-fix sanitiser, for the negative control only.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	function legacy_sanitize_settings( $input ) {
		$clean = Intent_Prefetch::defaults();
		$input = is_array( $input ) ? $input : array();

		$clean['exclusions'] = legacy_sanitize_exclusions( $input['exclusions'] ?? '' );

		return $clean;
	}

	$legacy_first  = legacy_sanitize_settings( $raw );
	$legacy_second = legacy_sanitize_settings( $legacy_first );

	check(
		array( '/cart/', '/member/', '?add-to-cart=' ) === $legacy_first['exclusions'],
		'negative control: the reconstructed sanitiser makes an array on the first pass'
	);
	check(
		array() === $legacy_second['exclusions'],
		'negative control: the reconstructed sanitiser empties exclusions on the second pass — the audit defect'
	);
}

if ( $failures ) {
	echo 'FAIL — ' . count( $failures ) . " of {$checks} checks failed\n";
	exit( 1 );
}

echo "PASS — {$checks} exclusion checks against admin/class-intent-prefetch-admin.php (the list survives WordPress's two sanitise passes)\n";
