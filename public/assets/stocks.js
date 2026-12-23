"use strict";
const prices = new Map();
const quoteLifetime = 600000;
function stockKey(market, ticker) {
  let code = ticker.trim().toUpperCase();
  if (market === "US") code = code.replace(".", "-");
  else if (!code.includes(".")) code += "." + market;
  return market + ":" + code;
}
function cachedMarket(key, path, force = false) {
  const old = prices.get(key);
  if (old?.pending) return old.pending;
  if (!force && old && Date.now() - old.time < quoteLifetime)
    return Promise.resolve(old.data);
  const entry = { time: Date.now(), data: old?.data };
  entry.pending = api(path)
    .catch(() => null)
    .then((data) => {
      entry.data = data;
      entry.pending = null;
      return data;
    });
  prices.set(key, entry);
  return entry.pending;
}
async function fetchStock(market, ticker, force = false) {
  const key = stockKey(market, ticker);
  await Promise.all([
    cachedMarket(
      key,
      "stock.php?market=" +
        encodeURIComponent(market) +
        "&ticker=" +
        encodeURIComponent(ticker),
      force,
    ),
    market === "US"
      ? cachedMarket("fx", "dashboard.php?feed=usd", force)
      : null,
  ]);
}
function valueStock(row) {
  if (!row.market) return row;
  const ref = prices.get(stockKey(row.market, row.ticker));
  const quote = ref?.data;
  const fx = row.market === "US" ? prices.get("fx") : null;
  const amount = positionValue(row.quantity, quote, fx?.data?.data?.price);
  return {
    ...row,
    quote,
    amount,
    pending: !ref || !!ref.pending || !!fx?.pending,
    fx: fx?.data,
    stale: quote?.stale || fx?.data?.stale,
  };
}
function stockDescription(r) {
  const shares =
    Number(r.quantity).toLocaleString("ko-KR", { maximumFractionDigits: 8 }) +
    "주";
  if (!r.quote) return r.ticker + " · " + shares;
  const unit =
    r.quote.currency === "USD"
      ? "$" +
        r.quote.price.toLocaleString("en-US", { maximumFractionDigits: 6 })
      : won(r.quote.price);
  const fx = r.fx?.data;
  return (
    r.quote.symbol +
    " · " +
    shares +
    " × " +
    unit +
    " · " +
    r.quote.asOf +
    " KST" +
    (fx ? " · 달러당 " + won(fx.price) + " (" + fx.asOf + ")" : "") +
    (r.stale ? " · 이전 조회값" : "")
  );
}
function showStockStatus(rows) {
  const stocks = rows.filter((r) => r.market);
  $("stock-status").hidden = !stocks.length;
  const pending = stocks.some((r) => r.pending);
  const missing = stocks.filter((r) => r.amount === null).length;
  $("reload-stocks").disabled = pending;
  $("stock-message").textContent = [
    "Yahoo Finance · 10분 간격 갱신 · 지연 가능",
    pending ? "시세 확인 중…" : "",
    missing
      ? missing + "개 종목은 평가액 미확인으로 합계에서 제외했습니다."
      : "",
    stocks.some((r) => r.stale) ? "일부 시세는 이전 조회값입니다." : "",
  ]
    .filter(Boolean)
    .join(" ");
}
async function refreshStocks(force = false) {
  const stocks = desk.rows.filter((r) => r.market);
  if (!stocks.length) return;
  const requests = stocks.map((r) => fetchStock(r.market, r.ticker, force));
  renderLedger();
  await Promise.all(requests);
  if (state.logged) renderLedger();
}
$("reload-stocks").onclick = () => refreshStocks(true);
setInterval(() => {
  if (state.logged && !document.hidden && !$("ledger").hidden) refreshStocks();
}, 600000);
function selectedMarket() {
  return $("record-kind").value === "asset" ? $("asset-mode").value : "";
}
function stockFields() {
  const market = selectedMarket();
  $("asset-fields").hidden = $("record-kind").value !== "asset";
  $("stock-fields").hidden = !market;
  $("asset-shortcuts").hidden = $("asset-fields").hidden || !!market;
  for (const id of ["ticker", "quantity"]) $(id).disabled = !market;
  for (const id of ["record-amount", "record-category", "record-day"]) {
    $(id).disabled = $(id).hidden = !!market;
    document.querySelector('label[for="' + id + '"]').hidden = !!market;
  }
  $("title-label").textContent = market ? "종목명 (선택)" : "내역";
  $("record-title").required = !market;
  $("record-title").placeholder = market
    ? "비우면 조회한 종목명을 사용합니다"
    : "상호명 또는 항목명";
  $("ticker").placeholder =
    market === "US"
      ? "예: AAPL, BRK.B"
      : market === "KS"
        ? "예: 005930"
        : "예: 247540";
  showEstimate();
}
function showEstimate() {
  $("estimate").textContent = "";
  const market = selectedMarket(),
    ticker = $("ticker").value.trim();
  if (!market || !ticker || !prices.has(stockKey(market, ticker))) return;
  const r = valueStock({
    market,
    ticker,
    quantity: Number($("quantity").value),
  });
  $("estimate").textContent = r.pending
    ? "시세 조회 중…"
    : !r.quote
      ? "시세를 확인하지 못했습니다. 시장과 티커를 확인하세요."
      : r.quote.name +
        " · " +
        stockDescription(r) +
        " · " +
        (r.amount !== null
          ? "평가액 " + won(r.amount)
          : r.quantity
            ? "환율 또는 수량 확인 필요"
            : "수량을 입력하세요.");
}
$("asset-mode").onchange = stockFields;
$("ticker").oninput = $("quantity").oninput = showEstimate;
$("lookup").onclick = async () => {
  const ticker = $("ticker").value.trim();
  if (!ticker) {
    $("ticker").focus();
    return;
  }
  $("estimate").textContent = "시세 조회 중…";
  await fetchStock(selectedMarket(), ticker, true);
  showEstimate();
  renderLedger();
};
