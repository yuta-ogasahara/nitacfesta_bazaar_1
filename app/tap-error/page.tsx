import Link from "next/link";
import type { ReactNode } from "react";
import FestaLogo from "../festa-logo";

export const dynamic = "force-dynamic";

const MESSAGES: Record<string, { title: string; body: ReactNode }> = {
  used: {
    title: "このURLは使用済みです",
    body: <>この投票権は受け取り済みです。履歴やブックマークからは<wbr />受け取れません。食品を購入したら、もう一度タグにタッチしてください。</>,
  },
  invalid: {
    title: "無効なURLです",
    body: <>タグの読み取りに失敗したか、URLが正しくありません。もう一度タグに<wbr />スマホをタッチしてください。</>,
  },
  cookie: {
    title: "Cookieが無効になっています",
    body: <>投票権の保存にCookieを使います。ブラウザの設定で<wbr />Cookieを有効にしてから、もう一度タグにタッチしてください。</>,
  },
  closed: {
    title: "投票は締め切りました",
    body: "投票の受け付けは終了しました。ご参加ありがとうございました。結果の発表をお待ちください。",
  },
  retry: {
    title: "通信エラーが発生しました",
    body: "投票権はまだ消費されていません。電波の良い場所で、もう一度試してください。",
  },
};

export default async function TapErrorPage({
  searchParams,
}: {
  searchParams: Promise<{ reason?: string; next?: string }>;
}) {
  const { reason, next } = await searchParams;
  const msg = MESSAGES[reason ?? ""] ?? MESSAGES.invalid;
  // 再試行先は自サイトの /t のみ許可（オープンリダイレクト防止）
  const retryHref = reason === "retry" && next && next.startsWith("/t?") ? next : null;

  return (
    <main>
      <FestaLogo />
      <h1>{msg.title}</h1>
      <div className={`banner ${reason === "retry" ? "warn" : "err"}`}>{msg.body}</div>
      {retryHref && (
        // 通常の <a> で完全な再リクエストを行う
        <a className="btn" href={retryHref} style={{ marginBottom: 12 }}>
          もう一度試す
        </a>
      )}
      <Link className="btn secondary" href="/">
        投票ページへ
      </Link>
    </main>
  );
}
