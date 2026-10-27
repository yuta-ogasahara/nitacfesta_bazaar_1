"""
マニュアル用に、管理画面の「不正が疑われるセッション」に出る見本データを入れる / 消す。

  python demo_suspicious.py add      … 見本を入れる（判定の条件ごとに 1 件 ＋ 普通の来場者 2 件）
  python demo_suspicious.py delete   … 見本だけを消す

見本のセッション ID は "dede" で始まる（管理画面では dede01… のように見える）。
タッチのカウンタは本物のタグも QR も使わない 0x7D0000 台を使う。
本番が始まる前に、delete かリセットで必ず消すこと。
"""
import datetime
import secrets
import sys

import sb

PREFIX = "dede"
JST = datetime.timezone(datetime.timedelta(hours=9))
CTR_BASE = 0x7D0000

# (説明, [(時:分:秒, 店舗名), ...], {団体名: 票数})
SCENARIOS = [
    ("高: 同じタグを短時間に連打", [("11:02:10", "サッカー部"), ("11:02:55", "サッカー部"), ("11:03:40", "サッカー部"),
                                    ("11:04:20", "サッカー部"), ("11:04:58", "サッカー部")], {"サッカー部": 5}),
    ("高: 自分の店に投票し続ける", [("10:15:00", "野球部"), ("11:00:00", "野球部"), ("11:45:00", "野球部"), ("12:00:00", "ESS"),
                                    ("12:30:00", "野球部"), ("13:15:00", "野球部"), ("14:00:00", "野球部")], {"野球部": 6, "ESS": 1}),
    ("中: 同じ店に 1 日で何度も", [("10:30:00", "吹奏楽部"), ("11:10:00", "茶道部"), ("11:40:00", "吹奏楽部"), ("12:50:00", "吹奏楽部"),
                                  ("13:00:00", "茶道部"), ("13:30:00", "吹奏楽部"), ("14:40:00", "吹奏楽部")],
     {"吹奏楽部": 3, "茶道部": 2, "ESS": 2}),
    ("中: 別の店へ速すぎる移動", [("10:40:00", "ESS"), ("10:40:08", "卓球部"), ("10:40:15", "陸上部"), ("11:20:00", "潮寮")],
     {"卓球部": 2, "陸上部": 2}),
]
NORMAL = [
    ([("10:05:00", "ESS"), ("10:35:00", "潮寮"), ("11:20:00", "フットサル同好会"), ("12:10:00", "茶道部")], {"潮寮": 3, "ESS": 1}),
    ([("12:00:00", "野球部"), ("12:40:00", "ものづくり研究会"), ("13:30:00", "交通研究会")], {"交通研究会": 2}),
]


def at(hms):
    h, m, s = map(int, hms.split(":"))
    return datetime.datetime.now(JST).replace(hour=h, minute=m, second=s, microsecond=0)


def add():
    if sb.select("sessions", {"select": "id", "id": f"like.{PREFIX}*"}):
        raise SystemExit("見本はもう入っています。入れ直すときは先に delete してください")
    stores ={s["name"]: s["uid"] for s in sb.select("stores", {"select": "uid,name"})}
    orgs = {o["name"]: o["id"] for o in sb.select("organizations", {"select": "id,name"})}
    names = [n for n in sorted(orgs, key=lambda n: orgs[n]) if n in stores] + ["本部"]
    # 参考: 1 日に何十回も回る人（どの店も 2 回まで、10 分おき）
    many = [(f"{10 + i * 10 // 60:02d}:{i * 10 % 60:02d}:00", names[i % len(names)]) for i in range(26)]
    rounds = SCENARIOS + [("参考: 回りすぎ", many, {n: 1 for n in names[:20] if n in orgs})] + [("普通の来場者", t, v) for t, v in NORMAL]

    sessions, taps, requests, votes = [], [], [], []
    ctr = CTR_BASE + secrets.randbelow(0x8000)
    for i, (label, tap_list, vote_map) in enumerate(rounds, 1):
        sid = f"{PREFIX}{i:02d}" + secrets.token_hex(29)
        times = [at(t) for t, _ in tap_list]
        total_votes = sum(vote_map.values())
        sessions.append({"id": sid, "balance": len(tap_list) - total_votes, "total_earned": len(tap_list),
                         "created_at": times[0].isoformat(), "last_seen_at": (times[-1] + datetime.timedelta(minutes=3)).isoformat()})
        for (t, store), when in zip(tap_list, times):
            ctr += 1
            taps.append({"uid": stores[store], "ctr": ctr, "session_id": sid, "created_at": when.isoformat()})
        if vote_map:
            key = "demo" + secrets.token_hex(8)
            when = (times[-1] + datetime.timedelta(minutes=2)).isoformat()
            requests.append({"session_id": sid, "idempotency_key": key, "total": total_votes, "created_at": when})
            votes += [{"session_id": sid, "idempotency_key": key, "organization_id": orgs[o], "count": c, "created_at": when}
                      for o, c in vote_map.items()]
        print(f"  {sid[:12]}  {label}（タッチ {len(tap_list)} 回、投票 {total_votes} 票）")

    sb.insert("sessions", sessions)
    sb.insert("taps", taps)
    sb.insert("vote_requests", requests)
    sb.insert("votes", votes)
    print(f"見本を入れました: セッション {len(sessions)}、タッチ {len(taps)}、票 {sum(v['count'] for v in votes)}")


def delete():
    like = f"like.{PREFIX}*"
    for table, col in [("votes", "session_id"), ("vote_requests", "session_id"), ("taps", "session_id"), ("sessions", "id")]:
        rows = sb.request("DELETE", f"/rest/v1/{table}?{col}={like}", headers={"Prefer": "return=representation"})
        print(f"  {table}: {len(rows or [])} 件 消しました")


if __name__ == "__main__":
    {"add": add, "delete": delete}[sys.argv[1] if len(sys.argv) > 1 else "add"]()
