<?php
/**
 * 更新到 1.0.11 時的一次性整理：啟用與否改成只看 YS CART 供應商頁的開關，並照更新前實際上有沒有在開發票的狀態走。
 *
 * 1.0.10 以前還要看設定頁另外存的一份開關（ys_ec_smilepay_enabled），兩邊不同時畫面寫啟用卻不會開立。
 *
 * @package YangSheep\SmilePayEInvoice\Support
 * @since   1.0.11
 */

namespace YangSheep\SmilePayEInvoice\Support;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Models\YSInvoice;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\SmilePayEInvoice\Providers\YSSmilePayInvoiceProvider;
use YangSheep\SmilePayEInvoice\YSSmilePayPlugin;

final class YSSmilePayUpdateCutover {

	/**
	 * 整理過的記號，也是更新的時間（時間戳）：這之前付款的訂單不自動開立。
	 * 更新當下就在開發票、或從來沒有用過的是 0，沒有訂單要擋。
	 */
	public const OPTION_SINCE = 'ys_ec_smilepay_auto_since';

	/** '1' 是更新時把供應商頁的速買配改成停用，店家還沒有打開或按過儲存；其他是 '0'。 */
	private const OPTION_TURNED_OFF = 'ys_ec_smilepay_update_turned_off';

	public const PAID_BEFORE_UPDATE = '這張訂單在更新外掛之前就付款，不會自動開立發票。要開的話，請到這張訂單按一次開立。';

	/** 決定不送出時，寫在回應內容的記號。 */
	private const NOT_SENT = [ 'smilepay' => 'not_sent' ];

	/**
	 * 更新後的第一個請求整理一次。
	 *
	 * @param bool $invoice_enabled YS CART 現在讓不讓速買配開發票（供應商和發票功能都開著）。
	 * @return bool false 是設定讀不到，或供應商頁的開關讀不到、寫不進去：這次先不要開立，下一個請求再試。
	 */
	public static function settle( bool $invoice_enabled ): bool {
		if ( false !== get_option( self::OPTION_SINCE ) ) {
			if ( YSSmilePayPlugin::is_enabled() && '1' === (string) get_option( self::OPTION_TURNED_OFF, '0' ) ) {
				self::forget_turned_off();
			}
			return true;
		}

		// 有一筆沒有讀到就先不整理：讀不到更新的時間會重新整理、蓋掉它，讀不到其他幾筆會判斷錯。
		foreach ( [ self::OPTION_SINCE, YSSmilePayInvoiceProvider::OPTION_SETTINGS, YSSmilePayInvoiceProvider::OPTION_ENABLED ] as $name ) {
			if ( ! self::option_read( $name ) ) {
				return false;
			}
		}

		$stored   = get_option( YSSmilePayInvoiceProvider::OPTION_SETTINGS );
		$enabled  = YSSmilePayPlugin::is_enabled();
		$turn_off = $enabled && false !== $stored && '1' !== (string) get_option( YSSmilePayInvoiceProvider::OPTION_ENABLED, '0' );
		if ( ! self::switches_read() ) {
			return false;
		}
		if ( $turn_off ) {
			// 先記再改：改成停用之後才進來的請求，不會把它當成店家自己關的。
			update_option( self::OPTION_TURNED_OFF, '1' );
			// 舊核心沒有回傳結果，只有明確的 false 代表寫入失敗。
			if ( false === YSProviderLifecycleState::set_provider_enabled( 'ys_smilepay', false, YSSmilePayPlugin::manifest() ) ) {
				return false;
			}
		}
		// 每個請求都會看它；沒有這一筆時，每次都要多查一次資料庫。
		add_option( self::OPTION_TURNED_OFF, '0' );

		$issuing = $invoice_enabled && ! $turn_off && ( new YSSmilePayInvoiceProvider() )->is_enabled();
		$unused  = ! $enabled && false === $stored;
		// 同時有好幾個請求時，只有寫進記號的那一個寫日誌。
		if ( add_option( self::OPTION_SINCE, $issuing || $unused ? '0' : (string) time() ) && $turn_off ) {
			YSLogger::info( 'invoice', '更新速買配電子發票外掛後照舊不開立：設定頁原本是關閉的，已把供應商頁的速買配改成停用。', [ 'provider_id' => 'ys_smilepay' ] );
		}

		return true;
	}

	/** 更新時被改成停用、店家還沒有打開或按過儲存時的說明；其他時候是空字串。 */
	public static function turned_off_note(): string {
		return '1' === (string) get_option( self::OPTION_TURNED_OFF, '0' ) && ! YSSmilePayPlugin::is_enabled()
			? __( '更新時依設定頁的開關改成停用；要繼續開發票，請在這裡打開。', 'ys-cart-smilepay-einvoice' )
			: '';
	}

