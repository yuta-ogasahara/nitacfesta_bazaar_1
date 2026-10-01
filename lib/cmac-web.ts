/**
 * 解説ページのデモ用: ブラウザの WebCrypto で動く AES-128 CMAC / SUN MAC 計算。
 * 本番の検証は lib/cmac.ts（node:crypto）で行う。ここで扱うのはデモ用の公開鍵だけ。
 *
 * WebCrypto には AES-ECB が無いので、IV=0 の AES-CBC で 1 ブロックだけ暗号化して代用する
 * （1 ブロック目の出力は ECB と同じ）。
 */
const BLOCK = 16;

async function aesBlock(key: CryptoKey, block: Uint8Array): Promise<Uint8Array> {
  const out = await crypto.subtle.encrypt(
    { name: "AES-CBC", iv: new Uint8Array(BLOCK) },
    key,
    block as BufferSource,
  );
  return new Uint8Array(out).slice(0, BLOCK);
}

function shiftLeftXor(input: Uint8Array): Uint8Array {
  const out = new Uint8Array(BLOCK);
  let carry = 0;
  for (let i = BLOCK - 1; i >= 0; i--) {
    out[i] = ((input[i] << 1) & 0xff) | carry;
    carry = (input[i] >> 7) & 1;
  }
  if (input[0] & 0x80) out[BLOCK - 1] ^= 0x87;
  return out;
}

function xor(a: Uint8Array, b: Uint8Array): Uint8Array {
  const out = new Uint8Array(BLOCK);
  for (let i = 0; i < BLOCK; i++) out[i] = a[i] ^ b[i];
  return out;
}

export async function aesCmacWeb(keyBytes: Uint8Array, message: Uint8Array): Promise<Uint8Array> {
  const key = await crypto.subtle.importKey("raw", keyBytes as BufferSource, "AES-CBC", false, ["encrypt"]);
  const l = await aesBlock(key, new Uint8Array(BLOCK));
  const k1 = shiftLeftXor(l);
  const k2 = shiftLeftXor(k1);

  const n = Math.max(1, Math.ceil(message.length / BLOCK));
  const complete = message.length > 0 && message.length % BLOCK === 0;
  let last: Uint8Array;
  if (complete) {
    last = xor(message.slice((n - 1) * BLOCK, n * BLOCK), k1);
  } else {
    const padded = new Uint8Array(BLOCK);
    const tail = message.slice((n - 1) * BLOCK);
    padded.set(tail);
    padded[tail.length] = 0x80;
    last = xor(padded, k2);
  }

  let x: Uint8Array = new Uint8Array(BLOCK);
  for (let i = 0; i < n - 1; i++) x = await aesBlock(key, xor(x, message.slice(i * BLOCK, (i + 1) * BLOCK)));
  return aesBlock(key, xor(x, last));
}

export function hexToBytes(hex: string): Uint8Array {
  const out = new Uint8Array(hex.length / 2);
  for (let i = 0; i < out.length; i++) out[i] = parseInt(hex.slice(i * 2, i * 2 + 2), 16);
  return out;
}

export function bytesToHex(bytes: Uint8Array): string {
  return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("").toUpperCase();
}

export interface SunMacSteps {
  sv2: string;
  sessionKey: string;
  fullMac: string;
  mac: string;
}

/** lib/cmac.ts の computeSdmMac と同じ計算を、途中経過つきで行う */
export async function computeSunMacSteps(keyHex: string, uid: string, ctrHex: string): Promise<SunMacSteps> {
  const ctrLe = hexToBytes(ctrHex).reverse();
  const sv2 = new Uint8Array([...hexToBytes("3CC300010080"), ...hexToBytes(uid), ...ctrLe]);
  const sessionKey = await aesCmacWeb(hexToBytes(keyHex), sv2);
  const full = await aesCmacWeb(sessionKey, new Uint8Array(0));
  const mac = new Uint8Array(8);
  for (let i = 0; i < 8; i++) mac[i] = full[i * 2 + 1];
  return {
    sv2: bytesToHex(sv2),
    sessionKey: bytesToHex(sessionKey),
    fullMac: bytesToHex(full),
    mac: bytesToHex(mac),
  };
}
