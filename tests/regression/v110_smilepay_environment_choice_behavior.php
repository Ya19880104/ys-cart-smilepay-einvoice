<?php
/**
 * 速買配設定頁的執行環境：sandbox 欄位畫成並排「正式環境」「測試環境」兩個 radio（Bootstrap form-check，
 * 群組 d-flex flex-wrap column-gap-4 row-gap-2），存的是測試環境時測試選項下方出灰字 div.form-text.ysca-radio-note
 * （帶 id，測試選項的 input 用 aria-describedby 指它）；存值照舊（'1' 測試、'0' 正式），儲存時只有字串 '1' 存成 '1'，
 * 選正式環境送 '0'、沒送、前後帶空白、別的字、陣列都存成 '0'。
 *
 * 用 YSSmilePayAdmin::render() 畫真的樣板（沒有核心的相容路徑：設定存在 option，欄位用外掛內建的定義），
 * 用 handle_save() 走真的儲存。每組判式另拿改壞的輸出再判一次，改壞要紅。
 *
 * Run: php -n tests/regression/v110_smilepay_environment_choice_behavior.php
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

	final class SmilePayEnvRedirect extends \RuntimeException {}

	function current_user_can( string $ability ): bool { return 'manage_options' === $ability; }
	function check_admin_referer( string $action ): void {}
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function apply_filters( string $tag, mixed $value ): mixed { return $value; }
	function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
	function sanitize_textarea_field( string $value ): string { return trim( strip_tags( $value ) ); }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function sanitize_html_class( string $value ): string { return preg_replace( '/[^A-Za-z0-9_-]/', '', $value ); }
	function admin_url( string $path ): string { return 'https://example.invalid/wp-admin/' . $path; }
	function wp_nonce_field( string $action ): void {}
	function wp_cache_delete( string $key, string $group ): bool { return true; }
	function __( string $text, string $domain ): string { return $text; }
	function esc_html__( string $text, string $domain ): string { return esc_html( $text ); }
	function esc_html( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( string $value ): string { return esc_html( $value ); }
	function esc_url( string $value ): string { return esc_html( $value ); }
	function esc_textarea( string $value ): string { return esc_html( $value ); }
	function esc_html_e( string $text, string $domain ): void { echo esc_html( __( $text, $domain ) ); }
	function esc_attr_e( string $text, string $domain ): void { echo esc_attr( __( $text, $domain ) ); }
	// 同 WordPress：兩邊轉字串相同時輸出 checked='checked'。
	function checked( mixed $left, mixed $right = true, bool $echo = true ): string {
		$out = (string) $left === (string) $right ? " checked='checked'" : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
	function selected( mixed $left, mixed $right = true, bool $echo = true ): string {
		$out = (string) $left === (string) $right ? " selected='selected'" : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
	function get_option( string $key, mixed $default = false ): mixed {
		return $GLOBALS['smilepay_env_options'][ $key ] ?? $default;
	}
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool {
		if ( $value === get_option( $key, null ) ) {
			return false;
		}
		$GLOBALS['smilepay_env_options'][ $key ] = $value;
		return true;
	}
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): void { throw new SmilePayEnvRedirect( $url ); }

	require YS_SMILEPAY_DIR . 'src/YSSmilePayPlugin.php';
	require YS_SMILEPAY_DIR . 'src/Support/YSSmilePayUpdateCutover.php';
	require YS_SMILEPAY_DIR . 'src/Admin/YSSmilePayAdmin.php';

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, bool $ok, string $detail = '' ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS' : 'FAIL' ) . ': ' . $label . ( $ok || '' === $detail ? '' : ' — ' . $detail ) . "\n";
	};

	const ENV_ID        = 'ys-ec-smilepay-sandbox';
	const ENV_NAME      = 'sandbox';
	const ENV_TITLE     = '執行環境';
	const ENV_TEST_NOTE = '目前為測試環境，不會開立實際發票。';
	const ENV_NOTE_ID   = 'ys-ec-smilepay-sandbox-1-note';
	const ENV_HINT      = '測試環境走 SmilePay 測試端點（api_test/*）；改選正式環境後開立的是真實發票。';

	$render = static function ( ?string $sandbox ): string {
		$settings = [ 'grvc' => 'SEI1000034' ];
		if ( null !== $sandbox ) {
			$settings['sandbox'] = $sandbox;
		}
		$GLOBALS['smilepay_env_options'] = [ YSSmilePayAdmin::OPTION_SETTINGS => $settings, YSSmilePayAdmin::OPTION_ENABLED => '1' ];
		$_GET = [];
		ob_start();
		YSSmilePayAdmin::render();
		return (string) ob_get_clean();
	};

	$xpath = static function ( string $html ): DOMXPath {
		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new DOMXPath( $doc );
	};
	$text = static fn( ?DOMNode $node ): string => null === $node ? '' : trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );

	/** @return list<string> 執行環境欄位的問題（空陣列＝沒問題）。 */
	$problems = static function ( string $html, bool $test ) use ( $xpath, $text ): array {
		$x   = $xpath( $html );
		$out = [];
		if ( 0 !== $x->query( '//input[@name="' . ENV_NAME . '" and (@type="checkbox" or @role="switch")]' )->length ) {
			$out[] = 'still a switch';
		}
		$radios = $x->query( '//input[@type="radio" and @name="' . ENV_NAME . '"]' );
		if ( 2 !== $radios->length ) {
			return array_merge( $out, [ 'radio count ' . $radios->length ] );
		}
		$live  = $radios->item( 0 );
		$trial = $radios->item( 1 );
		if ( '0' !== $live->getAttribute( 'value' ) || '1' !== $trial->getAttribute( 'value' ) ) {
			$out[] = 'values not 0/1 in order';
		}
		if ( ENV_ID . '-0' !== $live->getAttribute( 'id' ) || ENV_ID . '-1' !== $trial->getAttribute( 'id' ) ) {
			$out[] = 'option ids';
		}
		if ( 'form-check-input' !== $live->getAttribute( 'class' ) || 'form-check-input' !== $trial->getAttribute( 'class' ) ) {
			$out[] = 'input class';
		}
		if ( $live->hasAttribute( 'checked' ) === $test || $trial->hasAttribute( 'checked' ) !== $test ) {
			$out[] = 'checked does not follow the stored value';
		}
		foreach ( [ [ $live, '正式環境' ], [ $trial, '測試環境' ] ] as [ $input, $label ] ) {
			$for = $x->query( '//label[@for="' . $input->getAttribute( 'id' ) . '"]' );
			if ( 1 !== $for->length || $label !== $text( $for->item( 0 ) ) || 'form-check-label' !== $for->item( 0 )->getAttribute( 'class' ) ) {
				$out[] = 'option label ' . $label;
			}
			if ( 'form-check' !== $input->parentNode->getAttribute( 'class' ) ) {
				$out[] = 'option wrapper ' . $label;
			}
		}
		$group = $live->parentNode->parentNode;
		if ( ! ( $group instanceof DOMElement ) || 'radiogroup' !== $group->getAttribute( 'role' ) || $group !== $trial->parentNode->parentNode ) {
			return array_merge( $out, [ 'radios not in one radiogroup' ] );
		}
		if ( 'd-flex flex-wrap column-gap-4 row-gap-2' !== $group->getAttribute( 'class' ) ) {
			$out[] = 'group class "' . $group->getAttribute( 'class' ) . '"';
		}
		$title = $x->query( '//*[@id="' . ENV_ID . '-label"]' );
		if ( ENV_ID . '-label' !== $group->getAttribute( 'aria-labelledby' ) || 1 !== $title->length || ENV_TITLE !== $text( $title->item( 0 ) ) ) {
			$out[] = 'group name';
		}
		$hint = $x->query( '//*[@id="' . ENV_ID . '-hint"]' );
		if ( ENV_ID . '-hint' !== $group->getAttribute( 'aria-describedby' ) || 1 !== $hint->length || ENV_HINT !== $text( $hint->item( 0 ) ) ) {
			$out[] = 'field hint';
		}
		if ( 0 !== $x->query( './/div[contains(concat(" ",normalize-space(@class)," ")," form-text ")]', $live->parentNode )->length ) {
			$out[] = 'production option has a note';
		}
		$notes = $x->query( './/div[contains(concat(" ",normalize-space(@class)," ")," form-text ")]', $trial->parentNode );
		if ( $test ) {
			if ( 1 !== $notes->length || 'form-text ysca-radio-note' !== $notes->item( 0 )->getAttribute( 'class' ) || ENV_TEST_NOTE !== $text( $notes->item( 0 ) ) ) {
				$out[] = 'note when test is stored';
			} elseif ( ENV_NOTE_ID !== $notes->item( 0 )->getAttribute( 'id' ) || ENV_NOTE_ID !== $trial->getAttribute( 'aria-describedby' ) ) {
				// 灰字帶 id，測試選項的 input 用 aria-describedby 指它。
				$out[] = 'note id or aria-describedby';
			}
		} elseif ( 0 !== $notes->length || str_contains( $html, ENV_TEST_NOTE ) ) {
			$out[] = 'note shown while production is stored';
		} elseif ( $trial->hasAttribute( 'aria-describedby' ) || str_contains( $html, ENV_NOTE_ID ) ) {
			// 沒有灰字時也不能指向灰字。
			$out[] = 'test option described by a note that is not there';
		}
		if ( str_contains( $html, '測試模式' ) || str_contains( $html, '使用測試環境' ) ) {
			$out[] = 'old wording remains';
		}
		return $out;
	};

	/** @return array<string,string> 改壞的輸出。 */
	$mutants = static function ( string $html, bool $test ): array {
		$checked_re = "~\\schecked(?:=(\"|')[^\"']*\\1)?~";
		$out        = [
			'group stacked'   => str_replace( 'class="d-flex flex-wrap column-gap-4 row-gap-2"', 'class="vstack gap-2"', $html ),
			'checked flipped' => preg_replace_callback(
				'~<input(?=[^>]*type="radio")(?=[^>]*name="' . ENV_NAME . '")[^>]*>~',
				static fn( array $m ): string => preg_match( $checked_re, $m[0] ) ? (string) preg_replace( $checked_re, '', $m[0] ) : substr( $m[0], 0, -1 ) . ' checked>',
				$html
			) ?? $html,
			'title renamed'   => str_replace( '>' . ENV_TITLE . '<', '>測試模式<', $html ),
			'hint dropped'    => str_replace( ENV_HINT, '', $html ),
			'one radio only'  => preg_replace( '~<input(?=[^>]*type="radio")(?=[^>]*name="' . ENV_NAME . '")(?=[^>]*value="0")[^>]*>~', '', $html, 1 ) ?? $html,
		];
		if ( $test ) {
			$out['note dropped']       = str_replace( ENV_TEST_NOTE, '', $html );
			$out['note id dropped']    = str_replace( ' id="' . ENV_NOTE_ID . '"', '', $html );
			$out['note not described'] = str_replace( ' aria-describedby="' . ENV_NOTE_ID . '"', '', $html );
		} else {
			$label              = '測試環境</label>';
			$out['note leaked'] = preg_replace( '~' . preg_quote( $label, '~' ) . '~', $label . '<div class="form-text ysca-radio-note">' . ENV_TEST_NOTE . '</div>', $html, 1 ) ?? $html;
		}
		return $out;
	};

	// ── 畫面 ──
	foreach ( [ '存測試環境（1）' => [ '1', true ], '存正式環境（0）' => [ '0', false ], '沒存過（預設測試環境）' => [ null, true ] ] as $label => [ $stored, $test ] ) {
		$html  = $render( $stored );
		$found = $problems( $html, $test );
		$check( "render {$label}: environment is a side-by-side radio pair with the right note", [] === $found, implode( '; ', $found ) );
		foreach ( $mutants( $html, $test ) as $mutant => $broken ) {
			$check( "render {$label}: mutant '{$mutant}' is caught", $broken !== $html && [] !== $problems( $broken, $test ) );
		}
	}

	// ── 儲存 ──
	$saves = [
		'選正式環境（送 0）'   => [ '1', '0', '0' ],
		'選測試環境（送 1）'   => [ '0', '1', '1' ],
		'沒送'                 => [ '1', null, '0' ],
		// 只有字串 '1' 是測試環境：前後帶空白、別的字、陣列都存正式環境。
		'送前面帶空白的 1'     => [ '1', ' 1', '0' ],
		'送後面帶空白的 1'     => [ '1', '1 ', '0' ],
		'送 true'              => [ '1', 'true', '0' ],
		'送 on'                => [ '1', 'on', '0' ],
		'送陣列'               => [ '1', [ '1' ], '0' ],
	];
	foreach ( $saves as $label => [ $before, $posted, $expected ] ) {
		$GLOBALS['smilepay_env_options'] = [ YSSmilePayAdmin::OPTION_SETTINGS => [ 'grvc' => 'SEI1000034', 'sandbox' => $before ], YSSmilePayAdmin::OPTION_ENABLED => '1' ];
		$_POST = [ 'grvc' => 'SEI1000034', YSSmilePayAdmin::OPTION_ENABLED => '1' ];
		if ( null !== $posted ) {
			$_POST['sandbox'] = $posted;
		}
		$_GET       = [];
		$redirected = false;
		try {
			YSSmilePayAdmin::handle_save();
		} catch ( SmilePayEnvRedirect $redirect ) {
			$redirected = true;
		}
		$stored = get_option( YSSmilePayAdmin::OPTION_SETTINGS )['sandbox'] ?? null;
		$check( "save {$label}: stored {$expected}", $redirected && $expected === $stored, 'stored=' . var_export( $stored, true ) );
	}

	echo "SmilePay environment choice: PASS=$pass FAIL=$fail\n";
	exit( 0 === $fail ? 0 : 1 );
}
