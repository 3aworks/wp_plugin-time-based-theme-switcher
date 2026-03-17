<?php
/**
 * Plugin Name: 時間指定テーマ切り替え
 * Description: 複数の予約を一覧管理し、指定時刻にテーマを切り替え、KUSANAGIキャッシュを削除します。
 * Version: 0.3.0
 * Author: 3aworks
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: time-based-theme-switcher
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Time_Based_Theme_Switcher {
	private const OPTION_KEY        = 'tbts_schedules';
	private const NOTICE_OPTION_KEY = 'tbts_admin_notice';
	private const CRON_HOOK         = 'tbts_execute_theme_switch';
	private const CAPABILITY        = 'manage_options';
	private const MENU_SLUG         = 'tbts-settings';
	private const STATUS_PENDING    = 'pending';
	private const STATUS_EXECUTED   = 'executed';
	private const STATUS_FAILED     = 'failed';

	private static ?Time_Based_Theme_Switcher $instance = null;

	public static function get_instance(): Time_Based_Theme_Switcher {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'bootstrap' ) );
	}

	// ── ライフサイクル ─────────────────────────────────────────

	public static function activate(): void {
		$instance = self::get_instance();
		add_filter( 'cron_schedules', array( $instance, 'register_cron_interval' ) );
		$instance->ensure_recurring_cron();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	// ── 初期化 ──────────────────────────────────────────────────

	public function bootstrap(): void {
		add_filter( 'cron_schedules', array( $this, 'register_cron_interval' ) );
		add_action( self::CRON_HOOK, array( $this, 'handle_scheduled_switch' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
			add_action( 'admin_post_tbts_save_reservation', array( $this, 'handle_save_reservation' ) );
			add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );
		}
	}

	public function register_cron_interval( array $schedules ): array {
		if ( ! isset( $schedules['tbts_every_minute'] ) ) {
			$schedules['tbts_every_minute'] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => __( 'Every Minute (TBTS)', 'time-based-theme-switcher' ),
			);
		}
		return $schedules;
	}

	// ── cron: pending かつ期限到来をまとめて処理 ─────────────────

	public function handle_scheduled_switch(): void {
		$schedules = $this->get_schedules();
		$now       = $this->normalize_to_minute_start( time() );
		$updated   = false;

		foreach ( $schedules as &$item ) {
			if ( self::STATUS_PENDING !== $item['status'] ) {
				continue;
			}
			if ( (int) $item['timestamp'] > $now ) {
				continue;
			}

			$target = (string) $item['theme'];
			$obj    = wp_get_theme( $target );

			if ( ! $obj->exists() ) {
				$item['status']      = self::STATUS_FAILED;
				$item['executed_at'] = $now;
				$item['message']     = __( '指定テーマが存在しません。', 'time-based-theme-switcher' );
				$updated             = true;
				continue;
			}

			if ( get_stylesheet() !== $target ) {
				switch_theme( $target );
			}

			if ( get_stylesheet() !== $target ) {
				$item['status']      = self::STATUS_FAILED;
				$item['executed_at'] = $now;
				$item['message']     = __( 'switch_theme() 後もテーマが変わりませんでした。', 'time-based-theme-switcher' );
				$updated             = true;
				continue;
			}

			$cleared             = $this->clear_kusanagi_cache();
			$item['status']      = self::STATUS_EXECUTED;
			$item['executed_at'] = $now;
			$item['message']     = $cleared
				? __( 'テーマ切替とKUSANAGIキャッシュ削除を実行しました。', 'time-based-theme-switcher' )
				: __( 'テーマ切替は成功しましたが、KUSANAGIキャッシュ削除は未実行です。', 'time-based-theme-switcher' );
			$updated             = true;
		}
		unset( $item );

		if ( $updated ) {
			update_option( self::OPTION_KEY, $schedules, false );
		}
	}

	// ── 管理画面: ページ登録 & ディスパッチ ──────────────────────

	public function register_settings_page(): void {
		add_options_page(
			__( '時間指定テーマ切り替え', 'time-based-theme-switcher' ),
			__( '時間指定テーマ切り替え', 'time-based-theme-switcher' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'dispatch_page' )
		);
	}

	public function dispatch_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : 'list';

		if ( 'delete' === $action ) {
			$this->handle_delete_reservation();
			return;
		}
		if ( 'edit' === $action ) {
			$this->render_add_edit_page();
			return;
		}
		$this->render_list_page();
	}

	// ── 一覧ページ ───────────────────────────────────────────────

	private function render_list_page(): void {
		$schedules = $this->get_schedules();
		usort(
			$schedules,
			static fn( array $a, array $b ): int => (int) $a['timestamp'] - (int) $b['timestamp']
		);
		$add_url = admin_url( 'options-general.php?page=' . self::MENU_SLUG . '&action=edit' );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( '時間指定テーマ切り替え', 'time-based-theme-switcher' ); ?></h1>
			<a href="<?php echo esc_url( $add_url ); ?>" class="page-title-action"><?php esc_html_e( '新規追加', 'time-based-theme-switcher' ); ?></a>
			<hr class="wp-header-end">

			<?php if ( empty( $schedules ) ) : ?>
				<p><?php esc_html_e( '予約はまだありません。', 'time-based-theme-switcher' ); ?></p>
			<?php else : ?>
			<table class="wp-list-table widefat fixed striped table-view-list">
				<thead>
					<tr>
						<th style="width:3em">#</th>
						<th><?php esc_html_e( '切替日時', 'time-based-theme-switcher' ); ?></th>
						<th><?php esc_html_e( '切替先テーマ', 'time-based-theme-switcher' ); ?></th>
						<th style="width:7em"><?php esc_html_e( 'ステータス', 'time-based-theme-switcher' ); ?></th>
						<th><?php esc_html_e( '実行結果', 'time-based-theme-switcher' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $schedules as $i => $item ) : ?>
					<?php
					$edit_url   = admin_url( 'options-general.php?page=' . self::MENU_SLUG . '&action=edit&id=' . rawurlencode( $item['id'] ) );
					$delete_url = wp_nonce_url(
						admin_url( 'options-general.php?page=' . self::MENU_SLUG . '&action=delete&id=' . rawurlencode( $item['id'] ) ),
						'tbts_delete_' . $item['id']
					);
					$datetime  = wp_date( 'Y-m-d H:i', (int) $item['timestamp'], wp_timezone() );
					$theme_obj = wp_get_theme( $item['theme'] );
					$theme_lbl = $theme_obj->exists() ? $theme_obj->get( 'Name' ) . ' (' . $item['theme'] . ')' : $item['theme'];
					?>
					<tr>
						<td><?php echo esc_html( (string) ( $i + 1 ) ); ?></td>
						<td>
							<strong>
								<?php if ( self::STATUS_PENDING === $item['status'] ) : ?>
									<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $datetime ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $datetime ); ?>
								<?php endif; ?>
							</strong>
							<div class="row-actions">
								<?php if ( self::STATUS_PENDING === $item['status'] ) : ?>
									<span><a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( '編集', 'time-based-theme-switcher' ); ?></a></span>
									&nbsp;|&nbsp;
								<?php endif; ?>
								<span class="trash">
									<a href="<?php echo esc_url( $delete_url ); ?>"
									   onclick="return confirm('<?php esc_attr_e( 'この予約を削除しますか？', 'time-based-theme-switcher' ); ?>')">
										<?php esc_html_e( '削除', 'time-based-theme-switcher' ); ?>
									</a>
								</span>
							</div>
						</td>
						<td><?php echo esc_html( $theme_lbl ); ?></td>
						<td><?php echo wp_kses_post( $this->status_badge( $item['status'] ) ); ?></td>
						<td>
							<?php echo esc_html( (string) ( $item['message'] ?? '' ) ); ?>
							<?php if ( ! empty( $item['executed_at'] ) ) : ?>
								<br><small><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $item['executed_at'], wp_timezone() ) ); ?></small>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private function status_badge( string $status ): string {
		$map = array(
			self::STATUS_PENDING  => array( 'label' => '待機中', 'color' => '#007cba' ),
			self::STATUS_EXECUTED => array( 'label' => '実行済', 'color' => '#00a32a' ),
			self::STATUS_FAILED   => array( 'label' => '失敗',   'color' => '#d63638' ),
		);
		$info  = $map[ $status ] ?? array( 'label' => $status, 'color' => '#646970' );
		$style = 'display:inline-block;padding:2px 8px;border-radius:3px;color:#fff;background:' . $info['color'] . ';font-size:11px;white-space:nowrap;';
		return '<span style="' . esc_attr( $style ) . '">' . esc_html( $info['label'] ) . '</span>';
	}

	// ── 新規追加 / 編集ページ ────────────────────────────────────

	private function render_add_edit_page(): void {
		$id      = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$item    = $id ? $this->find_schedule( $id ) : null;
		$is_edit = null !== $item;
		$locked  = $is_edit && self::STATUS_PENDING !== $item['status'];
		$themes  = wp_get_themes();

		$datetime = '';
		if ( $is_edit && ! empty( $item['timestamp'] ) ) {
			$datetime = wp_date( 'Y-m-d\\TH:i', (int) $item['timestamp'], wp_timezone() );
		}

		$list_url = admin_url( 'options-general.php?page=' . self::MENU_SLUG );
		$title    = $is_edit ? __( '予約を編集', 'time-based-theme-switcher' ) : __( '新規予約を追加', 'time-based-theme-switcher' );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( $title ); ?></h1>
			<a href="<?php echo esc_url( $list_url ); ?>" class="page-title-action"><?php esc_html_e( '← 一覧に戻る', 'time-based-theme-switcher' ); ?></a>
			<hr class="wp-header-end">

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'tbts_save_reservation_action', 'tbts_nonce' ); ?>
				<input type="hidden" name="action" value="tbts_save_reservation" />
				<input type="hidden" name="tbts_id" value="<?php echo esc_attr( $item['id'] ?? '' ); ?>" />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="tbts_datetime"><?php esc_html_e( '切替日時', 'time-based-theme-switcher' ); ?></label></th>
						<td>
							<input
								name="tbts_datetime" id="tbts_datetime" type="datetime-local"
								value="<?php echo esc_attr( $datetime ); ?>" class="regular-text"
								required <?php disabled( $locked ); ?>
							/>
							<p class="description"><?php esc_html_e( 'WordPressサイトのタイムゾーンで解釈されます。', 'time-based-theme-switcher' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="tbts_theme"><?php esc_html_e( '切替先テーマ', 'time-based-theme-switcher' ); ?></label></th>
						<td>
							<select name="tbts_theme" id="tbts_theme" class="regular-text" required <?php disabled( $locked ); ?>>
								<option value=""><?php esc_html_e( 'テーマを選択してください', 'time-based-theme-switcher' ); ?></option>
								<?php foreach ( $themes as $stylesheet => $theme ) : ?>
									<option value="<?php echo esc_attr( $stylesheet ); ?>" <?php selected( $item['theme'] ?? '', $stylesheet ); ?>>
										<?php echo esc_html( $theme->get( 'Name' ) . ' (' . $stylesheet . ')' ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>

				<?php if ( $locked ) : ?>
					<p>
						<?php echo wp_kses_post( $this->status_badge( $item['status'] ) ); ?>
						&nbsp;<?php esc_html_e( '実行済みのため編集できません。', 'time-based-theme-switcher' ); ?>
					</p>
				<?php else : ?>
					<?php submit_button( $is_edit ? __( '予約を更新', 'time-based-theme-switcher' ) : __( '予約を追加', 'time-based-theme-switcher' ) ); ?>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	// ── フォーム保存 ─────────────────────────────────────────────

	public function handle_save_reservation(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( '権限がありません。', 'time-based-theme-switcher' ) );
		}
		check_admin_referer( 'tbts_save_reservation_action', 'tbts_nonce' );

		$id           = isset( $_POST['tbts_id'] ) ? sanitize_text_field( wp_unslash( $_POST['tbts_id'] ) ) : '';
		$datetime_raw = isset( $_POST['tbts_datetime'] ) ? wp_unslash( (string) $_POST['tbts_datetime'] ) : '';
		$theme_raw    = isset( $_POST['tbts_theme'] ) ? wp_unslash( (string) $_POST['tbts_theme'] ) : '';

		$timestamp = $this->parse_datetime_to_timestamp( $datetime_raw );
		$theme     = sanitize_text_field( $theme_raw );
		$list_url  = admin_url( 'options-general.php?page=' . self::MENU_SLUG );
		$edit_url  = admin_url( 'options-general.php?page=' . self::MENU_SLUG . '&action=edit' . ( $id ? '&id=' . rawurlencode( $id ) : '' ) );

		if ( 0 === $timestamp ) {
			$this->set_admin_notice( 'error', __( '切替日時の形式が不正です。', 'time-based-theme-switcher' ) );
			wp_safe_redirect( $edit_url ); exit;
		}
		if ( $timestamp <= time() ) {
			$this->set_admin_notice( 'error', __( '切替日時は現在時刻より未来を指定してください。', 'time-based-theme-switcher' ) );
			wp_safe_redirect( $edit_url ); exit;
		}
		if ( empty( $theme ) || ! wp_get_theme( $theme )->exists() ) {
			$this->set_admin_notice( 'error', __( '切替先テーマが見つかりません。', 'time-based-theme-switcher' ) );
			wp_safe_redirect( $edit_url ); exit;
		}

		$schedules = $this->get_schedules();

		if ( $id ) {
			$found = false;
			foreach ( $schedules as &$entry ) {
				if ( $entry['id'] !== $id ) {
					continue;
				}
				if ( self::STATUS_PENDING !== $entry['status'] ) {
					$this->set_admin_notice( 'error', __( '実行済みの予約は編集できません。', 'time-based-theme-switcher' ) );
					wp_safe_redirect( $list_url ); exit;
				}
				$entry['timestamp'] = $timestamp;
				$entry['theme']     = $theme;
				$found              = true;
				break;
			}
			unset( $entry );
			if ( ! $found ) {
				$this->set_admin_notice( 'error', __( '予約が見つかりません。', 'time-based-theme-switcher' ) );
				wp_safe_redirect( $list_url ); exit;
			}
		} else {
			$schedules[] = array(
				'id'          => 'tbts_' . bin2hex( random_bytes( 8 ) ),
				'timestamp'   => $timestamp,
				'theme'       => $theme,
				'status'      => self::STATUS_PENDING,
				'created_at'  => time(),
				'executed_at' => null,
				'message'     => null,
			);
		}

		update_option( self::OPTION_KEY, $schedules, false );
		$this->ensure_recurring_cron();
		$this->set_admin_notice( 'success', __( '予約を保存しました。', 'time-based-theme-switcher' ) );
		wp_safe_redirect( $list_url ); exit;
	}

	// ── 削除 ─────────────────────────────────────────────────────

	private function handle_delete_reservation(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( '権限がありません。', 'time-based-theme-switcher' ) );
		}
		$id       = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$list_url = admin_url( 'options-general.php?page=' . self::MENU_SLUG );

		if ( ! $id ) {
			wp_safe_redirect( $list_url ); exit;
		}
		check_admin_referer( 'tbts_delete_' . $id );

		$schedules = array_values(
			array_filter(
				$this->get_schedules(),
				static fn( array $item ): bool => $item['id'] !== $id
			)
		);
		update_option( self::OPTION_KEY, $schedules, false );
		$this->set_admin_notice( 'success', __( '予約を削除しました。', 'time-based-theme-switcher' ) );
		wp_safe_redirect( $list_url ); exit;
	}

	// ── 管理画面通知 ─────────────────────────────────────────────

	public function render_admin_notice(): void {
		$notice = get_option( self::NOTICE_OPTION_KEY, array() );
		if ( empty( $notice['type'] ) || empty( $notice['message'] ) ) {
			return;
		}
		$type = in_array( $notice['type'], array( 'success', 'warning', 'error', 'info' ), true ) ? $notice['type'] : 'info';
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible">
			<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
		</div>
		<?php
		delete_option( self::NOTICE_OPTION_KEY );
	}

	// ── データアクセス ───────────────────────────────────────────

	private function get_schedules(): array {
		$raw = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		// v0.2.0 以前の単一予約形式を自動移行.
		if ( isset( $raw['timestamp'] ) || isset( $raw['theme'] ) ) {
			$migrated = array(
				array(
					'id'          => 'tbts_' . bin2hex( random_bytes( 8 ) ),
					'timestamp'   => $this->normalize_to_minute_start( (int) ( $raw['timestamp'] ?? 0 ) ),
					'theme'       => $raw['theme'] ?? '',
					'status'      => self::STATUS_PENDING,
					'created_at'  => time(),
					'executed_at' => null,
					'message'     => null,
				),
			);
			update_option( self::OPTION_KEY, $migrated, false );
			delete_option( 'tbts_schedule' );
			return $migrated;
		}

		$normalized = array();
		$dirty      = false;

		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$original_timestamp = (int) ( $item['timestamp'] ?? 0 );
			$timestamp          = $this->normalize_to_minute_start( $original_timestamp );
			$item['timestamp']  = $timestamp;

			$original_executed_at = isset( $item['executed_at'] ) && null !== $item['executed_at'] ? (int) $item['executed_at'] : null;
			$item['executed_at']  = null === $original_executed_at ? null : $this->normalize_to_minute_start( $original_executed_at );

			if ( $timestamp !== $original_timestamp || ( null !== $original_executed_at && $item['executed_at'] !== $original_executed_at ) ) {
				$dirty = true;
			}

			$normalized[] = $item;
		}

		if ( $dirty ) {
			update_option( self::OPTION_KEY, $normalized, false );
		}

		return $normalized;
	}

	private function find_schedule( string $id ): ?array {
		foreach ( $this->get_schedules() as $item ) {
			if ( $item['id'] === $id ) {
				return $item;
			}
		}
		return null;
	}

	// ── cron ユーティリティ ──────────────────────────────────────

	private function ensure_recurring_cron(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$first_run = $this->normalize_to_minute_start( time() ) + MINUTE_IN_SECONDS;
			wp_schedule_event( $first_run, 'tbts_every_minute', self::CRON_HOOK );
		}
	}

	// ── KUSANAGI キャッシュ削除 ──────────────────────────────────

	private function clear_kusanagi_cache(): bool {
		if ( function_exists( 'kusanagi_cache_clear' ) ) {
			kusanagi_cache_clear();
			return true;
		}
		if ( function_exists( 'fcache_clear_all' ) ) {
			fcache_clear_all();
			return true;
		}
		if ( ! $this->is_exec_available() ) {
			return false;
		}
		foreach ( array( 'kusanagi fcache clear', 'kusanagi bcache clear' ) as $cmd ) {
			$out  = array();
			$code = 1;
			exec( $cmd . ' 2>&1', $out, $code );
			if ( 0 === $code ) {
				return true;
			}
		}
		return false;
	}

	private function is_exec_available(): bool {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}
		$disabled = ini_get( 'disable_functions' );
		if ( empty( $disabled ) ) {
			return true;
		}
		return ! in_array( 'exec', array_map( 'trim', explode( ',', (string) $disabled ) ), true );
	}

	// ── その他ユーティリティ ─────────────────────────────────────

	private function parse_datetime_to_timestamp( string $datetime_raw ): int {
		$datetime_raw = trim( $datetime_raw );
		if ( '' === $datetime_raw ) {
			return 0;
		}
		$date = date_create_immutable_from_format( 'Y-m-d\\TH:i', $datetime_raw, wp_timezone() );
		if ( false === $date ) {
			return 0;
		}
		return $this->normalize_to_minute_start( $date->getTimestamp() );
	}

	private function normalize_to_minute_start( int $timestamp ): int {
		if ( $timestamp <= 0 ) {
			return 0;
		}
		return $timestamp - ( $timestamp % MINUTE_IN_SECONDS );
	}

	private function set_admin_notice( string $type, string $message ): void {
		update_option(
			self::NOTICE_OPTION_KEY,
			array( 'type' => $type, 'message' => $message ),
			false
		);
	}
}

Time_Based_Theme_Switcher::get_instance();

register_activation_hook( __FILE__, array( 'Time_Based_Theme_Switcher', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Time_Based_Theme_Switcher', 'deactivate' ) );
