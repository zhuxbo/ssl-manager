export function groupCertumReviews<
  Event extends { application_ref: string; current: boolean }
>(events: Event[]): [string, Event[]][] {
  const grouped = new Map<string, Event[]>();
  for (const event of events) {
    const application = grouped.get(event.application_ref) ?? [];
    application.push(event);
    grouped.set(event.application_ref, application);
  }
  return [...grouped].sort(
    (a, b) => Number(b[1][0].current) - Number(a[1][0].current)
  );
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
