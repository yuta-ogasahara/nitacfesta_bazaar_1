"use client";

import { useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";

const CHANNEL = "bz-tabs";
const REFRESH_INTERVAL_MS = 2000;

/**
 * NFC タグをタッチするたびにブラウザが新しいタブを開くため（OS の仕様で防げない）、
 * 古いタブが残っても困らないようにする。
 *   - タブに戻ってきたら残高などを最新に更新する
 *   - 新しいタブが開いたら、古いタブに「閉じて大丈夫」と表示する
 */
export default function TabGuard() {
  const router = useRouter();
  const [stale, setStale] = useState(false);
  const channelRef = useRef<BroadcastChannel | null>(null);
  const idRef = useRef("");
  const lastRefresh = useRef(0);

  useEffect(() => {
    idRef.current = Math.random().toString(36).slice(2);

    const refresh = () => {
      const now = Date.now();
      if (now - lastRefresh.current < REFRESH_INTERVAL_MS) return;
      lastRefresh.current = now;
      router.refresh();
    };
    const onVisible = () => {
      if (document.visibilityState === "visible") refresh();
    };
    const onPageShow = (e: PageTransitionEvent) => {
      if (e.persisted) refresh(); // 戻るボタン等でキャッシュから復元された場合
    };
    document.addEventListener("visibilitychange", onVisible);
    window.addEventListener("pageshow", onPageShow);

    if (typeof BroadcastChannel !== "undefined") {
      const ch = new BroadcastChannel(CHANNEL);
      channelRef.current = ch;
      ch.onmessage = (e) => {
        if (e.data?.type === "newer-tab" && e.data.id !== idRef.current) setStale(true);
      };
      ch.postMessage({ type: "newer-tab", id: idRef.current });
    }

    return () => {
      document.removeEventListener("visibilitychange", onVisible);
      window.removeEventListener("pageshow", onPageShow);
      channelRef.current?.close();
      channelRef.current = null;
    };
  }, [router]);

  function continueHere() {
    setStale(false);
    channelRef.current?.postMessage({ type: "newer-tab", id: idRef.current });
    lastRefresh.current = Date.now();
    router.refresh();
  }

  if (!stale) return null;
  return (
    <div className="modal-bg stale-bg" role="dialog" aria-modal="true">
      <div className="modal stale">
        <h2 style={{ marginTop: 0 }}>このタブは古くなりました</h2>
        <p>
          新しいタブで投票ページが開かれています。投票権はどのタブでも共通なので、このタブは閉じて大丈夫です。
        </p>
        <div className="actions">
          <button className="btn" type="button" onClick={continueHere}>
            このタブで続ける
          </button>
        </div>
      </div>
    </div>
  );
}
