<?php
/**
 * SmilePay must participate in Core 2.60+ exact invoice delivery without
 * falling back to ambient WordPress state or collapsing uncertain HTTP results.
 */
declare(strict_types=1);

namespace {
	define('ABSPATH', __DIR__ . '/');
	define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
	define('YS_SMILEPAY_VERSION', '1.0.8');

	$GLOBALS['v109_http'] = [];
	$GLOBALS['v109_http_response'] = [
		'code' => 200,
		'body' => '<SmilePayEinvoice><Status>0</Status><InvoiceNumber>AB12345678</InvoiceNumber><RandomNumber>1234</RandomNumber><Desc></Desc></SmilePayEinvoice>',
	];

	function wp_remote_post(string $url, array $args): array {
		$GLOBALS['v109_http'][] = [$url, $args];
		return $GLOBALS['v109_http_response'];
	}
	function wp_remote_retrieve_response_code(array $response): int { return (int) $response['code']; }
	function wp_remote_retrieve_body(array $response): string { return (string) $response['body']; }
	function wp_remote_retrieve_header(array $response, string $name): string { return ''; }
	function is_wp_error(mixed $value): bool { return false; }
	function get_option(string $key, mixed $default = false): mixed { throw new \RuntimeException('ambient option read'); }
	function wp_generate_uuid4(): string { throw new \RuntimeException('ambient UUID fallback'); }
	function wp_json_encode(mixed $value): string|false { return json_encode($value); }
	function __($text, $domain = null): string { return (string) $text; }
}

namespace YangSheep\Ecommerce\Invoice {
	interface YSInvoiceProviderInterface {}
	interface YSInvoiceExactEffectProviderInterface {
		public const DISPATCH_NOT_ATTEMPTED = 'not_attempted';
		public const DISPATCH_CONFIRMED = 'confirmed';
		public const DISPATCH_INDETERMINATE = 'indeterminate_after_dispatch';
		public function issue_invoice_effect_exact(array $invoice_data, object $db, array $session_fence): array;
		public function void_invoice_effect_exact(string $invoice_number, string $reason, object $db, array $session_fence): array;
	}
}

namespace YangSheep\Ecommerce\Services\Checkout {
	final class YSCheckoutTransactionFence {
		public static bool $matches = true;
		public static array $rows = [];
		public static function values(?array $fence): ?array { return ['1', 'test', str_repeat('a', 32)]; }
		public static function session_matches(object $db, array $fence, bool $slot = true): bool { return self::$matches; }
		public static function read_one(object $db, string $table, array $where, array $fence): object|false|null {
			$key = isset($where['option_name']) ? 'option' : (isset($where['invoice_number']) ? 'issued' : 'pending');
			return self::$rows[$key] ?? null;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function info(...$args): void {}
		public static function warning(...$args): void {}
		public static function error(...$args): void {}
	}
}

namespace {
	require dirname(__DIR__, 2) . '/src/Api/YSSmilePayApiResponse.php';
	require dirname(__DIR__, 2) . '/src/Api/YSSmilePayApiClient.php';
	require dirname(__DIR__, 2) . '/src/Support/YSSmilePayErrorCodes.php';
	require dirname(__DIR__, 2) . '/src/Support/YSSmilePayUpdateCutover.php';
	require dirname(__DIR__, 2) . '/src/Providers/YSSmilePayInvoiceProvider.php';

	use YangSheep\Ecommerce\Invoice\YSInvoiceExactEffectProviderInterface;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;
	use YangSheep\SmilePayEInvoice\Providers\YSSmilePayInvoiceProvider;

	$pass = 0; $fail = 0;
	$check = static function(string $name, bool $ok) use (&$pass, &$fail): void {
		$ok ? ++$pass : ++$fail;
		echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	};

