import {salarySavings,offerCompare,overlapSlots} from './calculators.mjs';
import {getProfile,changeSaved,initRadar} from './radar_ui.mjs';
const $=(sel,root=document)=>root.querySelector(sel);
const format=(n,curr='INR')=>new Intl.NumberFormat('en-IN',{style:'currency',currency:curr,maximumFractionDigits:2}).format(n);
const number=(name,root=document)=>{const f=$(`[name="${name}"]`,root);return f?f.value:'0'};
function say(target,msg,isError=false){const el=$(target);if(!el)return;el.textContent=msg;el.classList.toggle('is-error',isError);}
// All calculator interactions remain on-device. Exports contain explicit user assumptions only.
function wireCalculator(id,compute,render,afterReset){
 const form=$(`#${id}-form`);if(!form)return;
 const result=$(`#${id}-result`),feedback=`#${id}-feedback`;
 function run(){
  if(!form.reportValidity())throw new Error('Review the input fields.');
  const data=compute(form);render(data.result,data.inputs);result.hidden=false;return data;
 }
 function perform(action){try{const data=run();action?.(data);}catch(err){result.hidden=true;say(feedback,err.message,true);}}
 form.addEventListener('submit',e=>{e.preventDefault();perform();});
 form.querySelector('[data-calc-export]')?.addEventListener('click',()=>perform(data=>{
  const blob=new Blob([JSON.stringify({version:1,tool:id,assumptions_user_entered:true,...data},null,2)],{type:'application/json'});
  const url=URL.createObjectURL(blob),link=document.createElement('a');link.href=url;link.download=`overseasjob-${id}.json`;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);say(feedback,'Private scenario exported.');
 }));
 form.querySelector('[data-calc-print]')?.addEventListener('click',()=>perform(()=>window.print()));
 form.addEventListener('reset',()=>{result.hidden=true;say(feedback,'Inputs reset to the initial illustrative values.');setTimeout(()=>afterReset?.(form),0);});
}
const salaryForm=$('#salary-form');
const toggleDeductions=form=>{const basis=form.elements.namedItem('basis');for(const n of ['rate','deduction'])form.elements.namedItem(n).disabled=basis.value==='net';};
if(salaryForm){salaryForm.elements.namedItem('basis').addEventListener('change',()=>toggleDeductions(salaryForm));toggleDeductions(salaryForm);}
wireCalculator('salary',form=>{
 const v=Object.fromEntries(['salary','period','basis','rate','deduction','oneTime','rent','food','transport','utilities','insurance','other','currency','destination','displayCurrency','fxRate'].map(k=>[k,number(k,form)]));
 if(v.basis==='net'){v.rate=0;v.deduction=0;}return {inputs:v,result:salarySavings(v)};
},(r,v)=>{
 const c=r.currency;
 for(const [id,n] of Object.entries({'salary-total':r.monthlySavings,'salary-take-home':r.monthlyTakeHome,'salary-expenses':r.monthlyExpenses,'salary-annual':r.annualSavings,'salary-first-year':r.firstYearAfterMove}))say('#'+id,format(n,c));
 say('#salary-rate',r.savingsRate===null?'N/A':`${r.savingsRate.toFixed(1)}%`);
 say('#salary-assumptions',`${v.destination.trim()||'Destination not specified'} · ${c} · user-entered ${v.basis} ${v.period} salary`);
 $('#salary-conversion').hidden=!r.conversion;
 if(r.conversion){const x=r.conversion;say('#salary-fx',x.direction);for(const [id,n] of Object.entries({'salary-fx-take':x.monthlyTakeHome,'salary-fx-expenses':x.monthlyExpenses,'salary-fx-monthly':x.monthlySavings,'salary-fx-annual':x.annualSavings,'salary-fx-first':x.firstYearAfterMove}))say('#'+id,format(n,x.currency));}
 say('#salary-feedback',r.monthlySavings<0?'Your estimated expenses exceed take-home pay. Review the inputs.':'Estimates use only the figures you entered.');
},toggleDeductions);
wireCalculator('compare',form=>{
 const read=p=>Object.fromEntries(['base','period','currency','deductions','costs','move','conditionalBonus','guaranteedCash','hoursWeek','weeksYear','fxToA','noncashBenefits'].filter(k=>k!=='fxToA'||p==='b').map(k=>[k,number(p+k,form)]));
 const a=read('a'),b=read('b');return {inputs:{a,b},result:offerCompare(a,b)};
},r=>{
 for(const side of ['a','b']){const x=r[side];say(`#compare-${side}`,format(x.firstYearSavings,x.currency));say(`#compare-${side}-detail`,`Monthly net ${format(x.monthlyNet,x.currency)} · monthly savings ${format(x.monthlySavings,x.currency)} · conditional bonus ${format(x.conditionalBonus,x.currency)} (excluded)`);say(`#compare-${side}-benefits`,x.noncashBenefits?`Noncash benefits: ${x.noncashBenefits}`:'Noncash benefits: not specified');}
 let message=r.reason;if(r.comparable){message=r.difference===0?'Equal first-year savings under these assumptions.':`Offer ${r.difference>0?'A':'B'} has ${format(Math.abs(r.difference),r.displayCurrency)} higher estimated first-year savings.`;if(r.rateUserProvided)message+=` User FX: 1 ${r.b.currency} = ${r.rate} ${r.a.currency}.`;}
 say('#compare-diff',message);say('#compare-feedback','One-time move costs deducted once; conditional bonuses and noncash benefits excluded. Higher savings do not prove a job is better or legitimate.');
});
wireCalculator('tz',form=>{
 const v=Object.fromEntries(['date','zoneA','zoneB','startA','endA','startB','endB','minutes'].map(k=>[k,number(k,form)]));
 for(const x of ['A','B']){v['days'+x]=[...form.querySelectorAll(`[name="days${x}"]:checked`)].map(e=>Number(e.value));v['overnight'+x]=form.elements.namedItem('overnight'+x).checked;}
 return {inputs:v,result:overlapSlots(v)};
},(res,v)=>{
 const holder=$('#tz-slots');holder.replaceChildren();if(!res.slots.length)holder.textContent='No meeting of this length found in the selected workdays and hours.';
 for(const slot of res.slots){const p=document.createElement('p');p.textContent=`${slot.a} ${slot.offsetA} → ${slot.endA} (${v.zoneA}) ↔ ${slot.b} ${slot.offsetB} → ${slot.endB} (${v.zoneB})`;holder.append(p);}
 say('#tz-total',`${res.overlapMinutes} available overlapping minutes (across the selected working windows)`);say('#tz-feedback','Local times include date and UTC offset; the same wall time during a DST fold can represent different instants.');
});
function saveJob(button){
 try{const id=button.dataset.jobId;const {profile,persisted}=changeSaved(id);const saved=profile.saved.includes(id);
  document.querySelectorAll('[data-job-id]').forEach(b=>{if(b.dataset.jobId===id){b.textContent=saved?(persisted?'Saved ✓':'Saved for session'):'Save job';b.setAttribute('aria-pressed',String(saved));}});
 }catch(err){button.textContent='Save unavailable';button.title=err.message;}
}
document.querySelectorAll('[data-job-id]').forEach(b=>{
 const id=b.dataset.jobId;const saved=getProfile().saved||[];
 b.textContent=saved.includes(id)?'Saved ✓':'Save job';b.setAttribute('aria-pressed',String(saved.includes(id)));
 b.addEventListener('click',()=>saveJob(b));
});
initRadar();
