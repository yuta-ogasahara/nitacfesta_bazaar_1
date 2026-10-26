"""
書き込み済みのタグの Key 0（マスターキー）を、全タグ共通の新しい鍵に変える。

  python -u change_key0.py 12   … 12 枚処理したら終わる

  1. 初期値（全部 0）の Key 0 で認証
  2. ChangeKey(Key 0) で新しい鍵に変更（鍵バージョン 01）
  3. 新しい Key 0 で認証し直して確認、URL の CMAC も検証
既に新しい Key 0 になっているタグは、確認だけして数に入れる。
"""
import os
import re
import sys
import datetime

import nfc
import ntag424 as n

# 全タグ共通の Key 0。秘密なのでリポジトリには入れない（"KEY0=<32 桁の 16 進>" の 1 行）
KEY0_FILE = os.environ.get(
    "NTAG_KEY0_FILE", os.path.join(os.path.expanduser("~"), "Documents", "nitacfesta-ntag-key0.txt"))
LOG = os.path.join(n.HERE, "key0-log.csv")


def load_key0():
    m = re.search(r"^KEY0=([0-9A-F]{32})$", open(KEY0_FILE, encoding="utf-8").read(), re.M)
    if not m:
        raise SystemExit("Key 0 のファイルが読めません")
    return bytes.fromhex(m.group(1))


def log(uid, status, note=""):
    new = not os.path.exists(LOG)
    with open(LOG, "a", encoding="utf-8") as f:
        if new:
            f.write("time,uid,status,note\n")
        f.write(f"{datetime.datetime.now().isoformat(timespec='seconds')},{uid},{status},{note}\n")


def done_uids():
    if not os.path.exists(LOG):
        return set()
    return {l.split(",")[1] for l in open(LOG, encoding="utf-8") if ",key0-ok," in l}


def verify_tag(t, key0, sdm_key):
    """新しい Key 0 で認証でき、URL の CMAC が正しいか"""
    t.select_app()
    t.authenticate(0, key0)
    t.select_app()
    fs, _ = t.file_settings()
    url = n.url_from_ndef(t.read_ndef())
    ok, info = n.verify_url(url, sdm_key)
    return ok and fs == n.TARGET_SETTINGS, f"{info} settings={'OK' if fs == n.TARGET_SETTINGS else fs}"


def main():
    count = int(sys.argv[1]) if len(sys.argv) > 1 else 1
    key0 = load_key0()
    sdm_key = n.load_new_key()
    written = n.done_uids()  # SDM の書き込みが済んだタグ
    clf = nfc.ContactlessFrontend("usb:054c:06c1")
    finished = 0

    def on_connect(tag):
        nonlocal finished
        uid = tag.identifier.hex().upper()
        if uid in done_uids():
            print(f"[{uid}] Key 0 は変更済みです。外して次のタグを置いてください", flush=True)
            n.beep(True)
            return True
        if uid not in written:
            print(f"[{uid}] SDM の書き込みをしていないタグなので飛ばします", flush=True)
            n.beep(False)
            return True
        t = n.Ntag424(tag)
        ok = False
        try:
            t.select_app()
            try:
                t.authenticate(0, n.DEFAULT_KEY)
                changed_now = True
            except n.TagError:
                changed_now = False  # 既に新しい Key 0 かもしれない
            if changed_now:
                t.full(0xC4, b"\x00", key0 + b"\x01")  # Key 0 の変更（認証は切れる）
                print(f"[{uid}] Key 0 を変更しました", flush=True)
            ok, info = verify_tag(t, key0, sdm_key)
            print(f"[{uid}] 確認: {'OK' if ok else 'NG'} {info}", flush=True)
            log(uid, "key0-ok" if ok else "key0-NG", info)
        except Exception as e:
            print(f"[{uid}] エラー: {e}", flush=True)
            log(uid, "error", str(e).replace(",", " "))
        if ok:
            finished += 1
            print(f"=== {finished}/{count} 枚目 完了（{uid}）。外して次のタグを置いてください ===", flush=True)
        else:
            print(f"=== [{uid}] 失敗。いったん外して、置き直してください ===", flush=True)
        n.beep(ok)
        return True

    try:
        print(f"{count} 枚の Key 0 を変更します。タグを 1 枚置いてください", flush=True)
        while finished < count:
            if not clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]}):
                break
        print(f"終了: {finished} 枚", flush=True)
    finally:
        clf.close()


if __name__ == "__main__":
    main()
