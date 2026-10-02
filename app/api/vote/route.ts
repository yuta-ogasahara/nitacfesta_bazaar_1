import { NextResponse, type NextRequest } from "next/server";
import { currentSessionId } from "@/lib/current-session";
import { db } from "@/lib/db";
import { parseVoteRequest } from "@/lib/vote";

export const runtime = "nodejs";
export const dynamic = "force-dynamic";

function json(body: unknown, status = 200) {
  return NextResponse.json(body, { status, headers: { "Cache-Control": "no-store" } });
}

export async function POST(request: NextRequest) {
  // CSRF 対策（SameSite=Lax に加えて Origin を確認）
  const origin = request.headers.get("origin");
  if (origin && origin !== request.nextUrl.origin) {
    return json({ status: "forbidden" }, 403);
  }

  const sessionId = await currentSessionId();
  if (!sessionId) return json({ status: "no_session" }, 401);

  const parsed = parseVoteRequest(await request.json().catch(() => null));
  if (!parsed) return json({ status: "invalid" }, 400);

  const { data, error } = await db().rpc("cast_votes", {
    p_session: sessionId,
    p_key: parsed.idempotencyKey,
    p_allocations: parsed.allocations.map((a) => ({
      organization_id: a.organizationId,
      count: a.count,
    })),
  });
  if (error) {
    console.error("[vote] cast_votes failed", error);
    return json({ status: "error" }, 503);
  }

  const result = data as { status: string; balance: number };
  switch (result.status) {
    case "ok":
    case "duplicate":
      return json(result);
    case "insufficient":
    case "closed":
      return json(result, 409);
    case "no_session":
      return json({ status: "insufficient", balance: 0 }, 409);
    default:
      return json(result, 400);
  }
}
