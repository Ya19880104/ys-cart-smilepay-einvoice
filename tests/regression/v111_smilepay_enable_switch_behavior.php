<?php
/**
 * 速買配有沒有啟用，只看 YS CART 供應商頁的開關；更新後照原本實際上有沒有在開發票的狀態走。
 *
 *   A  更新後第一個請求：供應商頁開著、設定頁關著的改成停用並寫一筆日誌；其他照舊。
 *   B  更新以後：供應商頁開就開、關就關，不看以前的設定頁開關。
 *   C  更新當下沒有在開發票的，更新前付款的訂單不自動開立，也不留失敗紀錄；店家自己按照常開立。
 *   D  驗證碼解不開或必填空白：設定頁、總覽、發票設定、發票供應商頁、訂單頁各寫一行紅字；沒問題或停用時不寫。
 *   E  設定頁寫現在是開還是關；關閉並儲存後到供應商頁說已停用。
 *   F  更新時被改成停用的，設定頁和供應商頁各寫一行；店家打開或按過儲存後不再寫。
 *
 * 替身見 tests/Support/invoice-core-fixture.php；其餘都是真的。
 *
 * Run: php -n -d extension=mbstring -d extension=openssl tests/regression/v111_smilepay_enable_switch_behavior.php <YS CART 3.0.5.1 以上的匯出夾>
 */

declare( strict_types=1 );

$core = $argv[1] ?? '';
if ( '' === $core || ! is_file( $core . '/tests/Support/src-autoload.php' ) || ! function_exists( 'mb_strlen' ) || ! function_exists( 'openssl_encrypt' ) ) {
	fwrite( STDERR, "HOST_GATE: usage: php -n -d extension=mbstring -d extension=openssl v111_smilepay_enable_switch_behavior.php <core export>\n" );
	exit( 2 );
}
preg_match( "/'YS_ECOMMERCE_VERSION'\s*,\s*'([^']+)'/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );

define( 'ABSPATH', __DIR__ . '/' );
foreach ( [ 'DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST', 'AUTH_SALT' ] as $name ) {
	define( $name, 'shop' );
}
define( 'HOUR_IN_SECONDS', 3600 );
define( 'YS_ECOMMERCE_ENCRYPTION_KEY', 'fixture-storage-key' );
define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
define( 'YS_ECOMMERCE_VERSION', $version[1] );
define( 'YS_SMILEPAY_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'YS_SMILEPAY_VERSION', 'test' );
define( 'YS_SMILEPAY_BASENAME', 'ys-cart-smilepay-einvoice/ys-cart-smilepay-einvoice.php' );

require_once dirname( __DIR__ ) . '/Support/invoice-core-fixture.php';
require_once $core . '/tests/Support/src-autoload.php';
foreach ( [
	'Utils/YSCrypto', 'Core/Provider/YSProviderLifecycleState', 'Core/Provider/YSProviderLifecycleRegistry', 'Services/Checkout/YSCheckoutTransactionFence',
	'Invoice/YSInvoiceProviderInterface', 'Invoice/YSInvoiceExactEffectProviderInterface', 'Invoice/YSInvoiceRegistry', 'Invoice/YSInvoiceManager',
	'Invoice/YSInvoiceManualIssueMark', 'Models/YSInvoice', 'Models/YSOrder', 'Cron/YSInvoiceCron',
] as $file ) {
	require_once $core . '/src/' . $file . '.php';
}
require_once YS_SMILEPAY_DIR . 'src/autoload.php';

use YangSheep\Ecommerce\Cron\YSInvoiceCron;
use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
use YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark;
use YangSheep\Ecommerce\Invoice\YSInvoiceRegistry;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\SmilePayEInvoice\Admin\YSSmilePayAdmin;

\YangSheep\SmilePayEInvoice\YSSmilePayPlugin::instance();

$pass  = 0;
$fail  = 0;
$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
	$ok = $expected === $actual;
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) ) . "\n";
};

const SINCE   = 'ys_ec_smilepay_auto_since';
const UPDATED = 1797912000; // 台北時間 2026-12-22 12:00:00。

$core_on    = [ 'ys_provider_ys_smilepay_enabled' => '1', 'ys_ec_smilepay_enabled' => '1', 'ys_capability_ys_smilepay_invoice_enabled' => '1', 'ys_methods_invoice_state' => '{"smilepay":{"enabled":true,"order":0,"provider_id":"ys_smilepay"}}' ];
$core_off   = [ 'ys_provider_ys_smilepay_enabled' => '0', 'ys_ec_smilepay_enabled' => '0' ] + $core_on;
$filled     = [ 'grvc' => 'SEI1000034', 'verify_key' => YSCrypto::encrypt_for_storage( 'DEMO-KEY-1234' ), 'sandbox' => '1', 'pos_system_id' => 'YSCART' ];
$unreadable = [ 'verify_key' => base64_encode( str_repeat( 'x', 48 ) ) ] + $filled;
$blank      = [ 'verify_key' => '' ] + $filled;

