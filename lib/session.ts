import { createHash, randomBytes } from "node:crypto";

export const SESSION_COOKIE = "bz_sid";
export const SESSION_MAX_AGE = 60 * 60 * 24 * 3; // 3 日

const TOKEN_RE = /^[A-Za-z0-9_-]{43}$/;

/** 256bit の乱数トークン（base64url, 43 文字） */
export function newSessionToken(): string {
  return randomBytes(32).toString("base64url");
}

export function isValidSessionToken(token: string | undefined | null): token is string {
  return !!token && TOKEN_RE.test(token);
}

/** DB に保存するのはトークンの SHA-256 のみ（DB 漏洩時のなりすまし対策） */
export function sessionIdFromToken(token: string): string {
  return createHash("sha256").update(token).digest("hex");
}

export const sessionCookieOptions = {
  httpOnly: true,
  secure: true,
  sameSite: "lax" as const,
  path: "/",
  maxAge: SESSION_MAX_AGE,
};
