/** 单次最多 20 笔重签（含 CSR 生成与可能的委托 TXT 写入），超时放宽至 60s。 */
export const BATCH_REISSUE_TIMEOUT = 60000;

export const BATCH_REISSUE_CONFIRM_MESSAGE =
  "将按原证书的域名、验证方式与加密算法重签选中的订单（产品不支持重签的订单会被跳过）。重签后订单变为待提交，确认解析或文件验证就绪后再批量提交。";

/**
 * 批量重签候选：已签发或已过期证书、订单未到期的 SSL 订单。
 * 产品是否支持重签由后端过滤（列表接口不返回产品 reissue 字段）。
 */
export function canBatchReissueOrder(order: any, now = Date.now()): boolean {
  const status = order?.latest_cert?.status;
  const productType = order?.product?.product_type;
  const periodTill = order?.period_till;
  return (
    ["active", "expired"].includes(status) &&
    (!productType || productType === "ssl") &&
    !!periodTill &&
    new Date(periodTill).getTime() > now
  );
}

export interface BatchReissueResult {
  succeeded?: Array<number | string>;
  failed?: Array<{ id: number | string; msg: string }>;
}

/** 部分失败时的明细行；全部成功返回空数组。 */
export function batchReissueFailureLines(
  result?: BatchReissueResult
): string[] {
  const failed = result?.failed ?? [];
  if (!failed.length) return [];
  const succeeded = result?.succeeded?.length ?? 0;
  return [
    `成功 ${succeeded} 个，失败 ${failed.length} 个：`,
    ...failed.map(item => `订单 #${item.id}：${item.msg}`)
  ];
}