/** 新的請求：供應商名單重新載入。 */
$request = static function (): void {
	( new ReflectionProperty( YSOrder::class, 'cache_by_id' ) )->setValue( null, [] );
	YSInvoiceRegistry::reset();
	YSInvoiceRegistry::init();
};
/**
 * 一張 500 元、12:30 付款的訂單，發票設定是付款後自動開立。
 *
 * @param array<string,string>      $switches 供應商頁的開關（設定表）。
 * @param array<string,mixed>|null  $settings 速買配設定；null 是從來沒有存過。
 * @param string|null               $old      以前設定頁另外存的開關；null 是沒有這一筆。
 * @param string|null               $since    更新時記下的時間；null 是還沒更新過。
 */
$start = static function ( array $switches, ?array $settings, ?string $old, ?string $since = null, array $order = [], array $invoice = [] ) use ( $request ): void {
	$options = [ 'timezone_string' => 'Asia/Taipei', 'ys_ec_invoice_settings' => serialize( $invoice + [ 'mode' => 'auto', 'auto_issue_trigger' => 'paid', 'auto_issue_delay_days' => 0, 'auto_void_on_cancel' => true, 'active_provider' => 'smilepay', 'max_retries' => 3 ] ) ]
		+ ( null === $settings ? [] : [ 'ys_ec_smilepay_settings' => serialize( $settings ) ] )
		+ ( null === $old ? [] : [ 'ys_ec_smilepay_enabled' => $old ] )
		+ ( null === $since ? [] : [ SINCE => $since ] );
	wpdb::$tables = [
		'wp_options'           => array_map( static fn ( string $key, string $value ): array => [ 'option_name' => $key, 'option_value' => $value ], array_keys( $options ), $options ),
		'wp_ys_ec_orders'      => [ 78 => $order + [
			'id' => 78, 'order_number' => 'YS78', 'status' => 'processing', 'total' => '500.00', 'shipping_total' => '0.00', 'currency' => 'TWD',
			'created_at' => '2026-12-20 09:00:00', 'paid_at' => '2026-12-22 12:30:00', 'payment_detail' => '{}',
			'invoice_buyer_type' => 'personal', 'invoice_buyer_name' => '', 'billing_name' => '測試買家', 'billing_email' => 'buyer@example.test',
			'invoice_tax_id' => '', 'invoice_carrier_type' => '', 'invoice_carrier_id' => '', 'invoice_donate_code' => '',
			'payment_method' => 'ys_ec_card', 'gateway_id' => 'ys_ec_card', 'gateway_trade_no' => null,
		] ],
		'wp_ys_ec_order_items' => [ [
			'id' => 1501, 'order_id' => 78, 'product_id' => 501, 'variant_id' => null, 'product_title' => '商品', 'quantity' => '1', 'unit_price' => '500.00', 'line_total' => '500.00',
			'discount_apportioned' => '0.00', 'coupon_apportioned' => '0.00', 'tier_apportioned' => '0.00', 'credit_apportioned' => '0.00',
		] ],
		'wp_ys_ec_products'    => [ [ 'id' => 501, 'tax_type' => '1' ] ],
		'wp_ys_ec_invoices'    => [],
		'wp_ys_ec_settings'    => [],
	];
	wpdb::$broken_table          = '';
	YSEcommerce::$settings       = $switches;
	YSEcommerce::$broken         = false;
	YSEcommerce::$unread         = [];
	YSEcommerce::$late           = [];
	$GLOBALS['smilepay_unread']  = $GLOBALS['smilepay_late'] = [];
	$GLOBALS['wpdb']             = new wpdb();
	$GLOBALS['wpdb']->owner      = str_repeat( 'a', 32 );
	$GLOBALS['smilepay_sent']    = [];
	$GLOBALS['smilepay_replies'] = [];
	$GLOBALS['smilepay_log']     = [];
	$request();
};
$fence = static fn ( wpdb $db ): array => [
	'connection_id' => $db->cid, 'database' => 'shop', 'owner_nonce' => $db->owner, 'table_prefix' => 'wp_', 'effect_time' => '2026-12-22 13:00:00', 'effect_time_utc' => '2026-12-22 05:00:00',
	'domain_tables' => array_combine( $names = [ 'orders', 'order_items', 'products', 'product_variants', 'credits', 'coupons', 'coupon_usage', 'discounts', 'discount_usage' ], array_map( static fn ( string $name ): string => 'wp_ys_ec_' . $name, $names ) ),
	'consumer_tables' => [ 'settings' => 'wp_ys_ec_settings', 'invoices' => 'wp_ys_ec_invoices', 'options' => 'wp_options' ],
];
// 訂單換狀態時，YS CART 的事件先決定要做什麼，再交給供應商做；做不成（false）會重送。回傳每件事做成了沒有。
$event = static function ( string $old, string $new ) use ( $fence ): array|string|null {
	static $number = 0;
	wpdb::$tables['wp_ys_ec_orders'][78]['status'] = $new;
	( new ReflectionProperty( YSOrder::class, 'cache_by_id' ) )->setValue( null, [] );
	$db      = $GLOBALS['wpdb'];
	$failure = null;
	$intents = YSInvoiceManager::discover_order_status_invoice_intents_exact( (object) [ 'event_id' => '78:' . ++$number, 'order_id' => 78, 'old_status' => $old, 'new_status' => $new ], $db, $fence( $db ), $failure );
	if ( ! is_array( $intents ) ) {
		return $failure;
	}
	$done = [];
	foreach ( $intents as $intent ) {
		for ( $try = 0, $ok = false; ! $ok && $try < 12; ++$try ) {
			$worker          = new wpdb();
			$worker->owner   = str_repeat( 'b', 32 );
			$observer        = new wpdb();
			$observer->owner = str_repeat( 'c', 32 );
			$ok              = YSInvoiceManager::deliver_order_status_invoice_intent_exact( $db, $fence( $db ), $intent, $worker, $fence( $worker ), $observer, $fence( $observer ) );
		}
		$done[ $intent['action'] ] = $ok;
	}
	return $done;
};
$cron = static function ( callable $job ): void {
	$GLOBALS['smilepay_cron'] = true;
	$job();
	$GLOBALS['smilepay_cron'] = false;
};
$press    = static fn (): array => YSInvoiceManager::issue_for_order( 78, 'smilepay' );
$column   = static fn ( string $name ): array => array_values( array_column( wpdb::$tables['wp_ys_ec_invoices'], $name ) );
$sent     = static fn (): array => array_column( $GLOBALS['smilepay_sent'], 0 );
$can      = static fn (): bool => isset( YSInvoiceRegistry::get_enabled()['smilepay'] );
$switched = static fn (): string => YSEcommerce::$settings['ys_provider_ys_smilepay_enabled'] ?? '沒有存過';
$logs     = static fn (): array => array_values( array_filter( $GLOBALS['smilepay_log'], static fn ( array $log ): bool => str_contains( (string) $log[2], '更新' ) ) );
$since    = static fn (): mixed => get_option( SINCE );
$near     = static fn ( int $from ): bool => is_numeric( $since() ) && (int) $since() >= $from && (int) $since() <= time();
$html     = static function ( callable $page, array $query = [] ): string {
	$_GET = $query;
	ob_start();
	try {
		$page();
	} finally {
		$out  = (string) ob_get_clean();
		$_GET = [];
	}
	return $out;
};
$plain    = static fn ( string $markup ): string => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( $markup ), ENT_QUOTES, 'UTF-8' ) ) );
$note     = static fn (): string => $html( static fn () => do_action( 'ys_ec_admin_order_detail_main_after_amounts', YSOrder::find( 78 ), 78, [] ) );
$notices  = static fn ( string $page, array $query = [] ): string => $html( static fn () => do_action( 'admin_notices' ), [ 'page' => $page ] + $query );
$dom      = static function ( string $markup ): DOMXPath {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8"><body>' . $markup . '</body>' );
	return new DOMXPath( $doc );
};
$settings_page = static fn (): DOMXPath => $dom( $html( [ YSSmilePayAdmin::class, 'render' ] ) );
/** 設定頁某一欄下方的紅字。 */
$field_error   = static fn ( DOMXPath $x, string $key ): string => trim( (string) $x->evaluate( 'string(//div[contains(@class,"ysca-field")][.//*[@id="ys-ec-smilepay-' . $key . '"]]//*[@role="alert"])' ) );

