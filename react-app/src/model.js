export const money = value => new Intl.NumberFormat('es-PE', {style:'currency', currency:'PEN'}).format(value / 100);
export const cents = value => Math.round(Number(value) * 100);
export const today = () => new Intl.DateTimeFormat('sv-SE', {timeZone:'America/Lima'}).format(new Date());
export const dateFormat = value => value.split('-').reverse().join('/');
export const sum = (items, value) => items.reduce((total, item) => total + value(item), 0);
export const isInterestRenewal = payment => payment.kind === 'interest-renewal';
export const isRefinanceSettlement = payment => payment.kind === 'refinance-settlement';
export const appliedPaid = loan => sum(loan.payments.filter(payment => !isInterestRenewal(payment)), payment => payment.amount);
export const renewalInterest = loan => sum(loan.payments.filter(isInterestRenewal), payment => payment.amount);
export const remaining = loan => loan.amount * loan.count - appliedPaid(loan);
export const totalPaid = loan => sum(loan.payments, payment => payment.amount);
export const renewalCapital = loan => loan?.type === 'old' ? loan.originalPrincipal : loan?.principal;
export const isWeeklyExtension = loan => loan?.frequency === 'week' && loan.count > 1;
export const renewalAmount = loan => Math.round((loan.amount * loan.count - renewalCapital(loan)) / loan.count);
export const nextUnpaidIndex = loan => Math.floor(appliedPaid(loan) / loan.amount);
export function installmentDate(loan, index) {
  const base = due(loan.first, loan.frequency, index);
  const extensions = loan.payments.filter(payment => payment.renewalMode === 'weekly-extension' && index >= payment.extensionFrom).length;
  return extensions ? due(base, 'week', extensions) : base;
}
export const renewalDue = (loan, date) => isWeeklyExtension(loan)
  ? due(installmentDate(loan, nextUnpaidIndex(loan)), 'week', 1) : due(date, loan.frequency, 1);
export function renewalBlockedReason(loan) {
  if (!loan) return 'Selecciona un préstamo de la lista.';
  if (!['week', 'month'].includes(loan.frequency)) return 'La renovación está disponible para préstamos semanales o mensuales.';
  if (loan.count !== 1 && !isWeeklyExtension(loan)) return 'La renovación de varias cuotas está disponible para préstamos semanales.';
  if (isWeeklyExtension(loan)) {
    if (remaining(loan) <= 0) return 'El préstamo ya está pagado.';
    if (appliedPaid(loan) % loan.amount !== 0) return 'Hay una cuota con abono parcial. Completa esa cuota antes de aplazar las siguientes.';
  } else if (loan.payments.some(payment => !isInterestRenewal(payment))) return 'Este préstamo ya tiene abonos normales. Revisa esos pagos antes de renovar; no vuelvas a registrar un pago ya recibido.';
  const capital = renewalCapital(loan);
  if (!Number.isSafeInteger(capital) || capital <= 0) return 'Falta el capital original. En Editar préstamo, completa «Monto prestado originalmente» con el dinero que entregaste al cliente.';
  if (capital >= loan.amount * loan.count || renewalAmount(loan) <= 0) return 'Las cuotas deben incluir capital más interés. Revisa el monto prestado y el monto por cuota en Editar préstamo.';
  return '';
}
export const canRenewInterest = loan => Boolean(loan && ['new', 'old'].includes(loan.type) && !renewalBlockedReason(loan));
export function renewInterestLoan(loan, payment) {
  if (!canRenewInterest(loan)) throw new Error(renewalBlockedReason(loan) || 'Préstamo no válido para renovación.');
  const lastRenewal = loan.payments.filter(isInterestRenewal).at(-1);
  if (!validDate(payment.date) || payment.date > today() || payment.date < (lastRenewal?.date ?? loan.issued ?? '1900-01-01'))
    throw new Error('La fecha debe ser igual o posterior al inicio del período vigente y no ser futura.');
  if (loan.payments.some(item=>item.date>payment.date)) throw new Error('La fecha no puede ser anterior a los pagos ya registrados.');
  if (payment.amount !== renewalAmount(loan)) throw new Error('El monto debe coincidir con el interés completo del período.');
  const nextDue = renewalDue(loan, payment.date);
  if (isWeeklyExtension(loan)) {
    const extensionFrom = nextUnpaidIndex(loan);
    return {...loan,payments:[...loan.payments,{...payment,kind:'interest-renewal',renewalMode:'weekly-extension',extensionFrom,
      previousDue:installmentDate(loan,extensionFrom),nextDue}]};
  }
  if (payment.renewalMode !== undefined || payment.extensionFrom !== undefined) throw new Error('Tipo de renovación inválido.');
  if (nextDue <= loan.first) throw new Error('La nueva fecha de vencimiento debe ser posterior a la actual.');
  return {...loan, first:nextDue, payments:[...loan.payments, {...payment,kind:'interest-renewal',previousDue:loan.first,nextDue}]};
}
export function paidOffClients(data) {
  return (data.friends ?? []).flatMap(friend => {
    const loans = data.loans.filter(loan => loan.person === friend.person);
    if (!loans.length || loans.some(loan => remaining(loan) > 0)) return [];
    const latest = loans.flatMap(loan => loan.payments)
      .sort((a, b) => (b.createdAt ?? 0) - (a.createdAt ?? 0) || b.date.localeCompare(a.date))[0];
    return latest ? [{friend, paidAt:latest.date, createdAt:latest.createdAt ?? 0}] : [];
  }).sort((a, b) => b.createdAt - a.createdAt || b.paidAt.localeCompare(a.paidAt)
    || a.friend.person.localeCompare(b.friend.person, 'es'));
}
export function monthlyLoanTotals(loans, year) {
  const months = Array.from({length:12}, (_, month) => ({month, capital:0, interest:0}));
  for (const loan of loans) {
    if (loan.type !== 'new') continue;
    if (validDate(loan.issued) && Number(loan.issued.slice(0, 4)) === year) {
      const row = months[Number(loan.issued.slice(5, 7)) - 1];
      row.capital += loan.principal;
      row.interest += loan.amount * loan.count - loan.principal;
    }
    for (const payment of loan.payments.filter(isInterestRenewal)) {
      if (Number(payment.date.slice(0, 4)) === year) {
        months[Number(payment.date.slice(5, 7)) - 1].interest += payment.amount;
      }
    }
  }
  return months;
}
export const opening = data => (data.initialReceivable ?? 0) - sum(data.loans.filter(loan => loan.type === 'old'), loan => loan.principal);
export const cash = data => (data.initialCash ?? 0)
  - sum(data.loans.filter(loan => loan.type === 'new'), loan => loan.principal)
  + sum(data.loans, loan => totalPaid(loan))
  + sum(data.cashMovements ?? [], movement => movement.type === 'income' ? movement.amount : -movement.amount);

