/** Parse a dollar amount typed by a human ("1 299,50 $") into cents; null if invalid or not > 0. */
export function dollarsToCents(input: string): number | null {
  const cleaned = input.replace(/[\s  $]/g, '').replace(',', '.');
  if (!/^\d+(\.\d{1,2})?$/.test(cleaned)) return null;
  const cents = Math.round(parseFloat(cleaned) * 100);
  return cents > 0 ? cents : null;
}

/** Cents → value for an amount input: '1299,50', or '1299' when round. */
export function centsToDollarsInput(cents: number): string {
  const whole = Math.floor(cents / 100);
  const rest = cents % 100;
  return rest === 0 ? String(whole) : `${whole},${String(rest).padStart(2, '0')}`;
}
