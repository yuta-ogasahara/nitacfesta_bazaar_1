import { NextResponse, type NextRequest } from "next/server";
import { fetchAll, getAdminSummary, getSuspicious } from "@/lib/admin";
import { toCsv } from "@/lib/csv";

// /api/admin/* は proxy.ts の Basic 認証で保護されている
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

async function build(type: string): Promise<{ header: string[]; rows: unknown[][] } | null> {
  switch (type) {
    case "organizations": {
      const s = await getAdminSummary({ fresh: true });
      return {
        header: ["団体ID", "団体名", "得票数", "有効"],
        rows: s.organizations.map((o) => [o.id, o.name, o.votes, o.is_active ? "1" : "0"]),
      };
    }
    case "stores": {
      const s = await getAdminSummary({ fresh: true });
      return {
        header: ["UID", "店舗名", "タップ数", "セッション数", "最終タップ"],
        rows: s.stores.map((x) => [x.uid, x.name ?? "", x.taps, x.sessions, x.last_tap_at]),
      };
    }
    case "suspicious": {
      const s = await getSuspicious();
      const label = `${Math.round(s.thresholds.burstWindowSec / 60)}分内の最大タップ数`;
      return {
        header: ["セッション(先頭12桁)", "合計タップ数", label, "残高", "店舗数", "作成", "最終操作"],
        rows: s.items.map((x) => [
          x.session, x.taps, x.max_burst, x.balance, x.distinct_uids, x.created_at, x.last_seen_at,
        ]),
      };
    }
    case "taps": {
      const rows = await fetchAll<{ uid: string; ctr: number; session_id: string; created_at: string }>(
        "taps", "uid, ctr, session_id, created_at", "created_at",
      );
      return {
        header: ["日時", "UID", "カウンタ", "セッション(先頭12桁)"],
        rows: rows.map((r) => [r.created_at, r.uid, r.ctr, r.session_id.slice(0, 12)]),
      };
    }
    case "votes": {
      const rows = await fetchAll<{ id: number; organization_id: number; count: number; session_id: string; created_at: string }>(
        "votes", "id, organization_id, count, session_id, created_at", "id",
      );
      return {
        header: ["票ID", "日時", "団体ID", "票数", "セッション(先頭12桁)"],
        rows: rows.map((r) => [r.id, r.created_at, r.organization_id, r.count, r.session_id.slice(0, 12)]),
      };
    }
    default:
      return null;
  }
}

export async function GET(request: NextRequest) {
  const type = request.nextUrl.searchParams.get("type") ?? "organizations";
  try {
    const result = await build(type);
    if (!result) return NextResponse.json({ error: "unknown type" }, { status: 400 });
    const stamp = new Date().toISOString().replace(/[:.]/g, "-");
    return new NextResponse(toCsv(result.header, result.rows), {
      headers: {
        "Content-Type": "text/csv; charset=utf-8",
        "Content-Disposition": `attachment; filename="${type}-${stamp}.csv"`,
        "Cache-Control": "no-store",
      },
    });
  } catch (e) {
    console.error("[admin] export failed", e);
    return NextResponse.json({ error: "failed" }, { status: 503 });
  }
}
