import "server-only";
import { db } from "./db";

export interface Organization {
  id: number;
  name: string;
  description: string | null;
}

export interface VoteHistoryItem {
  organizationId: number;
  count: number;
  createdAt: string;
}

export async function listActiveOrganizations(): Promise<Organization[]> {
  const { data, error } = await db()
    .from("organizations")
    .select("id, name, description")
    .eq("is_active", true)
    .order("sort_order", { ascending: true })
    .order("id", { ascending: true });
  if (error) throw error;
  return data ?? [];
}

export async function getSessionView(sessionId: string) {
  const [s, v] = await Promise.all([
    db().from("sessions").select("balance, total_earned").eq("id", sessionId).maybeSingle(),
    db()
      .from("votes")
      .select("organization_id, count, created_at")
      .eq("session_id", sessionId)
      .order("created_at", { ascending: false }),
  ]);
  if (s.error) throw s.error;
  if (v.error) throw v.error;
  return {
    balance: s.data?.balance ?? 0,
    totalEarned: s.data?.total_earned ?? 0,
    history: (v.data ?? []).map(
      (r): VoteHistoryItem => ({
        organizationId: r.organization_id,
        count: r.count,
        createdAt: r.created_at,
      }),
    ),
  };
}

export interface VotingStatus {
  closed: boolean;
  closedAt: string | null;
}

export async function getVotingStatus(): Promise<VotingStatus> {
  const { data, error } = await db()
    .from("settings")
    .select("voting_closed, voting_closed_at")
    .eq("id", true)
    .maybeSingle();
  if (error) throw error;
  return { closed: data?.voting_closed ?? false, closedAt: data?.voting_closed_at ?? null };
}
