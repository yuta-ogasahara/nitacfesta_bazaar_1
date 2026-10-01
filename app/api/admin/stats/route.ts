import { NextResponse } from "next/server";
import { getAdminStats } from "@/lib/admin";

// /api/admin/* は proxy.ts の Basic 認証で保護されている
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function GET() {
  try {
    const stats = await getAdminStats();
    return NextResponse.json(stats, { headers: { "Cache-Control": "no-store" } });
  } catch (e) {
    console.error("[admin] stats failed", e);
    return NextResponse.json({ error: "failed" }, { status: 503 });
  }
}
