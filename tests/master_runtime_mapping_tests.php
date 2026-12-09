<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/MasterJobStore.php';
require_once dirname(__DIR__).'/src/HimalayasFeed.php';
$n=0;
function checkMapping(bool $v,string $msg):void {global $n;if(!$v)throw new RuntimeException('FAIL '.$msg);$n++;echo 'PASS '.$msg."\n";}
function mappingReject(callable $f):bool {try{$f();return false;}catch(RuntimeException){return true;}}
$now=time();$stamp=gmdate('Y-m-d\TH:i:s\Z',$now);
$job=Jobs::fromJobicy(['id'=>123,'url'=>'https://jobicy.com/jobs/test','jobTitle'=>'Synthetic role','jobGeo'=>'Worldwide','salaryMin'=>1200,'salaryMax'=>1200,'salaryCurrency'=>'USD','salaryPeriod'=>'monthly']);$job['from_fixture']=false;
$m=MasterJobStore::mapped('jobicy',$job,$now);
checkMapping($m['provider_job_id']==='123'&&$m['apply_url']===$job['apply_url'],'Identity and original Apply preserved');
checkMapping($m['india_eligibility_state']==='unknown','No India eligibility promoted');
checkMapping($m['display_status']==='visible'&&$m['last_verified_at']===str_replace(['T','Z'],[' ',''],$stamp),'Verified chronology mapped to UTC SQL');
checkMapping($m['salary_min']===1200.0&&$m['salary_period']==='month','Disclosed salary mapped');
checkMapping(MasterJobStore::mapped('jobicy',array_replace($job,['salary_min'=>1200.123,'salary_max'=>1200.123]),$now)['salary_min']===null,'No rounding invented salary');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('jobicy',array_replace($job,['from_fixture'=>true]),$now)),'Fixtures never enter SQL runtime');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('jobicy',array_replace($job,['migration_only'=>true]),$now)),'Migration-only never enters SQL runtime');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('jobicy',array_replace($job,['apply_url'=>'https://example.com/']),$now)),'Wrong Jobicy Apply rejected');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('jobicy',array_replace($job,['source_policy_id'=>'wrong']),$now)),'Wrong policy identity rejected');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('jobicy',array_replace($job,['last_verified_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+1)]),$now)),'Future verification rejected');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('jobicy',array_replace($job,['work_mode'=>'onsite']),$now)),'Unknown onsite country rejected');
checkMapping(MasterJobStore::mapped('jobicy',array_replace($job,['availability'=>'closed']),$now)['display_status']==='hidden','Closed row hidden');
$raw=['title'=>'Synthetic remote role','guid'=>'https://himalayas.app/companies/sample/jobs/role','applicationLink'=>'https://example.com/apply?a=1','companyName'=>'Synthetic','locationRestrictions'=>[],'timezoneRestrictions'=>[],'pubDate'=>$now-3600,'expiryDate'=>$now+3600];
$h=HimalayasFeed::normalize($raw,$now);$hm=MasterJobStore::mapped('himalayas',$h,$now);
checkMapping($hm['provider_job_id']===$raw['guid']&&$hm['source_published_at']===null&&$hm['source_updated_at']===gmdate('Y-m-d H:i:s',$now-3600),'Himalayas exact GUID and independent update date mapped');
checkMapping(mappingReject(fn()=>MasterJobStore::mapped('himalayas',array_replace($h,['valid_through'=>null]),$now)),'Missing Himalayas expiry rejected');
checkMapping(MasterJobStore::mapped('himalayas',HimalayasFeed::reconcile($h,['status'=>410,'body'=>''],$now),$now)['display_status']==='hidden','410 mapping hides confirmed closure');
checkMapping(MasterJobStore::mapped('himalayas',HimalayasFeed::reconcile($h,['status'=>404,'body'=>''],$now),$now)['availability']==='unknown','404 remains unknown');
putenv('OJ_JOB_STORE=');checkMapping(!MasterJobStore::enabled(),'Master mode is explicit opt-in');
echo "$n master runtime mapping checks passed (no database or network).\n";
