import assert from "node:assert/strict";
import test from "node:test";
import { authorizationFields, titles } from "../src/utils/authorization.ts";

const order = {
  id: 42,
  product: { product_type: "ssl" },
  organization: { name: " 示例科技有限公司 " },
  contact: { first_name: "明 ", last_name: " 王", title: "技术员" }
};

test("授权人默认总经理，授权予订单联系人", () => {
  assert.equal(titles[0], "总经理");
  assert.ok(titles.includes("法定代表人"));
  assert.deepEqual(authorizationFields(order), {
    organization: "示例科技有限公司",
    applicant: "王明",
    product: "SSL",
    englishProduct: "SSL"
  });
});

test("英文姓名和非 SSL 产品使用对应的授权信息", () => {
  const fields = authorizationFields({
    ...order,
    contact: { first_name: "Alex", last_name: "Smith" },
    product: { product_type: "docsign" }
  });
  assert.equal(fields?.applicant, "Alex Smith");
  assert.equal(fields?.product, "文档签名");
  assert.equal(fields?.englishProduct, "document signing");
});

test("企业或联系人信息不完整时禁止生成空白授权书", () => {
  assert.equal(authorizationFields({ ...order, organization: null }), null);
  assert.equal(authorizationFields({ ...order, contact: null }), null);
  assert.equal(
    authorizationFields({
      ...order,
      contact: { last_name: "杨", first_name: " " }
    }),
    null
  );
});

test("兼容订单接口转成数值的文本字段", () => {
  const fields = authorizationFields({
    ...order,
    organization: { name: 123 },
    contact: { first_name: 8, last_name: "王" }
  });
  assert.equal(fields?.organization, "123");
  assert.equal(fields?.applicant, "王8");
});
