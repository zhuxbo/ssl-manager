export interface SchemaFieldLike {
  label?: string;
  description?: string;
  help?: string;
  tip?: string;
}

export interface TextOverflowMetrics {
  scrollWidth: number;
  clientWidth: number;
}

export function isTextTruncated(element: TextOverflowMetrics): boolean {
  return element.scrollWidth > element.clientWidth;
}

function splitLabel(label: string): { label: string; hint: string } {
  const match = label.match(/^(.*?)\s*[（(]([^（）()]*)[）)]\s*$/);
  if (!match) return { label, hint: "" };

  return {
    label: match[1].trim(),
    hint: match[2].trim()
  };
}

export function schemaFieldLabel(field: SchemaFieldLike): string {
  return splitLabel(field.label ?? "").label;
}

export function schemaFieldHelp(field: SchemaFieldLike): string {
  const labelHint = splitLabel(field.label ?? "").hint;
  return [labelHint, field.description, field.help, field.tip]
    .map(value => (value ?? "").trim())
    .filter(Boolean)
    .join("\n");
}

export const formHelp = {
  user: "选择凭证和订单所属的用户。",
  access: "选择有权管理目标资源的云账号凭证。凭证名是本地备注，可用产品由云平台决定。",
  order: "选择提供证书的订单，并确认其证书覆盖要部署的域名。",
  product: "选择实际接收证书的云产品。仅上传或导入证书的产品不会把证书绑定到网站。",
  enabled: "开启后，此订单签发或续期时会自动推送到该目标。关闭后仍可单独选择目标手动部署。",
  name: "给这组凭证起一个便于识别的备注名，如「生产账号」。仅改备注时请保持凭证字段原样；更换凭证时需重新填写整组认证信息。",
  provider: "选择签发这组凭证的平台。保存后如需更换平台，请新建凭证。"
};
