<?php
/**
 * Exercise the settings POST/redirect/render flow with archived Core classes.
 *
 * Run with the Core archive directory and shape (bool or void), or no arguments
 * to exercise the pre-lifecycle compatibility path. All storage is in memory.
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $breadcrumb ): void {}
		public static function close(): void {}
	}
}

namespace YangSheep\SmilePayEInvoice\Providers {
	final class YSSmilePayInvoiceProvider {
		public const ID = 'ys_smilepay';
	}
}

namespace {
	use YangSheep\SmilePayEInvoice\Admin\YSSmilePayAdmin;

	if ( 'cli' !== PHP_SAPI ) {
		exit;
	}

	define( 'ABSPATH', __DIR__ );
	define( 'YS_SMILEPAY_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_SMILEPAY_VERSION', 'test' );
	define( 'YS_SMILEPAY_BASENAME', 'ys-cart-smilepay-einvoice/ys-cart-smilepay-einvoice.php' );

	final class SmilePaySettingsRedirect extends \RuntimeException {}

	final class SmilePayMemoryWpdb {
		public string $prefix = 'wp_';
		public string $options = 'wp_options';
		public string $last_error = '';
		public int $conflicts = 0;

		public function prepare( string $sql, ...$args ): array {
			return [ $sql, ...( is_array( $args[0] ?? null ) ? $args[0] : $args ) ];
		}

		public function get_row( array $prepared ): ?object {
			$option = get_option( $prepared[1], null );
			return null === $option ? null : (object) [ 'setting_value' => $option ];
		}

		/** Core 3.0.5.1+ reads the row back after a compare-and-swap; a lost swap finds bytes written by someone else. */
		public function get_var( array $prepared ): ?string {
			$option = get_option( $prepared[1], null );
			return null === $option ? null : $option . ( 'ys_methods_invoice_state' === $prepared[1] && $GLOBALS['smilepay_test_conflict'] ? ' ' : '' );
		}

		public function query( array $prepared ): int {
			[, $value, $name, $before] = $prepared;
			if ( 'ys_methods_invoice_state' === $name && $GLOBALS['smilepay_test_conflict'] ) {
				++$this->conflicts;
				return 0;
			}
			if ( get_option( $name, null ) !== $before ) {
				return 0;
			}
			update_option( $name, $value );
			return 1;
		}
	}

	function current_user_can( string $ability ): bool { return 'manage_options' === $ability; }
	function check_admin_referer( string $action ): void {}
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function apply_filters( string $tag, mixed $value ): mixed { return $value; }
	function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_html_class( string $value ): string { return preg_replace( '/[^A-Za-z0-9_-]/', '', $value ); }
	function admin_url( string $path ): string { return 'https://example.invalid/wp-admin/' . $path; }
	function wp_nonce_field( string $action ): void {}
	function wp_cache_delete( string $key, string $group ): bool { return true; }
	function __( string $text, string $domain ): string {
		if ( '設定未完整儲存，請重新整理後再試' === $text ) {
			$GLOBALS['smilepay_test_notice_domains'][] = $domain;
		}
		return $text;
	}
	function esc_html( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( string $value ): string { return esc_html( $value ); }
	function esc_url( string $value ): string { return esc_html( $value ); }
	function esc_html_e( string $text, string $domain ): void { echo esc_html( __( $text, $domain ) ); }
	function esc_attr_e( string $text, string $domain ): void { echo esc_attr( __( $text, $domain ) ); }
	function checked( mixed $left, mixed $right = true ): void {}
	function selected( mixed $left, mixed $right ): void {}

	function get_option( string $key, mixed $default = false ): mixed {
		return $GLOBALS['smilepay_test_options'][ $key ] ?? $default;
	}
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool {
		if ( 'ys_provider_ys_smilepay_enabled' === $key && $GLOBALS['smilepay_test_fail_write'] ) {
			return false;
		}
		if ( $value === get_option( $key, null ) ) {
			return false;
		}
		$GLOBALS['smilepay_test_options'][ $key ] = $value;
		return true;
	}
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): void { throw new SmilePaySettingsRedirect( $url ); }

	$core = $argv[1] ?? '';
	$shape = $argv[2] ?? 'absent';
	if ( '' !== $core ) {
		foreach ( [ 'src/Core/Provider/YSProviderLifecycleState.php', 'src/Core/Provider/YSProviderLifecycleRegistry.php', 'src/Security/YSAtomicLease.php', 'src/Admin/Partials/YSAdminNoticePartial.php' ] as $file ) {
			require $core . '/' . $file;
		}
	}
	require YS_SMILEPAY_DIR . 'src/YSSmilePayPlugin.php';
	require YS_SMILEPAY_DIR . 'src/Support/YSSmilePayUpdateCutover.php';
	require YS_SMILEPAY_DIR . 'src/Admin/YSSmilePayAdmin.php';

	$pass = 0;
	$fail = 0;
	$check = static function ( string $label, bool $result ) use ( &$pass, &$fail ): void {
		$result ? ++$pass : ++$fail;
		echo ( $result ? 'PASS' : 'FAIL' ) . ': ' . $label . "
";
	};
	$message = '設定未完整儲存，請重新整理後再試';
	$save = static function ( bool $conflict = false, bool $fail_write = false ): array {
		$GLOBALS['smilepay_test_conflict'] = $conflict;
		$GLOBALS['smilepay_test_fail_write'] = $fail_write;
		$GLOBALS['smilepay_test_notice_domains'] = [];
		$GLOBALS['smilepay_test_options'] = [
			'ys_methods_invoice_state' => '{}',
			'ys_capability_ys_smilepay_invoice_enabled' => '0',
			'ys_provider_ys_smilepay_enabled' => '0',
			'ys_ec_smilepay_enabled' => '0',
		];
		$GLOBALS['wpdb'] = new SmilePayMemoryWpdb();
		$_POST = [ 'grvc' => 'fixture', YSSmilePayAdmin::OPTION_ENABLED => '1' ];
		$_GET = [];

		try {
			YSSmilePayAdmin::handle_save();
		} catch ( SmilePaySettingsRedirect $notice ) {
			parse_str( (string) parse_url( $notice->getMessage(), PHP_URL_QUERY ), $_GET );
		}

		ob_start();
		YSSmilePayAdmin::render();
		$html = (string) ob_get_clean();
		return [ $_GET, $html ];
	};

	[ $query, $html ] = $save();
	$check( 'normal save redirects to SmilePay and shows success',
		'ys-provider-smilepay' === ( $query['page'] ?? '' )
		&& '1' === ( $query['ys_ec_smilepay_saved'] ?? '' )
		&& str_contains( $html, '設定已儲存。' ) && ! str_contains( $html, $message ) );
	$check( 'normal save retains plugin settings and the legacy toggle',
		'fixture' === ( get_option( YSSmilePayAdmin::OPTION_SETTINGS )['grvc'] ?? null )
		&& '1' === get_option( YSSmilePayAdmin::OPTION_ENABLED ) );

	if ( 'bool' === $shape ) {
		foreach ( [ 'CAS conflict' => [ true, false ], 'provider write failure' => [ false, true ] ] as $label => $flags ) {
			[ $query, $html ] = $save( ...$flags );
			$check( $label . ' redirects to the error state without a success flag',
				'ys-provider-smilepay' === ( $query['page'] ?? '' )
				&& '1' === ( $query['ys_ec_smilepay_save_failed'] ?? '' )
				&& ! array_key_exists( 'ys_ec_smilepay_saved', $query ) );
			$check( $label . ' renders the translated central danger notice only',
				str_contains( $html, 'ysca-notice--danger' )
				&& str_contains( $html, $message ) && ! str_contains( $html, '設定已儲存。' )
				&& [ 'ys-cart-smilepay-einvoice' ] === $GLOBALS['smilepay_test_notice_domains'] );
			$check( $label . ' preserves disabled state with independently saved credentials',
				'fixture' === ( get_option( YSSmilePayAdmin::OPTION_SETTINGS )['grvc'] ?? null )
				&& '0' === get_option( 'ys_provider_ys_smilepay_enabled' )
				&& '0' === get_option( YSSmilePayAdmin::OPTION_ENABLED ) );
			if ( $flags[0] ) {
				$check( 'core retried the CAS before giving up', $GLOBALS['wpdb']->conflicts >= 2 );
			}
		}
	} elseif ( 'void' === $shape ) {
		[ $query, $html ] = $save( false, true );
		$check( 'historical void core return keeps its original success feedback',
			'1' === ( $query['ys_ec_smilepay_saved'] ?? '' )
			&& str_contains( $html, '設定已儲存。' ) && ! str_contains( $html, $message ) );
	}

	echo "SmilePay provider save result: PASS=$pass FAIL=$fail
";
	exit( 0 === $fail ? 0 : 1 );
}
