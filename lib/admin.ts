import "server-only";
import { db } from "./db";
import { suspiciousMinIntervalSec, suspiciousTapThreshold } from "./config";

export interface AdminStats {
  generated_at: string;
  summary: { sessions: number; taps: number; votes: number; unused_balance: number };
  organizations: { id: number; name: string; is_active: boolean; votes: number }[];
  stores: { uid: string; name: string | null; taps: number; sessions: number; last_tap_at: string }[];
  suspicious: {
    session: string;
    taps: number;
    balance: number;
    distinct_uids: number;
    min_gap_sec: number | null;
    created_at: string;
    last_seen_at: string;
  }[];
  thresholds: { taps: number; minIntervalSec: number };
}

export async function getAdminStats(): Promise<AdminStats> {
  const taps = suspiciousTapThreshold();
  const minIntervalSec = suspiciousMinIntervalSec();
  const { data, error } = await db().rpc("admin_stats", {
    p_tap_threshold: taps,
    p_min_interval_sec: minIntervalSec,
  });
  if (error) throw error;
  return { ...(data as Omit<AdminStats, "thresholds">), thresholds: { taps, minIntervalSec } };
}

/** PostgREST の 1000 行制限を超えて全件取得する */
export async function fetchAll<T>(table: string, columns: string, orderBy: string): Promise<T[]> {
  const PAGE = 1000;
  const out: T[] = [];
  for (let from = 0; ; from += PAGE) {
    const { data, error } = await db()
      .from(table)
      .select(columns)
      .order(orderBy, { ascending: true })
      .range(from, from + PAGE - 1);
    if (error) throw error;
    out.push(...((data ?? []) as T[]));
    if (!data || data.length < PAGE) return out;
  }
}
