# 時間指定テーマ切り替えプラグイン（ローカル開発）

WordPress プラグイン開発用のローカル環境です。Docker で WordPress と MySQL を起動し、`plugin/time-based-theme-switcher` を即時反映で開発できます。

## セットアップ

```bash
./scripts/local-setup.sh
```

上記で以下まで自動実行されます。

- Docker 起動（MySQL / WordPress）
- WordPress 初期インストール
- プラグイン `time-based-theme-switcher` 有効化

確認先:

- サイト: `http://localhost:8080`
- 管理画面: `http://localhost:8080/wp-admin`
- 設定画面: `http://localhost:8080/wp-admin/options-general.php?page=tbts-settings`

デフォルト管理者情報（`.env` で変更可）:

- ユーザー名: `admin`
- パスワード: `admin12345`

## プラグイン

- プラグイン本体: `plugin/time-based-theme-switcher/time-based-theme-switcher.php`
- WordPress 管理画面で **時間指定テーマ切り替え** を有効化
- 設定画面: `設定 > 時間指定テーマ切り替え`

### 実装済み要件

1. 予約した日時に指定テーマへ切り替え（WP-Cron の単発実行）
2. 切替時に KUSANAGI キャッシュ削除を実行
3. 切替失敗時は管理画面にエラー通知を表示

### KUSANAGI キャッシュ削除ロジック

以下を順に試行します。

- `kusanagi_cache_clear()` が存在する場合は実行
- `fcache_clear_all()` が存在する場合は実行
- `exec()` が利用可能な場合、`kusanagi fcache clear` / `kusanagi bcache clear` を実行

※ Docker 開発環境では KUSANAGI コマンドが通常存在しないため、切替成功後に「キャッシュ削除未実行」の警告通知が出ることがあります（本番 KUSANAGI 上では実行可能）。

## よく使うコマンド

```bash
./scripts/local-setup.sh
./scripts/local-reset.sh
./scripts/e2e-theme-switch-test.sh
# 任意テーマを指定する場合
./scripts/e2e-theme-switch-test.sh twentytwentythree
docker compose ps
docker compose logs -f wordpress
docker compose down
docker compose down -v
```

## E2E確認（予約切替）

`./scripts/e2e-theme-switch-test.sh` は以下を自動実行します。

- ローカル環境の起動と初期化確認
- 切替先テーマのインストール確認
- 予約データ (`tbts_schedule`) と cron イベント登録
- 予約イベントを即時実行して切替結果を検証
- 管理画面通知オプション (`tbts_admin_notice`) の確認

## agent-skills（導入済み）

このプロジェクトには WordPress `agent-skills` を導入済みです。

- `.codex/skills/`
- `.github/skills/`

WordPress 関連タスクでは、これらのスキルを前提に作業できます。
