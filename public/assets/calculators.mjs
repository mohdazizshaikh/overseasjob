// User-entered scenarios only. No external data or inferred exchange rates.
import {decimal,add,sub,mul,div,cmp,num,integer,sum,positiveOrZero} from './decimal.mjs';
const opt=(v,k,max=1e11)=>decimal(v[k],k,{optional:true,max});
const months=integer(12), hundred=integer(100), zero=integer(0);
const currencyCode=(v)=>{if(typeof v!=='string'||!/^[A-Z]{3}$/.test(v.trim().toUpperCase()))throw new Error('Use a three-letter currency code');return v.trim().toUpperCase();};
export function finiteNonnegative(value,field='Amount'){return num(decimal(value,field));}
export function salarySavings(v){
 const salary=decimal(v.salary,'Salary'),period=v.period||'monthly',basis=v.basis||'net';
 if(!['monthly','annual'].includes(period))throw new Error('Invalid salary period');
 if(!['gross','net'].includes(basis))throw new Error('Invalid salary basis');
 const monthly=period==='annual'?div(salary,months):salary;
 const deduction=opt(v,'deduction'),rate=opt(v,'rate',100);
 if(basis==='net'&&(cmp(deduction,zero)!==0||cmp(rate,zero)!==0))throw new Error('Net salary cannot have added deductions');
 const takeHome=basis==='gross'?positiveOrZero(sub(sub(monthly,deduction),div(mul(monthly,rate),hundred))):monthly;
 const expenses=sum(['rent','food','transport','utilities','insurance','other'].map(k=>opt(v,k)));
 const savings=sub(takeHome,expenses),annual=mul(savings,months),first=sub(annual,opt(v,'oneTime'));
 const result={monthlyTakeHome:num(takeHome),monthlyExpenses:num(expenses),monthlySavings:num(savings),savingsRate:cmp(takeHome,zero)>0?num(mul(div(savings,takeHome),hundred)):null,annualSavings:num(annual),firstYearAfterMove:num(first)};
 if(v.currency!==undefined){result.currency=currencyCode(v.currency);}
 const hasCurrency=v.displayCurrency!==undefined&&v.displayCurrency!==null&&v.displayCurrency!=='';
 const hasRate=v.fxRate!==undefined&&v.fxRate!==null&&v.fxRate!=='';
 if(hasCurrency||hasRate){
  if(!result.currency||!hasCurrency||!hasRate)throw new Error('Enter both presentation currency and user-supplied FX rate, or leave both blank.');
  const displayCurrency=currencyCode(v.displayCurrency),fx=decimal(v.fxRate,'FX rate',{max:1000000});
  if(cmp(fx,zero)<=0||(displayCurrency===result.currency&&cmp(fx,integer(1))!==0))throw new Error('FX rate must be positive; same-currency conversion must equal 1.');
  result.conversion={currency:displayCurrency,rate:num(fx),direction:`1 ${result.currency} = ${num(fx)} ${displayCurrency}`,monthlyTakeHome:num(mul(takeHome,fx)),monthlyExpenses:num(mul(expenses,fx)),monthlySavings:num(mul(savings,fx)),annualSavings:num(mul(annual,fx)),firstYearAfterMove:num(mul(first,fx))};
 }
 return result;
}
export function offerCompare(a,b){
 const normalize=o=>{
  const currency=currencyCode(o.currency),base=decimal(o.base,'Base salary'),period=o.period||'monthly';let monthly;
  if(period==='monthly')monthly=base;
  else if(period==='annual')monthly=div(base,months);
  else if(period==='hourly'){
   const hours=decimal(o.hoursWeek,'Hours per week',{max:168}),weeks=decimal(o.weeksYear,'Weeks per year',{max:53});
   if(cmp(hours,zero)<=0||cmp(weeks,zero)<=0)throw new Error('Hourly offers require positive hours per week and weeks per year.');
   monthly=div(mul(mul(base,hours),weeks),months);
  }else throw new Error('Invalid offer period');
  monthly=add(monthly,opt(o,'guaranteedCash'));
  const monthlyNet=sub(monthly,opt(o,'deductions')),monthlySavings=sub(monthlyNet,opt(o,'costs'));
  const first=sub(mul(monthlySavings,months),opt(o,'move')),bonus=opt(o,'conditionalBonus');
  const noncash=typeof o.noncashBenefits==='string'?o.noncashBenefits.trim():'';if(noncash.length>500)throw new Error('Noncash benefits must be at most 500 characters.');
  return {first,shown:{currency,monthlyNet:num(monthlyNet),monthlySavings:num(monthlySavings),firstYearSavings:num(first),conditionalBonus:num(bonus),noncashBenefits:noncash}};
 };
 const ax=normalize(a),by=normalize(b),x=ax.shown,y=by.shown;
 if(x.currency!==y.currency){
  let fx;try{fx=decimal(b.fxToA,'FX rate',{max:1000000});if(cmp(fx,zero)<=0)throw Error();}catch{return {a:x,b:y,comparable:false,reason:'Comparison incomplete: enter a valid user-supplied conversion rate for Offer B to Offer A.'};}
  const converted=mul(by.first,fx);y.firstYearSavingsInA=num(converted);
  return {a:x,b:y,comparable:true,difference:num(sub(ax.first,converted)),displayCurrency:x.currency,rateUserProvided:true,rate:num(fx)};
 }
 return {a:x,b:y,comparable:true,difference:num(sub(ax.first,by.first)),displayCurrency:x.currency,rateUserProvided:false};
}
const formatters=new Map();
export function wallParts(date,zone){
 if(!(date instanceof Date)||!Number.isFinite(date.getTime()))throw new Error('Select a valid calendar date');
 if(typeof zone!=='string'||zone.length>100||!zone)throw new Error('Choose a supported IANA time zone');
 let f=formatters.get(zone);
 if(!f){try{f=new Intl.DateTimeFormat('en-GB',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23',timeZoneName:'longOffset'});}catch{throw new Error('Time zone unavailable on this device.');}if(formatters.size>=64)formatters.clear();formatters.set(zone,f);}
 const p=Object.fromEntries(f.formatToParts(date).filter(x=>x.type!=='literal').map(x=>[x.type,x.value]));
 if(!p.timeZoneName)throw new Error('Time-zone offsets unavailable on this device.');
 return {date:`${p.year}-${p.month}-${p.day}`,min:Number(p.hour)*60+Number(p.minute),time:`${p.hour}:${p.minute}`,offset:p.timeZoneName};
}
function parseClock(s){if(!/^([01]\d|2[0-3]):[0-5]\d$/.test(s))throw new Error('Use HH:MM working hours');const [h,m]=s.split(':').map(Number);return h*60+m;}
const DAY=86400000,STEP=15*60000;
function dateEpoch(d){if(typeof d!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(d))throw new Error('Select a calendar date');const t=Date.parse(d+'T00:00:00Z');if(!Number.isFinite(t)||new Date(t).toISOString().slice(0,10)!==d||+d.slice(0,4)<1900||+d.slice(0,4)>2100)throw new Error('Select a valid calendar date (1900–2100)');return t;}
function dayKey(t){return new Date(t).toISOString().slice(0,10);}
function workdays(v){if(v===undefined)return [0,1,2,3,4,5,6];if(!Array.isArray(v)||!v.length||v.some(x=>!Number.isInteger(x)||x<0||x>6))throw new Error('Select valid working days');return [...new Set(v)];}
function shift(w,start,end,days){
 let anchor=Date.parse(w.date+'T00:00:00Z');
 if(start<end){if(w.min<start||w.min>=end)return null;}
 else if(w.min<end)anchor-=DAY;else if(w.min<start)return null;
 return days.includes(new Date(anchor).getUTCDay())?dayKey(anchor):null;
}
export function overlapSlots({date,zoneA,zoneB,startA,endA,startB,endB,minutes=30,daysA,daysB,overnightA,overnightB}){
 const epoch=dateEpoch(date),aS=parseClock(startA),aE=parseClock(endA),bS=parseClock(startB),bE=parseClock(endB);
 if(aS===aE||bS===bE)throw new Error('Start and end time must differ');
 if((overnightA===false&&aS>aE)||(overnightB===false&&bS>bE))throw new Error('Enable overnight shift when end time is before start.');
 const aDays=workdays(daysA),bDays=workdays(daysB),length=Number(minutes);
 if(!Number.isInteger(length)||length<15||length>240||length%15!==0)throw new Error('Meeting must be 15–240 minutes');
 wallParts(new Date(epoch),zoneA);wallParts(new Date(epoch),zoneB);
 // Selected day is the start day of Zone A's shift. Check all instants in each 15-minute window,
 // so unusual offsets or non-quarter-hour shift boundaries never extend a window beyond allowed hours.
 const eligible=t=>{const a=wallParts(new Date(t),zoneA),b=wallParts(new Date(t),zoneB);return shift(a,aS,aE,aDays)===date&&shift(b,bS,bE,bDays)!==null;};
 const groups=[];let first=null,last=null;
 // Scan minute precision for exact entered clock boundaries; output suggestions on 15-minute UTC grid.
 for(let t=epoch-15*3600000;t<epoch+64*3600000;t+=60000){
  if(eligible(t)){if(first===null)first=t;last=t;}else if(first!==null){groups.push([first,last+60000]);first=last=null;}
 }
 if(first!==null)groups.push([first,last+60000]);
 const slots=[];
 for(const [s,e] of groups){for(let t=Math.ceil(s/STEP)*STEP;t+length*60000<=e&&slots.length<5;t+=STEP*2){
  const wa=wallParts(new Date(t),zoneA),wb=wallParts(new Date(t),zoneB),ea=wallParts(new Date(t+length*60000),zoneA),eb=wallParts(new Date(t+length*60000),zoneB);
  slots.push({utc:new Date(t).toISOString(),utcEnd:new Date(t+length*60000).toISOString(),a:`${wa.date} ${wa.time}`,b:`${wb.date} ${wb.time}`,offsetA:wa.offset,offsetB:wb.offset,endA:`${ea.date} ${ea.time} ${ea.offset}`,endB:`${eb.date} ${eb.time} ${eb.offset}`});
 }}
 return {slots,overlapMinutes:groups.reduce((s,[a,b])=>s+(b-a)/60000,0)};
}