// Los abonos normales reparten capital e interés según lo pactado para cada préstamo.
// Los pagos de renovación son únicamente interés y no reducen el saldo por cobrar.
export function loanBalanceBreakdown(loan) {
  const total = loan.amount * loan.count;
  const capital = Math.min(total, loan.type === 'old' ? (loan.originalPrincipal ?? Math.round(total / 1.2)) : loan.principal);
  const paid = Math.min(total, appliedPaid(loan));
  const capitalCollected = Math.min(capital, Math.round(paid * capital / total));
  const capitalPending = capital - capitalCollected;
  return {
    capitalPending,
    interestPending: remaining(loan) - capitalPending,
    capitalCollected,
    interestCollected: paid - capitalCollected + renewalInterest(loan),
  };
}

export function portfolioBreakdown(data) {
  const unassigned = Math.max(0, opening(data));
  // El saldo inicial sin préstamo identificado usa la tasa del corte original (20 %).
  const unassignedCapital = Math.round(unassigned / 1.2);
  const loans = data.loans.map(loanBalanceBreakdown);
  return {
    capitalPending: unassignedCapital + sum(loans, item => item.capitalPending),
    interestPending: unassigned - unassignedCapital + sum(loans, item => item.interestPending),
    interestCollected: sum(loans, item => item.interestCollected),
  };
}

export function due(first, frequency, index) {
  const date = new Date(first + 'T12:00:00Z');
  if (frequency === 'week') date.setUTCDate(date.getUTCDate() + index * 7);
  else if (frequency === 'fortnight') date.setUTCDate(date.getUTCDate() + index * 15);
  else {
    const day = date.getUTCDate();
    date.setUTCDate(1);
    date.setUTCMonth(date.getUTCMonth() + index);
    const last = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 0)).getUTCDate();
    date.setUTCDate(Math.min(day, last));
  }
  return date.toISOString().slice(0, 10);
}

export const validDate = value => typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)
  && !Number.isNaN(Date.parse(value)) && new Date(value).toISOString().slice(0, 10) === value;
export const validRate = rate => Number.isSafeInteger(rate) && rate >= 0;

export function installmentWithInterest(principal, frequency, count, rate) {
  const unitsPerMonth = {week:1, fortnight:2, month:4};
  const units = BigInt(count * unitsPerMonth[frequency]);
  const numerator = BigInt(principal) * (40000n + units * BigInt(rate));
  const denominator = 40000n * BigInt(count);
  return Number((numerator + denominator - 1n) / denominator);
}

