import test from 'node:test';
import assert from 'node:assert/strict';
import {appliedPaid, canRenewInterest, cash, due, installmentDate, installmentsOf, loanBalanceBreakdown, monthlyLoanTotals, paymentsOf, portfolioBreakdown, remaining, renewalAmount, renewalBlockedReason, renewalCapital, renewInterestLoan, renewalInterest, reportRows, totalPaid, valid} from './model.js';

const loan = () => ({id:'monthly',person:'Cliente',type:'new',principal:20000,amount:24000,count:1,
  frequency:'month',issued:'2020-10-30',first:'2020-11-30',payments:[]});
const snapshot = item => ({initialCash:20000,loans:[item],friends:[]});
const payment = (date='2020-11-30',id='interest-1') => ({id,date,amount:4000,createdAt:1});

test('refinancing settles old balance and transfers only the difference', () => {
  const previous={id:'old',person:'Cliente',type:'new',principal:10000,amount:3000,count:4,
    frequency:'week',issued:'2026-11-01',first:'2026-11-08',payments:[
      {id:'p1',amount:3000,date:'2026-11-08'},
      {id:'p2',amount:3000,date:'2026-11-15'},
      {id:'p3',amount:3000,date:'2026-11-22'},
      {id:'settlement',kind:'refinance-settlement',refinanceLoanId:'new',amount:3000,date:'2026-12-01'}]};
  const next={id:'new',person:'Cliente',type:'new',principal:10000,amount:3000,count:4,
    frequency:'week',issued:'2026-12-01',first:'2026-12-08',payments:[],
    refinance:{fromLoanId:'old',settled:3000,disbursed:7000}};
  const data={initialCash:20000,loans:[previous,next],friends:[]};
  assert.equal(valid(data),true);
  assert.equal(remaining(previous),0);
  assert.equal(remaining(next),12000);
  assert.equal(cash(data),12000);
  assert.equal(valid({...data,loans:[{...previous,payments:previous.payments.slice(0,-1)},next]}),false);
  assert.equal(valid({...data,loans:[previous,{...next,refinance:{...next.refinance,disbursed:8000}}]}),false);
});

test('interest receipt preserves principal and next debt, increases cash and profit', () => {
  const original=loan(), renewed=renewInterestLoan(original,payment());
  assert.equal(renewed.principal,20000);
  assert.equal(renewed.first,'2020-12-30');
  assert.equal(remaining(renewed),24000);
  assert.equal(appliedPaid(renewed),0);
  assert.equal(totalPaid(renewed),4000);
  assert.equal(renewalInterest(renewed),4000);
  assert.equal(cash(snapshot(renewed)),4000);
  assert.equal(installmentsOf(snapshot(renewed))[0].left,24000);
  assert.equal(installmentsOf(snapshot(renewed))[0].date,'2020-12-30');
  assert.equal(paymentsOf(snapshot(renewed))[0].balance,24000);
  assert.equal(reportRows([renewed],'2020-12-01')[0][13],'0.00');
  assert.equal(reportRows([renewed],'2020-12-01')[0][10],'280.00');
  assert.equal(monthlyLoanTotals([renewed],2020)[10].capital,0);
  assert.equal(monthlyLoanTotals([renewed],2020)[10].interest,4000);
  assert.equal(valid(snapshot(renewed)),true);
  assert.equal(original.first,'2020-11-30');
  assert.equal(original.payments.length,0);
});

test('repeated renewals and final repayment reconcile cash and remaining balance', () => {
  const first=renewInterestLoan(loan(),payment());
  const second=renewInterestLoan(first,payment('2020-12-30','interest-2'));
  const closed={...second,payments:[...second.payments,{id:'final',date:'2021-01-30',amount:24000}]};
  assert.equal(second.first,'2021-01-30');
  assert.equal(remaining(second),24000);
  assert.equal(remaining(closed),0);
  assert.equal(cash(snapshot(closed)),32000);
  assert.equal(totalPaid(closed)-Math.min(closed.principal,appliedPaid(closed)),12000);
  assert.equal(valid(snapshot(closed)),true);
  assert.equal(canRenewInterest(closed),false);
  const undone={...second,first:second.payments.at(-1).previousDue,payments:second.payments.slice(0,-1)};
  assert.deepEqual(undone,first);
});

test('ordinary partial payments retain existing behavior', () => {
  const partial={...loan(),payments:[{id:'partial',date:'2020-11-30',amount:4000}]};
  assert.equal(remaining(partial),20000);
  assert.equal(cash(snapshot(partial)),4000);
  assert.equal(installmentsOf(snapshot(partial))[0].left,20000);
  assert.equal(valid(snapshot(partial)),true);
  assert.equal(canRenewInterest(partial),false);
});

