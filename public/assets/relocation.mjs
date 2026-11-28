// T04: exact entered decimal arithmetic, no external cost estimates.
import {decimal,add,mul,div,num,sum,integer} from './decimal.mjs';
function amount(value,name,max=1e11){return decimal(value,name,{optional:true,max});}
export const ONCE=['flight','visa','documents','deposit','setup','arrival'];
export const MONTHLY=['rent','food','utilities','transport','insurance','other'];
export function relocationBudget(data) {
  if(!data||typeof data!=='object')throw new Error('Missing budget inputs');
  const once=Object.fromEntries(ONCE.map(k=>[k,amount(data[k],k)]));
 const monthly=Object.fromEntries(MONTHLY.map(k=>[k,amount(data[k],k)]));
 const reserveMonths=amount(data.reserveMonths,'Reserve months',36);
 const rate=amount(data.contingencyPct,'Contingency rate',100);
 const oneTimeTotal=sum(Object.values(once)),monthlyCost=sum(Object.values(monthly));
 const reserve=mul(reserveMonths,monthlyCost),contingency=mul(div(rate,integer(100)),add(oneTimeTotal,reserve));
 const targetCash=sum([oneTimeTotal,reserve,contingency]);
 const values=Object.fromEntries(Object.entries({oneTimeTotal,monthlyCost,reserve,contingency,targetCash,reserveMonths,rate}).map(([k,v])=>[k,num(v)]));
 for(const n of Object.values(values))if(!Number.isFinite(n)||n>1e13)throw new Error('Budget amount is too large.');
 return {...values,once:Object.fromEntries(Object.entries(once).map(([k,v])=>[k,num(v)])),monthly:Object.fromEntries(Object.entries(monthly).map(([k,v])=>[k,num(v)]))};
}
export function exportBudget(data,currency='INR') {
  if(!/^[A-Z]{3}$/.test(currency))throw new Error('Currency must be a three-letter code.');
  const values=relocationBudget(data);
  return JSON.stringify({schema_version:1,source:'OverseasJob.in T04',currency,assumptions_user_entered:true,
    note:'Planning scenario only. Not an official visa, tax, airline or cost-of-living estimate.',
    inputs:data,result:values},null,2);
}

// Explicit single private scenario; never auto-save. The app's global privacy deletion includes this key.
export const BUDGET_KEY='overseasjob_relocation_v1';
export function saveScenario(storage,data,currency){
 const payload=JSON.parse(exportBudget(data,currency));
 const record={version:1,currency:payload.currency,inputs:Object.fromEntries([...ONCE,...MONTHLY,'reserveMonths','contingencyPct'].map(k=>[k,String(data[k]??'0')]))};
 storage.setItem(BUDGET_KEY,JSON.stringify(record));return record;
}
export function loadScenario(storage){
 const raw=storage.getItem(BUDGET_KEY);if(raw===null)return null;
 if(typeof raw!=='string'||raw.length>8192)throw new Error('Stored budget is invalid.');
 const x=JSON.parse(raw),keys=[...ONCE,...MONTHLY,'reserveMonths','contingencyPct'];
 if(!x||x.version!==1||!x.inputs||Object.keys(x.inputs).length!==keys.length||keys.some(k=>typeof x.inputs[k]!=='string'))throw new Error('Stored budget is invalid.');
 exportBudget(x.inputs,x.currency);return x;
}
export function deleteScenario(storage){storage.removeItem(BUDGET_KEY);}
