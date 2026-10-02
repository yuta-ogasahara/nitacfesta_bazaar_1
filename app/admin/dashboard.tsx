"use client";

import { useEffect, useState } from "react";
import type { AdminSummary, SuspiciousResult } from "@/lib/admin";

// DB の負荷を抑えるため 10 秒間隔。タブが裏にある間は更新しない
const POLL_MS = 10000;

function fmt(ts: string | null | undefined) {
  if (!ts) return "";
  return new Date(ts).toLocaleString("ja-JP", { hour12: false });
}

export default function Dashboard() {
  const [stats, setStats] = useState<AdminSummary | null>(null);
  const [error, setError] = useState(false);

  useEffect(() => {
    let alive = true;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let inFlight = false; // 通信中に再度呼ばれて更新ループが二重にならないように
    async function load() {
      clearTimeout(timer);
      if (inFlight || document.visibilityState === "hidden") return; // 非表示中は止め、表示に戻ったら再開
      inFlight = true;
      try {
        const res = await fetch("/api/admin/stats", { cache: "no-store" });
        if (!res.ok) throw new Error(String(res.status));
        const data = (await res.json()) as AdminSummary;
        if (alive) {
          setStats(data);
          setError(false);
        }
      } catch {
        if (alive) setError(true);
      } finally {
        inFlight = false;
        if (alive) timer = setTimeout(load, POLL_MS);
      }
    }
    const onVisible = () => {
      if (document.visibilityState === "visible") load();
    };
    document.addEventListener("visibilitychange", onVisible);
    load();
    return () => {
      alive = false;
      clearTimeout(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, []);

  if (!stats) return <p>{error ? "読み込みに失敗しました。再試行中…" : "読み込み中…"}</p>;

  const maxVotes = Math.max(1, ...stats.organizations.map((o) => o.votes));
  const maxTaps = Math.max(1, ...stats.stores.map((s) => s.taps));

  return (
    <>
      <p className="center" style={{ color: "var(--muted)", fontSize: "0.85rem" }}>
        {error ? "⚠ 更新失敗（再試行中）・" : ""}最終更新 {fmt(stats.generated_at)}（{POLL_MS / 1000}秒ごとに自動更新）
      </p>

      <section className="card kpis">
        <div className="kpi"><div className="v">{stats.summary.votes}</div><div className="k">総投票数</div></div>
        <div className="kpi"><div className="v">{stats.summary.taps}</div><div className="k">総タップ数（付与済み投票権）</div></div>
        <div className="kpi"><div className="v">{stats.summary.unused_balance}</div><div className="k">未使用の投票権</div></div>
        <div className="kpi"><div className="v">{stats.summary.sessions}</div><div className="k">参加セッション数</div></div>
      </section>

      <section className="card links">
        <strong>CSVエクスポート：</strong>
        <a href="/api/admin/export?type=organizations">団体別得票</a>
        <a href="/api/admin/export?type=stores">店舗別タップ</a>
        <a href="/api/admin/export?type=suspicious">要注意セッション</a>
        <a href="/api/admin/export?type=taps">全タップ</a>
        <a href="/api/admin/export?type=votes">全投票</a>
      </section>

      <div className="grid">
        <section className="card">
          <h2 style={{ marginTop: 0 }}>団体別 得票数</h2>
          <table>
            <thead><tr><th>#</th><th>団体</th><th className="num">得票</th><th style={{ width: "35%" }}></th></tr></thead>
            <tbody>
              {stats.organizations.map((o, i) => (
                <tr key={o.id} style={o.is_active ? undefined : { opacity: 0.5 }}>
                  <td>{i + 1}</td>
                  <td>{o.name}{o.is_active ? "" : "（無効）"}</td>
                  <td className="num">{o.votes}</td>
                  <td><div className="bar" style={{ width: `${(o.votes / maxVotes) * 100}%` }} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>

        <section className="card">
          <h2 style={{ marginTop: 0 }}>店舗（タグUID）別 タップ数</h2>
          <table>
            <thead><tr><th>店舗 / UID</th><th className="num">タップ</th><th className="num">人数</th><th style={{ width: "25%" }}></th></tr></thead>
            <tbody>
              {stats.stores.map((s) => (
                <tr key={s.uid}>
                  <td>{s.name ?? "（未登録）"}<br /><code style={{ fontSize: "0.75rem" }}>{s.uid}</code></td>
                  <td className="num">{s.taps}</td>
                  <td className="num">{s.sessions}</td>
                  <td><div className="bar" style={{ width: `${(s.taps / maxTaps) * 100}%` }} /></td>
                </tr>
              ))}
              {stats.stores.length === 0 && <tr><td colSpan={4}>まだタップはありません</td></tr>}
            </tbody>
          </table>
        </section>
      </div>

      <SuspiciousPanel />
    </>
  );
}

/** 不正の疑いがあるセッション。集計が重いので、ボタンを押したときだけ取得する */
function SuspiciousPanel() {
  const [result, setResult] = useState<SuspiciousResult | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(false);

  async function check() {
    setLoading(true);
    setError(false);
    try {
      const res = await fetch("/api/admin/suspicious", { cache: "no-store" });
      if (!res.ok) throw new Error(String(res.status));
      setResult((await res.json()) as SuspiciousResult);
    } catch {
      setError(true);
    } finally {
      setLoading(false);
    }
  }

  const t = result?.thresholds;
  const windowMin = t ? Math.round(t.burstWindowSec / 60) : 5;

  return (
    <section className="card">
      <h2 style={{ marginTop: 0 }}>不正が疑われるセッション</h2>
      <p style={{ fontSize: "0.85rem", color: "var(--muted)", marginTop: 0 }}>
        {t
          ? `条件：${windowMin}分以内に${t.burstCount}回以上タップ、または合計${t.taps}回以上タップ`
          : "集計が重いため自動更新しません。必要なときにボタンを押してください。"}
        <br />
        まとめ買いで続けてタッチした来場者も含まれます。表示されたセッションが不正だとは限りません。
      </p>
      <p>
        <button className="btn" type="button" style={{ width: "auto", padding: "8px 16px", fontSize: "0.95rem" }} disabled={loading} onClick={check}>
          {loading ? "集計中…" : result ? "もう一度調べる" : "調べる"}
        </button>
        {result && <span style={{ marginLeft: 12, fontSize: "0.85rem", color: "var(--muted)" }}>{fmt(result.generated_at)} 時点</span>}
        {error && <span style={{ marginLeft: 12, color: "var(--err)" }}>取得に失敗しました</span>}
      </p>
      {result && (
        <div style={{ overflowX: "auto" }}>
          <table>
            <thead>
              <tr><th>セッション</th><th className="num">{windowMin}分内の最大</th><th className="num">合計タップ</th><th className="num">残高</th><th className="num">店舗数</th><th>作成</th><th>最終操作</th></tr>
            </thead>
            <tbody>
              {result.items.map((s) => (
                <tr key={s.session}>
                  <td><code>{s.session}</code></td>
                  <td className="num">{s.max_burst}</td>
                  <td className="num">{s.taps}</td>
                  <td className="num">{s.balance}</td>
                  <td className="num">{s.distinct_uids}</td>
                  <td>{fmt(s.created_at)}</td>
                  <td>{fmt(s.last_seen_at)}</td>
                </tr>
              ))}
              {result.items.length === 0 && <tr><td colSpan={7}>該当なし</td></tr>}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}
