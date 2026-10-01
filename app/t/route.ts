import { NextResponse, type NextRequest } from "next/server";
import { sdmMacKey } from "@/lib/config";
import { currentSessionId } from "@/lib/current-session";
import { processTap } from "@/lib/tap";
import { supabaseTapStore } from "@/lib/supabase-tap-store";

// CMAC 検証に node:crypto を使うため Node.js ランタイムで動かす
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

function redirect(request: NextRequest, path: string) {
  const res = NextResponse.redirect(new URL(path, request.url), 303);
  res.headers.set("Cache-Control", "no-store");
  return res;
}

export async function GET(request: NextRequest) {
  const sp = request.nextUrl.searchParams;
  const query = { uid: sp.get("uid"), ctr: sp.get("ctr"), cmac: sp.get("cmac") };

  const sessionId = await currentSessionId();
  if (!sessionId) return redirect(request, "/tap-error?reason=cookie");

  let key: Buffer;
  try {
    key = sdmMacKey();
  } catch (e) {
    console.error("[tap] SDM_MAC_KEY misconfigured", e);
    return retryable(request);
  }

  const result = await processTap(query, sessionId, { key, store: supabaseTapStore });
  switch (result.kind) {
    case "granted":
      return redirect(request, "/?tap=ok");
    case "already_mine":
      return redirect(request, "/?tap=already");
    case "used":
      return redirect(request, "/tap-error?reason=used");
    case "invalid":
      return redirect(request, "/tap-error?reason=invalid");
    case "error":
      console.error("[tap] redeem failed", result.error);
      return retryable(request);
  }
}

/** DB 障害時: 同じ URL で再試行できるエラー画面へ（uid+ctr は未消費なので投票権は失われない） */
function retryable(request: NextRequest) {
  const retry = request.nextUrl.pathname + request.nextUrl.search;
  return redirect(request, `/tap-error?reason=retry&next=${encodeURIComponent(retry)}`);
}
