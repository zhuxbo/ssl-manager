import assert from "node:assert/strict";
import test from "node:test";
import { groupCertumReviews } from "../src/components/certumReviewGroups.ts";

test("同订单重签按原申请分组，当前申请独立显示", () => {
  const original = { application_ref: "original", current: false };
  const successor = { application_ref: "successor", current: true };
  const late = { ...original, type: "rejected" };

  assert.deepEqual(groupCertumReviews([original, successor, late]), [
    ["successor", [successor]],
    ["original", [original, late]]
  ]);
});
