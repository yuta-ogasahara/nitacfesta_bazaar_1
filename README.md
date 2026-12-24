# 明石高専祭 バザー王投票（NFC 投票システム）

食品を購入した来場者が NFC タグ（NXP NTAG 424 DNA）にスマホをタッチすると投票権を 1 個獲得し、
貯めた投票権を好きな団体にまとめて投票できるシステムです。

**本番は `php/` の PHP 版（XServer + MySQL）です。** `app/` `lib/` `supabase/` にある Next.js 版は最初に作ったもので、今は使っていません。

---

## PHP 版（本番）

### 毎年の作業（すべて管理画面 `/Bazaarforms/admin/` でできる）

1. **年度の切り替え** … 前の年の記録を保存して空にする。「準備中」になる
2. **団体** … 今年の団体を登録する（Excel から貼り付けできる）
3. **タグ・QR** … スマホで「タッチで登録」を始め、タグに 1 枚ずつタッチして団体を選ぶ
4. **集計** … 当日「投票の受付を始める」、終わったら「投票を締め切る」を押し、CSV を保存する

ドメイン・URL・鍵（`sdm_mac_key`）が変わらなければ、タグは書き直さずに毎年使えます。

### サーバーに置くとき

1. XServer のサーバーパネル「MySQL設定」で、データベースとユーザーを作り、ユーザーに権限を付ける
2. `php/bazaar-app/` を `public_html` の外（`nitacfesta.com/bazaar-app/`）に、`php/public_html/Bazaarforms/` を `public_html/Bazaarforms/` に置く
3. `bazaar-app/config.example.php` を `config.php` にコピーして値を書く。**`sdm_mac_key` は今タグに入っている鍵と同じにする**
4. 管理画面を開く。テーブルは自動で作られる

PHP 8.1 以上、MySQL 5.7 以上または MariaDB 10.5 以上が必要です。

### Supabase 版からの引っ越し（1 回だけ）

`config.php` に `supabase_url` と `supabase_service_role_key` を残したまま管理画面を開くと、取り込みの画面が出ます。
前の年のタップの記録も取り込むので、前の年の URL は引っ越し後も使えません。
**取り込まずに始めると、前の年に使われた URL がもう一度使えてしまいます。** 取り込んだら Supabase の 2 行は消してかまいません。

### なくしてはいけないもの（このリポジトリには入っていない）

- `config.php`（`sdm_mac_key` など）
- タグのマスターキー（Key 0）のファイル。なくすと、今のタグは二度と書き直せない

### タグ書き込みスクリプト（`tools/ntag/`）

`new_tags.py`（新品のタグの書き込み）は DB を使わないので、そのまま使えます。書き込んだタグは管理画面の「タッチで登録」で登録します。
`add_tags.py` `assign.py` `demo_suspicious.py` は Supabase に書き込むので、MySQL 版では使えません。

### テスト

```bash
TEST_DB_PORT=3306 TEST_DB_USER=... TEST_DB_PASSWORD=... php tests/php/run.php
```

`bazaar_test` というデータベースの中身をすべて消して使います。

---

# 以下は Next.js 版（今は使っていない）の説明

- Next.js 16 (App Router) + TypeScript
- Supabase (PostgreSQL)
- Vercel デプロイ前提（リージョン `hnd1` = 東京）

---

## 仕組み

```
[タグにタッチ]
   │  https://<ドメイン>/t?uid=...&ctr=...&cmac=...
   ▼
GET /t  (Node.js runtime)  … 副作用なし
   1. 形式チェック（uid 14桁 / ctr 6桁 / cmac 16桁 HEX）
   2. CMAC 検証（AES-128, timingSafeEqual による定数時間比較）
   3. POST /t を自動送信する小さなページを返す
   ▼  （ブラウザが JavaScript で自動送信）
POST /t
   4. 同一オリジン確認 → CMAC 再検証
   5. DB 関数 redeem_tap()  … uid+ctr の記録と残高 +1 を 1 トランザクションで実行
   ▼
303 → /?tap=ok             （成功）
    → /?tap=already        （同じ人が同じURLを再読み込み：付与済み）
    → /tap-error?reason=used    「このURLは使用済みです」
    → /tap-error?reason=invalid （改ざん・偽造）
    → /tap-error?reason=retry   （DB/通信障害：同じURLで再試行できる）
```

| パス | 内容 |
|---|---|
| `GET /t` | タップ受付 |
| `GET /` | 投票画面（残高・団体一覧・増減ボタン・投票履歴） |
| `POST /api/vote` | 投票確定（冪等性キー付き） |
| `GET /admin` | 管理画面（Basic 認証） |
| `GET /api/admin/stats` | 管理画面用 JSON（Basic 認証） |
| `POST /api/admin/voting` | 投票の締め切り / 再開（Basic 認証 + 同一オリジンのみ） |
| `GET /api/admin/export?type=...` | CSV（`organizations` / `stores` / `suspicious` / `taps` / `votes`） |