	$settings = serialize([
		'grvc' => 'TEST-GRVC', 'verify_key' => 'plain-test-key', 'sandbox' => '1',
		'pos_system_id' => 'YSCART',
	]);
	YSCheckoutTransactionFence::$rows = [
		'option' => (object) ['option_value' => $settings],
		'pending' => (object) ['id' => '91', 'order_id' => '42', 'provider' => 'smilepay', 'status' => 'pending'],
		'issued' => (object) ['invoice_number' => 'AB12345678', 'issued_at' => '2026-09-10 12:30:00', 'provider' => 'smilepay'],
	];
	$db = (object) ['prefix' => 'wp_'];
	$fence = [
		'table_prefix' => 'wp_',
		'domain_tables' => array_fill_keys(['orders','order_items','products','product_variants','credits','coupons','coupon_usage','discounts','discount_usage'], ''),
		'consumer_tables' => [
			'settings'=>'wp_ys_ec_settings','customers'=>'wp_ys_ec_customers','member_tiers'=>'wp_ys_ec_member_tiers',
			'member_tier_logs'=>'wp_ys_ec_member_tier_logs','referrals'=>'wp_ys_ec_referrals','email_templates'=>'wp_ys_ec_email_templates',
			'email_logs'=>'wp_ys_ec_email_logs','invoices'=>'wp_ys_ec_invoices','options'=>'wp_options',
		],
	];
	$invoice = [
		'order_id'=>42, 'order_number'=>'EC42', 'buyer_type'=>'personal', 'buyer_name'=>'測試', 'buyer_email'=>'test@example.invalid',
		'buyer_tax_id'=>'', 'carrier_type'=>'', 'carrier_id'=>'', 'donate_code'=>'', 'total_amount'=>100.0, 'tax_amount'=>0.0,
		'items'=>[['name'=>'商品','qty'=>1,'unit_price'=>100.0,'amount'=>100.0,'line_total'=>100.0,'source'=>['kind'=>'order_item','order_item_id'=>7,'product_id'=>8,'variant_id'=>null,'tax_type'=>'1']]],
		'print_mark'=>'N',
	];

	$provider = new YSSmilePayInvoiceProvider();
	$check('provider declares exact-effect capability', $provider instanceof YSInvoiceExactEffectProviderInterface);
	$issued = $provider->issue_invoice_effect_exact($invoice, $db, $fence);
	$check('confirmed issue has Core envelope', 'confirmed' === ($issued['dispatch_outcome'] ?? null) && true === ($issued['result']['success'] ?? null));
	$check('exact pending row owns data_id', str_contains((string)($GLOBALS['v109_http'][0][1]['body']['data_id'] ?? ''), '-91'));

	$GLOBALS['v109_http_response'] = [
		'code' => 200,
		'body' => '<SmilePayEinvoice><Status>-10021</Status><Desc>rejected</Desc></SmilePayEinvoice>',
	];
	$rejected = $provider->issue_invoice_effect_exact($invoice, $db, $fence);
	$check('application rejection is confirmed failure', 'confirmed' === ($rejected['dispatch_outcome'] ?? null) && false === ($rejected['result']['success'] ?? null));

	$GLOBALS['v109_http_response'] = [
		'code' => 200,
		'body' => '<SmilePayEinvoice><Status>0</Status><Desc></Desc></SmilePayEinvoice>',
	];
	$voided = $provider->void_invoice_effect_exact('AB12345678', '測試作廢', $db, $fence);
	$check('confirmed void has Core envelope and exact date',
		'confirmed' === ($voided['dispatch_outcome'] ?? null)
		&& true === ($voided['result']['success'] ?? null)
		&& '2026/09/10' === ($GLOBALS['v109_http'][2][1]['body']['InvoiceDate'] ?? null)
	);

	$GLOBALS['v109_http_response'] = ['code'=>503, 'body'=>''];
	$uncertain = $provider->issue_invoice_effect_exact($invoice, $db, $fence);
	$check('HTTP non-200 remains indeterminate', ['dispatch_outcome'=>'indeterminate_after_dispatch'] === $uncertain);

	YSCheckoutTransactionFence::$matches = false;
	$count = count($GLOBALS['v109_http']);
	$refused = $provider->issue_invoice_effect_exact($invoice, $db, $fence);
	$check('fence refusal is not attempted', ['dispatch_outcome'=>'not_attempted'] === $refused && $count === count($GLOBALS['v109_http']));

	echo "RESULT: $pass pass / $fail fail\n";
	exit($fail > 0 ? 1 : 0);
}