$broken_text = '速買配的驗證碼解不開，請到速買配設定頁重新填寫。';
$blank_text  = '速買配還沒有填好：驗證碼（Verify_key），請到速買配設定頁填寫。';
$link        = '前往速買配設定';
$before_text = '這張訂單在更新外掛之前就付款，不會自動開立發票。要開的話，請到這張訂單按一次開立。';

// ── O：還沒有原位一行字的 YS CART 照舊用 WordPress 的提示框（這時提示元件還沒有載入）。──
$start( $core_on, $unreadable, '1' );
$check( 'O1 驗證碼解不開：提示框', true, str_contains( $notices( 'ys-ec-orders' ), 'notice notice-error' ) && str_contains( $notices( 'ys-ec-orders' ), '驗證碼無法解密' ) );
$check( 'O2 驗證碼解不開：訂單頁一行說明', $broken_text . ' ' . $link, $plain( $note() ) );
$start( $core_on, $unreadable, '0', '0' );
$check( 'O3 以前的設定頁開關是關的，供應商頁開著：照樣提示', true, str_contains( $notices( 'ys-ec-orders' ), '驗證碼無法解密' ) );
$start( $core_off, $unreadable, '1' );
$check( 'O4 供應商頁關著：不提示', '', $notices( 'ys-ec-orders' ) . $note() );

require_once $core . '/src/Admin/Partials/YSAdminNoticePartial.php';