### 設計上のポイント

- **CMAC 検証**: NXP AN12196 に従い、`SV2 = 3CC3 0001 0080 ‖ UID ‖ CTR(LSB first)` からセッション鍵を導出し、
  `CMAC(セッション鍵, 空)` の奇数バイト 8 バイトと比較します（`lib/cmac.ts`）。
  AN12196 の公開例と RFC 4493 のテストベクタで検証済みです。
- **リプレイ防止**: `taps` テーブルの主キーが `(uid, ctr)`。他人が同じ URL を開くと「このURLは使用済みです」。
  同じセッションでの再読み込み（応答前に通信が切れた等）は「受け取り済み」として成功扱いにし、二重付与しません。
- **URL を開いただけ（GET）では投票権を消費しません**。メッセージアプリのリンクプレビューや
  セキュリティ製品の URL 検査が先にアクセスしても、JavaScript を実行しないため消費されません。
  実際にブラウザで開いたときだけ、自動送信される POST で投票権が付与されます。
- **ctr の単調増加チェックはしていません**。電波不良で送信できなかった URL を後から再試行したとき、
  その間に他の人がタップしていても投票権を失わないようにするためです（CMAC で偽造は防げます）。
- **セッション**: `proxy.ts` が初回アクセス時に 256bit 乱数トークンを発行（`bz_sid`, httpOnly / Secure / SameSite=Lax / 3日）。
  DB にはトークンの **SHA-256 のみ** を保存します。Cookie が消えた場合の救済はありません（画面に明記）。
- **投票**: DB 関数 `cast_votes()` がセッション行を `FOR UPDATE` でロックしてから、
  冪等性キー確認 → 団体・残高検証 → 減算と票の記録 を 1 トランザクションで実行します。
  クライアントは同じ投票内容の再送に同じキーを使うので、通信エラー後に再度押しても二重投票になりません。
- **権限**: 全テーブル RLS 有効・ポリシーなし。関数は `service_role` のみ実行可。
  Supabase のキーはサーバー側でのみ使い、ブラウザには一切渡しません。

---

## セットアップ

### 1. Supabase

1. Supabase でプロジェクトを作成（リージョンは **Northeast Asia (Tokyo)** 推奨）
2. SQL Editor で `supabase/schema.sql` を実行（何度実行しても安全）
3. 投票先団体と店舗を登録する。`supabase/seed.sql` を編集して実行するか、Table Editor で直接編集
   - `organizations`: 投票先団体。`is_active=false` にすると投票画面から消えます。`sort_order` で並び順
   - `stores`: タグ UID と店舗名の対応（任意。未登録 UID も受け付け、管理画面では「未登録」と表示）
4. Project Settings → API から `Project URL` と `service_role` キーを控える

### 2. 環境変数

`.env.example` を `.env.local` にコピーして設定します。

| 変数 | 必須 | 説明 |
|---|---|---|
| `SUPABASE_URL` | ✔ | Supabase の Project URL |
| `SUPABASE_SERVICE_ROLE_KEY` | ✔ | service_role キー（**絶対に公開しない**） |
| `SDM_MAC_KEY` | ✔ | NTAG 424 DNA の SDM MAC 計算に使う AES-128 鍵（HEX 32 桁）。全タグ共通 |
| `ADMIN_USER` | ✔ | 管理画面 Basic 認証のユーザー名 |
| `ADMIN_PASSWORD` | ✔ | 管理画面 Basic 認証のパスワード（未設定だと管理画面には誰も入れません） |
| `SUSPICIOUS_TAP_THRESHOLD` |  | この回数以上タップしたセッションを要注意表示（既定 10） |
| `SUSPICIOUS_BURST_WINDOW_SEC` |  | 「短い時間」の長さ（秒、既定 300 = 5分） |
| `SUSPICIOUS_BURST_COUNT` |  | 「短い時間」にこの回数以上タップしたセッションを要注意表示（既定 6） |

鍵の生成例:

```bash
node -e "console.log(require('crypto').randomBytes(16).toString('hex').toUpperCase())"
```

### 3. ローカル実行

```bash
npm install
npm run dev        # http://localhost:3000
npm test           # 単体テスト
npm run build      # 本番ビルド確認
```

> Cookie に `Secure` を付けているため、ローカルでは `localhost`（Chrome/Firefox は http でも可）で確認してください。
> スマホ実機での確認は Vercel のプレビュー環境（https）を使うのが確実です。

タグなしで動作確認する場合は、タグと同じ URL をスクリプトで生成できます（Node 22.18 以降）:

