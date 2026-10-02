import "server-only";
import { db } from "./db";
import type { RedeemStatus, TapStore } from "./tap";

export const supabaseTapStore: TapStore = {
  async redeem(sessionId, uid, ctr) {
    const { data, error } = await db().rpc("redeem_tap", {
      p_session: sessionId,
      p_uid: uid,
      p_ctr: ctr,
    });
    if (error) throw error;
    const row = Array.isArray(data) ? data[0] : data;
    const status = row?.status as RedeemStatus | undefined;
    if (status !== "ok" && status !== "already_mine" && status !== "used" && status !== "closed") {
      throw new Error(`unexpected redeem_tap result: ${JSON.stringify(data)}`);
    }
    return status;
  },
};
