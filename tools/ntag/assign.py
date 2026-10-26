"""
タグを置くと、団体のリスト順に割り当てて本番 DB の stores に登録し、団体名を読み上げる。
団体が全部埋まったあとのタグは「予備」として登録する。
登録済みのタグを置くと、割り当て済みの団体名を読み上げるだけ（確認用）。

  python -u assign.py 20   … stores が 20 件になったら終わる
"""
import os
import subprocess
import sys

import nfc
import ntag424 as n
import change_key0 as k
import sb

READING = {"ESS": "イーエスエス"}
MAP_CSV = os.path.join(n.HERE, "assignment.csv")


def say(text):
    env = dict(os.environ, SPEAK_TEXT=text)
    subprocess.run(
        ["powershell", "-NoProfile", "-Command",
         "Add-Type -AssemblyName System.Speech; "
         "$s = New-Object System.Speech.Synthesis.SpeechSynthesizer; "
         "$s.SelectVoice('Microsoft Haruka Desktop'); $s.Rate = 1; $s.Speak($env:SPEAK_TEXT)"],
        env=env, check=False)


def spoken(name):
    return READING.get(name, name)


def save_csv(stores, orgs):
    order = {o["name"]: i for i, o in enumerate(orgs)}
    rows = sorted(stores, key=lambda s: order.get(s["name"], 999))
    with open(MAP_CSV, "w", encoding="utf-8-sig") as f:
        f.write("団体,UID\n")
        for s in rows:
            f.write(f"{s['name']},{s['uid']}\n")


class Screen:
    """PC がミュートでも分かるよう、結果を大きな文字で画面に出す（常に最前面）"""

    COLORS = {"ok": "#1f7a1f", "info": "#1f4f99", "err": "#b00020", "wait": "#444444"}

    def __init__(self):
        import queue
        import tkinter as tk
        self.q = queue.Queue()
        self.root = tk.Tk()
        self.root.title("タグの割り当て")
        self.root.geometry("900x420")
        self.root.attributes("-topmost", True)
        self.big = tk.Label(self.root, font=("Meiryo", 54, "bold"), fg="white", wraplength=860)
        self.small = tk.Label(self.root, font=("Meiryo", 22), fg="white", wraplength=860)
        self.big.pack(expand=True, fill="both")
        self.small.pack(fill="x", ipady=20)
        self.show("wait", "タグを置いてください", "")
        self.root.after(100, self._poll)

    def show(self, kind, big, small):
        self.q.put((kind, big, small))

    def _poll(self):
        while not self.q.empty():
            kind, big, small = self.q.get()
            if kind == "quit":
                self.root.after(3000, self.root.destroy)
                continue
            color = self.COLORS[kind]
            for w in (self.root, self.big, self.small):
                w.configure(bg=color)
            self.big.configure(text=big)
            self.small.configure(text=small)
        self.root.after(100, self._poll)


def main():
    import threading
    screen = Screen()
    t = threading.Thread(target=worker, args=(screen,), daemon=True)
    t.start()
    screen.root.mainloop()


def worker(screen):
    global say
    say = lambda text: None  # 音は出さない
    target = int(sys.argv[1]) if len(sys.argv) > 1 else 20
    orgs = sb.select("organizations", {"select": "id,name", "order": "sort_order.asc,id.asc"})
    ready = k.done_uids()  # 本番用に仕上げたタグ
    clf = nfc.ContactlessFrontend("usb:054c:06c1")

    def stores():
        return sb.select("stores", {"select": "uid,name"})

    def on_connect(tag):
        uid = tag.identifier.hex().upper()
        try:
            cur = stores()
            by_uid = {s["uid"]: s["name"] for s in cur}
            if uid not in ready:
                print(f"[{uid}] 本番用に仕上げたタグではありません", flush=True)
                screen.show("err", "本番用のタグではありません", f"UID {uid}　外してください")
                return True
            if uid in by_uid:
                name = by_uid[uid]
                print(f"[{uid}] 登録済み: {name}", flush=True)
                screen.show("info", name, f"このタグは登録済みです（UID {uid}）　外して次のタグを置いてください")
                return True
            used = set(by_uid.values())
            name = next((o["name"] for o in orgs if o["name"] not in used), None)
            if name is None:
                i = 1
                while (name := "予備" if i == 1 else f"予備{i}") in used:
                    i += 1
            sb.insert("stores", [{"uid": uid, "name": name}])
            cur = stores()
            save_csv(cur, orgs)
            print(f"=== [{uid}] → {name}（{len(cur)}/{target} 枚）===", flush=True)
            screen.show("ok", name, f"{len(cur)} / {target} 枚目　タグを外して「{name}」のシールを貼り、次のタグを置いてください")
        except Exception as e:
            print(f"[{uid}] エラー: {e}", flush=True)
            screen.show("err", "エラー", "タグを置き直してください")
        return True

    try:
        print("タグを 1 枚置いてください", flush=True)
        while len(stores()) < target:
            if not clf.connect(rdwr={"on-connect": on_connect, "targets": ["106A"]}):
                break
        save_csv(stores(), orgs)
        print("終了", flush=True)
        screen.show("ok", "すべて登録しました", f"{target} 枚の割り当てが終わりました。この画面は自動で閉じます")
        screen.show("quit", "", "")
    except Exception as e:
        print("エラー:", e, flush=True)
        screen.show("err", "エラーで止まりました", str(e))
    finally:
        clf.close()


if __name__ == "__main__":
    main()