export function withFriends(snapshot) {
  const friends = new Map((snapshot.friends ?? []).map(friend => [friend.person, friend]));
  for (const loan of snapshot.loans) {
    if (!friends.has(loan.person)) friends.set(loan.person, {person:loan.person, dni:'', phone:'', address:''});
  }
  return {...snapshot, friends:[...friends.values()]};
}

function validRenewals(loan) {
  const firstRenewal=loan.payments.find(isInterestRenewal);
  if (!firstRenewal) return true;
  let replay={...loan,first:isWeeklyExtension(loan)?loan.first:firstRenewal.previousDue,payments:[]};
  let lastRenewal=null;
  try {
    for (const payment of loan.payments) {
      if (!isInterestRenewal(payment)) {
        if (lastRenewal && payment.date<lastRenewal.date) return false;
        replay.payments.push(payment);
        continue;
      }
      replay=renewInterestLoan(replay,payment);
      const expected=replay.payments.at(-1);
      for (const field of ['previousDue','nextDue','renewalMode','extensionFrom']) {
        if (expected[field]!==payment[field]) return false;
      }
      lastRenewal=payment;
    }
    return replay.first===loan.first;
  } catch {return false;}
}
export function valid(snapshot) {
  const positive = value => Number.isSafeInteger(value) && value > 0 && value <= 10000000000;
  if (!Array.isArray(snapshot?.loans)) return false;
  for (const field of ['initialCash', 'initialReceivable']) {
    if (snapshot[field] !== undefined && (!Number.isSafeInteger(snapshot[field]) || snapshot[field] < 0 || snapshot[field] > 10000000000)) return false;
  }
  if (snapshot.monthlyRate != null && !validRate(snapshot.monthlyRate)) return false;
  if (snapshot.cashMovements !== undefined && (!Array.isArray(snapshot.cashMovements)
    || !snapshot.cashMovements.every(m => m && typeof m.id === 'string' && m.id
      && ['income', 'expense'].includes(m.type) && positive(m.amount) && validDate(m.date)
      && (m.description === undefined || (typeof m.description === 'string' && m.description.length <= 200)))
    || new Set(snapshot.cashMovements.map(m => m.id)).size !== snapshot.cashMovements.length)) return false;
  if (snapshot.friends !== undefined && (!Array.isArray(snapshot.friends)
    || !snapshot.friends.every(f => f && typeof f.person === 'string' && f.person.trim()
      && typeof f.dni === 'string' && /^(?:\d{8})?$/.test(f.dni)
      && typeof f.phone === 'string' && typeof f.address === 'string'
      && (f.accessSecret === undefined || (typeof f.accessSecret === 'string' && f.accessSecret.length <= 512))
      && (f.whatsappConsent === undefined || typeof f.whatsappConsent === 'boolean'))
    || new Set(snapshot.friends.map(f => f.person)).size !== snapshot.friends.length)) return false;
  const loansValid = snapshot.loans.every(l => l && typeof l.id === 'string' && l.id && typeof l.person === 'string'
    && l.person.trim() && ['old', 'new'].includes(l.type) && ['week', 'fortnight', 'month'].includes(l.frequency)
    && (l.monthlyRate === undefined || (l.type === 'new' && validRate(l.monthlyRate)))
    && (l.originalPrincipal === undefined || (l.type === 'old' && positive(l.originalPrincipal)))
    && positive(l.principal) && positive(l.amount) && Number.isInteger(l.count) && l.count >= 1 && l.count <= 120
    && (l.issued === undefined || (validDate(l.issued) && l.issued <= l.first))
    && validDate(l.first) && l.first >= '1900-01-01' && l.first <= '2200-12-31'
    && Array.isArray(l.payments) && l.payments.every(p => p && positive(p.amount) && validDate(p.date)
      && (p.createdAt === undefined || (Number.isSafeInteger(p.createdAt) && p.createdAt > 0)))
    && validRenewals(l) && remaining(l) >= 0 && (l.type === 'old' ? l.principal === l.amount * l.count : l.principal <= l.amount * l.count))
    && new Set(snapshot.loans.map(l => l.id)).size === snapshot.loans.length
    && cash(snapshot) >= 0 && opening(snapshot) >= 0;
  if (!loansValid) return false;
  const byId = new Map(snapshot.loans.map(loan => [loan.id,loan]));
  for (const loan of snapshot.loans) {
    if (loan.refinance !== undefined) {
      const {fromLoanId,settled,disbursed}=loan.refinance ?? {};
      const old=byId.get(fromLoanId);
      const settlement=old?.payments.filter(payment=>isRefinanceSettlement(payment)&&payment.refinanceLoanId===loan.id) ?? [];
      if (loan.type!=='new' || !old || old===loan || old.person!==loan.person
        || !positive(settled) || !positive(disbursed) || loan.principal!==settled+disbursed
        || settlement.length!==1 || settlement[0].amount!==settled
        || settlement[0].date!==loan.issued || remaining(old)!==0
        || old.payments.at(-1)!==settlement[0]) return false;
    }
    for (const payment of loan.payments) {
      if (!isRefinanceSettlement(payment)) continue;
      const newLoan=byId.get(payment.refinanceLoanId);
      if (!newLoan || newLoan.refinance?.fromLoanId!==loan.id
        || newLoan.refinance.settled!==payment.amount) return false;
    }
  }
  return true;
}

