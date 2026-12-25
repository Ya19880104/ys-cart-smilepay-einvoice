<?php
/**
 * 用真的 YS CART 發票程式測速買配時的替身：WordPress 函式、資料庫、設定表、HTTP。不連資料庫、不上網。
 *
 * 真的：發票管理器、供應商名單、供應商開關、發票列、訂單、排程、連線圍欄、提示元件、加解密，以及這個外掛的全部程式。
 * 速買配的回應放在 $GLOBALS['smilepay_replies']，送出的內容記在 $GLOBALS['smilepay_sent']，日誌記在 $GLOBALS['smilepay_log']。
 */

declare( strict_types=1 );

namespace {
	final class WP_Error {
		public function __construct( private string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}

	final class SmilePayRedirect extends RuntimeException {}

	/** 資料庫替身：每個物件是一條連線，資料共用。看得懂發票管理器與連線圍欄送出的 SQL。 */
	final class wpdb {
		/** @var array<string,array<int,array<string,mixed>>> */
		public static array $tables = [];
		public static int $connections = 81000;
		/** 讀哪一張表時出錯。 */
		public static string $broken_table = '';

		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';
		public int $insert_id     = 0;
		public string $cid;
		public string $owner = '';

		public function __construct( string ...$login ) { $this->cid = (string) ++self::$connections; }
		public function set_prefix( string $prefix ): string { return $this->prefix = $prefix; }
		public function suppress_errors( bool $suppress = true ): bool { return $suppress; }
		public function close(): bool { return true; }

		public function prepare( string $sql, mixed ...$args ): string {
			return (string) preg_replace_callback( '/%[dsf]/', static function () use ( &$args ): string {
				$arg = array_shift( $args );
				return is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . str_replace( "'", "''", (string) $arg ) . "'";
			}, $sql );
		}

		private const VALUE = "NULL|-?\\d+(?:\\.\\d+)?|'(?:[^']|'')*'|CONVERT\\(UNHEX\\('[0-9a-f]*'\\) USING utf8mb4\\)";

		private static function value( string $token ): ?string {
			return match ( true ) {
				'NULL' === $token                    => null,
				str_starts_with( $token, 'CONVERT' ) => (string) hex2bin( explode( "'", $token )[1] ),
				str_starts_with( $token, "'" )       => str_replace( "''", "'", substr( $token, 1, -1 ) ),
				default                              => $token,
			};
		}

		/** @return array<int,array<string,mixed>> */
		private function rows( string $sql ): array {
			preg_match( '/(?:FROM|UPDATE|INTO) (wp_\w+)/', $sql, $table );
			$rows  = self::$tables[ $table[1] ] ?? [];
			$where = explode( 'NOT EXISTS', (string) ( preg_split( '/\sWHERE\s/', $sql, 2 )[1] ?? '' ) )[0];
			if ( str_contains( $where, 'CONNECTION_ID()' ) && ( ! str_contains( $where, "'{$this->cid}'" ) || ! str_contains( $where, "'{$this->owner}'" ) ) ) {
				return [];
			}
			preg_match_all( '/(?<![\w@.])(?:BINARY )?(?:CAST\()?`?(\w+)`?(?: AS BINARY\))? = (?:BINARY )?(?:CAST\()?(' . self::VALUE . ')/', $where, $equals, PREG_SET_ORDER );
			foreach ( $equals as [ , $column, $token ] ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => array_key_exists( $column, $row ) && null !== $row[ $column ] && self::value( $token ) === (string) $row[ $column ] );
			}
			preg_match_all( '/`(\w+)` IS NULL/', $where, $nulls );
			foreach ( $nulls[1] as $column ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => null === ( $row[ $column ] ?? null ) );
			}
			if ( preg_match( '/\bid IN \(([\d,]+)\)/', $where, $match ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => in_array( (string) $row['id'], explode( ',', $match[1] ), true ) );
			}
			return str_contains( $sql, 'DESC' ) ? array_reverse( $rows, true ) : $rows;
		}