// ── A：更新後第一個請求 ──
$start( $core_on, $filled, '1' );
$check( 'A1 兩邊都開、都填好：照舊能開立，不寫日誌，更新前付款的訂單也照舊', [ true, '1', [], '0' ], [ $can(), $switched(), $logs(), $since() ] );
$now = time();
$start( $core_on, $filled, '0' );
$check( 'A2 供應商頁開著、設定頁關著：改成停用，不能開立', [ false, '0', true ], [ $can(), $switched(), $near( $now ) ] );
$check( 'A3 日誌寫一筆', [ [ 'info', 'invoice', '更新速買配電子發票外掛後照舊不開立：設定頁原本是關閉的，已把供應商頁的速買配改成停用。', [ 'provider_id' => 'ys_smilepay' ] ] ], $logs() );
$request();
$request();
$check( 'A4 之後的請求不再改、不再寫', [ '0', 1 ], [ $switched(), count( $logs() ) ] );
$check( 'A5 以前的設定頁開關不動', '0', get_option( 'ys_ec_smilepay_enabled' ) );
$start( $core_on, $filled, null );
$check( 'A6 供應商頁開著、有設定但沒有設定頁開關那一筆：以前不會開立，改成停用', [ false, '0', 1 ], [ $can(), $switched(), count( $logs() ) ] );
$now = time();
$start( $core_off, $filled, '1' );
$check( 'A7 供應商頁關著、設定頁開著：維持停用，不寫日誌', [ false, '0', [], true ], [ $can(), $switched(), $logs(), $near( $now ) ] );
foreach ( [ '驗證碼解不開' => $unreadable, '驗證碼空白' => $blank ] as $name => $settings ) {
	$now = time();
	$start( $core_on, $settings, '1' );
	$check( "A8 兩邊都開、{$name}：不改成停用，不能開立，不寫日誌", [ false, '1', [], true ], [ $can(), $switched(), $logs(), $near( $now ) ] );
}
$now = time();
$start( $core_on, null, null );
$check( 'A9 供應商頁剛打開、還沒存過設定：不改成停用', [ false, '1', [], true ], [ $can(), $switched(), $logs(), $near( $now ) ] );
$start( [], null, null );
$check( 'A10 全新安裝：不能開立，不寫日誌，沒有更新前的訂單要擋', [ false, '沒有存過', [], '0' ], [ $can(), $switched(), $logs(), $since() ] );
$start( $core_off, $filled, '0' );
YSEcommerce::$settings = $core_on;
delete_option( SINCE );
YSEcommerce::$broken = true;
$request();
$check( 'A11 供應商頁的開關寫不進去：這次先不開立，也不記成處理過', [ false, '1', [], false ], [ $can(), $switched(), $logs(), $since() ] );
YSEcommerce::$broken = false;
$request();
$check( 'A12 下一次寫得進去就改成停用，日誌一筆', [ false, '0', 1 ], [ $can(), $switched(), count( $logs() ) ] );
// 供應商、舊的開關、發票功能、發票方式：判斷更新前有沒有在開發票時會看的四個設定，任何一個讀不到都一樣。
$keys = array_keys( $core_on );
foreach ( [ '四個設定' => $keys ] + array_combine( $keys, array_chunk( $keys, 1 ) ) as $key => $unread ) {
	foreach ( [ 'unread' => '讀不到', 'late' => '剛才讀不到、再讀一次讀得到' ] as $how => $name ) {
		$start( [], null, null, '0' );
		wpdb::$tables['wp_options'] = array_merge( wpdb::$tables['wp_options'], [ [ 'option_name' => 'ys_ec_smilepay_settings', 'option_value' => serialize( $filled ) ], [ 'option_name' => 'ys_ec_smilepay_enabled', 'option_value' => '0' ] ] );
		delete_option( SINCE );
		YSEcommerce::$settings = $core_on;
		YSEcommerce::$$how     = $unread;
		$request();
		$check( "A13 {$key} {$name}：這次不開立", false, $can() );
		// 「再讀一次讀得到」的，YS CART 同一個請求會呼叫登記程式兩輪，第二輪就照讀到的值處理。
		'late' === $how || $check( "A13 {$key} {$name}：不記成處理過，開關不動，不寫日誌", [ '1', [], false ], [ $switched(), $logs(), $since() ] );
		YSEcommerce::$$how = [];
		$request();
		$check( "A14 {$key} 下一次讀得到就改成停用，日誌一筆", [ false, '0', 1 ], [ $can(), $switched(), count( $logs() ) ] );
	}
}

// 設定頁另外存的開關、速買配設定：判斷時也會看，讀不到一樣先不整理。
$stored = static fn ( string $name ): mixed => array_column( wpdb::$tables['wp_options'], 'option_value', 'option_name' )[ $name ] ?? null;
foreach ( [ 'unread' => '讀不到', 'late' => '剛才讀不到、再讀一次讀得到' ] as $how => $name ) {
	foreach ( [ 'ys_ec_smilepay_enabled', 'ys_ec_smilepay_settings' ] as $option ) {
		$start( [], null, null, '0' );
		wpdb::$tables['wp_options'] = array_merge( wpdb::$tables['wp_options'], [ [ 'option_name' => 'ys_ec_smilepay_settings', 'option_value' => serialize( $filled ) ], [ 'option_name' => 'ys_ec_smilepay_enabled', 'option_value' => '0' ] ] );
		delete_option( SINCE );
		YSEcommerce::$settings         = $core_on;
		$GLOBALS[ 'smilepay_' . $how ] = [ $option ];
		$request();
		$check( "A15 {$option} {$name}：這次不開立", false, $can() );
		'late' === $how || $check( "A15 {$option} {$name}：不記成處理過，開關不動，不寫日誌", [ '1', [], null ], [ $switched(), $logs(), $stored( SINCE ) ] );
		$GLOBALS['smilepay_unread'] = [];
		$request();
		$check( "A16 {$option} 下一次讀得到就改成停用，日誌一筆（{$name}）", [ false, '0', 1 ], [ $can(), $switched(), count( $logs() ) ] );
	}
	foreach ( [ '0' => '以前的設定頁開關是關的', '1' => '以前的設定頁開關是開的' ] as $old => $which ) {
		$start( $core_on, $filled, (string) $old, (string) UPDATED );
		$GLOBALS[ 'smilepay_' . $how ] = [ SINCE ];
		$request();
		$check( "A17 整理過之後，更新的時間{$name}（{$which}）：時間和開關不動，不寫日誌", [ (string) UPDATED, '1', [] ], [ $stored( SINCE ), $switched(), $logs() ] );
		'late' === $how || $check( "A17 整理過之後，更新的時間{$name}（{$which}）：這次先不開立", false, $can() );
		$GLOBALS['smilepay_unread'] = [];
		$request();
		$check( "A18 下一次讀得到：照常能開立，時間還是原來的（{$name}，{$which}）", [ true, (string) UPDATED ], [ $can(), $stored( SINCE ) ] );
	}
	$start( $core_on, $filled, '1', (string) UPDATED );
	YSEcommerce::$$how = array_keys( $core_on );
	$request();
	$check( "A19 整理過之後，供應商頁的開關{$name}：更新的時間不動", (string) UPDATED, $stored( SINCE ) );
	'late' === $how || $check( "A19 整理過之後，供應商頁的開關{$name}：這次先不開立", false, $can() );
}

