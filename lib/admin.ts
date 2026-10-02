import "server-only";
import { db } from "./db";
import { suspiciousBurstCount, suspiciousBurstWindowSec, suspiciousTapThreshold } from "./config";

export interface VotingState {
  closed: boolean;
  closed_at: string | null;
}

export interface AdminSummary {
  generated_at: string;
  voting: VotingState;
  summary: { sessions: number; taps: number; votes: number; unused_balance: number };
  organizations: { id: number; name: string; is_active: boolean; votes: number }[];
  stores: { uid: string; name: string | null; taps: number; sessions: number; last_tap_at: string }[];
}

export interface SuspiciousResult {
  generated_at: string;
  items: {
    session: string;
    taps: number;
    max_burst: number;
    balance: number;
    distinct_uids: number;
    created_at: string;
    last_seen_at: string;
  }[];
  thresholds: { taps: number; burstWindowSec: number; burstCount: number };
}

// 複数の管理画面が同時に開いていても DB に負荷をかけないよう、短時間だけ結果を使い回す
const SUMMARY_CACHE_MS = 5000;
let summaryCache: { at: number; value: Promise<AdminSummary> } | null = null;

/**
 * 軽い集計（合計・団体別得票・店舗別タップ数）。管理画面が定期的に呼ぶ。
 * fresh: true なら使い回さずに必ず DB から取る（CSV で結果を確定させるとき用）
 */
export function getAdminSummary(opts: { fresh?: boolean } = {}): Promise<AdminSummary> {
  const now = Date.now();
  if (!opts.fresh && summaryCache && now - summaryCache.at < SUMMARY_CACHE_MS) return summaryCache.value;
  const value = (async () => {
    const { data, error } = await db().rpc("admin_summary");
    if (error) throw error;
    return data as AdminSummary;
  })();
  summaryCache = { at: now, value };
  value.catch(() => {
    if (summaryCache?.value === value) summaryCache = null; // 失敗した結果は使い回さない
  });
  return value;
}

/** 投票を締め切る / 再開する。締め切りは DB 側で処理中のタッチ・投票の完了を待ってから切り替わる */
export async function setVotingClosed(closed: boolean): Promise<VotingState> {
  const { data, error } = await db().rpc("set_voting_closed", { p_closed: closed });
  if (error) throw error;
  summaryCache = null; // 管理画面にすぐ反映させる
  return data as VotingState;
}

/** 不正の疑いがあるセッション。重いので管理画面でボタンを押したときだけ呼ぶ */
export async function getSuspicious(): Promise<SuspiciousResult> {
  const thresholds = {
    taps: suspiciousTapThreshold(),
    burstWindowSec: suspiciousBurstWindowSec(),
    burstCount: suspiciousBurstCount(),
  };
  const { data, error } = await db().rpc("admin_suspicious", {
    p_tap_threshold: thresholds.taps,
    p_burst_window_sec: thresholds.burstWindowSec,
    p_burst_count: thresholds.burstCount,
  });
  if (error) throw error;
  return { ...(data as Omit<SuspiciousResult, "thresholds">), thresholds };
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
