import { PageSizes, PDFDocument, StandardFonts } from "pdf-lib";
import type { authorizationFields } from "./authorization";

type Fields = NonNullable<ReturnType<typeof authorizationFields>>;

export async function createAuthorizationPdf(
  fields: Fields,
  title: string,
  date: string
) {
  const pdf = await PDFDocument.create();
  const page = pdf.addPage(PageSizes.A4);
  const { width, height } = page.getSize();
  const margin = 54;
  const bodyWidth = width - 2 * margin;
  const font = await pdf.embedFont(StandardFonts.TimesRoman);
  pdf.setTitle("Certum 授权书 / Power of Attorney");

  // 坐标从纸张上边缘起算，单位为磅。中英文按授权函原有顺序排版。
  function line(top: number, left = margin, span = bodyWidth) {
    page.drawLine({
      start: { x: left, y: height - top },
      end: { x: left + span, y: height - top },
      thickness: 0.6
    });
  }

  function english(text: string, top: number, size = 11, centered = false) {
    const x = centered
      ? (width - font.widthOfTextAtSize(text, size)) / 2
      : margin;
    page.drawText(text, { x, y: height - top, size, font });
  }

  // 仅将含中文或订单数据的文字行用本机字体高分辨率绘制，不传输客户信息。
  async function textRow(
    text: string,
    top: number,
    size = 12,
    left = margin,
    span = bodyWidth,
    centered = false
  ) {
    const canvas = document.createElement("canvas");
    const scale = 5;
    const rowHeight = size * 1.6;
    canvas.width = Math.ceil(span * scale);
    canvas.height = Math.ceil(rowHeight * scale);
    const ctx = canvas.getContext("2d");
    if (!ctx) throw new Error("无法绘制授权书");
    ctx.scale(scale, scale);
    ctx.font = `${size}px "Songti SC", SimSun, "Noto Serif CJK SC", serif`;
    ctx.textAlign = centered ? "center" : "left";
    ctx.fillText(text, centered ? span / 2 : 0, size * 1.15, span);
    const image = await pdf.embedPng(canvas.toDataURL());
    page.drawImage(image, {
      x: left,
      y: height - top - size * 0.45,
      width: span,
      height: rowHeight
    });
  }

  async function field(value: string, top: number) {
    const size = Math.min(
      15,
      Math.max(10, bodyWidth / Array.from(value).length)
    );
    await textRow(value, top - 6, size);
    line(top);
  }

  await textRow("授权书", 64, 21, margin, bodyWidth, true);
  english("Power of Attorney", 87, 16, true);
  await textRow(date, 121, 13, 405, 136, true);
  line(127, 405, 136);
  await textRow("（日期，Date）", 143, 10, 405, 136, true);

  await field(fields.organization, 184);
  await textRow("（委托授权公司、组织或机构的名称）", 202, 10);
  english(
    "Name of company with designation of legal form, organization, or institution that grants power of attorney",
    217,
    10
  );
  await textRow("授权予", 252, 13);
  await field(fields.applicant, 290);
  await textRow("（授予委托书的人的姓名）", 308, 10);
  english(
    "Name of the person to whom the power of attorney is granted",
    323,
    10
  );

  await textRow(
    `向 Asseco Data Systems SA 提交 ${fields.product} 证书的申请和申请审批。`,
    364
  );
  english(
    `To submit to Asseco Data Systems SA an application for ${fields.englishProduct} certificate and application approval.`,
    383
  );
  await textRow("授权书有效期为：自本授权书签字盖章之日起 13 个月内。", 417);
  english(
    "The validity of this Power of Attorney: Within 13 months from the date of signature and seal of this",
    436
  );
  english("Power of Attorney.", 451);

  await textRow("授权人签署（Authorized signature）：", 547, 11, 174, 190);
  line(551, 364, 177);
  await textRow("职位（Title）：", 596, 11, 280, 84);
  await textRow(title, 596, 13, 364, 177, true);
  line(601, 364, 177);
  await textRow("（授权人的易读签名，职位，公司、组织或机构的印章）", 638, 10);
  english(
    "A legible signature of the authorized persons, Title, in accordance with the representation of the company,",
    654,
    10
  );
  english("organization or institution, Company Stamp.", 668, 10);

  await textRow(
    "备注：授权函签署人可以是：公司法人，总裁，副总裁，总经理，副总经理，CEO，COO，CIO，",
    717,
    10.5
  );
  await textRow("CFO，CSO 或 IT 部门负责人之一。", 733, 10.5);
  english(
    "The power of attorney can be signed by the following persons: Company legal representative, president,",
    751,
    10
  );
  english(
    "vice president, general manager, deputy general manager, CEO, COO, CIO, CFO, CSO or IT leader.",
    765,
    10
  );

  return new Blob([new Uint8Array(await pdf.save())], {
    type: "application/pdf"
  });
}
