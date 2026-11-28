import {PROFILE_KEY,normaliseProfile,importCareer,exportCareer,findRadarMatches,markRadarViewed,resolveSavedJobs,toggleSaved} from './radar.mjs';
import {loadWorkspaceSnapshot,exportWorkspace,restoreWorkspace,importWorkspace} from './career_backup.mjs';
import {saveFromJob} from './tracker.mjs';
import {clearOverseasJobData} from './privacy.mjs';
const $=(selector,root=document)=>root.querySelector(selector);
let session=null,corrupt=false;
export function getProfile(){
 if(session)return normaliseProfile(session);
 try{const raw=localStorage.getItem(PROFILE_KEY);if(!raw)return normaliseProfile({});try{return normaliseProfile(JSON.parse(raw));}catch{corrupt=true;return normaliseProfile({});}}
 catch{return normaliseProfile({});}
}
export function writeProfile(p,{replace=false}={}){
 const clean=normaliseProfile(p);if(corrupt&&!replace)throw Error('Stored career profile is unreadable. Import a valid backup or delete local data before saving.');
 try{localStorage.setItem(PROFILE_KEY,JSON.stringify(clean));session=null;corrupt=false;return true;}catch{session=clean;return false;}
}
export function changeSaved(id){const profile=toggleSaved(getProfile(),id);return {profile,persisted:writeProfile(profile)};}
export function initRadar(){
 const form=$('#career-form');if(!form)return;
 const tell=(txt,error=false)=>{const el=$('#career-message');el.textContent=txt;el.classList.toggle('is-error',error);};
 const first=getProfile();
 for(const k of ['role','workPath'])if(first[k]&&form.elements.namedItem(k))form.elements.namedItem(k).value=first[k];
 let jobs=[];let valid=true;
 try{jobs=JSON.parse($('#career-data')?.textContent||'[]');if(!Array.isArray(jobs))throw Error();}catch{valid=false;tell('Job feed preview unavailable.',true);}
 const saved=()=>{
  const area=$('#career-saved');if(!area)return;area.replaceChildren();
  const p=getProfile(),entries=resolveSavedJobs(valid?jobs:[],p);
  if(!entries.length){area.textContent='No saved jobs on this device.';return;}
  for(const {id,job} of entries){const row=document.createElement('p');
   if(job){const a=document.createElement('a');a.href=job.url;a.textContent=job.title;row.append(a,document.createTextNode(job.company?' — '+job.company:''));const track=document.createElement('button');track.type='button';track.className='button button-secondary';track.textContent='Add to application tracker';track.addEventListener('click',()=>{try{const entries=saveFromJob({jobId:id,title:job.title,company:job.company||'Company not disclosed',url:''});const current=entries.find(x=>x.id===id);tell('Application tracker status: '+current.status+'. Adding a reference never changes an existing status or submits an application.');}catch(e){tell(e.message,true);}});row.append(track);}
   else row.append(document.createTextNode('Saved reference '+id+' — not available in the current snapshot; status unknown.'));
   const remove=document.createElement('button');remove.type='button';remove.className='button button-text';remove.textContent='Remove saved reference';remove.addEventListener('click',()=>{try{const result=changeSaved(id);saved();tell(result.persisted?'Saved reference removed. Application records are unchanged.':'Removed for this session only.',!result.persisted);}catch(e){tell(e.message,true);}});row.append(remove);area.append(row);
  }
 };
 const render=()=>{
  const area=$('#career-results');area.replaceChildren();
  try{
   if(!valid)throw Error('Catalogue unavailable');
   const p=getProfile(),matches=findRadarMatches(jobs,p),shown=matches.slice(0,50);
   if(!shown.length)area.textContent='No currently confirmed matches from approved sources. Try another role or visit the career tools.';
   const labels={new_to_you:'New to your Radar — not necessarily newly published',details_changed:'Listing details changed since your last Radar visit',previously_seen:'Previously seen — older version unavailable',unchanged:'Previously seen · no observed changes'};
   for(const j of shown){const row=document.createElement('p'),a=document.createElement('a');a.href=j.url;a.textContent=j.title;
    row.append(a,document.createTextNode(` · ${labels[j.change]} · ${j.matchReason}`));const button=document.createElement('button');button.type='button';button.className='button button-text';const paint=()=>{const yes=getProfile().saved.includes(j.id);button.textContent=yes?'Remove saved job':'Save job';button.setAttribute('aria-pressed',String(yes));};paint();button.addEventListener('click',()=>{try{const result=changeSaved(j.id);paint();saved();tell(result.persisted?'Saved references updated.':'Saved references are session-only.',!result.persisted);}catch(e){tell(e.message,true);}});row.append(button);area.append(row);
   }
   if(matches.length>shown.length){const more=document.createElement('p');more.textContent=`Showing ${shown.length} of ${matches.length} matches in this snapshot. Undisplayed matches remain unseen.`;area.append(more);}
   saved();if(shown.length&&!writeProfile(markRadarViewed(p,shown)))tell('Storage unavailable: history is session-only.',true);
  }catch(err){area.textContent='Radar cannot safely display these listings.';tell(err.message,true);try{saved();}catch{}}
 };
 form.addEventListener('submit',e=>{e.preventDefault();const p=getProfile();p.role=String(form.elements.namedItem('role').value).slice(0,100);p.workPath=form.elements.namedItem('workPath').value;
  try{if(!writeProfile(p))tell('Preferences are session-only because storage is blocked.',true);else tell('Preferences saved on this device. No background monitoring or email alert is active.');render();}catch(err){tell(err.message,true);}
 });
 render();if(corrupt)tell('Stored profile is unreadable. Import a valid backup or delete local data; nothing was overwritten.',true);
 $('#profile-export')?.addEventListener('click',()=>{if(corrupt){tell('Stored profile is unreadable; no valid export available.',true);return;}const url=URL.createObjectURL(new Blob([exportCareer(getProfile())],{type:'application/json'}));const a=document.createElement('a');a.href=url;a.download='overseasjob-career-profile.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);});
 $('#workspace-export')?.addEventListener('click',()=>{try{if(session)throw Error('Unsaved session changes exist. Use the individual profile export before making a combined stored backup.');const url=URL.createObjectURL(new Blob([exportWorkspace(loadWorkspaceSnapshot(localStorage))],{type:'application/json'}));const a=document.createElement('a');a.href=url;a.download='overseasjob-career-workspace.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);tell('Stored career profile and tracker backup exported.');}catch(e){tell(e.message,true);}});
 $('#workspace-import')?.addEventListener('change',async e=>{const file=e.target.files?.[0];if(!file)return;try{if(file.size>2*1024*1024)throw Error('Workspace backup exceeds 2 MiB');const expected=loadWorkspaceSnapshot(localStorage),raw=await file.text();importWorkspace(raw);if(!confirm('Replace both stored career profile and application tracker with this backup? Existing entries are not merged.'))return;restoreWorkspace(localStorage,expected,raw);session=null;corrupt=false;location.reload();}catch(err){tell(err.message,true);}finally{e.target.value='';}});
 $('#profile-delete')?.addEventListener('click',()=>{if(!confirm('Delete all saved OverseasJob data on this device?'))return;try{clearOverseasJobData(localStorage);session=null;corrupt=false;location.reload();}catch{tell('Could not clear browser storage. Use browser site-data settings.',true);}});
 $('#profile-import')?.addEventListener('change',async e=>{const file=e.target.files?.[0];if(!file)return;try{if(file.size>1024*1024)throw Error('Profile import must be smaller than 1 MiB.');const profile=importCareer(JSON.parse(await file.text()));if(!confirm('Replace your current career profile with this backup?'))return;
    if(!writeProfile(profile,{replace:true})){tell('Imported profile is available for this session only.',true);for(const k of ['role','workPath'])form.elements.namedItem(k).value=profile[k];render();}else location.reload();}
  catch(err){tell(`Import rejected: ${err.message}`,true);}finally{e.target.value='';}
 });
}
