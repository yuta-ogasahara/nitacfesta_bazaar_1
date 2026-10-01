import { describe, expect, it } from "vitest";
import { aesCmac, computeSdmMac, parseKey, parseSunParams, verifySunMac } from "@/lib/cmac";

const hex = (s: string) => Buffer.from(s, "hex");

describe("AES-128 CMAC (RFC 4493 テストベクタ)", () => {
  const key = hex("2b7e151628aed2a6abf7158809cf4f3c");
  const msg = hex(
    "6bc1bee22e409f96e93d7e117393172aae2d8a571e03ac9c9eb76fac45af8e5130c81c46a35ce411e5fbc1191a0a52eff69f2445df4f9b17ad2b417be66c3710",
  );
  it.each([
    [0, "bb1d6929e95937287fa37d129b756746"],
    [16, "070a16b46b4d4144f79bdd9dd04a287c"],
    [40, "dfa66747de9ae63030ca32611497c827"],
    [64, "51f0bebf7e3b9d92fc49741779363cfe"],
  ])("長さ %i バイト", (len, expected) => {
    expect(aesCmac(key, msg.subarray(0, len)).toString("hex")).toBe(expected);
  });
});

describe("NTAG 424 DNA SUN の SDMMAC", () => {
  // NXP AN12196 の例: 鍵 = 00..00, UID=041E3C8A2D6B80, ctr=000006 → 4B00064004B0B3D3
  const zeroKey = Buffer.alloc(16);

  it("AN12196 の公開例と一致する（正常系）", () => {
    expect(computeSdmMac(zeroKey, "041E3C8A2D6B80", "000006").toString("hex").toUpperCase()).toBe(
      "4B00064004B0B3D3",
    );
    const p = parseSunParams({ uid: "041E3C8A2D6B80", ctr: "000006", cmac: "4B00064004B0B3D3" })!;
    expect(verifySunMac(zeroKey, p)).toBe(true);
  });

  it("小文字の HEX も受け付ける", () => {
    const p = parseSunParams({ uid: "041e3c8a2d6b80", ctr: "000006", cmac: "4b00064004b0b3d3" })!;
    expect(p).not.toBeNull();
    expect(verifySunMac(zeroKey, p)).toBe(true);
  });

  const key = parseKey("00112233445566778899AABBCCDDEEFF");
  const uid = "04A1B2C3D4E5F6";
  const ctr = "00002A";
  const good = computeSdmMac(key, uid, ctr).toString("hex").toUpperCase();

  it("任意の鍵で生成した正しい MAC を受理する", () => {
    expect(verifySunMac(key, parseSunParams({ uid, ctr, cmac: good })!)).toBe(true);
  });

  describe("改ざん検知", () => {
    it("cmac を 1 文字変えると拒否", () => {
      const last = good.endsWith("0") ? "1" : "0";
      const bad = good.slice(0, -1) + last;
      expect(verifySunMac(key, parseSunParams({ uid, ctr, cmac: bad })!)).toBe(false);
    });
    it("ctr を書き換えると拒否（カウンタ偽造）", () => {
      expect(verifySunMac(key, parseSunParams({ uid, ctr: "00002B", cmac: good })!)).toBe(false);
    });
    it("uid を書き換えると拒否（店舗なりすまし）", () => {
      expect(verifySunMac(key, parseSunParams({ uid: "04A1B2C3D4E5F7", ctr, cmac: good })!)).toBe(false);
    });
    it("別の鍵では拒否", () => {
      const other = parseKey("FFEEDDCCBBAA99887766554433221100");
      expect(verifySunMac(other, parseSunParams({ uid, ctr, cmac: good })!)).toBe(false);
    });
    it("全ゼロの MAC は拒否", () => {
      expect(verifySunMac(key, parseSunParams({ uid, ctr, cmac: "0000000000000000" })!)).toBe(false);
    });
  });

  describe("形式チェック", () => {
    it.each([
      [{ uid, ctr }],
      [{ uid: uid.slice(1), ctr, cmac: good }],
      [{ uid, ctr: "2A", cmac: good }],
      [{ uid, ctr, cmac: good + "00" }],
      [{ uid: "ZZA1B2C3D4E5F6", ctr, cmac: good }],
      [{ uid, ctr: "00002A&x=1", cmac: good }],
    ])("不正なパラメータは null: %o", (q) => {
      expect(parseSunParams(q)).toBeNull();
    });
    it("鍵の形式が不正なら例外", () => {
      expect(() => parseKey("1234")).toThrow();
      expect(() => parseKey(undefined)).toThrow();
    });
  });
});
