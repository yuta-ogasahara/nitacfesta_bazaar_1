import { describe, expect, it } from "vitest";
import { parseVoteRequest } from "@/lib/vote";

describe("parseVoteRequest", () => {
  const key = "4f9c2a1e-8b7d-4c3e-9f10-123456789abc";

  it("複数団体への分配を受け付ける", () => {
    const body = {
      idempotencyKey: key,
      allocations: [
        { organizationId: 1, count: 2 },
        { organizationId: 2, count: 1 },
      ],
    };
    expect(parseVoteRequest(body)).toEqual(body);
  });

  it.each([
    [{ idempotencyKey: "short", allocations: [{ organizationId: 1, count: 1 }] }],
    [{ idempotencyKey: key, allocations: [] }],
    [{ idempotencyKey: key, allocations: [{ organizationId: 1, count: 0 }] }],
    [{ idempotencyKey: key, allocations: [{ organizationId: 1, count: -1 }] }],
    [{ idempotencyKey: key, allocations: [{ organizationId: 1, count: 1.5 }] }],
    [{ idempotencyKey: key, allocations: [{ organizationId: "1", count: 1 }] }],
    [{ idempotencyKey: key, allocations: [{ organizationId: 1, count: 1 }, { organizationId: 1, count: 1 }] }],
    [null],
  ])("不正なリクエストを拒否: %o", (body) => {
    expect(parseVoteRequest(body)).toBeNull();
  });
});
