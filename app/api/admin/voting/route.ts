import { NextResponse, type NextRequest } from "next/server";
import { setVotingClosed } from "@/lib/admin";

// /api/admin/* は proxy.ts の Basic 認証で保護されている
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

function json(body: unknown, status = 200) {
  return NextResponse.json(body, { status, headers: { "Cache-Control": "no-store" } });
}

/** 投票の締め切り / 再開。body: {"closed": true | false} */
export async function POST(request: NextRequest) {
  // Basic 認証の資格情報はブラウザが自動で送るため、他サイトからの送信（CSRF）を拒否する
  const origin = request.headers.get("origin");
  if (origin !== request.nextUrl.origin) return json({ error: "forbidden" }, 403);
  if (!request.headers.get("content-type")?.startsWith("application/json")) {
    return json({ error: "unsupported" }, 415);
  }

  const body = await request.json().catch(() => null);
  if (typeof body?.closed !== "boolean") return json({ error: "invalid" }, 400);

  try {
    const state = await setVotingClosed(body.closed);
    console.log(`[admin] voting ${state.closed ? "closed" : "reopened"}`);
    return json(state);
  } catch (e) {
    console.error("[admin] set voting failed", e);
    return json({ error: "failed" }, 503);
  }
}
