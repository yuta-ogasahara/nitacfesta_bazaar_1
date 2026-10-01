import "server-only";
import { cookies } from "next/headers";
import { SESSION_COOKIE, isValidSessionToken, sessionIdFromToken } from "./session";

/** Cookie から DB 用セッション ID（SHA-256）を得る。proxy が必ず発行するので通常は非 null */
export async function currentSessionId(): Promise<string | null> {
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  return isValidSessionToken(token) ? sessionIdFromToken(token) : null;
}