```bash
# SDM_MAC_KEY=<.env.local と同じ鍵> npm run tap-url -- <uid> <ctr(10進)> <ベースURL>
SDM_MAC_KEY=00112233445566778899AABBCCDDEEFF npm run tap-url -- 04A1B2C3D4E5F6 1 http://localhost:3000
```

ctr を 1, 2, 3… と変えれば複数回のタップを再現でき、同じ URL を別のブラウザで開くと「使用済み」になります。

### 4. Vercel デプロイ

1. リポジトリを Vercel にインポート
2. Settings → Environment Variables に上記の環境変数を登録
3. デプロイ。`vercel.json` で関数リージョンを東京（`hnd1`）に固定しています（Supabase も東京にすると、タップ → 画面表示が速くなります）
4. 独自ドメインを使う場合は、タグに書き込む URL のドメインと一致させること

---

## NTAG 424 DNA に書き込む URL テンプレート

NDEF の URI レコードに次の URL を書き込み、SDM（Secure Dynamic Messaging）で
**UID ミラー・SDMReadCtr ミラー・SDMMAC ミラー** を有効にします（PICCData は暗号化しない平文ミラー）。

```
https://vote.example.com/t?uid=00000000000000&ctr=000000&cmac=0000000000000000
                               └─ UID (14桁) ─┘    └ctr 6桁┘      └── MAC 16桁 ──┘
```

タップ時には、例えば次のように置き換わります:

```
https://vote.example.com/t?uid=04A1B2C3D4E5F6&ctr=00002A&cmac=0E0FFFB31F4C25E8
```

（鍵 `00112233445566778899AABBCCDDEEFF` の場合の実際の値）

### SDM 設定の要点（NXP TagXplorer / NFC Developer App など）

| 項目 | 設定 |
|---|---|
| File | NDEF ファイル（File 02） |
| SDM | 有効 |
| UID mirror | 有効（ASCII）。オフセット = `uid=` の直後 |
| SDMReadCtr mirror | 有効（ASCII）。オフセット = `ctr=` の直後 |
| PICCData 暗号化 | **無効**（SDMMetaRead = `E`：平文ミラー） |
| SDMFileRead key | `SDM_MAC_KEY` と同じ鍵を入れたキー番号（例: Key 1。Key 0 = マスターキーは避ける） |
| SDMMACInputOffset | **SDMMACOffset と同じ値**（= `cmac=` の直後）。MAC の対象データを空にする |
| SDMMACOffset | `cmac=` の直後 |
| SDMReadCtr limit | 無効（または十分大きく） |

- 本システムは「MAC の対象データが空」の構成（`SDMMACInputOffset == SDMMACOffset`）を前提としています
- 全タグで同じ `SDM_MAC_KEY` を使います。タグのマスターキー（Key 0）は必ず既定値から変更してください
- 設定後、タグを実機でタッチし、`/t` で「投票権を1個獲得しました！」と表示されることを確認してください

---

## 当日の運用メモ

- 通信が不安定でタップ処理が失敗した場合は「もう一度試す」ボタンが表示されます。投票権は失われません
- 来場者には「タグにタッチして開いたブラウザのまま投票する」「プライベートブラウズは使わない」よう案内してください
- 管理画面の得票数・店舗別タップ数は 10 秒ごとに自動更新されます（画面が裏にある間は止まります）
- 「不正が疑われるセッション」は集計が重いため、「調べる」ボタンを押したときだけ集計します。
  短時間の連続タップや極端なタップ数を表示しますが、まとめ買いで続けてタッチした来場者も含まれます
- 管理画面の「投票を締め切る」で投票の受付を終了します。締め切り後はタッチしても投票権は付与されず、投票もできません。
  誤って押した場合は「受付を再開する」で戻せます。締め切ったら団体別得票と全投票の CSV を保存してください
- 既存の Supabase プロジェクトを更新するときは `supabase/migrations/` の SQL を番号順に実行してください
- 集計の確定時は CSV エクスポートで保存してください

## ディレクトリ構成

```
app/
  page.tsx              投票画面
  vote-form.tsx         投票 UI（クライアント）
  t/route.ts            タップ受付
  tap-error/page.tsx    タップ時のエラー画面
  api/vote/route.ts     投票確定
  admin/                管理画面
  api/admin/            管理用 API（統計・CSV）
lib/
  cmac.ts               AES-CMAC / SUN 検証
  tap.ts                タップ処理本体（DB 抽象化）
  session.ts            セッション Cookie
  vote.ts               投票リクエスト検証
proxy.ts                セッション Cookie 発行・管理画面 Basic 認証
supabase/schema.sql     スキーマ・DB 関数
supabase/seed.sql       サンプルデータ
tests/                  単体テスト（Vitest）
```
