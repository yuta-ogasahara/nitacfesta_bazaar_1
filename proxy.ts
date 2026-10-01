import { NextResponse, type NextRequest } from "next/server";
import { createHash, timingSafeEqual } from "node:crypto";
import {
  SESSION_COOKIE,
  isValidSessionToken,
  newSessionToken,
  sessionCookieOptions,
} from "@/lib/session";

/** 長さに依存しない定数時間比較（ハッシュ化してから比較） */
function safeEqual(a: string, b: string): boolean {
  const ha = createHash("sha256").update(a).digest();
  const hb = createHash("sha256").update(b).digest();
  return timingSafeEqual(ha, hb);
}

function isAuthorizedAdmin(request: NextRequest): boolean {
  const user = process.env.ADMIN_USER;
  const pass = process.env.ADMIN_PASSWORD;
  if (!user || !pass) return false; // 未設定なら常に拒否

  const header = request.headers.get("authorization") ?? "";
  if (!header.startsWith("Basic ")) return false;
  let decoded = "";
  try {
    decoded = Buffer.from(header.slice(6), "base64").toString("utf8");
  } catch {
    return false;
  }
  const idx = decoded.indexOf(":");
  if (idx < 0) return false;
  const okUser = safeEqual(decoded.slice(0, idx), user);
  const okPass = safeEqual(decoded.slice(idx + 1), pass);
  return okUser && okPass;
}

export function proxy(request: NextRequest) {
  const { pathname } = request.nextUrl;

  // ---- 管理画面: Basic 認証 ----
  if (pathname.startsWith("/admin") || pathname.startsWith("/api/admin")) {
    if (!isAuthorizedAdmin(request)) {
      return new NextResponse("認証が必要です", {
        status: 401,
        headers: {
          "WWW-Authenticate": 'Basic realm="admin", charset="UTF-8"',
          "Content-Type": "text/plain; charset=utf-8",
        },
      });
    }
    return NextResponse.next();
  }

  // ---- 来場者: 匿名セッション Cookie の発行 ----
  const current = request.cookies.get(SESSION_COOKIE)?.value;
  if (isValidSessionToken(current)) return NextResponse.next();

  const token = newSessionToken();
  // 同じリクエスト内のハンドラからも新しいセッションが見えるようにする
  request.cookies.set(SESSION_COOKIE, token);
  const response = NextResponse.next({ request: { headers: request.headers } });
  response.cookies.set(SESSION_COOKIE, token, sessionCookieOptions);
  return response;
}

export const config = {
  matcher: ["/((?!_next/static|_next/image|favicon.ico|robots.txt).*)"],
};
