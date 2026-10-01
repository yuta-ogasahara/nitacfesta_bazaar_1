import { parseSunParams, verifySunMac } from "./cmac";

export type RedeemStatus = "ok" | "already_mine" | "used";

/** uid+ctr の記録と残高加算を原子的に行うストア（本番は Supabase の redeem_tap） */
export interface TapStore {
  redeem(sessionId: string, uid: string, ctr: number): Promise<RedeemStatus>;
}

export type TapResult =
  | { kind: "granted" }
  | { kind: "already_mine" }
  | { kind: "used" }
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
    return { kind: "used" };
  } catch (error) {
    return { kind: "error", error };
  }
}