// ── B：更新以後只看供應商頁 ──
$start( $core_on, $filled, '0' );
YSEcommerce::$settings['ys_provider_ys_smilepay_enabled'] = '1';
$request();
$check( 'B1 店家之後在供應商頁打開：能開立，不再被改回停用', [ true, '1' ], [ $can(), $switched() ] );
YSEcommerce::$settings['ys_provider_ys_smilepay_enabled'] = '0';
$request();
$check( 'B2 在供應商頁關閉：不能開立', false, $can() );
$start( $core_off, $filled, '1', '0' );
$check( 'B3 供應商頁關著，以前的設定頁開關是開的：不能開立', false, $can() );

// ── C：更新前付款的訂單 ──
$early = [ 'paid_at' => '2026-12-22 11:59:59' ];
$start( $core_on, $filled, '1', (string) UPDATED, $early );
$check( 'C1 更新前付款、更新後才處理到付款：不送，不留發票紀錄', [ [ 'issue' => true ], [], [] ], [ $event( 'pending', 'processing' ), $sent(), $column( 'status' ) ] );
$check( 'C2 更新前付款、更新後才完成：不送，不留發票紀錄', [ [ 'issue' => true ], [], [] ], [ $event( 'processing', 'completed' ), $sent(), $column( 'status' ) ] );
$check( 'C3 訂單頁用灰字說明', [ $before_text, false ], [ $plain( $note() ), str_contains( $note(), 'role="alert"' ) ] );
$cron( static fn () => YSInvoiceCron::run_auto_issue( 78 ) );
$check( 'C4 延後幾天開立的排程也不送，不留發票紀錄', [ [], [] ], [ $sent(), $column( 'status' ) ] );
$check( 'C5 店家自己按：開立，說明消失', [ true, [ 'SPEinvoice_Storage.asp' ], [ 'issued' ], '' ], [ $press()['success'], $sent(), $column( 'status' ), $note() ] );
$start( $core_on, $filled, '1', (string) UPDATED, [ 'paid_at' => '2026-12-22 12:00:00' ] );
$check( 'C6 更新那一秒付款：自動開立', [ '', [ 'issue' => true ], [ 'issued' ] ], [ $note(), $event( 'pending', 'processing' ), $column( 'status' ) ] );
$start( $core_on, $filled, '1', (string) UPDATED );
$cron( static fn () => YSInvoiceCron::run_auto_issue( 78 ) );
$check( 'C7 更新後付款，延後開立的排程照常送', [ 'issued' ], $column( 'status' ) );
$start( $core_on, $filled, '1', '0', $early );
$check( 'C8 更新當下就在開發票的：更新前付款的照常自動開立', [ '', [ 'issue' => true ], [ 'issued' ] ], [ $note(), $event( 'pending', 'processing' ), $column( 'status' ) ] );
$start( $core_on, $filled, '1', '0', $early );
$cron( static fn () => YSInvoiceCron::run_auto_issue( 78 ) );
$check( 'C9 更新當下就在開發票的：延後開立的排程也照常', [ 'issued' ], $column( 'status' ) );
$start( $core_on, $filled, '1', (string) UPDATED, [ 'paid_at' => null ] );
$check( 'C10 沒有付款時間、更新前成立：不送', [ [ 'issue' => true ], [] ], [ $event( 'pending', 'processing' ), $sent() ] );
$start( $core_on, $filled, '1', (string) UPDATED, [ 'paid_at' => null, 'created_at' => '2026-12-22 12:10:00' ] );
$check( 'C11 沒有付款時間、更新後成立：自動開立', [ 'issued' ], [ $event( 'pending', 'processing' ), $column( 'status' ) ][1] );

