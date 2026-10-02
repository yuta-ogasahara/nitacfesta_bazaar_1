import "server-only";
import { parseKey } from "./cmac";

let cachedKey: Buffer | null = null;

export function sdmMacKey(): Buffer {
  if (!cachedKey) cachedKey = parseKey(process.env.SDM_MAC_KEY);
  return cachedKey;
}

function intEnv(name: string, fallback: number): number {
  const v = Number.parseInt(process.env[name] ?? "", 10);
  return Number.isFinite(v) && v >= 0 ? v : fallback;
}

export const suspiciousTapThreshold = () => intEnv("SUSPICIOUS_TAP_THRESHOLD", 10);
/** 「短い時間」の長さ（秒） */
export const suspiciousBurstWindowSec = () => Math.max(1, intEnv("SUSPICIOUS_BURST_WINDOW_SEC", 300));
/** 「短い時間」の中でこの回数以上タップしたら要注意 */
export const suspiciousBurstCount = () => Math.max(2, intEnv("SUSPICIOUS_BURST_COUNT", 6));
