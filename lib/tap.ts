import { parseSunParams, verifySunMac, type SunParams } from "./cmac";

export type RedeemStatus = "ok" | "already_mine" | "used" | "closed";

/** uid+ctr の記録と残高加算を原子的に行うストア（本番は Supabase の redeem_tap） */
export interface TapStore {
  redeem(sessionId: string, uid: string, ctr: number): Promise<RedeemStatus>;
}

export type TapResult =
  | { kind: "granted" }
  | { kind: "already_mine" }
  | { kind: "used" }
  | { kind: "closed" }
  | { kind: "invalid" }
  | { kind: "error"; error: unknown };

/**
 * タップ処理本体。
 *   1. パラメータ形式チェック
 *   2. CMAC 検証（定数時間比較）
 *   3. リプレイ防止付きで投票権を付与
 */
export async function processTap(
  query: { uid?: string | null; ctr?: string | null; cmac?: string | null },
  sessionId: string,
  deps: { key: Buffer; store: TapStore },
): Promise<TapResult> {
  const params = parseSunParams(query);
  if (!params) return { kind: "invalid" };
  if (!verifySunMac(deps.key, params)) return { kind: "invalid" };

  try {
    const status = await deps.store.redeem(sessionId, params.uid, params.ctr);
    if (status === "ok") return { kind: "granted" };
    if (status === "already_mine") return { kind: "already_mine" };
    if (status === "closed") return { kind: "closed" };
    return { kind: "used" };
  } catch (error) {
    return { kind: "error", error };
  }
}

/** 副作用なしで URL の正当性だけを確認する（GET /t 用） */
export function checkTapUrl(
  query: { uid?: string | null; ctr?: string | null; cmac?: string | null },
  key: Buffer,
): SunParams | null {
  const params = parseSunParams(query);
  if (!params || !verifySunMac(key, params)) return null;
  return params;
}

/**
 * GET /t が返すページ。開いた瞬間に JavaScript で POST /t を送り、そこで初めて投票権を消費する。
 * リンクプレビューやセキュリティ製品の URL 検査は JavaScript を実行しないため、
 * それらのアクセスで投票権が消費されることはない。
 */
export function renderClaimPage(params: SunParams): string {
  const hidden = (name: string, value: string) =>
    `<input type="hidden" name="${name}" value="${value.replace(/[^0-9A-F]/g, "")}">`;
  return `<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>投票権を受け取っています…</title>
<style>
body{margin:0;background:#fbf7f6;color:#222;font-family:-apple-system,BlinkMacSystemFont,"Hiragino Sans","Noto Sans JP",sans-serif}
main{max-width:560px;margin:0 auto;padding:48px 16px;text-align:center}
p{font-size:1.15rem;font-weight:700}
button{width:100%;padding:14px;border:none;border-radius:12px;background:#9f3b42;color:#fff;font-size:1.1rem;font-weight:700}
</style>
</head>
<body>
<main>
<form id="claim" method="post" action="/t">
${hidden("uid", params.uid)}
${hidden("ctr", params.ctrHex)}
${hidden("cmac", params.cmac)}
<p id="msg">投票権を受け取っています…</p>
<noscript><button type="submit">投票権を受け取る</button></noscript>
</form>
</main>
<script>document.getElementById("claim").submit();</script>
</body>
</html>`;
}
