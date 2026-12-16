export interface AuthorizationOrder {
  id: string | number;
  product: { product_type: string };
  organization?: { name?: string | number } | null;
  contact?: {
    first_name?: string | number;
    last_name?: string | number;
  } | null;
}

export const titles = [
  "总经理",
  "法定代表人",
  "总裁",
  "副总裁",
  "副总经理",
  "CEO",
  "COO",
  "CIO",
  "CFO",
  "CSO",
  "IT部门负责人"
];

const products: Record<string, [string, string]> = {
  ssl: ["SSL", "SSL"],
  codesign: ["代码签名", "code signing"],
  docsign: ["文档签名", "document signing"],
  smime: ["S/MIME", "S/MIME"]
};

export function authorizationFields(order: AuthorizationOrder) {
  const organization = order.organization?.name?.toString().trim();
  const first = order.contact?.first_name?.toString().trim();
  const last = order.contact?.last_name?.toString().trim();
  if (!organization || !first || !last) return null;
  const applicant = /\p{Script=Han}/u.test(last + first)
    ? last + first
    : `${first} ${last}`;
  const [product, englishProduct] =
    products[order.product.product_type] ?? products.ssl;
  return { organization, applicant, product, englishProduct };
}
