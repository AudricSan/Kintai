# 🕒 Kintai

🌐 [English](../../README.md) · [Français](README.fr.md) · **日本語**

**複数店舗を運営する企業向けの、オープンソースなシフト・勤怠・労務管理システム。**

[![Version](https://img.shields.io/github/v/release/AudricSan/Kintai?include_prereleases&label=version&color=purple)](https://github.com/AudricSan/Kintai/releases)
[![License: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0-blue.svg)](../../LICENSE)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D%208.3-8892bf.svg)](https://php.net)
[![Tests](https://github.com/AudricSan/Kintai/actions/workflows/tests.yml/badge.svg)](https://github.com/AudricSan/Kintai/actions/workflows/tests.yml)
[![Architecture](https://img.shields.io/badge/architecture-custom%20MVC-orange.svg)]()

Kintaiは、Excelの勤怠表と大企業向けERPの間を埋めるツールです。複数店舗を展開する小売・飲食業向けに、シフト管理、勤怠打刻、休暇申請、シフト交換、オープンシフトへの応募、日報、給与概算までを一括で提供します。自社インフラ上で、自社データを保持したまま運用できます。

> **ステータス：1.0 未満。** Kintaiは実用段階にありますが、安定版 `1.0.0` に至るまでAPIやデータスキーマが変更される可能性があります。バージョンの付け方は [CHANGELOG.ja.md](CHANGELOG.ja.md) と [リリースの作成手順 (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%83%AA%E3%83%AA%E3%83%BC%E3%82%B9%E3%81%AE%E4%BD%9C%E6%88%90%E6%89%8B%E9%A0%86) をご覧ください。

---

## Kintaiが選ばれる理由

- **データは自分たちのもの。** マルチテナントのブラックボックスではなく、導入ごとに専用インスタンス・専用データベースを持ちます。`git clone` で自社サーバーに導入できます。ベンダーロックインはありません。
- **本物のマルチ店舗運用を想定。** 店舗ごとのタイムゾーン、通貨、休憩ルール、人員不足のしきい値、機能の個別有効化に対応 — 単一店舗向けツールを無理やり拡張したものではありません。
- **日本市場に最適化、世界でも利用可能。** CJK対応のPDF出力、「姓 名」の氏名順、円・ユーロ・ドル表示、日本語・英語・フランス語の翻訳を標準搭載 — 日本の小売業の商習慣を前提に設計しつつ、他国でも利用可能です。
- **モジュール式の設計。** 独自の軽量なPHP 8.3コア（Laravel、Symfonyなし。借用しているのはEloquentのみ）が、シフト、ユーザー、店舗、認証を担当します。日報、メッセージング、シフト交換、給与などそれ以外の機能は、個別に有効化できる独立したバンドルとして提供されます。不要な機能は無効にして軽量に保つことも、[独自のバンドルを作成する](https://github.com/AudricSan/Kintai/wiki/%E3%83%90%E3%83%B3%E3%83%89%E3%83%AB%E3%82%92%E4%BD%9C%E6%88%90%E3%81%99%E3%82%8B)こともできます。詳細は [アーキテクチャ (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%82%A2%E3%83%BC%E3%82%AD%E3%83%86%E3%82%AF%E3%83%81%E3%83%A3) をご覧ください。
- **実際にテストされています。** コア、リポジトリ、コントローラーをカバーする3,000件以上のPHPUnitテストが、GitHub Actions上でプッシュのたびに実行されます。

---

## 主な機能

**シフト管理** — シフトとシフト種別のCRUD（中間テーブルにより種別を複数店舗で共有可能）、リスト・カレンダー・週・日・ガントチャート形式のタイムライン表示、ドラッグ＆ドロップ、一括操作、印刷用タイムライン出力、重複の検出、視覚解析と信頼度スコアリングによるExcelインポート。

**勤怠管理** — リアルタイムタイマー付きの打刻、管理者による打刻編集、シフト・休憩・時給・控除に基づく共通の計算処理による給与自動概算。

**オープンシフトとシフト交換** — 従業員は未割り当てのシフトに応募したり、同僚に直接交換を申し込んだりできます。マネージャーが承認・却下し、重複は自動で確認されます。

**休暇と勤務可能時間** — 週次の勤務可能時間の登録と休暇申請、マネージャーによる承認フロー。

**従業員向けセルフサービス** — 個別ダッシュボード、iCalフィード、本人による打刻。

**人事書類** — 従業員の登録時に自動生成される採用レポート、退職レポート、期間の自動入力とPDF出力に対応した給与レポート。

**店舗写真** — 売場写真の週次提出と管理、同じ日の提出の自動集約。

**コミュニケーション** — スレッド形式の社内メッセージング（SSEによるリアルタイム更新）、トースト通知と既読/未読状態を備えた通知センター、任意のプッシュ通知（Firebase Cloud Messaging）。

**日報** — 売上・来客数・人件費などの店舗別KPIレポート、下書き→提出→承認のワークフロー、PDF出力（mPDF、CJKフォント対応）、自動承認スケジュール、メール送信。

**アクセス制御** — データベースで管理する役割と権限（RBAC）。店舗単位または全体に割り当てられ、WebとAPIの両方のルートで専用ミドルウェアが確認します。

**REST API** — バージョン管理された `/api/v1`、Bearerトークン認証、ページネーション対応で、コアの全リソースと各バンドル独自のエンドポイントを網羅。リファレンス：[APIリファレンス (wiki)](https://github.com/AudricSan/Kintai/wiki/API%E3%83%AA%E3%83%95%E3%82%A1%E3%83%AC%E3%83%B3%E3%82%B9)。

**インストール可能なPWA** — ホーム画面への追加、オフラインページ、不安定な接続に備えた画面のキャッシュに対応。

**運用機能** — GitHub Releasesからのワンクリック自己更新（進捗バーとバックアップ／ロールバックの自動セーフティネット付き）、SQLite/MySQLのバックアップと復元、外部スケジューラー向けのトークン保護されたcronエンドポイント。

詳細は [アーキテクチャ (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%82%A2%E3%83%BC%E3%82%AD%E3%83%86%E3%82%AF%E3%83%81%E3%83%A3) と [データベース戦略 (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%83%87%E3%83%BC%E3%82%BF%E3%83%99%E3%83%BC%E3%82%B9%E6%88%A6%E7%95%A5) をご覧ください。

---

## 権限と業務フロー

| 権限 | 範囲 |
| :--- | :--- |
| オーナー | 全店舗、監査ログ、全体設定、バンドルと役割の管理 |
| 店舗マネージャー/管理者 | 担当店舗のシフト、人員、休暇、交換、レポート、統計 |
| スタッフ | 自分のシフト、打刻、休暇、交換、オープンシフト、メッセージ |

これらの役割に加えて、細かな権限をインスタンスごとに設定できます（上記の「アクセス制御」を参照）。

典型的な流れ：シフト作成・インポート → コンフリクト確認 → 従業員へ通知 → 勤怠打刻 → 日報承認 → 給与概算。

---

## はじめに

### 動作要件

- PHP 8.3以上、Composer 2.x。OPcache の JIT は無効のままにしてください（PHP の既定値）。PHP 8.3 ではサーバーがクラッシュすることがあります。
- `pdo_sqlite` または `pdo_mysql`、`mbstring`、`gd`、`intl`

### ローカルインストール

```bash
git clone https://github.com/AudricSan/Kintai.git
cd Kintai
composer install
php -S 127.0.0.1:8000 -t public
```

続けて `http://127.0.0.1:8000/install.php` を開いてください — Webインストーラーが `config/database.local.php` を作成し、マイグレーションを実行、管理者アカウントを作成し、選択したインスタンスの言語を保存して（`.env` の `APP_LOCALE`、後からインスタンス設定で変更可能）ログインし、設定アシスタント（`/admin/setup`）を開きます：ライセンスキーを入力するか無料プランで続行し、インストールするバンドル（機能）を選びます——ライセンスで許可された数まで（無料プランは4つ）。バンドルはバンドルカタログからダウンロードされ、インストールできなかったものはカタログから再試行できるよう一覧表示されます。 インストーラーは書き込みの前にサーバーの必要条件（PHP のバージョン、拡張、書き込み可能なフォルダー）を確認し、失敗したインストールはすべて元に戻されるため、原因を直してそのまま再試行できます。

インストーラーは、インストールに使ったアドレスをインスタンスの**公開URL**としても記録します。これはメール内リンク（パスワード再設定）に使われます。ユーザーが別のアドレスで Kintai にアクセスする場合は、オーナー設定（`/admin/owner-settings`）で確認してください。環境変数 `APP_URL` が設定されている場合はそちらが優先されます。公開URLがないと、パスワード再設定メールは送信されず、オーナーに警告が表示されます。

ブラウザーを使わずにインストールする場合（スクリプトによるデプロイ）は、`scripts/provision.php` がコマンドラインで同じ処理を行います。デフォルトは SQLite で、MySQL の場合は `--db-driver=mysql` と `--db-*` オプションを使い、環境変数がフォールバックになります（スクリプト冒頭を参照）。公開URLを推測できるリクエストがないため、`--app-url` を指定してください。インスタンスの言語は、`--locale=fr` または `--locale=ja` を指定しない限り英語です（Web インストーラーと同じ既定値）：

```bash
php scripts/provision.php --admin-email=admin@example.com --admin-password='…' --app-url=https://kintai.example.com
```

### Webサーバー

配信するのは `public/` だけです。Webサーバーのドキュメントルート（Apacheの `DocumentRoot`、nginxの `root`）をそこに向けてください——リポジトリのルートに向けてはいけません。向けてしまうと、`.env`、`storage/app/database.sqlite`、バックアップ、ソースコードがダウンロードできてしまいます。`php -S … -t public` はすでにそうなっています。Apacheでは、サーバー（または共有ホスティングの `www/` フォルダー）がそれでもリポジトリのルートを指している場合、ルートの `.htaccess` がすべてのリクエストを `public/` へ透過的に書き換えます。URLはそのままきれいに保たれ、`public/` の外側には一切アクセスできず、サブフォルダー（`/Kintai/`）からでも動作します。`storage/.htaccess` が拒否するのは、実在する技術用サブフォルダー（`app`、`backups`、`bundles`、`cache`、`logs`、`uploads`）だけです。Apacheは書き換えの*前*に元の `/storage/…` のURLでこのファイルを確認するため、すべてを拒否すると、アクセス制御付きの `/storage/{path}` ルートが配信する写真やアバターまで403になります。nginxには同等の仕組みがないため、`root` を正しく設定する必要があります。

Apache では `public/.htaccess` が HTTP のリクエストをすべて HTTPS へリダイレクトします（301）。ただし、ローカル開発用のホスト（`localhost`、`127.x`、`[::1]`、`*.test`、`*.localhost`、プライベートネットワークのアドレス）と、TLS を終端するプロキシやホスティングによってすでに HTTPS と示されたリクエスト（`X-Forwarded-Proto: https`）は除きます。本番サイトは有効な証明書を使って HTTPS で配信してください。

### アップデート

```bash
php scripts/db-migrate.php --dry-run   # 未適用のマイグレーションを確認
php scripts/db-migrate.php             # 適用する
```

オーナーは `/admin/update` からワンクリックでアップデートすることもできます。チャンネル（安定版/ベータ/アルファ）を選ぶと、先にデータベースとコードをバックアップしてから該当するGitHub Releaseを取得し、進捗をリアルタイムに表示します。

---

## 技術スタック

独自設計のPHP 8.3 MVC — LaravelもSymfonyも使用せず、ORMとして `illuminate/database`（Eloquent）のみを採用。SQLiteまたはMySQLを設定で切り替え可能。サーバーサイドレンダリングのPHPビュー、モジュール化されたvanilla CSS/JS、ビルドツール不要。

```
public/index.php        → フロントコントローラー
src/Core/                → フレームワーク本体：DIコンテナ、ルーター、ミドルウェア、リポジトリ、サービス
src/Contract/            → コアとバンドルの間のバージョン管理された契約
storage/bundles/         → インストール済みのバンドル（DailyReport、Messaging、ShiftSwap、TimeOffなど）。それぞれ独自のリポジトリから配布
src/UI/                  → Web/APIコントローラー、PHPビュー
public/assets/           → モジュール化されたCSS/JS、ビルド不要
database/migrations/php/ → 単一スキーマからSQLite・MySQL双方に対応するEloquentマイグレーション
```

さらに詳しく：[アーキテクチャ (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%82%A2%E3%83%BC%E3%82%AD%E3%83%86%E3%82%AF%E3%83%81%E3%83%A3) · [データベース戦略 (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%83%87%E3%83%BC%E3%82%BF%E3%83%99%E3%83%BC%E3%82%B9%E6%88%A6%E7%95%A5) · [マルチテナンシー (wiki)](https://github.com/AudricSan/Kintai/wiki/%E3%83%9E%E3%83%AB%E3%83%81%E3%83%86%E3%83%8A%E3%83%B3%E3%82%B7%E3%83%BC)

---

## コントリビュート

バグ報告、機能提案、プルリクエストなど、あらゆる形の貢献を歓迎します。

```bash
composer install
./vendor/bin/phpunit
```

PRを開く前に [CONTRIBUTING.ja.md](CONTRIBUTING.ja.md)（コーディング規約：strict types、コンストラクタインジェクション、Gitのワークフローなど）をご確認ください。脆弱性を発見した場合は、公開issueではなく [SECURITY.ja.md](SECURITY.ja.md) の手順に従って非公開で報告してください。

---

## ロードマップ

**次のステップ**
- [ ] 従業員とマネージャー向けのネイティブモバイルアプリ — プッシュ通知API（デバイストークン、Firebase Cloud Messagingの中継）はすでに用意されています
- [ ] スケジューリングのタイムライン上にコンフリクトを視覚的に表示
- [ ] 給与計算、シフト交換、オープンシフト、通知機能を対象とした重点的なテスト追加

**将来的に**
- [ ] 給与データのCSV/XMLエクスポート
- [ ] Slack、LINE、Teams向けの送信Webhook
- [ ] Webインターフェースの対応言語の追加（現状はFR/EN/JA）
- [ ] 複数店舗をまたいだ分析・レポートダッシュボード

変更履歴の全体は [CHANGELOG.ja.md](CHANGELOG.ja.md) をご覧ください。

---

## ライセンス

[GNU Affero General Public License v3.0](../../LICENSE)。Kintaiは商用利用を含め自由に利用・改変・再配布できますが、改変版をネットワークサービスとして提供する場合は、そのソースコードを公開する義務があります。全文は [LICENSE](../../LICENSE) を参照してください。
