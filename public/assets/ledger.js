"use strict";

// Fixed expenses are projections from a single rule, never copied into the ledger.
function monthly(rows, month) {
  const index = (s) => Number(s.slice(0, 4)) * 12 + Number(s.slice(5, 7)) - 1;
  const last = new Date(
    Date.UTC(Number(month.slice(0, 4)), Number(month.slice(5, 7)), 0),
  ).getUTCDate();
  const visible = [];
  for (const r of rows) {
    if (r.kind === "fixed") {
      const offset = index(month) - index(r.date);
      if (offset < 0 || offset >= r.months) continue;
      const day = Math.min(Number(r.date.slice(8)), last);
      visible.push({
        ...r,
        displayDate: month + "-" + String(day).padStart(2, "0"),
        cycle: offset + 1,
      });
    } else if (
      ["income", "expense"].includes(r.kind) &&
      r.date.startsWith(month)
    )
      visible.push({ ...r, displayDate: r.date });
  }
  return visible.sort((a, b) => b.displayDate.localeCompare(a.displayDate));
}
function sumMoney(rows) {
  return rows.reduce((n, r) => n + r.amount, 0);
}
function byCategory(rows) {
  const totals = new Map();
  for (const r of rows)
    totals.set(r.category, (totals.get(r.category) || 0) + r.amount);
  return [...totals].sort((a, b) => b[1] - a[1]);
}

// Round once, after converting the entire position to KRW.
function positionValue(quantity, quote, rate) {
  if (!(quantity > 0 && quote?.price > 0)) return null;
  const fx =
    quote.currency === "USD" ? rate : quote.currency === "KRW" ? 1 : null;
  if (!(fx > 0)) return null;
  const amount = Math.round(quantity * quote.price * fx);
  return Number.isSafeInteger(amount) ? amount : null;
}
