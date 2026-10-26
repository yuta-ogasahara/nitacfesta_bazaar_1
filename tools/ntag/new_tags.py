"""
新品のタグを、置くだけで本番用に仕上げる（SDM の書き込み → Key 0 の変更 → 確認）。

  python -u new_tags.py 8   … 8 枚仕上げたら終わる

途中で外れたタグは、置き直せば続きから行う。
"""
import sys

import nfc
import ntag424 as n
import change_key0 as k


def finish_key0(t, uid, key0, sdm_key):
    t.select_app()
    try:
        t.authenticate(0, n.DEFAULT_KEY)
        t.full(0xC4, b"\x00", key0 + b"\x01")
        print(f"[{uid}] Key 0 を変更しました", flush=True)
    except n.TagError:
        pass  # 既に新しい Key 0 かもしれない。下の確認で分かる
    ok, info = k.verify_tag(t, key0, sdm_key)
    print(f"[{uid}] 確認: {'OK' if ok else 'NG'} {info}", flush=True)
    k.log(uid, "key0-ok" if ok else "key0-NG", info)
    return ok


def main():
    count = int(sys.argv[1]) if len(sys.argv) > 1 else 1
    key0 = k.load_key0()
    sdm_key = n.load_new_key()
    clf = nfc.ContactlessFrontend("usb:054c:06c1")
    finished = 0

    def on_connect(tag):
        nonlocal finished
        uid = tag.identifier.hex().upper()
        if uid in k.done_uids():
            print(f"[{uid}] 仕上げ済みのタグです。外して次のタグを置いてください", flush=True)
            n.beep(True)
            return True
        ok = False
        try:
            t = n.Ntag424(tag)
            t.select_app()
            fs, _ = t.file_settings()
            if uid not in n.done_uids():
                if fs == n.FACTORY_SETTINGS:
                    n.run("write", tag)
                elif fs == n.TARGET_SETTINGS:
                    print(f"[{uid}] 途中まで書き込まれたタグです。続きを行います", flush=True)
                    n.resume(t, uid)
                else:
                    print(f"[{uid}] 新品の設定ではないので飛ばします（{fs}）", flush=True)
                    n.log(uid, "skipped", f"settings={fs}")
            if uid in n.done_uids():
                ok = finish_key0(t, uid, key0, sdm_key)
        except Exception as e:
            print(f"[{uid}] エラー: {e}", flush=True)
            k.log(uid, "error", str(e).replace(",", " "))
        if ok:
            finished += 1
            print(f"=== {finished}/{count} 枚目 完了（{uid}）。外して次のタグを置いてください ===", flush=True)
        else:
            print(f"=== [{uid}] 失敗。いったん外して、置き直してください ===", flush=True)
        n.beep(ok)
        return True

    try:
        print(f"{count} 枚仕上げます。タグを 1 枚置いてください", flush=True)
        while finished < count:
            if not clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]}):
                break
        print(f"終了: {finished} 枚", flush=True)
    finally:
        clf.close()


if __name__ == "__main__":
    main()
