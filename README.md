# Certify LMS

マルチ資格対応の資格学習プラットフォームです。受講生は資格ごとの教材で学習し、演習問題・模擬試験で理解度を確かめながら、コーチの面談サポートを受けて資格取得を目指せます。

> プロジェクト構造・ドメインモデル・コードの読み進め方は [ONBOARDING.md](./ONBOARDING.md) を参照してください。

## 主な機能

| ロール | 機能 |
|---|---|
| 受講生（student） | 教材閲覧 / 演習問題・苦手分野ドリル / 模擬試験（分野別ヒートマップ・合格可能性スコア）/ 面談予約 / チャット / 学習時間・進捗・ストリーク管理 / 修了証の受領 |
| コーチ（coach） | 教材・演習問題・模試の管理 / 担当受講生の進捗フォロー / 面談対応・面談メモ / チャット |
| 管理者（admin） | ユーザー招待・管理 / 資格・資格分類マスタ管理 / 資格へのコーチ割当 / 面談回数の付与 / 全体ダッシュボード |

## 動作環境

- Docker Desktop / Docker Compose
- 開発環境は Laravel Sail で構築します（PHP コンテナ・MySQL・Mailpit・phpMyAdmin を起動）

## 環境構築手順

### 1. リポジトリの clone

```bash
git clone <このリポジトリの URL>
cd <リポジトリ名>
```

### 2. 環境変数ファイルの作成

```bash
cp .env.example .env
```

`.env.example` は Sail 向けに設定済みのため、コピーするだけでローカル開発を始められます（外部サービス連携のキーは後述）。

### 3. 依存パッケージのインストール（初回のみ）

`vendor/` がまだ無いため、初回のみ Docker 経由で Composer を実行します。

```bash
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs
```

### 4. Sail エイリアスの設定（推奨）

```bash
alias sail='./vendor/bin/sail'
```

以降のコマンドはこのエイリアス前提で記載します（未設定の場合は `./vendor/bin/sail` に読み替えてください）。

### 5. コンテナの起動

```bash
sail up -d
```

### 6. アプリケーションの初期化

```bash
sail artisan key:generate
sail artisan storage:link
sail artisan migrate:fresh --seed
```

`storage:link` は教材画像・プロフィール画像の配信に必要です。`migrate:fresh --seed` でテーブル作成とデモデータ投入が行われます（いつでも再実行してデータを初期状態に戻せます）。

### 7. フロントエンドのビルド

```bash
sail npm install
sail npm run build
```

Blade / CSS / JS を編集しながら開発する場合は、`build` の代わりに `sail npm run dev` を起動したままにしてください（Vite のホットリロードが効きます）。

### 8. 動作確認

http://localhost:8000 にアクセスし、下記の[ログインアカウント](#ログインアカウント)でログインできればセットアップ完了です。

## 開発環境 URL

| 用途 | URL |
|---|---|
| アプリケーション | http://localhost:8000 |
| phpMyAdmin（DB 確認） | http://localhost:8080 |
| Mailpit（メール確認） | http://localhost:8025 |

アプリケーションが送信するメール（招待メールなど）はすべて Mailpit に届きます。実際のメールは送信されません。

## 通知・メール配信のキュー運用

通知・メールは DB キューで非同期処理します。Sail 起動後、`.env` の `QUEUE_CONNECTION=database` を確認し、既存環境では最新の Migration を適用してください。

```bash
sail artisan migrate
sail artisan config:clear
```

### Worker の起動

アプリケーションとは別のターミナルで、以下を起動したままにします。

```bash
sail artisan queue:work
```

Worker が停止している間は、Job が `jobs` テーブルに残り、通知・メールの配信は進みません。停止は `Ctrl+C`、コード変更後は `sail artisan queue:restart` で既存 Worker を終了させ、再起動します。

### 失敗 Job の確認・再投入

通知・招待メール・個別のお知らせ配信では、初回を含む最大4回の試行と、10秒・30秒・60秒の段階的な待機を設定しています。最終的に失敗した Job は `failed_jobs` に記録されます。

```bash
sail artisan queue:failed                   # 失敗 Job の一覧
sail artisan queue:retry <JobのUUID>        # 指定 Job をキューへ再投入
sail artisan queue:retry-batch <バッチID>   # バッチ内の失敗 Job を再投入
```

`queue:failed` で対象を確認し、失敗原因を解消してから再投入してください。バッチIDは `job_batches` テーブルで確認できます。再投入した Job は稼働中の Worker が処理します。既に送信済みのメールが重複しないかにも注意し、必要な Job だけを再投入してください。

## ログインアカウント

`migrate:fresh --seed` 後、以下の固定アカウントが使えます（パスワードはすべて `password`）。

| ロール | メールアドレス | 備考 |
|---|---|---|
| 管理者 | admin@certify-lms.test | 全機能にアクセス可能 |
| コーチ | coach@certify-lms.test | IT 系資格の担当 |
| コーチ | coach2@certify-lms.test | ビジネス系資格の担当 |
| 受講生 | student@certify-lms.test | 受講中の資格・学習履歴・面談などのデモデータ付き |

このほか、ライフサイクル（招待中 / 受講中 / 卒業 / 退会）を網羅したデモユーザーが投入されます。

> 本サービスは**招待制**です。公開の会員登録画面はありません。新規ユーザーを作るには、管理者でログイン → ユーザー管理から招待 → Mailpit で招待メールの URL を開く → オンボーディング登録、という流れになります。

## テスト

```bash
sail artisan test                  # 全テスト実行
sail artisan test --filter=Xxx    # クラス名・メソッド名で絞り込み
```

