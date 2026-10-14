"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import { useRouter } from "next/navigation";

interface Org {
  id: number;
  name: string;
  description: string | null;
}

type Message = { kind: "ok" | "warn" | "err"; text: ReactNode } | null;

function newKey(): string {
  if (typeof crypto !== "undefined" && "randomUUID" in crypto) return crypto.randomUUID();
  return `${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

export default function VoteForm({ organizations, balance }: { organizations: Org[]; balance: number }) {
  const router = useRouter();
  const [counts, setCounts] = useState<Record<number, number>>({});
  const [confirming, setConfirming] = useState(false);
  const [sending, setSending] = useState(false);
  const [message, setMessage] = useState<Message>(null);
  // 同じ投票内容の再送には同じキーを使う（通信エラー後の再試行で二重投票しない）
  const keyRef = useRef<string | null>(null);

  const total = Object.values(counts).reduce((a, b) => a + b, 0);
  const remaining = balance - total;

  // 別のタブで投票して残高が減った場合など、選択中の票数が残高を超えたらリセットする
  useEffect(() => {
    if (total > balance && !sending) {
      setCounts({});
      setConfirming(false);
      keyRef.current = null;
    }
  }, [total, balance, sending]);

  function change(id: number, delta: number) {
    setCounts((prev) => {
      const cur = prev[id] ?? 0;
      const next = cur + delta;
      if (next < 0) return prev;
      const prevTotal = Object.values(prev).reduce((a, b) => a + b, 0);
      if (delta > 0 && prevTotal + delta > balance) return prev; // 残高超過はブロック
      keyRef.current = null; // 内容が変わったら新しいキー
      return { ...prev, [id]: next };
    });
  }

  async function submit() {
    if (sending || total === 0 || total > balance) return;
    setSending(true);
    setMessage(null);
    if (!keyRef.current) keyRef.current = newKey();

    const allocations = Object.entries(counts)
      .filter(([, c]) => c > 0)
      .map(([id, c]) => ({ organizationId: Number(id), count: c }));

    try {
      const res = await fetch("/api/vote", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ idempotencyKey: keyRef.current, allocations }),
      });
      const body = await res.json().catch(() => ({}));

      if (res.ok && (body.status === "ok" || body.status === "duplicate")) {
        keyRef.current = null;
        setCounts({});
        setConfirming(false);
        // 残高が 0 になるとこのフォームごと消えるので、完了メッセージはページ側（TapBanner）で出す
        // n は送信ごとの番号。続けて同じ票数を投票しても、メッセージを出し直せるようにする
        router.replace(`/?voted=${total}&n=${Date.now()}`);
      } else if (body.status === "insufficient") {
        keyRef.current = null;
        setConfirming(false);
        setMessage({ kind: "err", text: "投票権が足りません。画面を更新しました。" });
        setCounts({});
        router.refresh();
      } else if (body.status === "closed") {
        keyRef.current = null;
        setConfirming(false);
        setCounts({});
        setMessage({ kind: "err", text: "投票は締め切られました。" });
        router.refresh();
      } else if (body.status === "invalid") {
        keyRef.current = null;
        setConfirming(false);
        setMessage({ kind: "err", text: <>投票内容が正しくありません。画面を更新して<wbr />やり直してください。</> });
        router.refresh();
      } else {
        setMessage({ kind: "warn", text: "通信エラーが発生しました。もう一度投票してください。二重投票にはなりません。" });
      }
    } catch {
      setMessage({ kind: "warn", text: "通信エラーが発生しました。電波の良い場所で、もう一度投票してください。二重投票にはなりません。" });
    } finally {
      setSending(false);
    }
  }

  return (
    <>
      {message && <div className={`banner ${message.kind}`}>{message.text}</div>}

      <div className="vote-select">
        <h2 style={{ marginTop: 0 }}>投票先を選ぶ</h2>
        {organizations.length === 0 && <p>現在、投票先の団体はありません。</p>}
        {organizations.map((o) => {
          const c = counts[o.id] ?? 0;
          return (
            <div className="org" key={o.id}>
              <div className="info">
                <div className="name">{o.name}</div>
                {o.description && <div className="desc">{o.description}</div>}
              </div>
              <div className="stepper">
                <button type="button" aria-label={`${o.name}を1票減らす`} disabled={c === 0 || sending} onClick={() => change(o.id, -1)}>
                  −
                </button>
                <span className="count" aria-live="polite">{c}</span>
                <button type="button" aria-label={`${o.name}に1票追加`} disabled={remaining <= 0 || sending} onClick={() => change(o.id, 1)}>
                  ＋
                </button>
              </div>
            </div>
          );
        })}
      </div>

      <div className="footer-bar">
        <div className="inner">
          <div className="summary">
            選択中 <strong>{total}</strong> 票 ／ 残り <strong>{remaining}</strong> 票
          </div>
          <button className="btn" type="button" disabled={total === 0 || sending} onClick={() => setConfirming(true)}>
            投票する
          </button>
        </div>
      </div>

      {confirming && (
        <div className="modal-bg" role="dialog" aria-modal="true" onClick={() => !sending && setConfirming(false)}>
          <div className="modal" onClick={(e) => e.stopPropagation()}>
            <h2 style={{ marginTop: 0 }}>この内容で投票しますか？</h2>
            <ul>
              {organizations
                .filter((o) => (counts[o.id] ?? 0) > 0)
                .map((o) => (
                  <li key={o.id}>
                    {o.name}：<strong>{counts[o.id]}票</strong>
                  </li>
                ))}
            </ul>
            <div className="banner err" style={{ marginBottom: 0 }}>
              確定後は取り消せません。
            </div>
            {message?.kind === "warn" && <div className="banner warn" style={{ marginTop: 12 }}>{message.text}</div>}
            <div className="actions">
              <button className="btn" type="button" disabled={sending} onClick={submit}>
                {sending ? "送信中…" : `${total}票を投票する`}
              </button>
              <button className="btn secondary" type="button" disabled={sending} onClick={() => setConfirming(false)}>
                戻る
              </button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
