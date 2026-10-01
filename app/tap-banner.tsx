"use client";

import { useEffect } from "react";

export default function TapBanner({ tap }: { tap?: string }) {
  // 再読み込みでメッセージが残らないよう URL から ?tap= を消す
  useEffect(() => {
    if (tap) window.history.replaceState(null, "", "/");
  }, [tap]);

  if (tap === "ok") return <div className="banner ok">投票権を1個獲得しました！</div>;
  if (tap === "already")
    return <div className="banner ok">このタップの投票権は受け取り済みです。</div>;
  return null;
}
