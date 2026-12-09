import assert from "node:assert/strict";
import test from "node:test";
import {
  batchReissueFailureLines,
  canBatchReissueOrder
} from "../src/utils/orderReissue.ts";

const now = new Date("2026-12-09T00:00:00Z").getTime();
const order = (overrides: any = {}) => ({
  period_till: "2027-06-01T00:00:00Z",
  product: { product_type: "ssl" },
  latest_cert: { status: "active" },
  ...overrides
});

test("批量重签仅允许已签发或已过期证书且订单未到期的 SSL 订单", () => {
  assert.equal(canBatchReissueOrder(order(), now), true);
  assert.equal(
    canBatchReissueOrder(order({ latest_cert: { status: "expired" } }), now),
    true
  );
  assert.equal(canBatchReissueOrder(order({ product: {} }), now), true);
  assert.equal(
    canBatchReissueOrder(order({ latest_cert: { status: "pending" } }), now),
    false
  );
  assert.equal(
    canBatchReissueOrder(order({ product: { product_type: "smime" } }), now),
    false
  );
  assert.equal(
    canBatchReissueOrder(order({ period_till: "2026-12-01T00:00:00Z" }), now),
    false
  );
  assert.equal(canBatchReissueOrder(order({ period_till: null }), now), false);
});

test("批量重签部分失败时按行返回失败明细", () => {
  assert.deepEqual(
    batchReissueFailureLines({ succeeded: [1], failed: [] }),
    []
  );
  assert.deepEqual(
    batchReissueFailureLines({
      succeeded: [1],
      failed: [
        { id: 2, msg: "订单状态错误" },
        { id: 3, msg: "验证方法是必填项" }
      ]
    }),
    [
      "成功 1 个，失败 2 个：",
      "订单 #2：订单状态错误",
      "订单 #3：验证方法是必填项"
    ]
  );
});
