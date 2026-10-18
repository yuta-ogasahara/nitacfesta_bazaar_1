# XServer 版（PHP）

`https://www.nitacfesta.com/Bazaarforms` で動かすための PHP 版です。
仕組み・データベース（Supabase）・画面は Next.js 版と同じで、サーバー側の処理だけを PHP に置き換えています。

- PHP 8.1 以上（openssl・curl 拡張。XServer では標準で有効）
- データベースは Next.js 版と同じ Supabase（`supabase/schema.sql`）をそのまま使う
- Node.js・Vercel・DNS の変更は不要

## ファイルの置き場所

XServer の `nitacfesta.com/` フォルダに、次のようにアップロードします。

```
nitacfesta.com/
  public_html/
    Bazaarforms/        ← xserver/public_html/Bazaarforms/ の中身（.htaccess も忘れずに）
  bazaar-app/           ← xserver/bazaar-app/ の中身（public_html の外。Web からは見えない）
    config.php          ← config.example.php をコピーして作る（秘密の値を書く）
```

`bazaar-app/` を別の場所に置く場合は、`Bazaarforms/_init.php` のパスを書き換えてください。

## アップロード手順

1. アップロードするファイル一式を作る（テストや手元用のツールを除き、PHP の文法チェックもする）

   ```bash
   bash xserver/tools/build-upload.sh
   # → xserver/dist/nitacfesta.com/ と xserver/dist/nitacfesta.com.zip
   ```

2. `xserver/dist/nitacfesta.com/` の中の `public_html/` と `bazaar-app/` を、XServer の `nitacfesta.com/` にアップロードする
   - FTP（FileZilla など）なら、フォルダごとドラッグする。**既存の `public_html/` を上書きしないよう、`Bazaarforms/` だけが増えることを確認する**
   - SSH が使えるなら、zip を `nitacfesta.com/` に置いて `unzip` し、中身を移す
   - `.htaccess` は隠しファイルなので、FTP ソフトで「隠しファイルを表示」にして送られたか確認する
3. サーバー上で `bazaar-app/config.example.php` をコピーして `bazaar-app/config.php` を作り、値を入れる（下の「セットアップ」）
4. 手元から確認する（データは変えない）

   ```bash
   php xserver/tools/check-deploy.php https://www.nitacfesta.com/Bazaarforms
   ```

5. ブラウザで管理画面にログインし、`make-tap-url.php` で作った URL でタップ → 投票まで一度試す

## セットアップ

1. Supabase の準備は Next.js 版の README と同じ（`supabase/schema.sql` を実行し、団体・店舗を登録）
2. `bazaar-app/config.example.php` を `bazaar-app/config.php` にコピーし、値を設定する

   | 項目 | 説明 |
   |---|---|
   | `supabase_url` | Supabase の Project URL |
   | `supabase_service_role_key` | service_role キー（**絶対に公開しない**） |
   | `sdm_mac_key` | NTAG 424 DNA の SDM MAC 鍵（HEX 32 桁）。全タグ共通 |
   | `admin_user` / `admin_password` | 管理画面の Basic 認証（パスワードが空だと誰も入れない） |
   | `suspicious_*` | 不正検知のしきい値（Next.js 版の環境変数と同じ意味） |
   | `base_path` | 公開場所。`/Bazaarforms` |

   Vercel で動かしていた Next.js 版から移る場合は、Vercel の環境変数と**同じ値**を入れれば、
   投票データ・タグの鍵はそのまま引き継がれます。
3. XServer の「PHP Ver.切替」で `nitacfesta.com` が PHP 8.1 以上になっていることを確認する
4. XServer の「SSL設定」で `nitacfesta.com` の SSL が有効になっていることを確認する（Cookie に Secure を付けるため https 必須）
5. ブラウザで `https://www.nitacfesta.com/Bazaarforms/` を開き、投票画面が出ることを確認する
6. `https://www.nitacfesta.com/Bazaarforms/admin/` で管理画面に入れることを確認する

## URL

| URL | 内容 |
|---|---|
| `/Bazaarforms/` | 投票画面 |
| `/Bazaarforms/t?uid=...&ctr=...&cmac=...` | タップ受付（NFC タグに書き込む URL） |
| `/Bazaarforms/admin/` | 管理画面（Basic 認証） |
| `/Bazaarforms/api/admin/export?type=...` | CSV（`organizations` / `stores` / `suspicious` / `taps` / `votes`） |

NFC タグに書き込む URL テンプレート:

```
https://www.nitacfesta.com/Bazaarforms/t?uid=00000000000000&ctr=000000&cmac=0000000000000000
```

SDM の設定（オフセットなど）は Next.js 版の README と同じです。

## 手元での動作確認

```bash
php xserver/tests/run.php        # 単体テスト（CMAC・タップ・投票の検証）
php xserver/tests/e2e.php        # 結合テスト（偽の Supabase を立てて、画面と API を一通り叩く）
```

実際の Supabase につないで画面を見る場合は、`bazaar-app/config.local.php` を作って
（`cookie_secure` は `false`）次のように起動します。

```bash
BAZAAR_CONFIG=xserver/bazaar-app/config.local.php \
  php -S localhost:8080 -t xserver/public_html xserver/tools/dev-router.php
# → http://localhost:8080/Bazaarforms/

# タグと同じ URL を作る
SDM_MAC_KEY=<config と同じ鍵> php xserver/tools/make-tap-url.php 04A1B2C3D4E5F6 1
```

`tools/dev-router.php` は `.htaccess` の URL の書き換えを真似するものです。本番の Apache では `.htaccess` が使われます。

## ファイル構成

```
public_html/Bazaarforms/
  .htaccess             URL の書き換え・Basic 認証ヘッダーの受け渡し
  _init.php             bazaar-app を読み込む
  index.php             投票画面
  t.php                 タップ受付
  tap-error.php         タップ時のエラー画面
  api/vote.php          投票確定
  api/state.php         タブに戻ったときの更新確認
  admin/index.php       管理画面
  api/admin/*.php       管理用 API（統計・不正調査・締め切り・CSV）
  assets/               CSS・JavaScript・ロゴ
bazaar-app/
  config.example.php    設定の見本
  lib/cmac.php          AES-CMAC / SUN 検証
  lib/tap.php           タップ処理本体
  lib/session.php       セッション Cookie
  lib/vote.php          投票リクエスト検証
  lib/supabase.php      Supabase（PostgREST）クライアント
  lib/admin.php         管理画面の集計・Basic 認証
tests/                  単体テスト・結合テスト・偽 Supabase
tools/
  build-upload.sh       アップロードするファイル一式（dist/）を作る
  check-deploy.php      アップロード後に公開 URL を外から確認する
  dev-router.php        手元で php -S を使うときのルーター
  make-tap-url.php      タグと同じ URL を作る
```

## 運用メモ

- エラーは `bazaar-app/logs/php-error.log` に記録されます
- 管理画面の集計は `bazaar-app/cache/` に 5 秒だけ保存して使い回します
- Cookie は `/Bazaarforms` の中だけで使い、nitacfesta.com の他のページには送られません
