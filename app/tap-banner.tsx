"use client";

import { useEffect, useState } from "react";

export default function TapBanner({ tap, voted }: { tap?: string; voted?: string }) {
  const [visible, setVisible] = useState(true);

  useEffect(() => {
    if (!tap && !voted) return;
    // 再読み込みでメッセージが残らないよう URL から ?tap= / ?voted= を消す
    window.history.replaceState(null, "", "/");
    // 別のタブに移ったら消す（古いタブに戻ったとき、また獲得したように見えないように）
    const onVisibility = () => {
      if (document.visibilityState === "hidden") setVisible(false);
    };
    document.addEventListener("visibilitychange", onVisibility);
    return () => document.removeEventListener("visibilitychange", onVisibility);
  }, [tap, voted]);

  if (!visible) return null;
  const votedCount = Number.parseInt(voted ?? "", 10);
  if (Number.isSafeInteger(votedCount) && votedCount > 0)
    return <div className="banner ok">{votedCount}票を投票しました。ありがとうございました！</div>;
  if (tap === "ok") return <div className="banner ok">投票権を1個獲得しました！</div>;
  if (tap === "already")
    return <div className="banner ok">このタップの投票権は受け取り済みです。</div>;
  return null;
}