		public function get_results( string $sql ): array {
			$this->last_error = '';
			if ( '' !== self::$broken_table && str_contains( $sql, 'FROM ' . self::$broken_table ) ) {
				$this->last_error = 'synthetic read failure';
				return [];
			}
			return array_map( static fn ( array $row ): object => (object) array_map( static fn ( mixed $value ): ?string => null === $value ? null : (string) $value, $row ), array_values( $this->rows( $sql ) ) );
		}

		public function get_row( string $sql ): ?object {
			$this->last_error = '';
			if ( ! str_contains( $sql, 'FROM wp_' ) ) {
				return (object) [ 'cid' => $this->cid, 'dbname' => 'shop', 'owner' => $this->owner, 'autocommit_mode' => '1', 'in_transaction' => '0', 'db_now' => '2026-12-22 05:00:00' ];
			}
			$row = $this->get_results( $sql )[0] ?? null;
			if ( null !== $row && str_contains( $sql, 'ys_site_effect_utc' ) ) {
				$row->ys_site_effect_utc = '2026-12-22 05:00:00';
			}
			return $row;
		}

		public function get_var( string $sql ): ?string {
			$this->last_error = '';
			if ( preg_match( "/^SELECT option_id FROM wp_options WHERE option_name = '([^']+)'/", $sql, $option ) ) {
				$this->last_error = in_array( $option[1], $GLOBALS['smilepay_unread'], true ) ? 'synthetic read failure' : '';
				return '' === $this->last_error && in_array( $option[1], array_column( self::$tables['wp_options'], 'option_name' ), true ) ? '9' : null;
			}
			if ( preg_match( '/^SELECT id FROM (wp_ys_ec_invoices) /', $sql ) ) {
				$row = $this->rows( $sql );
				return [] === $row ? null : (string) reset( $row )['id'];
			}
			return match ( true ) { str_contains( $sql, 'GET_LOCK' ) => '1', str_contains( $sql, 'COUNT(*)' ) => '0', default => null };
		}

		public function query( string $sql ): int|false {
			$this->last_error = '';
			if ( preg_match( "/^SET @ys_checkout_tx_owner = '(\w+)'/", $sql, $match ) ) {
				$this->owner = $match[1];
				return 0;
			}
			if ( preg_match( '/^INSERT INTO (wp_ys_ec_invoices) \(([^)]+)\) SELECT (.+) FROM DUAL/s', $sql, $match ) ) {
				if ( ! str_contains( $sql, "'{$this->cid}'" ) ) {
					return 0;
				}
				preg_match_all( '/' . self::VALUE . '/', $match[3], $tokens );
				return $this->insert( $match[1], array_combine( explode( ', ', str_replace( '`', '', $match[2] ) ), array_map( self::value( ... ), $tokens[0] ) ) );
			}
			if ( preg_match( '/^UPDATE (wp_ys_ec_invoices) SET (.+?) WHERE /s', $sql, $match ) ) {
				preg_match_all( '/`(\w+)` = (' . self::VALUE . ')/', $match[2], $sets, PREG_SET_ORDER );
				$rows = $this->rows( $sql );
				foreach ( array_keys( $rows ) as $id ) {
					foreach ( $sets as [ , $column, $token ] ) {
						self::$tables[ $match[1] ][ $id ][ $column ] = self::value( $token );
					}
				}
				return count( $rows );
			}
			return 0;
		}

		public function insert( string $table, array $row, mixed $format = null ): int {
			static $id       = 500;
			$this->insert_id = ++$id;
			self::$tables[ $table ][ $id ] = [ 'id' => $id ] + $row;
			return 1;
		}

		public function update( string $table, array $row, array $where, mixed ...$formats ): int {
			self::$tables[ $table ][ $where['id'] ] = array_merge( self::$tables[ $table ][ $where['id'] ], $row );
			return 1;
		}

