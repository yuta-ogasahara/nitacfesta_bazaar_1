import { describe, expect, it } from "vitest";
import { computeSdmMac, parseKey } from "@/lib/cmac";
import { checkTapUrl, processTap, renderClaimPage, type RedeemStatus, type TapStore } from "@/lib/tap";

/** supabase/schema.sql の redeem_tap() と同じ意味論を持つインメモリ実装 */
class MemoryTapStore implements TapStore {
  taps = new Map<string, string>(); // "uid:ctr" -> sessionId
  balances = new Map<string, number>();
  failNext = false;

  async redeem(sessionId: string, uid: string, ctr: number): Promise<RedeemStatus> {
    if (this.failNext) {
      this.failNext = false;
      throw new Error("network down");
    }
    const k = `${uid}:${ctr}`;
    const owner = this.taps.get(k);
    if (owner !== undefined) return owner === sessionId ? "already_mine" : "used";
    this.taps.set(k, sessionId);
    this.balances.set(sessionId, (this.balances.get(sessionId) ?? 0) + 1);
    return "ok";
  }
}

const key = parseKey("00112233445566778899AABBCCDDEEFF");
const uid = "04A1B2C3D4E5F6";

function tapUrl(ctr: number) {
  const ctrHex = ctr.toString(16).toUpperCase().padStart(6, "0");
  return { uid, ctr: ctrHex, cmac: computeSdmMac(key, uid, ctrHex).toString("hex").toUpperCase() };
}

describe("processTap", () => {
  it("正常系: 正しい URL で投票権が 1 個付与される", async () => {
    const store = new MemoryTapStore();
    expect(await processTap(tapUrl(1), "alice", { key, store })).toEqual({ kind: "granted" });
    expect(store.balances.get("alice")).toBe(1);
  });

  it("連続タップ（ctr が進む）はそれぞれ付与される", async () => {
    const store = new MemoryTapStore();
    for (let i = 1; i <= 3; i++) await processTap(tapUrl(i), "alice", { key, store });
    expect(store.balances.get("alice")).toBe(3);
  });

  describe("リプレイ検知", () => {
    it("他人が同じ URL を開くと used で拒否、残高は増えない", async () => {
      const store = new MemoryTapStore();
      const url = tapUrl(10);
      await processTap(url, "alice", { key, store });
      expect(await processTap(url, "mallory", { key, store })).toEqual({ kind: "used" });
      expect(store.balances.get("mallory")).toBeUndefined();
    });

    it("本人が履歴から再訪しても二重付与されない", async () => {
      const store = new MemoryTapStore();
      const url = tapUrl(11);
      await processTap(url, "alice", { key, store });
      expect(await processTap(url, "alice", { key, store })).toEqual({ kind: "already_mine" });
      expect(store.balances.get("alice")).toBe(1);
    });

    it("ctr だけ書き換えた再利用は CMAC で拒否される", async () => {
      const store = new MemoryTapStore();
      const url = tapUrl(12);
      await processTap(url, "alice", { key, store });
      const forged = { ...url, ctr: "00000D" };
      expect(await processTap(forged, "mallory", { key, store })).toEqual({ kind: "invalid" });
      expect(store.taps.size).toBe(1);
    });
  });

  it("改ざん URL は DB に触れずに拒否される", async () => {
    const store = new MemoryTapStore();
    const url = { ...tapUrl(20), cmac: "0123456789ABCDEF" };
    expect(await processTap(url, "alice", { key, store })).toEqual({ kind: "invalid" });
    expect(store.taps.size).toBe(0);
  });

  it("DB 障害時は error を返し、同じ URL で再試行すると付与される（投票権を失わない）", async () => {
    const store = new MemoryTapStore();
    const url = tapUrl(30);
    store.failNext = true;
    expect((await processTap(url, "alice", { key, store })).kind).toBe("error");
    expect(await processTap(url, "alice", { key, store })).toEqual({ kind: "granted" });
    expect(store.balances.get("alice")).toBe(1);
  });
});

describe("GET /t（URL を開いただけ）では投票権を消費しない", () => {
  it("正しい URL は検証に通るが、ストアには一切触れない", () => {
    const params = checkTapUrl(tapUrl(40), key);
    expect(params).not.toBeNull();
    expect(params!.ctr).toBe(40);
  });

  it("改ざん URL は検証で弾く", () => {
    expect(checkTapUrl({ ...tapUrl(41), ctr: "00002A" }, key)).toBeNull();
  });

  it("返すページは POST /t を自動送信するフォーム", () => {
    const url = tapUrl(42);
    const html = renderClaimPage(checkTapUrl(url, key)!);
    expect(html).toContain('<form id="claim" method="post" action="/t">');
    expect(html).toContain(`name="cmac" value="${url.cmac}"`);
    expect(html).toContain('document.getElementById("claim").submit()');
  });
});

describe("投票の締め切り後", () => {
  it("正しい URL でも closed を返し、投票権は付与されない", async () => {
    const store: TapStore = { redeem: async () => "closed" };
    expect(await processTap(tapUrl(50), "alice", { key, store })).toEqual({ kind: "closed" });
  });

  it("改ざん URL は締め切りに関係なく invalid", async () => {
    const store: TapStore = { redeem: async () => "closed" };
    expect(await processTap({ ...tapUrl(51), cmac: "0123456789ABCDEF" }, "alice", { key, store })).toEqual({ kind: "invalid" });
  });
});
