<?php
/**
 * 啟用了卻不能開立時，在 YS CART 的後台頁面與訂單頁寫清楚原因。設定頁自己寫在欄位下方（YSSmilePayAdmin）。
 *
 * @package YangSheep\SmilePayEInvoice\Admin
 * @since   1.0.11
 */

namespace YangSheep\SmilePayEInvoice\Admin;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
use YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark;
use YangSheep\Ecommerce\Invoice\YSInvoiceRegistry;
use YangSheep\Ecommerce\Models\YSInvoice;
use YangSheep\SmilePayEInvoice\Providers\YSSmilePayInvoiceProvider;
use YangSheep\SmilePayEInvoice\Support\YSSmilePayUpdateCutover;
use YangSheep\SmilePayEInvoice\YSSmilePayPlugin;

final class YSSmilePayNotices {

	/** 總覽、發票設定、電子發票供應商。 */
	private const PAGES = [ 'ys-cart', 'ys-ec-invoice-settings', 'ys-ec-invoice-providers' ];

	/** YS CART 有原位一行字時為真；沒有的版本沿用 WordPress 的提示框。 */
	public static function has_line(): bool {
		return method_exists( YSAdminNoticePartial::class, 'line' );
	}

	/** 啟用了卻不能開立的原因；停用或沒有問題時是空字串。 */
	public static function problem(): string {
		if ( ! YSSmilePayPlugin::is_enabled() ) {
			return '';
		}

		$provider = new YSSmilePayInvoiceProvider();
		if ( $provider->verify_key_needs_reentry() ) {
			return __( '速買配的驗證碼解不開，請到速買配設定頁重新填寫。', 'ys-cart-smilepay-einvoice' );
		}

		$missing = $provider->missing_fields();
		/* translators: %s: 欄位名稱，用頓號隔開。 */
		return [] === $missing ? '' : sprintf( __( '速買配還沒有填好：%s，請到速買配設定頁填寫。', 'ys-cart-smilepay-einvoice' ), implode( '、', $missing ) );
	}

	public static function render_page_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定要不要顯示說明。
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( in_array( $page, self::PAGES, true ) ) {
			self::render_problem( self::problem(), [ 'data-ys-notice-placement' => 'page' ] );
		}

		// 3.0.6 起供應商頁一家一列，說明收在名稱旁的問號裡，所以在頁面上再寫一行。
		$turned_off = 'ys-ec-invoice-providers' === $page && version_compare( YS_ECOMMERCE_VERSION, '3.0.6', '>=' ) ? YSSmilePayUpdateCutover::turned_off_note() : '';
		if ( '' !== $turned_off ) {
			/* translators: %s: 改成停用的原因。 */
			self::render_line( [ 'text' => sprintf( __( '速買配：%s', 'ys-cart-smilepay-einvoice' ), $turned_off ), 'tone' => 'muted', 'attrs' => [ 'data-ys-notice-placement' => 'page' ] ] );
		}
	}

	/** 供應商頁速買配那一列的說明：更新時被改成停用、店家還沒有決定之前，換成原因。 */
	public static function describe_turned_off( $providers ) {
		$turned_off = is_array( $providers ) && isset( $providers['ys_smilepay'] ) ? YSSmilePayUpdateCutover::turned_off_note() : '';
		if ( '' !== $turned_off ) {
			$providers['ys_smilepay']['description'] = $turned_off;
		}

		return $providers;
	}

	/** 訂單頁：說明速買配為什麼不能開立，或這張訂單為什麼沒有自動開立。已經有發票、或本來就不開立的訂單不寫。 */
	public static function render_order_note( $order, $order_id ): void {
		$order_id = (int) $order_id;
		if ( ! is_object( $order )
			|| (float) ( $order->total ?? 0 ) <= 0
			|| 'TWD' !== strtoupper( ( $order->currency ?? '' ) ?: 'TWD' )
			|| ( is_callable( [ YSInvoiceManager::class, 'order_status_allows_invoice_issue' ] ) && ! YSInvoiceManager::order_status_allows_invoice_issue( $order->status ?? null ) )
			|| ( class_exists( YSInvoiceManualIssueMark::class ) && YSInvoiceManualIssueMark::is_marked( $order ) )
			|| [] !== array_diff( array_column( YSInvoice::find_by_order( $order_id ), 'status' ), [ 'failed' ] ) ) {
			return;
		}

		$settings = (array) get_option( 'ys_ec_invoice_settings', [] );
		$active   = YSInvoiceRegistry::get_active_for_order( $order_id );
		$problem  = self::problem();
		if ( '' !== $problem ) {
			// 店家選了別家、而且那一家能開立時，和這張訂單無關。
			if ( null === $active || YSSmilePayInvoiceProvider::ID === ( $settings['active_provider'] ?? '' ) ) {
				self::render_problem( $problem );
			}
			return;
		}

		$since = (int) get_option( YSSmilePayUpdateCutover::OPTION_SINCE, 0 );
		if ( $since > 0
			&& 'auto' === ( $settings['mode'] ?? '' )
			&& $active instanceof YSSmilePayInvoiceProvider
			&& in_array( $order->status ?? '', [ 'processing', 'awaiting_ship', 'shipped', 'completed' ], true )
			&& YSSmilePayUpdateCutover::paid_before( $order, $since ) ) {
			self::render_line( [ 'text' => YSSmilePayUpdateCutover::PAID_BEFORE_UPDATE, 'tone' => 'muted' ] );
		}
	}

	/** @param array<string,string> $attrs */
	private static function render_problem( string $problem, array $attrs = [] ): void {
		if ( '' === $problem ) {
			return;
		}

		self::render_line( [
			'text'  => $problem,
			'tone'  => 'danger',
			'link'  => [ 'text' => __( '前往速買配設定', 'ys-cart-smilepay-einvoice' ), 'href' => admin_url( 'admin.php?page=' . YSSmilePayAdmin::MENU_SLUG ) ],
			'attrs' => $attrs,
		] );
	}

	/** @param array<string,mixed> $line */
	private static function render_line( array $line ): void {
		if ( self::has_line() ) {
			YSAdminNoticePartial::line( $line );
			return;
		}

		printf(
			'<p class="%s"%s>%s%s</p>',
			'danger' === $line['tone'] ? 'ysca-field__error' : 'description',
			'danger' === $line['tone'] ? ' role="alert"' : '',
			esc_html( $line['text'] ),
			isset( $line['link'] ) ? ' <a href="' . esc_url( $line['link']['href'] ) . '">' . esc_html( $line['link']['text'] ) . '</a>' : ''
		);
	}
}
