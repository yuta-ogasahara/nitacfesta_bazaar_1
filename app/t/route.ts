import { NextResponse, type NextRequest } from "next/server";
import { sdmMacKey } from "@/lib/config";
import { currentSessionId } from "@/lib/current-session";
import { checkTapUrl, processTap, renderClaimPage } from "@/lib/tap";
import { supabaseTapStore } from "@/lib/supabase-tap-store";

// CMAC 検証に node:crypto を使うため Node.js ランタイムで動かす
export const runtime = "nodejs";
export const dynamic = "force-dynamic";

type TapQuery = { uid: string | null; ctr: string | null; cmac: string | null };

function redirect(request: NextRequest, path: string) {
  const res = NextResponse.redirect(new URL(path, request.url), 303);
  res.headers.set("Cache-Control", "no-store");
  return res;
}

function loadKey(): Buffer | null {
  try {
    return sdmMacKey();
  } catch (e) {
    console.error("[tap] SDM_MAC_KEY misconfigured", e);
    return null;
  }
}

/**
 * タグから開かれる URL。ここでは CMAC を確認するだけで投票権は消費しない。
 * リンクプレビュー等の自動アクセスで消費されないよう、ブラウザに POST を送らせるページを返す。
 */
export async function GET(request: NextRequest) {
  const sp = request.nextUrl.searchParams;
  const query: TapQuery = { uid: sp.get("uid"), ctr: sp.get("ctr"), cmac: sp.get("cmac") };

  const key = loadKey();
  if (!key) return retryable(request, query);

  const params = checkTapUrl(query, key);
  if (!params) return redirect(request, "/tap-error?reason=invalid");

  return new NextResponse(renderClaimPage(params), {
    headers: {
      "Content-Type": "text/html; charset=utf-8",
      "Cache-Control": "no-store",
      "X-Robots-Tag": "noindex",
    },
  });
}

/** GET /t のページから自動送信される。ここで初めて投票権を付与する */
export async function POST(request: NextRequest) {
  const origin = request.headers.get("origin");
  if (origin && origin !== request.nextUrl.origin) {
    return redirect(request, "/tap-error?reason=invalid");
  }

  const form = await request.formData().catch(() => null);
  const field = (name: string) => {
    const v = form?.get(name);
    return typeof v === "string" ? v : null;
  };
  const query: TapQuery = { uid: field("uid"), ctr: field("ctr"), cmac: field("cmac") };

  const sessionId = await currentSessionId();
  if (!sessionId) return redirect(request, "/tap-error?reason=cookie");

  const key = loadKey();
  if (!key) return retryable(request, query);

  const result = await processTap(query, sessionId, { key, store: supabaseTapStore });
  switch (result.kind) {
    case "granted":
      return redirect(request, "/?tap=ok");
    case "already_mine":
      return redirect(request, "/?tap=already");
    case "used":
      return redirect(request, "/tap-error?reason=used");
    case "closed":
      return redirect(request, "/tap-error?reason=closed");
    case "invalid":
      return redirect(request, "/tap-error?reason=invalid");
    case "error":
      console.error("[tap] redeem failed", result.error);
      return retryable(request, query);
  }
}

/** DB 障害時: 同じ URL で再試行できるエラー画面へ（uid+ctr は未消費なので投票権は失われない） */
function retryable(request: NextRequest, query: TapQuery) {
  const qs = new URLSearchParams({
    uid: query.uid ?? "",
    ctr: query.ctr ?? "",
    cmac: query.cmac ?? "",
  });
  const retry = `/t?${qs.toString()}`;
  return redirect(request, `/tap-error?reason=retry&next=${encodeURIComponent(retry)}`);
}
