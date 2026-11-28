// Exact rational arithmetic for entered decimal values. Convert only when returning UI numbers.
// Bound precision to twelve decimal places (including scientific notation) and input magnitude.
const ZERO=Object.freeze([0n,1n]);
function gcd(a,b){a=a<0n?-a:a;while(b){[a,b]=[b,a%b];}return a||1n;}
function reduce(n,d){if(d===0n)throw new Error('Division by zero');if(d<0n){n=-n;d=-d;}const g=gcd(n,d);return [n/g,d/g];}
export function decimal(value,field='Amount',{optional=false,max=1e11}={}){
 if(value===undefined||value===null||value===''){if(optional)return ZERO;throw new Error(`${field} is required.`);}
 if(typeof value!=='number'&&typeof value!=='string')throw new Error(`${field} must be a valid non-negative number.`);
 const s=String(value).trim(); const m=/^(?:\+)?(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/.exec(s);
 if(!m||s.length>64||!Number.isFinite(Number(s))||Number(s)>max)throw new Error(`${field} must be a valid non-negative number.`);
 const frac=m[2]??m[3]??'';const exp=Number(m[4]||0);if(!Number.isInteger(exp)||Math.abs(exp)>24)throw new Error(`${field} precision is unsupported.`);
 let digits=(m[1]||'0')+frac, scale=frac.length-exp;
 while(scale>0&&digits.endsWith('0')){digits=digits.slice(0,-1);scale--;}
 if(scale>12||scale< -24)throw new Error(`${field} supports up to 12 decimal places.`);
 const n=BigInt(digits||'0');const r=scale<0?reduce(n*10n**BigInt(-scale),1n):reduce(n,10n**BigInt(scale));
 if(r[0]>BigInt(max)*r[1])throw new Error(`${field} exceeds its supported maximum.`);
 return r;
}
export const add=(a,b)=>reduce(a[0]*b[1]+b[0]*a[1],a[1]*b[1]);
export const sub=(a,b)=>reduce(a[0]*b[1]-b[0]*a[1],a[1]*b[1]);
export const mul=(a,b)=>reduce(a[0]*b[0],a[1]*b[1]);
export const div=(a,b)=>reduce(a[0]*b[1],a[1]*b[0]);
export const cmp=(a,b)=>{const n=a[0]*b[1]-b[0]*a[1];return n<0n?-1:n>0n?1:0;};
export const num=(a)=>Number(a[0])/Number(a[1]);
export const integer=n=>[BigInt(n),1n];
export const sum=values=>values.reduce(add,ZERO);
export const positiveOrZero=a=>cmp(a,ZERO)<0?ZERO:a;
