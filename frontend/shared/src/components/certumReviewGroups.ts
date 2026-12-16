export const reviewEventLabels = {
  accepted: "订单材料已受理",
  supplement_required: "要求补件",
  supplement_resolved: "补件要求已解除",
  rejected: "申请已拒绝",
  retracted: "审核通知已撤回",
  validation_email_sent: "验证邮件已发送",
  verification_passed: "验证已通过"
};

function eventTime(event: { time?: string | null }): number {
  const timestamp = event.time ? Date.parse(event.time) : Number.NaN;
  return Number.isNaN(timestamp) ? Number.NEGATIVE_INFINITY : timestamp;
}

/** 按申请分组，组内与历史组均按时间倒序（最新在上），当前申请置顶。 */
export function groupCertumReviews<
  Event extends {
    application_ref: string;
    current: boolean;
    type?: string;
    time?: string | null;
  }
>(events: Event[]): [string, Event[]][] {
  const grouped = new Map<string, Event[]>();
  // 接口按写入顺序升序返回；倒序遍历使同一时间的后写入事件排在前面。
  for (const event of [...events].reverse()) {
    if (event.type === "supplement_resolved") continue;
    const application = grouped.get(event.application_ref) ?? [];
    application.push(event);
    grouped.set(event.application_ref, application);
  }
  for (const application of grouped.values()) {
    application.sort((a, b) => {
      const diff = eventTime(b) - eventTime(a);
      return Number.isNaN(diff) ? 0 : diff;
    });
  }
  return [...grouped].sort(
    (a, b) =>
      Number(b[1][0].current) - Number(a[1][0].current) ||
      eventTime(b[1][0]) - eventTime(a[1][0]) ||
      0
  );
}

const channelStatuses: Record<string, string> = {
  pending: "待发送",
  sending: "发送中",
  acknowledged: "已送达",
  legacy_ack: "已送达（旧版确认）",
  unknown: "结果未确认",
  failed: "发送失败",
  failed_unreachable: "地址不可达",
  skipped_no_email: "未发送（无邮箱）",
  skipped_unconfigured: "未发送（未配置回调）",
  skipped_destination_changed: "未发送（地址已变更）",
  skipped_inactive: "未发送（已失效）"
};

export function channelStatusLabel(status: string): string {
  return channelStatuses[status] ?? status;
}

export function reviewGroupTitle(
  application: { current: boolean; time?: string | null }[],
  earliestTime?: string | null
): string {
  if (application[0]?.current) {
    return "当前申请";
  }
  let earliest: Date | null = null;
  if (earliestTime) {
    const timestamp = Date.parse(earliestTime);
    if (!Number.isNaN(timestamp)) {
      earliest = new Date(timestamp);
    }
  }
  if (earliest === null) {
    for (const event of application) {
      if (!event.time) continue;
      const timestamp = Date.parse(event.time);
      if (Number.isNaN(timestamp)) continue;
      if (earliest === null || timestamp < earliest.getTime()) {
        earliest = new Date(timestamp);
      }
    }
  }
  if (earliest === null) {
    return "历史申请";
  }
  const year = earliest.getFullYear();
  const month = String(earliest.getMonth() + 1).padStart(2, "0");
  const day = String(earliest.getDate()).padStart(2, "0");
  return `历史申请 · ${year}/${month}/${day}`;
}
