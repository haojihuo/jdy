export function normalizeDisplayName(value: string | null | undefined): string | null {
  if (typeof value !== 'string') return null;
  const trimmed = value.trim();
  return trimmed === '' ? null : trimmed;
}

export function resolveDisplayUserName(input: {
  displayName?: string | null;
  userName?: string | null;
  mobile?: string | null;
}): string {
  return (
    normalizeDisplayName(input.displayName) ||
    normalizeDisplayName(input.userName) ||
    normalizeDisplayName(input.mobile) ||
    '?????'
  );
}