		public function delete( string $table, array $where, mixed $format = null ): int {
			$before = self::$tables[ $table ];
			self::$tables[ $table ] = array_filter( $before, static fn ( array $row ): bool => array_map( 'strval', array_intersect_key( $row, $where ) ) !== array_map( 'strval', $where ) );
			return count( $before ) - count( self::$tables[ $table ] );
		}
	}

	$GLOBALS['smilepay_hooks']   = [];
	$GLOBALS['smilepay_cron']    = false;
	$GLOBALS['smilepay_log']     = [];
	$GLOBALS['smilepay_sent']    = [];
	$GLOBALS['smilepay_replies'] = [];

	function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { $GLOBALS['smilepay_hooks'][ $hook ][] = [ $callback, $args ]; return true; }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { return add_action( $hook, $callback, $priority, $args ); }
	function do_action( string $hook, mixed ...$args ): void {
		foreach ( $GLOBALS['smilepay_hooks'][ $hook ] ?? [] as [ $callback, $count ] ) {
			$callback( ...array_slice( $args, 0, $count ) );
		}
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['smilepay_hooks'][ $hook ] ?? [] as [ $callback, $count ] ) {
			$value = $callback( ...array_slice( [ $value, ...$args ], 0, $count ) ) ?? $value;
		}
		return $value;
	}
	function wp_doing_cron(): bool { return $GLOBALS['smilepay_cron']; }
	function get_transient( string $key ): mixed { return false; }
	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { return true; }
	function delete_transient( string $key ): bool { return true; }
	function wp_cache_delete( string $key, string $group = '' ): bool {
		if ( [ 'notoptions', 'options' ] === [ $key, $group ] ) {
			$GLOBALS['smilepay_late'] = [];
		}
		return true;
	}
	function wp_next_scheduled( mixed ...$args ): bool { return false; }
	// 讀取出錯時，WordPress 在這個請求裡一直當成沒有存過；smilepay_late 是直接再讀一次就讀得到的，有物件快取的網站會一直記到清掉 notoptions 為止。
	$GLOBALS['smilepay_unread'] = $GLOBALS['smilepay_late'] = [];
	function get_option( string $name, mixed $default = false ): mixed {
		if ( in_array( $name, [ ...$GLOBALS['smilepay_unread'], ...$GLOBALS['smilepay_late'] ], true ) ) {
			return $default;
		}
		foreach ( wpdb::$tables['wp_options'] ?? [] as $row ) {
			if ( $name === $row['option_name'] ) {
				$value = @unserialize( $row['option_value'] );
				return false === $value ? $row['option_value'] : $value;
			}
		}
		return $default;
	}
	function add_option( string $name, mixed $value = '', mixed ...$args ): bool {
		if ( false !== get_option( $name ) ) {
			return false;
		}
		delete_option( $name ); // 讀不到時當成沒有這一筆，寫入會蓋過原來的值，和 WordPress 相同。
		wpdb::$tables['wp_options'][] = [ 'option_name' => $name, 'option_value' => is_array( $value ) ? serialize( $value ) : (string) $value ];
		return true;
	}
	function update_option( string $name, mixed $value, mixed ...$args ): bool { delete_option( $name ); return add_option( $name, $value ); }
	function delete_option( string $name ): bool {
		$before                     = count( wpdb::$tables['wp_options'] );
		wpdb::$tables['wp_options'] = array_values( array_filter( wpdb::$tables['wp_options'], static fn ( array $row ): bool => $name !== $row['option_name'] ) );
		return count( wpdb::$tables['wp_options'] ) < $before;
	}
	function __( string $text, string $domain = '' ): string { return $text; }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
	function esc_url( mixed $url ): string { return esc_html( $url ); }
	function esc_textarea( mixed $text ): string { return esc_html( $text ); }
	function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
	function esc_html_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
	function esc_attr_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
	function checked( mixed $left, mixed $right = true ): void { echo $left == $right ? " checked='checked'" : ''; }
	function selected( mixed $left, mixed $right = true ): void { echo $left == $right ? " selected='selected'" : ''; }
	function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) ); }
	function sanitize_text_field( mixed $text ): string { return trim( strip_tags( (string) $text ) ); }
	function sanitize_textarea_field( mixed $text ): string { return sanitize_text_field( $text ); }
	function sanitize_html_class( mixed $text ): string { return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $text ); }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_nonce_field( string $action ): void {}
	function check_admin_referer( string $action ): bool { return true; }
	function admin_url( string $path = '' ): string { return 'https://shop.example.test/wp-admin/' . $path; }
	function wp_safe_redirect( string $url ): never { throw new SmilePayRedirect( $url ); }
	function wp_date( string $format, ?int $timestamp = null ): string { return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( wp_timezone() )->format( $format ); }
	function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Asia/Taipei' ); }
	function current_time( string $type ): string { return '2026-12-22 13:00:00'; }
	function is_admin(): bool { return true; }
	function current_user_can( string $cap ): bool { return true; }
	function get_current_user_id(): int { return 1; }
	function is_user_logged_in(): bool { return true; }
	function wp_hash( string $data ): string { return md5( $data ); }
	function rest_url( string $path = '' ): string { return 'https://shop.example.test/wp-json/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_retrieve_response_code( mixed $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( mixed $response ): string { return $response['body']; }
	function wp_remote_post( string $url, array $args ): array|WP_Error {
		$GLOBALS['smilepay_sent'][] = [ basename( $url ), $args['body'] ];
		return array_shift( $GLOBALS['smilepay_replies'] ) ?? [ 'code' => 200, 'body' => '<SmilePayEinvoice><Status>0</Status><Desc></Desc><InvoiceNumber>AB12345678</InvoiceNumber><RandomNumber>1234</RandomNumber></SmilePayEinvoice>' ];
	}
}