test('reject wrong amount, unsupported loans, earlier cycle, and inconsistent history', () => {
  assert.throws(()=>renewInterestLoan(loan(),{...payment(),amount:3000}));
  assert.throws(()=>renewInterestLoan({...loan(),frequency:'fortnight'},payment()));
  assert.throws(()=>renewInterestLoan({...loan(),count:2},payment()));
  assert.throws(()=>renewInterestLoan(loan(),payment('2020-10-29')));
  const renewed=renewInterestLoan(loan(),payment());
  assert.throws(()=>renewInterestLoan(renewed,payment()));
  assert.equal(valid(snapshot({...renewed,first:'2020-11-30'})),false);
  assert.equal(valid(snapshot({...renewed,payments:[...renewed.payments,{date:'2020-11-29',amount:1000}]})),false);
});

test('monthly dates clamp at month end, including leap years', () => {
  assert.equal(due('2020-01-31','month',1),'2020-02-29');
  assert.equal(due('2021-01-31','month',1),'2021-02-28');
  assert.equal(due('2020-11-30','month',1),'2020-12-30');
});

test('legacy loan uses original capital, preserving imported receivable and cash', () => {
  const original={...loan(),type:'old',principal:24000,originalPrincipal:20000};
  const before={initialCash:0,initialReceivable:24000,loans:[original],friends:[]};
  assert.equal(canRenewInterest(original),true);
  const renewed=renewInterestLoan(original,payment());
  const after={...before,loans:[renewed]};
  assert.equal(renewalCapital(renewed),20000);
  assert.equal(renewed.principal,24000);
  assert.equal(renewed.first,'2020-12-30');
  assert.equal(remaining(renewed),24000);
  assert.equal(cash(after)-cash(before),4000);
  assert.equal(valid(after),true);
  assert.equal(valid({...after,loans:[{...renewed,originalPrincipal:22000}]}),false);
  assert.deepEqual({...renewed,first:renewed.payments[0].previousDue,payments:[]},original);
});

test('unavailable renewal explains missing original capital, multiple installments or prior payments', () => {
  const missing={...loan(),type:'old',principal:24000};
  assert.equal(canRenewInterest(missing),false);
  assert.match(renewalBlockedReason(missing),/capital original/);
  assert.throws(()=>renewInterestLoan(missing,payment()),/capital original/);
  assert.match(renewalBlockedReason({...loan(),count:4}),/varias cuotas/);
  assert.match(renewalBlockedReason({...loan(),payments:[payment()]}),/abonos normales/);
});

test('weekly interest renewals preserve capital and move the debt seven days from receipt', () => {
  const original={...loan(),frequency:'week',amount:21000,issued:'2020-11-23',first:'2020-11-30'};
  const first=renewInterestLoan(original,{...payment(),amount:1000});
  assert.equal(first.first,'2020-12-07');
  assert.equal(first.principal,20000);
  assert.equal(remaining(first),21000);
  assert.equal(cash(snapshot(first)),1000);
  assert.equal(appliedPaid(first),0);
  assert.equal(valid(snapshot(first)),true);
  assert.equal(installmentsOf(snapshot(first))[0].date,'2020-12-07');
  assert.equal(paymentsOf(snapshot(first))[0].balance,21000);
  const second=renewInterestLoan(first,{...payment('2020-12-09','interest-2'),amount:1000});
  assert.equal(second.first,'2020-12-16');
  assert.equal(second.payments.at(-1).previousDue,'2020-12-07');
  assert.equal(cash(snapshot(second)),2000);
  assert.equal(valid(snapshot(second)),true);
  assert.deepEqual({...second,first:second.payments.at(-1).previousDue,payments:second.payments.slice(0,-1)},first);
  const closed={...second,payments:[...second.payments,{id:'final',date:'2020-12-16',amount:21000}]};
  assert.equal(remaining(closed),0);
  assert.equal(cash(snapshot(closed)),23000);
  assert.equal(valid(snapshot(closed)),true);
  assert.equal(canRenewInterest(closed),false);
});

test('weekly renewal crosses years and rejects monthly dates, wrong interest and installments', () => {
  const original={...loan(),frequency:'week',amount:21000,issued:'2020-12-24',first:'2020-12-31'};
  const renewed=renewInterestLoan(original,{...payment('2020-12-31'),amount:1000});
  assert.equal(renewed.first,'2021-01-07');
  assert.equal(valid(snapshot(renewed)),true);
  assert.throws(()=>renewInterestLoan(original,payment('2020-12-31')));
  assert.throws(()=>renewInterestLoan({...original,count:4},{...payment('2020-12-31'),amount:1000}));
  const wrong={...renewed,first:'2021-01-31',payments:[{...renewed.payments[0],nextDue:'2021-01-31'}]};
  assert.equal(valid(snapshot(wrong)),false);
  assert.equal(canRenewInterest({...original,payments:[{date:'2020-12-31',amount:1000}]}),false);
});