export function installmentsOf(data) {
  const rows = [];
  data.loans.forEach((loan, index) => {
    let paid = appliedPaid(loan);
    for (let n = 0; n < loan.count; n++) {
      const left = Math.max(loan.amount - paid, 0);
      paid = Math.max(paid - loan.amount, 0);
      rows.push({loan, reference:`N.º ${index + 1}`, date:installmentDate(loan, n), left, amount:loan.amount, index:n});
    }
  });
  return rows.sort((a, b) => a.date.localeCompare(b.date));
}

export function paymentsOf(data) {
  const rows = [];
  data.loans.forEach((loan, index) => {
    let balance = loan.amount * loan.count;
    for (const payment of [...loan.payments].sort((a,b) => a.date.localeCompare(b.date))) {
      if (!isInterestRenewal(payment)) balance -= payment.amount;
      rows.push({loan, payment, reference:`N.º ${index + 1}`, balance, order:rows.length});
    }
  });
  return rows.sort((a,b) => (b.payment.createdAt ?? 0) - (a.payment.createdAt ?? 0)
    || b.payment.date.localeCompare(a.payment.date) || b.order - a.order);
}

export function whatsappNumber(phone) {
  const number = phone.replace(/\D/g, '');
  if (/^9\d{8}$/.test(number)) return '51' + number;
  if (/^519\d{8}$/.test(number)) return number;
  return '';
}

export function download(name, contents, type) {
  const url = URL.createObjectURL(new Blob([contents], {type}));
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  link.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export const reportHeaders=['N.º','Cliente','Tipo','Frecuencia','Fecha de desembolso','Primera cuota','Número de cuotas','Monto prestado original (S/)','Capital o saldo inicial (S/)','Cuota (S/)','Total pactado (S/)','Abonos recibidos (S/)','Saldo pendiente (S/)','Cuotas vencidas (S/)','Estado'];
function reportMoney(value){return (value/100).toFixed(2);}
export function reportLoanEntries(loans){
  return loans.map((loan,index)=>({loan,number:index+1})).reverse();
}
export function reportRows(loans,current){
  return reportLoanEntries(loans).map(({loan,number})=>{
    let paid=appliedPaid(loan),overdue=0;
    for(let i=0;i<loan.count;i++){
      const unpaid=Math.max(loan.amount-paid,0);
      paid=Math.max(paid-loan.amount,0);
      if(installmentDate(loan,i)<current) overdue+=unpaid;
    }
    const balance=remaining(loan);
    return [number,loan.person,loan.type==='old'?'Saldo anterior':'Nuevo desembolso',
      {week:'Semanal',fortnight:'Quincenal',month:'Mensual'}[loan.frequency],
      loan.issued||'',installmentDate(loan,0),loan.count,loan.originalPrincipal?reportMoney(loan.originalPrincipal):'',
      reportMoney(loan.principal),reportMoney(loan.amount),reportMoney(loan.amount*loan.count+renewalInterest(loan)),
      reportMoney(sum(loan.payments,p=>p.amount)),reportMoney(balance),reportMoney(overdue),
      balance===0?'Pagado':overdue>0?'Vencido':'Pendiente'];
  });
}
export function reportCsv(rows){
  const numericColumns=new Set([0,6,7,8,9,10,11,12,13]);
  const escape=value=>{
    let cell=String(value);
    if(/^[\s]*[=+@-]/.test(cell)) cell="'"+cell;
    return '"'+cell.replace(/"/g,'""')+'"';
  };
  const lines=[reportHeaders.map(escape).join(';'),...rows.map(row=>
    row.map((value,index)=>numericColumns.has(index)?String(value):escape(value)).join(';'))];
  return '\uFEFFsep=;\r\n'+lines.join('\r\n');
}
