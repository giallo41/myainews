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

function fixedForecast(rows, today) {
  const rules = rows.filter((r) => r.kind === "fixed");
  const date = new Date(today.slice(0, 7) + "-01T00:00:00Z");
  return Array.from({ length: 6 }, () => {
    const month = date.toISOString().slice(0, 7);
    date.setUTCMonth(date.getUTCMonth() + 1);
    return { month, entries: monthly(rules, month) };
  });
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

// Group actual observations only. The first entry of each group is the month's latest.
function wealthMonths(days, today, count) {
  const start = new Date(today.slice(0, 7) + "-01T00:00:00Z");
  start.setUTCMonth(start.getUTCMonth() + 1 - count);
  const cutoff = start.toISOString().slice(0, 10);
  const groups = new Map();
  for (const date of Object.keys(days).sort().reverse()) {
    if (date < cutoff || date > today) continue;
    const month = date.slice(0, 7);
    if (!groups.has(month)) groups.set(month, []);
    groups.get(month).push({ date, ...days[date] });
  }
  return [...groups.values()];
}

function wealthCalendar(today) {
  const end = new Date(today.slice(0, 7) + "-01T00:00:00Z");
  return Array.from({ length: 36 }, (_, i) => {
    const date = new Date(end);
    date.setUTCMonth(end.getUTCMonth() - 35 + i);
    return date.toISOString().slice(0, 7);
  });
}

function wealthRange(days, today, from, to) {
  const groups = wealthMonths(days, today, 36);
  const records = new Map(
    groups.map((group) => [group[0].date.slice(0, 7), group]),
  );
  return wealthCalendar(today)
    .filter((month) => month >= from && month <= to)
    .map((month) => ({ month, records: records.get(month) || [] }));
}

// Use the saved category for both live positions and historical daily balances.
function assetGroup(category) {
  const name = category.trim();
  if (["부동산", "토지", "부동자산"].includes(name)) return "property";
  if (["차량", "자동차"].includes(name)) return "vehicle";
  if (["외화 · USD", "외화 · EUR"].includes(name)) return "foreign";
  return "liquid";
}

function assetTotals(assets) {
  const totals = { liquid: 0, property: 0, vehicle: 0, foreign: 0 };
  for (const [category, amount] of Object.entries(assets))
    totals[assetGroup(category)] += amount;
  return totals;
}

function currencyValue(balance, rate) {
  if (!(balance > 0 && rate > 0)) return null;
  const value = Math.round(balance * rate);
  return Number.isSafeInteger(value) ? value : null;
}
