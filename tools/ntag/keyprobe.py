"""
読むだけの調査: タグの設定・URL と、Key 0〜4 が初期値（全部 0）のままかを調べる。何も書き換えない。

  python -u keyprobe.py
"""
import nfc

import ntag424 as n


def on_connect(tag):
    uid = tag.identifier.hex().upper()
    print("UID:", uid, flush=True)
    t = n.Ntag424(tag)
    try:
        t.select_app()
        fs, sw = t.file_settings()
        print("FileSettings(02):", fs, sw, flush=True)
        print("URL:", n.url_from_ndef(t.read_ndef()), flush=True)
    except Exception as e:
        print("読み取りエラー:", e, flush=True)
    for key_no in range(5):
        try:
            t.select_app()
            t.authenticate(key_no, n.DEFAULT_KEY)
            print(f"Key {key_no}: 初期値（全部 0）のまま", flush=True)
        except Exception as e:
            print(f"Key {key_no}: 初期値ではない（{e}）", flush=True)
    return False


clf = nfc.ContactlessFrontend("usb:054c:06c1")
try:
    print("タグを 1 枚置いてください", flush=True)
    clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]})
finally:
    clf.close()
