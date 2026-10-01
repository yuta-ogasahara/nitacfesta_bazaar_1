export interface Allocation {
  organizationId: number;
  count: number;
}

export interface VoteRequest {
  idempotencyKey: string;
  allocations: Allocation[];
}

const KEY_RE = /^[A-Za-z0-9_-]{8,100}$/;
const MAX_ALLOCATIONS = 100;
const MAX_COUNT = 10_000;

/** リクエストボディの検証。残高チェックはサーバー側 DB 関数で行う */
export function parseVoteRequest(body: unknown): VoteRequest | null {
  if (!body || typeof body !== "object") return null;
  const { idempotencyKey, allocations } = body as Record<string, unknown>;
  if (typeof idempotencyKey !== "string" || !KEY_RE.test(idempotencyKey)) return null;
  if (!Array.isArray(allocations) || allocations.length === 0 || allocations.length > MAX_ALLOCATIONS) {
    return null;
  }

  const seen = new Set<number>();
  const result: Allocation[] = [];
  for (const a of allocations) {
    if (!a || typeof a !== "object") return null;
    const { organizationId, count } = a as Record<string, unknown>;
    if (!Number.isSafeInteger(organizationId) || (organizationId as number) <= 0) return null;
    if (!Number.isSafeInteger(count) || (count as number) <= 0 || (count as number) > MAX_COUNT) return null;
    if (seen.has(organizationId as number)) return null;
    seen.add(organizationId as number);
    result.push({ organizationId: organizationId as number, count: count as number });
  }
  return { idempotencyKey, allocations: result };
}
