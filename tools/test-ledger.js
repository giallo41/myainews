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
