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
export const suspiciousMinIntervalSec = () => intEnv("SUSPICIOUS_MIN_INTERVAL_SEC", 20);