	/** 店家已經自己決定開或關，不再說明。 */
	public static function forget_turned_off(): void {
		update_option( self::OPTION_TURNED_OFF, '0' );
	}

	/** 供應商頁的開關剛才真的讀到了嗎。設定讀取出錯時，這個請求一直當成沒有存過，所以再直接讀一次；讀取出錯、或剛才當成沒有現在卻讀得到，都是還不知道。 */
	private static function switches_read(): bool {
		if ( ! method_exists( YSEcommerce::class, 'read_setting_for_update' ) ) {
			return true; // 較早的 YS CART 分不出讀不到和沒有存過。
		}

		$core = YSEcommerce::get_instance();
		foreach ( [
			YSProviderLifecycleState::provider_key( 'ys_smilepay' ),
			(string) ( YSSmilePayPlugin::manifest()['legacy_setting_key'] ?? '' ),
			YSProviderLifecycleState::capability_key( 'ys_smilepay', 'invoice' ),
			YSProviderLifecycleState::methods_key( 'invoice' ),
		] as $key ) {
			$used = $core->get_setting( $key, null ); // 要先看：下一行會清掉這個請求記住的值。
			$read = $core->read_setting_for_update( $key );
			if ( 'read_failed' === $read['status'] || ( null === $used && 'value' === $read['status'] ) ) {
				return false;
			}
		}

		return true;
	}

	/** 這一筆 WordPress 設定剛才真的讀到了嗎。讀取出錯時 get_option() 也當成沒有存過，所以沒有值的再直接讀一次：讀得到、又真的沒有這一筆，才是沒有存過。 */
	private static function option_read( string $name ): bool {
		if ( false !== get_option( $name ) ) {
			return true;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 要略過這個請求記住的結果。
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		if ( null !== $stored ) {
			// 有物件快取的網站會一直記得「沒有存過」；清掉，下一次才讀得到。
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $name, 'options' );
		}

		return null === $stored && '' === (string) $wpdb->last_error;
	}

	/** 這張訂單是不是在 $since 之前就付款。沒有付款時間時看成立時間，都看不出來也算。 */
	public static function paid_before( object $order, int $since ): bool {
		$paid = method_exists( YSOrder::class, 'paid_at_timestamp' )
			? YSOrder::paid_at_timestamp( $order )
			: ( empty( $order->paid_at ) ? null : ( strtotime( $order->paid_at . ' ' . wp_timezone_string() ) ?: null ) );

		return ( $paid ?? YSOrder::created_at_timestamp( $order ) ?? 0 ) < $since;
	}

	/** 排程（延後幾天開立、每小時重試）要不要跳過這張訂單。 */
	public static function skips_in_cron( int $order_id ): bool {
		$since = (int) get_option( self::OPTION_SINCE, 0 );
		$order = wp_doing_cron() && $since > 0 ? YSOrder::find( $order_id ) : null;
		if ( ! is_object( $order ) || ! self::paid_before( $order, $since ) ) {
			return false;
		}

		// 店家更新後自己按過開立、那一次沒有成功的，照舊由排程重試。
		$updated = wp_date( 'Y-m-d H:i:s', $since );
		foreach ( YSInvoice::find_by_order( $order_id ) as $invoice ) {
			if ( YSSmilePayInvoiceProvider::ID === $invoice->provider && 'failed' === $invoice->status && (string) $invoice->created_at >= $updated ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * 決定不送出時給 YS CART 的結果。YS CART 會先寫一筆失敗的發票，再由 drop_unsent_invoice() 移除。
	 *
	 * @return array{success:bool, invoice_number:string, random_code:string, raw:array, error:string}
	 */
	public static function not_sent(): array {
		return [ 'success' => false, 'invoice_number' => '', 'random_code' => '', 'raw' => self::NOT_SENT, 'error' => self::PAID_BEFORE_UPDATE ];
	}

	/** 沒有送出不是開立失敗：移除那一筆，訂單維持「還沒有發票」，後台和顧客都不會看到失敗。 */
	public static function drop_unsent_invoice( $order_id, $invoice_id, $invoice ): void {
		$invoice = (array) $invoice;
		if ( YSSmilePayInvoiceProvider::ID !== ( $invoice['provider'] ?? '' ) || self::NOT_SENT !== json_decode( (string) ( $invoice['raw_response'] ?? '' ), true ) ) {
			return;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 發票表由 YS CART 提供，沒有刪除單筆的方法。
		$wpdb->delete( YSInvoice::table(), [ 'id' => (int) $invoice_id, 'status' => 'failed' ] );
	}
}