// 每小時的排程會重試失敗的發票。
$failed = static function ( string $created_at ): int {
	$GLOBALS['wpdb']->insert( 'wp_ys_ec_invoices', [ 'order_id' => 78, 'provider' => 'smilepay', 'invoice_number' => null, 'status' => 'failed', 'raw_response' => '{"Status":"-10021"}', 'error_message' => '速買配拒絕', 'retry_count' => 0, 'total_amount' => '500.00', 'created_at' => $created_at ] );
	return $GLOBALS['wpdb']->insert_id;
};
$start( $core_on, $filled, '1', (string) UPDATED, $early );
$id = $failed( '2026-12-21 10:00:00' );
$cron( static fn () => YSInvoiceManager::retry_failed( $id ) );
$check( 'C12 更新前就失敗的發票：排程不重送，原本的紀錄留著，不多一筆', [ [], [ 'failed' ], [ '速買配拒絕' ] ], [ $sent(), $column( 'status' ), $column( 'error_message' ) ] );
$check( 'C13 店家自己按重試：開立', [ true, [ 'failed', 'issued' ] ], [ YSInvoiceManager::retry_failed( $id )['success'], $column( 'status' ) ] );
$start( $core_on, $filled, '1', (string) UPDATED, $early );
$id = $failed( '2026-12-22 12:40:00' );
$cron( static fn () => YSInvoiceManager::retry_failed( $id ) );
$check( 'C14 店家更新後自己按過、那次沒有成功的：排程照舊重試', [ 'failed', 'issued' ], $column( 'status' ) );
$start( $core_on, $filled, '1', (string) UPDATED, [] );
$id = $failed( '2026-12-21 10:00:00' );
$cron( static fn () => YSInvoiceManager::retry_failed( $id ) );
$check( 'C15 更新後付款的訂單：排程照舊重試', [ 'failed', 'issued' ], $column( 'status' ) );

// 直接問供應商：讀不到要看的資料時不送，之後可以再試。
$pending = [ 'order_id' => 78, 'provider' => 'smilepay', 'invoice_number' => null, 'status' => 'pending', 'raw_response' => '', 'error_message' => null, 'retry_count' => 0, 'created_at' => '2026-12-22 13:00:00' ];
$direct  = static fn (): mixed => YSInvoiceRegistry::get( 'smilepay' )->issue_invoice_effect_exact( [ 'order_id' => 78, 'total_amount' => 500, 'items' => [ [ 'name' => '商品', 'qty' => 1, 'amount' => 500 ] ] ], $GLOBALS['wpdb'], $fence( $GLOBALS['wpdb'] ) )['dispatch_outcome'];
$start( $core_on, $filled, '1', (string) UPDATED );
$GLOBALS['wpdb']->insert( 'wp_ys_ec_invoices', $pending );
wpdb::$broken_table = 'wp_ys_ec_orders';
$first              = $direct();
wpdb::$broken_table = '';
delete_option( SINCE );
$second = $direct();
add_option( SINCE, (string) UPDATED );
$check( 'C16 讀不到訂單、讀不到更新時間：不送；讀得到就送', [ 'not_attempted', 'not_attempted', 'confirmed', [ 'SPEinvoice_Storage.asp' ] ], [ $first, $second, $direct(), $sent() ] );

foreach ( [
	'發票設定是手動開立' => [ $early, [ 'mode' => 'manual' ] ],
	'訂單已取消'         => [ $early + [ 'status' => 'cancelled' ], [] ],
	'還沒付款'           => [ [ 'paid_at' => null, 'status' => 'pending' ], [] ],
	'0 元訂單'           => [ $early + [ 'total' => '0.00' ], [] ],
	'外幣訂單'           => [ $early + [ 'currency' => 'USD' ], [] ],
	'已標記手動開立'     => [ $early + [ 'payment_detail' => json_encode( [ YSInvoiceManualIssueMark::META_KEY => [ 'user_id' => 1, 'at' => '2026-12-22 12:20:00' ] ] ) ], [] ],
	'更新後付款'         => [ [], [] ],
] as $name => [ $order, $invoice ] ) {
	$start( $core_on, $filled, '1', (string) UPDATED, $order, $invoice );
	$check( "C17 {$name}：沒有灰字說明", '', $note() );
}

