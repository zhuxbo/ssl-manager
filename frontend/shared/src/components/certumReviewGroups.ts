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
