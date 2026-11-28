// The workspace backup contains only local preferences, saved IDs, seen versions
// and manually entered application records. Separate v1/v2 exports still work.
import {PROFILE_KEY,normaliseProfile,importCareer,exportCareer} from './radar.mjs';
import {TRACKER_KEY,importTrackerJSON,exportTrackerJSON,MAX_IMPORT_BYTES} from './tracker.mjs';
const LIMIT=2*1024*1024;
const utf8=s=>new TextEncoder().encode(s).length;
const hasKeys=(x,keys)=>x&&typeof x==='object'&&!Array.isArray(x)&&Object.keys(x).every(k=>keys.includes(k));
export function loadWorkspaceSnapshot(store){
 const profile=store.getItem(PROFILE_KEY),tracker=store.getItem(TRACKER_KEY);
 return {profile,tracker};
}
export function exportWorkspace(snapshot){
 const p=normaliseProfile(snapshot.profile===null?{}:JSON.parse(snapshot.profile));
 const t=snapshot.tracker===null?[]:importTrackerJSON(snapshot.tracker);
 const raw=JSON.stringify({kind:'overseasjob_career_workspace',schema_version:1,profile:JSON.parse(exportCareer(p)),tracker:JSON.parse(exportTrackerJSON(t))},null,2);
 if(utf8(raw)>LIMIT)throw Error('Workspace exceeds 2 MiB');
 return raw;
}
export function importWorkspace(raw){
 if(typeof raw!=='string'||utf8(raw)>LIMIT)throw Error('Workspace backup must be under 2 MiB');
 const doc=JSON.parse(raw);
 if(!hasKeys(doc,['kind','schema_version','profile','tracker'])||doc.kind!=='overseasjob_career_workspace'||doc.schema_version!==1)throw Error('Unsupported workspace backup');
 const p=importCareer(doc.profile),t=importTrackerJSON(JSON.stringify(doc.tracker));
 const profile=JSON.stringify(p),tracker=JSON.stringify({schema_version:1,records:t});
 if(utf8(tracker)>MAX_IMPORT_BYTES)throw Error('Tracker exceeds 1 MiB');
 return {profile,tracker};
}
// Optimistic compare + compensation, NOT an atomic multi-tab transaction. If a
// concurrent writer intervenes, never roll back its unrelated new data.
export function restoreWorkspace(store,expected,raw){
 const next=importWorkspace(raw),before=loadWorkspaceSnapshot(store);
 if(before.profile!==expected.profile||before.tracker!==expected.tracker)throw Error('Local workspace changed. Reload and confirm again.');
 const changes=[[PROFILE_KEY,before.profile,next.profile],[TRACKER_KEY,before.tracker,next.tracker]];
 const applied=[];
 try{
  for(const [key,old,value] of changes){
   if(store.getItem(key)!==old)throw Error('Local workspace changed during restore');
   store.setItem(key,value);applied.push([key,old,value]);
   if(store.getItem(key)!==value)throw Error('Could not confirm stored workspace data');
  }
  const result=loadWorkspaceSnapshot(store);
  if(result.profile!==next.profile||result.tracker!==next.tracker)throw Error('Concurrent workspace change');
  return result;
 }catch(error){
  let safe=true;
  for(const [key,old,value] of applied.reverse()){
   try{if(store.getItem(key)!==value){safe=false;continue;}if(old===null)store.removeItem(key);else store.setItem(key,old);if(store.getItem(key)!==old)safe=false;}catch{safe=false;}
  }
  if(!safe)throw Error('Restore interrupted and rollback could not be fully confirmed. Do not edit; keep your backup and inspect local data.');
  throw Error('Workspace restore did not complete; earlier writes restored. '+error.message);
 }
}