// ── D：解不開、必填空白 ──
foreach ( [ '解不開' => [ $unreadable, $broken_text, '存著的驗證碼用網站目前的加密金鑰解不開，目前不會用速買配開立發票。請重新輸入驗證碼後儲存。' ], '空白' => [ $blank, $blank_text, '還沒有填寫，目前不會用速買配開立發票。' ] ] as $name => [ $settings, $text, $field ] ) {
	$start( $core_on, $settings, '1' );
	foreach ( [ 'ys-cart' => '總覽', 'ys-ec-invoice-settings' => '發票設定', 'ys-ec-invoice-providers' => '發票供應商頁' ] as $page => $title ) {
		$x = $dom( $notices( $page ) );
		$check( "D1 驗證碼{$name}：{$title}一行紅字加連結", [ 1, $text . ' ' . $link, 'https://shop.example.test/wp-admin/admin.php?page=ys-provider-smilepay', 'page', 0 ], [
			$x->query( '//*[@role="alert"]' )->length, trim( (string) $x->evaluate( 'string(//*[@role="alert"])' ) ), $x->evaluate( 'string(//*[@role="alert"]//a/@href)' ),
			$x->evaluate( 'string(//*[@role="alert"]/@data-ys-notice-placement)' ), $x->query( '//*[contains(@class,"notice-error")]' )->length,
		] );
	}
	$check( "D2 驗證碼{$name}：其他後台頁和設定頁不放", '', $notices( 'ys-ec-products' ) . $notices( 'ys-provider-smilepay' ) . $notices( '' ) );
	$check( "D3 驗證碼{$name}：設定頁寫在驗證碼欄下方，帳號欄沒有", [ $field, '' ], [ $field_error( $x = $settings_page(), 'verify_key' ), $field_error( $x, 'grvc' ) ] );
	$x = $dom( $note() );
	$check( "D4 驗證碼{$name}：訂單頁一行紅字加連結", [ $text . ' ' . $link, 'https://shop.example.test/wp-admin/admin.php?page=ys-provider-smilepay' ], [ trim( (string) $x->evaluate( 'string(//*[@role="alert"])' ) ), $x->evaluate( 'string(//a/@href)' ) ] );
	$start( $core_off, $settings, '1' );
	$check( "D5 驗證碼{$name}、速買配停用：都不寫", '', $notices( 'ys-cart' ) . $note() );
}
$start( $core_on, [], '1' );
$x = $settings_page();
$check( 'D6 帳號和驗證碼都空白：兩欄都寫，總覽一起列', [ '還沒有填寫，目前不會用速買配開立發票。', '還沒有填寫，目前不會用速買配開立發票。', '速買配還沒有填好：SmilePay 電子發票帳號（Grvc）、驗證碼（Verify_key），請到速買配設定頁填寫。 ' . $link ], [ $field_error( $x, 'grvc' ), $field_error( $x, 'verify_key' ), $plain( $notices( 'ys-cart' ) ) ] );
$start( $core_on, $filled, '1' );
$x = $settings_page();
$check( 'D7 都填好：哪裡都沒有紅字', [ '', '', '', '' ], [ $notices( 'ys-cart' ), $note(), $field_error( $x, 'grvc' ), $field_error( $x, 'verify_key' ) ] );
foreach ( [
	'訂單已取消'     => [ 'status' => 'cancelled' ],
	'0 元訂單'       => [ 'total' => '0.00' ],
	'外幣訂單'       => [ 'currency' => 'USD' ],
	'已標記手動開立' => [ 'payment_detail' => json_encode( [ YSInvoiceManualIssueMark::META_KEY => [ 'user_id' => 1, 'at' => '2026-12-22 12:20:00' ] ] ) ],
] as $name => $order ) {
	$start( $core_on, $unreadable, '1', null, $order );
	$check( "D8 {$name}：訂單頁不寫", '', $note() );
}
foreach ( [ 'issued' => false, 'pending' => false, 'voided' => false, 'failed' => true ] as $status => $shown ) {
	$start( $core_on, $unreadable, '1' );
	$GLOBALS['wpdb']->insert( 'wp_ys_ec_invoices', [ 'status' => $status ] + $pending );
	$check( "D9 已經有一筆 {$status} 的發票：訂單頁" . ( $shown ? '寫' : '不寫' ), $shown, '' !== $note() );
}
// 店家另外有一家能開立的發票供應商。
$other = new class() extends \YangSheep\SmilePayEInvoice\Providers\YSSmilePayInvoiceProvider {
	public function get_id(): string { return 'other'; }
	public function is_enabled(): bool { return true; }
};
foreach ( [ 'other' => false, '' => false, 'smilepay' => true ] as $active => $shown ) {
	$start( $core_on, $unreadable, '1', null, [], [ 'active_provider' => $active ] );
	YSInvoiceRegistry::register( $other );
	$check( 'D10 另一家能開立，發票設定選的是「' . $active . '」：訂單頁' . ( $shown ? '寫' : '不寫' ), $shown, '' !== $note() );
}
$start( $core_on, $unreadable, '1', (string) UPDATED, $early );
$check( 'D11 更新前付款、驗證碼又解不開：只寫紅字那一句', $broken_text . ' ' . $link, $plain( $note() ) );

// ── E：設定頁寫現在是開還是關 ──
$start( $core_on, $filled, '1' );
$state = static fn ( DOMXPath $x ): array => [ trim( (string) $x->evaluate( 'string(//p[@id="ys-ec-smilepay-enabled-hint"])' ) ), $x->evaluate( 'string(//input[@id="ys-ec-smilepay-enabled"]/@aria-describedby)' ), $x->query( '//input[@id="ys-ec-smilepay-enabled" and @checked]' )->length ];
$check( 'E1 啟用中', [ '目前已啟用，和「電子發票供應商」頁是同一個開關。', 'ys-ec-smilepay-enabled-hint', 1 ], $state( $settings_page() ) );
$start( $core_off, $filled, '1' );
$check( 'E2 停用中：說明要去哪裡開', [ '目前已停用。要啟用請到「電子發票供應商」頁打開。', 'ys-ec-smilepay-enabled-hint', 0 ], $state( $settings_page() ) );
$save = static function ( bool $on ): string {
	$_POST = ( $on ? [ 'ys_ec_smilepay_enabled' => '1' ] : [] ) + [ 'grvc' => 'SEI1000034', 'verify_key' => 'DEMO-KEY-1234', 'sandbox' => '1' ];
	try {
		YSSmilePayAdmin::handle_save();
	} catch ( SmilePayRedirect $redirect ) {
		return (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY );
	} finally {
		$_POST = [];
	}
	return '';
};
$start( $core_on, $filled, '1' );
$check( 'E3 設定頁關閉並儲存：停用，回到供應商頁（停用後沒有設定頁）', [ 'page=ys-ec-invoice-providers&ys_ec_smilepay_disabled=1', '0' ], [ $save( false ), $switched() ] );
$request();
$markup = $notices( 'ys-ec-invoice-providers', [ 'ys_ec_smilepay_disabled' => '1' ] );
$check( 'E4 供應商頁說已停用，用右下通知', [ '速買配設定已儲存，速買配已停用。', true, '' ], [ $plain( $markup ), str_contains( $markup, 'data-ysca-operation-feedback="success"' ), $notices( 'ys-ec-products', [ 'ys_ec_smilepay_disabled' => '1' ] ) ] );
$check( 'E5 設定頁打開並儲存：啟用，留在設定頁', [ 'page=ys-provider-smilepay&ys_ec_smilepay_saved=1', '1' ], [ $save( true ), $switched() ] );
YSEcommerce::$broken = true;
$check( 'E6 關閉時寫不進去：留在設定頁說沒有存成', [ 'page=ys-provider-smilepay&ys_ec_smilepay_save_failed=1', '1' ], [ $save( false ), $switched() ] );

