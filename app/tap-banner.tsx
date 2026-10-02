"use client";

import { useEffect, useState } from "react";

export default function TapBanner({ tap }: { tap?: string }) {
  const [visible, setVisible] = useState(true);

  useEffect(() => {
    if (!tap) return;
    // 再読み込みでメッセージが残らないよう URL から ?tap= を消す
    window.history.replaceState(null, "", "/");
    // 別のタブに移ったら消す（古いタブに戻ったとき、また獲得したように見えないように）
    const onVisibility = () => {
      if (document.visibilityState === "hidden") setVisible(false);
    };
    document.addEventListener("visibilitychange", onVisibility);
    return () => document.removeEventListener("visibilitychange", onVisibility);
  }, [tap]);

  if (!visible) return null;
  if (tap === "ok") return <div className="banner ok">投票権を1個獲得しました！</div>;
  if (tap === "already")
    return <div className="banner ok">このタップの投票権は受け取り済みです。</div>;
  return null;
}
