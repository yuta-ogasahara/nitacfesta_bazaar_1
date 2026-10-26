"""
本番への負荷テスト。N 人が同時に「タッチ 2 回 → 投票ページ → 2 票投票」を行う。
タグは実在しない UID（04EEEE…）で、本物の SDM 鍵で正しい CMAC を付けるので、本物のタグとぶつからない。
作ったセッション ID を sessions.txt に残す（あとでこのセッションの分だけ消す）。

  python loadtest.py 20 50 100

終わったら、sessions.txt に書いたセッションの votes → vote_requests → taps → sessions だけを消すこと。
"""
import hashlib
import json
import os
import random
import secrets
import statistics
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

import ntag424 as n

BASE = "https://www.nitacfesta.com/Bazaarforms"
ORIGIN = "https://www.nitacfesta.com"
HERE = os.path.dirname(os.path.abspath(__file__))
KEY = n.load_new_key()
ORG_IDS = list(range(1, 20))
lock = threading.Lock()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


opener = urllib.request.build_opener(NoRedirect)


def call(method, path, token, data=None, ctype=None):
    h = {"User-Agent": "nitacfesta-loadtest"}
    if token:
        h["Cookie"] = "bz_sid=" + token
    if method == "POST":
        h["Origin"] = ORIGIN
    if ctype:
        h["Content-Type"] = ctype
    req = urllib.request.Request(BASE + path, data=data, method=method, headers=h)
    t0 = time.perf_counter()
    try:
        r = opener.open(req, timeout=30)
        status, headers, body = r.status, r.headers, r.read()
    except urllib.error.HTTPError as e:
        status, headers, body = e.code, e.headers, e.read()
    return status, headers, body, time.perf_counter() - t0


def tap_url():
    uid = "04EEEE" + secrets.token_hex(4).upper()
    ctr = "%06X" % random.randint(1, 0xFFFFFF)
    return uid, ctr, n.sdm_mac(KEY, uid, ctr)


def user(results, barrier):
    rec = {"times": {}, "errors": []}
    token = None

    def step(name, ok, t):
        rec["times"].setdefault(name, []).append(t)
        if not ok:
            rec["errors"].append(name)

    barrier.wait()
    t_start = time.perf_counter()
    try:
        for _ in range(2):
            uid, ctr, mac = tap_url()
            q = urllib.parse.urlencode({"uid": uid, "ctr": ctr, "cmac": mac})
            s, h, b, t = call("GET", "/t?" + q, token)
            if token is None:
                for c in h.get_all("Set-Cookie") or []:
                    if c.startswith("bz_sid="):
                        token = c.split(";")[0][len("bz_sid="):]
            step("タッチ(GET /t)", s == 200 and b"claim" in b, t)
            s, h, b, t = call("POST", "/t", token, q.encode(), "application/x-www-form-urlencoded")
            step("受け取り(POST /t)", s in (302, 303) and "tap=ok" in (h.get("Location") or ""), t)
            s, h, b, t = call("GET", "/?tap=ok", token)
            step("投票ページ(GET /)", s == 200, t)
        orgs = random.sample(ORG_IDS, 2)
        body = json.dumps({"idempotencyKey": secrets.token_hex(8),
                           "allocations": [{"organizationId": o, "count": 1} for o in orgs]}).encode()
        s, h, b, t = call("POST", "/api/vote", token, body, "application/json")
        step("投票(POST /api/vote)", s == 200 and b'"ok"' in b, t)
    except Exception as e:
        rec["errors"].append("例外: " + type(e).__name__ + " " + str(e)[:80])
    rec["total"] = time.perf_counter() - t_start
    if token:
        with lock, open(os.path.join(HERE, "sessions.txt"), "a") as f:
            f.write(hashlib.sha256(token.encode()).hexdigest() + "\n")
    results.append(rec)


def run(users):
    results = []
    barrier = threading.Barrier(users)
    threads = [threading.Thread(target=user, args=(results, barrier)) for _ in range(users)]
    t0 = time.perf_counter()
    for th in threads:
        th.start()
    for th in threads:
        th.join()
    wall = time.perf_counter() - t0
    print(f"\n===== 同時 {users} 人（全員が同時に開始） 全体 {wall:.1f} 秒 =====")
    names = []
    for r in results:
        for k in r["times"]:
            if k not in names:
                names.append(k)
    for k in names:
        ts = sorted(t for r in results for t in r["times"].get(k, []))
        p95 = ts[max(0, int(len(ts) * 0.95) - 1)]
        print(f"  {k:<22} 回数 {len(ts):>4}  中央値 {statistics.median(ts):.2f}s  95% {p95:.2f}s  最大 {ts[-1]:.2f}s")
    errs = [e for r in results for e in r["errors"]]
    tot = sorted(r["total"] for r in results)
    print(f"  1 人分（タッチ 2 回＋投票）にかかった時間: 中央値 {statistics.median(tot):.1f}s  最大 {tot[-1]:.1f}s")
    print(f"  エラー: {len(errs)} 件" + ("" if not errs else "  " + ", ".join(sorted(set(errs)))))
    return len(errs)


if __name__ == "__main__":
    for i, u in enumerate(int(x) for x in sys.argv[1:]):
        if i:
            time.sleep(10)
        if run(u) > u // 5:
            print("エラーが多いので、ここで止めます")
            break
