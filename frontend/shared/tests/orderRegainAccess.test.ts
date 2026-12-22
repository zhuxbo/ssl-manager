import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import {
  canRegainOrderAccess,
  REGAIN_ACCESS_CONFIRM_MESSAGE,
  REGAIN_ACCESS_SUCCESS_MESSAGE,
  REGAIN_ACCESS_TIMEOUT
} from "../src/utils/orderRegainAccess.ts";

const makeOrder = (overrides: Record<string, any> = {}) => ({
  product: { ca: "certum", product_type: "codesign", ...overrides.product },
  latest_cert: {
    status: "active",
    api_id: "UP-1001",
    ...overrides.latest_cert
  }
});

test("重发激活邮件仅限已签发的 Certum 代码签名与文档签名订单", () => {
  assert.equal(canRegainOrderAccess(makeOrder()), true);
  assert.equal(
    canRegainOrderAccess(
      makeOrder({ product: { ca: "Certum", product_type: "docsign" } })
    ),
    true
  );

  // 用户端隐藏 api_id 字段时仍允许展示
  assert.equal(
    canRegainOrderAccess({
      product: { ca: "certum", product_type: "codesign" },
      latest_cert: { status: "active" }
    }),
    true
  );

  // 管理端返回空 api_id 时不展示
  assert.equal(
    canRegainOrderAccess(makeOrder({ latest_cert: { api_id: "" } })),
    false
  );
  assert.equal(
    canRegainOrderAccess(makeOrder({ latest_cert: { api_id: null } })),
    false
  );

  // 非 Certum、非代码/文档签名、非 active 均不展示
  assert.equal(
    canRegainOrderAccess(makeOrder({ product: { ca: "sectigo" } })),
    false
  );
  assert.equal(
    canRegainOrderAccess(makeOrder({ product: { product_type: "ssl" } })),
    false
  );
  assert.equal(
    canRegainOrderAccess(makeOrder({ product: { product_type: "smime" } })),
    false
  );
  assert.equal(
    canRegainOrderAccess(makeOrder({ latest_cert: { status: "processing" } })),
    false
  );
  assert.equal(canRegainOrderAccess({}), false);
});

test("重发提示文案不含英文 Regain access，且两端 operate 均接入重发按钮", () => {
  assert.doesNotMatch(REGAIN_ACCESS_CONFIRM_MESSAGE, /regain\s*access/i);
  assert.equal(
    REGAIN_ACCESS_CONFIRM_MESSAGE,
    "确认重发 SimplySign 激活邮件？受理后，系统将在 30 分钟内发送至该账号的注册邮箱，请勿重复申请。"
  );
  assert.equal(
    REGAIN_ACCESS_SUCCESS_MESSAGE,
    "重发申请已受理，SimplySign 激活邮件将在 30 分钟内发送，请留意注册邮箱。"
  );
  assert.ok(REGAIN_ACCESS_TIMEOUT >= 180000);

  for (const channel of ["admin", "user"]) {
    const source = readFileSync(
      new URL(
        `../../${channel}/src/views/order/detail/components/operate.vue`,
        import.meta.url
      ),
      "utf8"
    );
    assert.match(source, /canRegainOrderAccess/);
    assert.match(source, /OrderApi\.regainAccess/);
    assert.match(source, /REGAIN_ACCESS_CONFIRM_MESSAGE/);
    assert.match(source, /res\.msg \|\| REGAIN_ACCESS_SUCCESS_MESSAGE/);
    assert.match(source, /confirmButtonText: "确认申请"/);
    assert.doesNotMatch(source, /Regain access/i);
  }
});
