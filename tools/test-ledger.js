const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const ctx={};
vm.runInNewContext(fs.readFileSync(__dirname+'/../public/assets/ledger.js','utf8'),ctx);
const rows=[{kind:'fixed',date:'2023-12-31',amount:100,months:3,category:'집'},
 {kind:'expense',date:'2024-02-13',amount:210,category:'집'},
 {kind:'asset',date:'2024-02-14',amount:500},
 {kind:'income',date:'2024-02-28',amount:400}];
const feb=ctx.monthly(rows,'2024-02');
assert.equal(feb.length,3);
assert.equal(feb[0].displayDate,'2024-02-29');
assert.equal(ctx.byCategory(feb.filter(r=>r.kind!=='income'))[0][1],310);
assert.equal(ctx.monthly(rows,'2024-03').length,0);
assert.equal(ctx.monthly(rows,'2023-12').length,1);
console.log('Monthly ledger checks passed');
assert.equal(ctx.positionValue(2.5,{currency:'USD',price:99.50},1300),323375);
assert.equal(ctx.positionValue(8,{currency:'KRW',price:53000}),424000);
assert.equal(ctx.positionValue(2,{currency:'USD',price:9}),null);
assert.equal(ctx.positionValue(1,null),null);
console.log('Stock valuation checks passed');
assert.equal(ctx.monthly([{kind:'loan',date:'2024-02-14',amount:500}],'2024-02').length,0);
const days={'2023-12-31':{net:8},'2024-01-01':{net:5},'2026-12-01':{net:10},'2026-12-23':{net:-20}};
const history=ctx.wealthMonths(days,'2026-12-23',36);
assert.equal(history.length,2);
assert.equal(history[0][0].net,-20);
assert.equal(history[0][1].net,10);
assert.equal(ctx.wealthMonths(days,'2026-12-23',6).length,1);
console.log('Net worth history checks passed');
const range=ctx.wealthRange(days,'2026-12-23','2026-10','2026-12');
assert.equal(range.length,3);
assert.equal(range[0].records.length,0);
assert.equal(range[2].records[0].net,-20);
assert.equal(ctx.wealthRange(days,'2026-12-23','2024-01','2024-01')[0].records[0].net,5);
assert.equal(ctx.wealthRange(days,'2026-12-23','2026-12','2026-11').length,0);
assert.equal(ctx.wealthCalendar('2026-01-31')[0],'2023-02');
console.log('Monthly chart checks passed');
const mixed={예금:100,주식:250,연금:20,기타:30,부동산:800,토지:200,차량:60,자동차:40};
const totals=ctx.assetTotals(mixed);
assert.equal(totals.liquid,400);
assert.equal(totals.property,1000);
assert.equal(totals.vehicle,100);
assert.equal(Object.values(totals).reduce((a,b)=>a+b),1500);
assert.equal(ctx.assetTotals({예금:50}).vehicle,0);
assert.equal(ctx.assetGroup(" 부동자산 "),"property");
console.log("Asset grouping checks passed");
assert.equal(ctx.currencyValue(100.25,1400),140350);
assert.equal(ctx.currencyValue(10.01,1550),15516);
assert.equal(ctx.currencyValue(10,null),null);
const portfolio=ctx.assetTotals({'외화 · USD':100,'외화 · EUR':200,주식:300});
assert.equal(portfolio.foreign,300);
assert.equal(portfolio.liquid,300);
console.log("Foreign cash checks passed");

const forecast = ctx.fixedForecast([
  ...rows,
  {kind:'fixed',date:'2024-02-01',amount:50,months:2,category:'보험'},
  {kind:'fixed',date:'2023-11-30',amount:99,months:1,category:'종료'},
  {kind:'fixed',date:'2024-06-01',amount:99,months:1,category:'예정'},
], '2023-12-31');
assert.deepEqual(Array.from(forecast,d=>d.month),['2023-12','2024-01','2024-02','2024-03','2024-04','2024-05']);
assert.deepEqual(Array.from(forecast,d=>ctx.sumMoney(d.entries)),[100,100,150,50,0,0]);
const projected=forecast.flatMap(d=>d.entries);
assert.equal(ctx.sumMoney(projected),400);
assert.equal(new Map(ctx.byCategory(projected)).get('보험'),100);
assert.equal(ctx.fixedForecast([], '2024-01-31').length,6);
console.log('Fixed expense forecast checks passed');