// ── F：更新時被改成停用的店 ──
$off_text  = '更新時依設定頁的開關改成停用；要繼續開發票，請在這裡打開。';
$row       = static fn (): array => array_column( (array) apply_filters( 'ys_ec_invoice_providers', [ 'other' => [ 'description' => '別家的說明' ], 'ys_smilepay' => [ 'description' => '速買配的說明' ] ] ), 'description' );
$old_row   = static fn (): string => (string) apply_filters( 'ys_ec_providers', [ 'ys_smilepay' => [ 'description' => '速買配的說明' ] ] )['ys_smilepay']['description'];
$hint      = static fn (): string => $state( $settings_page() )[0];
$plain_off = '目前已停用。要啟用請到「電子發票供應商」頁打開。';
// 3.0.6 起供應商頁一家一列，說明收在名稱旁的問號，看不到；另外在頁面上寫一行。
$listed    = version_compare( YS_ECOMMERCE_VERSION, '3.0.6', '>=' );
$page_line = static fn ( string $page = 'ys-ec-invoice-providers' ): string => $plain( $notices( $page ) );
$gone      = [ [ '別家的說明', '速買配的說明' ], '' ];
$start( $core_on, $filled, '0' );
$check( 'F1 供應商那一列寫這一句，別家的不動', [ [ '別家的說明', $off_text ], $off_text ], [ $row(), $old_row() ] );
$check( 'F2 供應商頁上看得到這一句', $listed ? '速買配：' . $off_text : '', $page_line() );
$x = $dom( $notices( 'ys-ec-invoice-providers' ) );
$check( 'F3 是頁面上的一行灰字，不是提示框，也不是紅字', $listed ? [ 1, 0, 0 ] : [ 0, 0, 0 ], [ $x->query( '//*[@data-ys-notice-placement="page"]' )->length, $x->query( '//*[@role="alert"]' )->length, $x->query( '//*[contains(concat(" ",@class," ")," notice ")]' )->length ] );
$check( 'F4 其他後台頁不寫', '', $page_line( 'ys-cart' ) . $page_line( 'ys-ec-invoice-settings' ) . $page_line( 'ys-ec-orders' ) . $note() );
$check( 'F5 設定頁的開關下方寫這一句', $off_text, $hint() );
$request();
$request();
$check( 'F6 之後的請求還在', [ [ '別家的說明', $off_text ], $off_text ], [ $row(), $hint() ] );
YSEcommerce::$settings['ys_provider_ys_smilepay_enabled'] = '1';
$request();
$check( 'F7 店家在供應商頁打開後：不再寫', $gone, [ $row(), $page_line() ] );
YSEcommerce::$settings['ys_provider_ys_smilepay_enabled'] = '0';
$request();
$check( 'F8 之後自己又關掉：也不再寫', [ ...$gone, $plain_off ], [ $row(), $page_line(), $hint() ] );
foreach ( [ '關著' => false, '開著' => true ] as $name => $on ) {
	$start( $core_on, $filled, '0' );
	$save( $on );
	$check( "F9 在設定頁{$name}按過儲存：不再寫", $gone, [ $row(), $page_line() ] );
	YSEcommerce::$settings['ys_provider_ys_smilepay_enabled'] = '0';
	$request();
	$check( "F10 在設定頁{$name}按過儲存、之後停用：也不再寫", [ ...$gone, $plain_off ], [ $row(), $page_line(), $hint() ] );
}
$start( $core_on, $filled, '0' );
YSEcommerce::$broken = true;
$save( true );
YSEcommerce::$broken = false;
$request();
$check( 'F11 儲存時開關寫不進去：還是停用，那一句還在', [ [ '別家的說明', $off_text ], $off_text ], [ $row(), $hint() ] );
foreach ( [ '更新前就停用' => [ $core_off, $filled, '1' ], '兩邊都開著' => [ $core_on, $filled, '1' ], '全新安裝' => [ [], null, null ] ] as $name => $shop ) {
	$start( ...$shop );
	$check( "F12 {$name}：不寫", $gone, [ $row(), $page_line() ] );
}
$check( 'F13 供應商清單被別的外掛改成不是陣列：不動它', null, apply_filters( 'ys_ec_invoice_providers', null ) );

echo "RESULT {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