## コード整形

Laravel Pint を使用しています。コミット前に実行してください。

```bash
sail bin pint --dirty    # 変更ファイルのみ整形
sail bin pint --test     # 整形漏れの確認（CI 相当のチェック）
```

## 使用技術

- PHP 8.5 / Laravel 10
- MySQL 8.4
- Laravel Fortify（認証）/ Laravel Sanctum（API 認証）
- Blade + Tailwind CSS + Vite（JavaScript は素の JS、フレームワーク不使用）
- PHPUnit / Laravel Pint
- league/commonmark（教材本文の Markdown レンダリング）
- Pusher（チャットのリアルタイム配信）
- Docker（Laravel Sail）

## 環境変数

`.env.example` をコピーしてローカルの設定を用意します（メールは Mailpit に配信されます）。Googleカレンダー連携には以下の追加設定が必要です。

- `PUSHER_*` — チャットのリアルタイム配信に使用します。有効にする場合は Pusher のキーを取得して設定し、`BROADCAST_DRIVER=pusher` に変更してください。未設定（既定の `BROADCAST_DRIVER=log`）でもメッセージの送受信自体は動作し、相手画面へのリアルタイム反映のみ行われません

新しい環境変数やセットアップ手順を追加した場合は、`.env.example` と本 README に追記し、チームの誰でも環境を再現できる状態を保ってください。

## Googleカレンダー連携

1. Google Cloudで Google Calendar API を有効にし、ウェブアプリケーション用の OAuth クライアントを作成します。 [Googleの公式セットアップ手順](https://developers.google.com/identity/protocols/oauth2/web-server#prerequisites)
2. OAuth クライアントの「承認済みのリダイレクト URI」に、LMSのコールバックURLを登録します。ローカルで `http://localhost:8000` を使う場合は `http://localhost:8000/settings/google-calendar/callback` です。
3. `.env` の `GOOGLE_CLIENT_ID` と `GOOGLE_CLIENT_SECRET` に発行された値を設定し、`GOOGLE_REDIRECT_URI` を手順2のURLと一致させます。
4. コーチとしてログインし、設定の面談タブから「Googleカレンダーと連携する」を選びます。

### 本番運用時の認証情報

Google連携のアクセストークン・リフレッシュトークンは、
本番運用では暗号化して保存することを推奨します。
認証情報の暗号化処理の実装は、本チケットの対象外です。

## Stripe Webhook のローカル動作確認

1. Sail を起動し、`sail artisan migrate` で最新の Migration を適用します。Stripe のテスト環境で取得した `sk_test_` から始まる API キーを、LMS の `.env` の `STRIPE_SECRET_KEY` に設定します。
2. [Stripe CLI](https://docs.stripe.com/stripe-cli/install?locale=ja-JP) をインストールし、同じテスト環境のアカウントでログインします。ホスト側のターミナルで通知の転送を開始し、起動したままにします。LMS のポートを変更している場合は転送先にも同じポートを指定します。

   ```bash
   stripe login
   stripe listen \
     --events checkout.session.completed,checkout.session.async_payment_succeeded,checkout.session.async_payment_failed,checkout.session.expired \
     --forward-to http://localhost:8000/webhooks/stripe
   ```

3. `stripe listen` に表示された `whsec_` から始まる署名シークレットを、`.env` の `STRIPE_WEBHOOK_SECRET` に設定します。設定キャッシュを使っている場合は `sail artisan config:clear` を実行します。
4. 学習中の受講生で LMS にログインし、`http://localhost:8000/meeting-quota/checkout` から公開中のパックを購入します。Stripe Checkout ではテストカード番号 `4242 4242 4242 4242`、将来の有効期限、任意の3桁の CVC を使用します。
5. Stripe CLI に `checkout.session.completed` の転送と LMS からの `204` が表示されることを確認します。LMS の購入完了画面と面談回数履歴を開き、購入した回数が残数に一度だけ反映されたことを確認します。`204` は通知への応答なので、付与結果は LMS の画面でも確認します。

`stripe trigger checkout.session.completed` は通知経路の確認に使えます。LMS の購入記録と紐づいた通知で付与まで確認する場合は、手順4のように LMS の購入画面から決済を開始します。

[Stripe 公式のローカル Webhook テスト手順](https://docs.stripe.com/webhooks?locale=ja-JP#local-listener)

## Gemini AI相談の設定

1. [Google AI Studio](https://aistudio.google.com/apikey)でGemini APIキーを取得します。
2. `.env`に`GEMINI_API_KEY`と`GEMINI_MODEL`を設定します。モデル名は利用するモデルのIDを指定してください。

```dotenv
GEMINI_API_KEY=取得したAPIキー
GEMINI_MODEL=利用するモデル名
AI_CHAT_ENABLED=true
AI_CHAT_AUTO_TITLE_ENABLED=true
```

3. 設定キャッシュを使用している場合は、`sail artisan config:clear`を実行します。
4. 学習中の受講生でログインし、AI相談から質問を送信して回答を確認します。

`AI_CHAT_ENABLED=false`でAI相談全体を無効にできます。未設定時は有効です。
`AI_CHAT_AUTO_TITLE_ENABLED=false`で最初のAI回答後のタイトル自動生成のみを無効にできます。未設定時は有効で、無効時も相談とタイトルの手動編集は利用できます。
日次送信上限は受講生1人あたり50回で、失敗した送信も含みます。日付は日本時間を基準に切り替わります。

[Google公式のAPIキー設定手順](https://ai.google.dev/gemini-api/docs/api-key?hl=ja)
