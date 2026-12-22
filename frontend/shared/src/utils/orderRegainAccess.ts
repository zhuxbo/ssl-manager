/**
 * Gateway 受理后异步发送。为兼容旧版同步上游，保留 180s 后端超时预算。
 * 前端超时略高于后端上限，避免后端已执行而界面提前超时误报失败。
 */
export const REGAIN_ACCESS_TIMEOUT = 190000;

export const REGAIN_ACCESS_CONFIRM_TITLE = "重发激活邮件";
export const REGAIN_ACCESS_CONFIRM_MESSAGE =
  "确认重发 SimplySign 激活邮件？受理后，系统将在 30 分钟内发送至该账号的注册邮箱，请勿重复申请。";
export const REGAIN_ACCESS_SUCCESS_MESSAGE =
  "重发申请已受理，SimplySign 激活邮件将在 30 分钟内发送，请留意注册邮箱。";

/** 仅限已签发的 Certum 代码签名与文档签名订单重发激活邮件。 */
export function canRegainOrderAccess(order: any): boolean {
  const ca = order?.product?.ca?.toString().toLowerCase();
  const productType = order?.product?.product_type;
  const cert = order?.latest_cert;
  if (
    ca !== "certum" ||
    !["codesign", "docsign"].includes(productType) ||
    cert?.status !== "active"
  ) {
    return false;
  }
  // 返回了 api_id 时（管理端与会员端都会返回），无上游订单号就不展示；未返回则跳过该项判断。
  if (Object.prototype.hasOwnProperty.call(cert, "api_id")) {
    return !!cert.api_id;
  }
  return true;
}
