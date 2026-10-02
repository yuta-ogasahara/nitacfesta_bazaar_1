import { NextResponse } from "next/server";
import { getSuspicious } from "@/lib/admin";

// /api/admin/* は proxy.ts の Basic 認証で保護されている
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

export async function GET() {
  try {
    const result = await getSuspicious();
    return NextResponse.json(result, { headers: { "Cache-Control": "no-store" } });
  } catch (e) {
    console.error("[admin] suspicious failed", e);
    return NextResponse.json({ error: "failed" }, { status: 503 });
  }
}
