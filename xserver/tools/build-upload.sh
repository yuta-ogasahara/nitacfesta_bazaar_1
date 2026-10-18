#!/usr/bin/env bash
# XServer にアップロードするファイル一式を dist/ に作る（テストや手元用のツールは含めない）
#   bash xserver/tools/build-upload.sh
# → xserver/dist/nitacfesta.com/ の中身を、XServer の nitacfesta.com/ にそのままアップロードする
set -euo pipefail

XSERVER="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$XSERVER/dist"
OUT="$DIST/nitacfesta.com"

rm -rf "$DIST"
mkdir -p "$OUT/public_html" "$OUT/bazaar-app"

cp -R "$XSERVER/public_html/Bazaarforms" "$OUT/public_html/"
cp -R "$XSERVER/bazaar-app/lib" "$OUT/bazaar-app/"
cp "$XSERVER/bazaar-app/.htaccess" "$XSERVER/bazaar-app/config.example.php" "$OUT/bazaar-app/"

# 手元で作った config.php があれば一緒に入れる（無ければアップロード後にサーバー上で作る）
if [[ -f "$XSERVER/bazaar-app/config.php" ]]; then
  cp "$XSERVER/bazaar-app/config.php" "$OUT/bazaar-app/"
  echo "config.php を含めました（秘密の値が入っているので zip の扱いに注意）"
else
  echo "config.php はまだありません。アップロード後に bazaar-app/config.example.php をコピーして作ってください"
fi

# 文法チェック（XServer に上げてから 500 エラーで気づかないように）
find "$OUT" -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null

(cd "$DIST" && python3 -m zipfile -c nitacfesta.com.zip nitacfesta.com)
echo "作成: $DIST/nitacfesta.com.zip"
(cd "$DIST" && find nitacfesta.com -type f | sort)