namespace YangSheep\Ecommerce {
	/** YS CART 的設定表。 */
	final class YSEcommerce {
		/** @var array<string,string> */
		public static array $settings = [];
		/** 設定寫不進去。 */
		public static bool $broken = false;
		/** 讀不到的設定：這個請求當成沒有這一列。 @var list<string> */
		public static array $unread = [];
		/** 剛才讀不到、直接再讀一次就讀得到的設定。 @var list<string> */
		public static array $late = [];
		public static function get_instance(): self { static $store; return $store ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed {
			if ( in_array( $key, [ ...self::$unread, ...self::$late ], true ) ) {
				return $default;
			}
			return self::$settings[ $key ] ?? match ( $key ) { 'currency' => 'TWD', 'price_rounding' => 'ceil', default => $default };
		}
		public function update_setting( string $key, mixed $value ): bool {
			if ( self::$broken ) {
				return false;
			}
			self::$settings[ $key ] = (string) $value;
			return true;
		}
		public function forget_setting( string $key ): void {}
		public function read_setting_for_update( string $key ): array {
			self::$late = array_values( array_diff( self::$late, [ $key ] ) ); // 真的 YS CART 會先清掉這個請求記住的值。
			if ( in_array( $key, self::$unread, true ) ) {
				return [ 'status' => 'read_failed', 'value' => null ];
			}
			return isset( self::$settings[ $key ] ) ? [ 'status' => 'value', 'value' => self::$settings[ $key ] ] : [ 'status' => 'missing', 'value' => null ];
		}
		public function insert_setting_if_absent( string $key, string $value ): string {
			if ( isset( self::$settings[ $key ] ) ) {
				return 'lost';
			}
			self::$settings[ $key ] = $value;
			return 'written';
		}
		public function compare_and_set_setting( string $key, ?string $before, string $after ): string {
			if ( $before !== ( self::$settings[ $key ] ?? null ) ) {
				return 'lost';
			}
			self::$settings[ $key ] = $after;
			return 'written';
		}
	}
}

namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $breadcrumb = '' ): void {}
		public static function close(): void {}
	}
	final class YSAdminAssets {
		public static function is_rebuilt_request(): bool { return false; }
	}
	/** 有 render_invoice 的 YS CART，發票供應商自己一頁。 */
	final class YSProviderAdmin {
		public static function render_invoice(): void {}
	}
	final class YSOrderAdmin {
		public static function __callStatic( string $name, array $args ): bool { return true; }
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function __callStatic( string $name, array $args ): void { $GLOBALS['smilepay_log'][] = [ $name, $args[0] ?? '', $args[1] ?? '', $args[2] ?? [] ]; }
	}
}