const weeklyInstallments = () => ({...loan(),frequency:'week',principal:10000,amount:3000,count:4,issued:'2020-11-25',first:'2020-12-02'});
test('100 capital, four weekly installments: 5 interest extends December 2 to December 9', () => {
  const original=weeklyInstallments();
  assert.equal(canRenewInterest(original),true);
  assert.equal(renewalAmount(original),500);
  const renewed=renewInterestLoan(original,{...payment(),amount:500});
  assert.equal(remaining(renewed),12000);
  assert.equal(renewed.principal,10000);
  assert.equal(cash(snapshot(renewed))-cash(snapshot(original)),500);
  assert.deepEqual(installmentsOf(snapshot(renewed)).map(item=>item.date),['2020-12-09','2020-12-16','2020-12-23','2020-12-30']);
  assert.equal(renewed.payments[0].extensionFrom,0);
  assert.equal(renewed.payments[0].previousDue,'2020-12-02');
  assert.equal(renewed.payments[0].nextDue,'2020-12-09');
  assert.equal(valid(snapshot(renewed)),true);
  const repeated=renewInterestLoan(renewed,{...payment('2020-12-08','second'),amount:500});
  assert.equal(installmentDate(repeated,0),'2020-12-16');
  assert.equal(remaining(repeated),12000);
  assert.equal(valid(snapshot(repeated)),true);
  assert.deepEqual({...repeated,payments:repeated.payments.slice(0,-1)},renewed);
  const forged={...renewed,payments:[{...renewed.payments[0],extensionFrom:1}]};
  assert.equal(valid(snapshot(forged)),false);
});

test('extensions preserve paid installment dates and reject partially paid installments', () => {
  const paid={...weeklyInstallments(),payments:[{id:'normal',amount:3000,date:'2020-12-02'}]};
  const renewed=renewInterestLoan(paid,{...payment('2020-12-07'),amount:500});
  assert.equal(renewed.payments.at(-1).extensionFrom,1);
  assert.deepEqual(installmentsOf(snapshot(renewed)).map(item=>[item.date,item.left]),[
    ['2020-12-02',0],['2020-12-16',3000],['2020-12-23',3000],['2020-12-30',3000],
  ]);
  assert.equal(remaining(renewed),9000);
  assert.equal(valid(snapshot(renewed)),true);
  assert.equal(valid(snapshot({...renewed,payments:renewed.payments.slice(1)})),false);
  assert.equal(canRenewInterest({...paid,payments:[{id:'partial',amount:1000,date:'2020-12-02'}]}),false);
  const settled={...renewed,payments:[...renewed.payments,{id:'settled',amount:9000,date:'2020-12-16'}]};
  assert.equal(remaining(settled),0);
  assert.equal(valid(snapshot(settled)),true);
  assert.equal(canRenewInterest(settled),false);
});

test('imported weekly installment loan uses original capital for weekly interest', () => {
  const original={...weeklyInstallments(),type:'old',principal:12000,originalPrincipal:10000};
  assert.equal(renewalAmount(original),500);
  const renewed=renewInterestLoan(original,{...payment(),amount:500});
  assert.equal(valid({initialReceivable:12000,loans:[renewed]}),true);
  assert.equal(remaining(renewed),12000);
});

test('portfolio separates capital, pending interest and earned interest as payments arrive', () => {
  const original=weeklyInstallments();
  const first=portfolioBreakdown(snapshot(original));
  assert.deepEqual(first,{capitalPending:10000,interestPending:2000,interestCollected:0});
  const extended=renewInterestLoan(original,{...payment(),amount:500});
  assert.deepEqual(portfolioBreakdown(snapshot(extended)),{capitalPending:10000,interestPending:2000,interestCollected:500});
  const paid={...extended,payments:[...extended.payments,{id:'normal',date:'2020-12-09',amount:3000}]};
  assert.deepEqual(loanBalanceBreakdown(paid),{capitalPending:7500,interestPending:1500,capitalCollected:2500,interestCollected:1000});
  const sums=portfolioBreakdown(snapshot(paid));
  assert.equal(sums.capitalPending+sums.interestPending,remaining(paid));
  assert.equal(sums.interestCollected,1000);
});

test('legacy loan uses known capital, and old unassigned receivables retain 20 percent estimate', () => {
  const old={...loan(),type:'old',principal:24000,originalPrincipal:20000};
  const data={initialReceivable:36000,loans:[old]};
  assert.deepEqual(portfolioBreakdown(data),{capitalPending:30000,interestPending:6000,interestCollected:0});
  const paid={...old,payments:[{id:'p',date:'2020-11-30',amount:12000}]};
  assert.deepEqual(portfolioBreakdown({...data,loans:[paid]}),{capitalPending:20000,interestPending:4000,interestCollected:2000});
});
