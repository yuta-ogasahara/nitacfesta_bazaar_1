/**
 * NTAG 424 DNA SUN (Secure Unique NFC) メッセージの検証。
 *
 * 参照: NXP AN12196 "NTAG 424 DNA and NTAG 424 DNA TagTamper features and hints"
 *   - UID と SDMReadCtr を平文ミラーし、SDMMAC を付与する構成を想定
 *   - SDMMACInputOffset == SDMMACOffset（MAC対象の動的データが空）の設定
 *
 * 計算手順:
 *   SV2         = 3C C3 00 01 00 80 || UID(7B) || SDMReadCtr(3B, LSB first)
 *   SesMACKey   = AES-CMAC(K_SDMFileRead, SV2)
 *   fullMAC     = AES-CMAC(SesMACKey, <空>)
 *   SDMMAC      = fullMAC の奇数番目バイト (index 1,3,5,...,15) → 8 バイト
 *
 * Node.js の crypto に依存するため Edge Runtime では動作しない。
 */
import { createCipheriv, timingSafeEqual } from "node:crypto";

const BLOCK = 16;
const ZERO_BLOCK = Buffer.alloc(BLOCK);

function aesEcbEncryptBlock(key: Buffer, block: Buffer): Buffer {
  const cipher = createCipheriv("aes-128-ecb", key, null);
  cipher.setAutoPadding(false);
  return Buffer.concat([cipher.update(block), cipher.final()]);
}

/** RFC 4493 の部分鍵生成で使う 1 ビット左シフト + 条件付き XOR 0x87 */
function shiftLeftXor(input: Buffer): Buffer {
  const out = Buffer.alloc(BLOCK);
  let carry = 0;
  for (let i = BLOCK - 1; i >= 0; i--) {
    const b = input[i];
    out[i] = ((b << 1) & 0xff) | carry;
    carry = (b >> 7) & 1;
  }
  if (input[0] & 0x80) out[BLOCK - 1] ^= 0x87;
  return out;
}

function xorBlock(a: Buffer, b: Buffer): Buffer {
  const out = Buffer.alloc(BLOCK);
  for (let i = 0; i < BLOCK; i++) out[i] = a[i] ^ b[i];
  return out;
}

/** AES-128 CMAC (RFC 4493)。16 バイトの MAC を返す。 */
export function aesCmac(key: Buffer, message: Buffer): Buffer {
  if (key.length !== BLOCK) throw new Error("AES-128 key must be 16 bytes");

  const l = aesEcbEncryptBlock(key, ZERO_BLOCK);
  const k1 = shiftLeftXor(l);
  const k2 = shiftLeftXor(k1);

  const n = Math.max(1, Math.ceil(message.length / BLOCK));
  const lastComplete = message.length > 0 && message.length % BLOCK === 0;

  let lastBlock: Buffer;
  if (lastComplete) {
    lastBlock = xorBlock(message.subarray((n - 1) * BLOCK, n * BLOCK), k1);
  } else {
    const padded = Buffer.alloc(BLOCK);
    const tail = message.subarray((n - 1) * BLOCK);
    tail.copy(padded);
    padded[tail.length] = 0x80;
    lastBlock = xorBlock(padded, k2);
  }

  let x: Buffer = ZERO_BLOCK;
  for (let i = 0; i < n - 1; i++) {
    x = aesEcbEncryptBlock(key, xorBlock(x, message.subarray(i * BLOCK, (i + 1) * BLOCK)));
  }
  return aesEcbEncryptBlock(key, xorBlock(x, lastBlock));
}

export const UID_RE = /^[0-9A-F]{14}$/;
export const CTR_RE = /^[0-9A-F]{6}$/;
export const CMAC_RE = /^[0-9A-F]{16}$/;
export const KEY_RE = /^[0-9A-F]{32}$/;

export interface SunParams {
  /** 7 バイト UID（大文字 HEX 14 桁） */
  uid: string;
  /** SDMReadCtr（大文字 HEX 6 桁, MSB first 表記） */
  ctrHex: string;
  /** 数値化したカウンタ */
  ctr: number;
  /** 受信した SDMMAC（大文字 HEX 16 桁） */
  cmac: string;
}

/** クエリ文字列を正規化・形式チェックする。不正なら null。 */
export function parseSunParams(input: {
  uid?: string | null;
  ctr?: string | null;
  cmac?: string | null;
}): SunParams | null {
  const uid = (input.uid ?? "").trim().toUpperCase();
  const ctrHex = (input.ctr ?? "").trim().toUpperCase();
  const cmac = (input.cmac ?? "").trim().toUpperCase();
  if (!UID_RE.test(uid) || !CTR_RE.test(ctrHex) || !CMAC_RE.test(cmac)) return null;
  return { uid, ctrHex, ctr: parseInt(ctrHex, 16), cmac };
}

/** 期待される SDMMAC（8 バイト）を計算する */
export function computeSdmMac(key: Buffer, uid: string, ctrHex: string): Buffer {
  const uidBytes = Buffer.from(uid, "hex");
  // URL 上は MSB first、SV2 には LSB first で入れる
  const ctrLe = Buffer.from(ctrHex, "hex").reverse();
  const sv2 = Buffer.concat([Buffer.from("3CC300010080", "hex"), uidBytes, ctrLe]);
  const sessionKey = aesCmac(key, sv2);
  const full = aesCmac(sessionKey, Buffer.alloc(0));
  const truncated = Buffer.alloc(8);
  for (let i = 0; i < 8; i++) truncated[i] = full[i * 2 + 1];
  return truncated;
}

/** SDMMAC を定数時間比較で検証する */
export function verifySunMac(key: Buffer, params: SunParams): boolean {
  const expected = computeSdmMac(key, params.uid, params.ctrHex);
  const received = Buffer.from(params.cmac, "hex");
  if (received.length !== expected.length) return false;
  return timingSafeEqual(expected, received);
}

/** 環境変数の HEX 文字列を鍵に変換する */
export function parseKey(hex: string | undefined): Buffer {
  const normalized = (hex ?? "").trim().toUpperCase();
  if (!KEY_RE.test(normalized)) {
    throw new Error("SDM_MAC_KEY must be 32 hex characters (AES-128)");
  }
  return Buffer.from(normalized, "hex");
}
