/**
 * Map df_flow_runs.trigger_source to UI labels.
 * Labels use unicode escapes so this file stays ASCII-safe.
 */
export function formatRunTriggerSource(value: unknown): string {
  const raw = String(value ?? '').trim();
  if (raw === '') return '-';

  const map: Record<string, string> = {
    manual: '\u624B\u52A8',
    schedule: '\u5B9A\u65F6',
    rerun: '\u91CD\u8DD1',
  };

  return map[raw.toLowerCase()] ?? raw;
}
