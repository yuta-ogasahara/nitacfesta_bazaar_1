import { NextResponse } from "next/server";
import { getAdminSummary } from "@/lib/admin";
import { getVotingStatus } from "@/lib/queries";

// /api/admin/* は proxy.ts の Basic 認証で保護されている
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function GET() {
  try {
    // 集計は短時間使い回すが、締め切り状態は切り替え直後に古い値が出ないよう毎回読む（1 行だけなので軽い）
    const [summary, voting] = await Promise.all([getAdminSummary(), getVotingStatus()]);
    return NextResponse.json(
      { ...summary, voting: { closed: voting.closed, closed_at: voting.closedAt } },
      { headers: { "Cache-Control": "no-store" } },
    );
  } catch (e) {
    console.error("[admin] summary failed", e);
    return NextResponse.json({ error: "failed" }, { status: 503 });
  }
}
