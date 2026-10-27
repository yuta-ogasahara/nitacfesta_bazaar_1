"""
新品のタグ（または Key 0 が初期値のままの使い古しのタグ）を、置くだけで本番用に仕上げて店舗として登録する（1 枚につき 1 回置くだけ）。
  SDM の書き込み → Key 0 の変更 → 確認 → stores に登録（名前は指定した順）

  python -u add_tags.py 予備1 予備2 予備3 予備4

結果は画面に大きく出す（PC がミュートでも分かるように）。途中で外れたタグは、置き直せば続きから行う。
"""
import sys
import threading

import nfc
import ntag424 as n
import change_key0 as k
import new_tags
import assign
import sb


def key0_is_default(t):
    try:
        t.select_app()
        t.authenticate(0, n.DEFAULT_KEY)
        return True
    except n.TagError:
        return False


def main():
    names = sys.argv[1:]
    if not names:
        raise SystemExit("登録する名前を順に指定してください")
    screen = assign.Screen()
    screen.root.title("タグの追加")
    threading.Thread(target=worker, args=(screen, names), daemon=True).start()
    screen.root.mainloop()


def worker(screen, names):
    key0 = k.load_key0()
    sdm_key = n.load_new_key()
    orgs = sb.select("organizations", {"select": "id,name", "order": "sort_order.asc,id.asc"})
    clf = nfc.ContactlessFrontend("usb:054c:06c1")

    def stores():
        return sb.select("stores", {"select": "uid,name"})

    def remaining():
        used = {s["name"] for s in stores()}
        return [x for x in names if x not in used]

    def on_connect(tag):
        uid = tag.identifier.hex().upper()
        try:
            by_uid = {s["uid"]: s["name"] for s in stores()}
            if uid in by_uid:
                screen.show("info", by_uid[uid], f"このタグは登録済みです（UID {uid}）　外して次のタグを置いてください")
                return True
            left = remaining()
            if not left:
                return True
            screen.show("wait", "書き込み中…", f"UID {uid}　タグを動かさないでください")
            ok = uid in k.done_uids()
            if not ok:
                t = n.Ntag424(tag)
                t.select_app()
                fs, _ = t.file_settings()
                if uid not in n.done_uids():
                    if fs == n.FACTORY_SETTINGS:
                        n.run("write", tag)
                    elif fs == n.TARGET_SETTINGS:
                        n.resume(t, uid)
                    elif key0_is_default(t):
                        # 前の Vercel 版で使っていたタグなど。Key 0 が初期値なら新品と同じ手順で書き直せる
                        print(f"[{uid}] 前に別の設定で使われたタグです。書き直します（{fs}）", flush=True)
                        n.run("write", tag)
                    else:
                        n.log(uid, "skipped", f"settings={fs}")
                        screen.show("err", "書き直せないタグです", f"UID {uid}　Key 0 が初期値ではありません　外してください")
                        return True
                if uid in n.done_uids():
                    ok = new_tags.finish_key0(t, uid, key0, sdm_key)
            if not ok:
                screen.show("err", "失敗しました", f"UID {uid}　いったん外して、置き直してください")
                n.beep(False)
                return True
            name = left[0]
            sb.insert("stores", [{"uid": uid, "name": name}])
            assign.save_csv(stores(), orgs)
            done = len(names) - len(remaining())
            print(f"=== [{uid}] → {name}（{done}/{len(names)} 枚）===", flush=True)
            screen.show("ok", name, f"{done} / {len(names)} 枚目　タグを外して「{name}」のシールを貼り、次のタグを置いてください")
            n.beep(True)
        except Exception as e:
            print(f"[{uid}] エラー: {e}", flush=True)
            k.log(uid, "error", str(e).replace(",", " "))
            screen.show("err", "エラー", "タグを置き直してください")
        return True

    try:
        print(f"{len(names)} 枚追加します。タグを 1 枚置いてください", flush=True)
        while remaining():
            if not clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]}):
                break
        print("終了", flush=True)
        screen.show("ok", "すべて登録しました", f"{len(names)} 枚の追加が終わりました。この画面は自動で閉じます")
        screen.show("quit", "", "")
    except Exception as e:
        print("エラー:", e, flush=True)
        screen.show("err", "エラーで止まりました", str(e))
    finally:
        clf.close()


if __name__ == "__main__":
    main()
