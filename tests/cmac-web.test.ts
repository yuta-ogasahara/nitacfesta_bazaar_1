import { describe, expect, it } from "vitest";
import { computeSdmMac } from "@/lib/cmac";
import { aesCmacWeb, bytesToHex, computeSunMacSteps, hexToBytes } from "@/lib/cmac-web";

describe("解説ページ用の WebCrypto 版 CMAC", () => {
  it("RFC 4493 のテストベクタと一致する", async () => {
    const key = hexToBytes("2B7E151628AED2A6ABF7158809CF4F3C");
    expect(bytesToHex(await aesCmacWeb(key, new Uint8Array(0)))).toBe("BB1D6929E95937287FA37D129B756746");
    expect(bytesToHex(await aesCmacWeb(key, hexToBytes("6BC1BEE22E409F96E93D7E117393172A")))).toBe(
      "070A16B46B4D4144F79BDD9DD04A287C",
    );
  });

  it("AN12196 の公開例と一致する", async () => {
    const s = await computeSunMacSteps("00".repeat(16), "041E3C8A2D6B80", "000006");
    expect(s.sv2).toBe("3CC300010080041E3C8A2D6B80060000");
    expect(s.mac).toBe("4B00064004B0B3D3");
  });

  it("サーバー側の実装（node:crypto）と同じ結果になる", async () => {
    for (const [uid, ctr] of [["04A1B2C3D4E5F6", "00002A"], ["04112233445566", "FFFFFF"]]) {
      const web = await computeSunMacSteps("00112233445566778899AABBCCDDEEFF", uid, ctr);
      const node = computeSdmMac(Buffer.from("00112233445566778899AABBCCDDEEFF", "hex"), uid, ctr);
      expect(web.mac).toBe(node.toString("hex").toUpperCase());
    }
  });
});
