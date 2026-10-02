import { NextResponse } from "next/server";
import { getAdminSummary } from "@/lib/admin";

// /api/admin/* は proxy.ts の Basic 認証で保護されている
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function GET() {
  try {
    const summary = await getAdminSummary();
    return NextResponse.json(summary, { headers: { "Cache-Control": "no-store" } });
  } catch (e) {
    console.error("[admin] summary failed", e);
    return NextResponse.json({ error: "failed" }, { status: 503 });
  }
}
