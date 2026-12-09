<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/MasterLegacyImport.php';
$n=0;
function migrationCheck(string $name,bool $ok):void {global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);$n++;echo "PASS $name\n";}
function migrationReject(callable $f):bool {try{$f();return false;}catch(Throwable){return true;}}
$now=strtotime('2026-12-08T00:00:00Z');$stamp='2026-12-07T00:00:00Z';$reviewed='2026-12-07T01:00:00+00:00';
$j=['origin'=>'provider','provider'=>'jobicy','provider_job_id'=>'123','id'=>'provider:jobicy:123','title'=>'Synthetic migration role','company_name'=>'Example','source_url'=>'https://jobicy.com/jobs/123','apply_url'=>'https://jobicy.com/jobs/123','first_seen_at'=>$stamp,'last_seen_at'=>$stamp,'last_verified_at'=>$stamp,'availability'=>'active','display_status'=>'visible','eligible_from_in'=>'allowed'];
$h=array_replace($j,['provider'=>'himalayas','provider_job_id'=>'https://himalayas.app/companies/sample/jobs/migrate','source_url'=>'https://himalayas.app/companies/sample/jobs/migrate','apply_url'=>'https://example.com/apply?a=1']);$h['id']='provider:himalayas:'.hash('sha256',$h['provider_job_id']);
$jobs=['providers'=>['jobicy'=>['from_fixture'=>false],'himalayas'=>['from_fixture'=>false]],'jobs'=>[$j,$h]];
$r1=['id'=>'report-'.str_repeat('a',20),'at'=>$stamp,'job_id'=>$j['id'],'reason'=>'broken_apply','details'=>'<b>Broken link</b>','state'=>'pending_review'];
$r2=['id'=>'report-'.str_repeat('b',20),'at'=>$stamp,'job_id'=>$h['id'],'reason'=>'scam','details'=>'Synthetic reviewed','state'=>'quarantined','reviewed_at'=>$reviewed];
$holds=[$h['id']=>['held_at'=>$reviewed,'report_id'=>$r2['id'],'reason'=>'Synthetic hold']];
$raw=['jobs.json'=>json_encode($jobs,JSON_THROW_ON_ERROR),'reports.json'=>json_encode([$r1,$r2],JSON_THROW_ON_ERROR),'quarantine.json'=>json_encode($holds,JSON_THROW_ON_ERROR)];
$p=MasterLegacyImport::plan($raw,$now);$s=MasterLegacyImport::summary($p);
migrationCheck('All three source snapshots bound to deterministic fingerprint',$s['fingerprint']===hash('sha256',implode(':',array_map(fn($v)=>hash('sha256',$v),$raw))));
migrationCheck('Both source identities and original Apply link retained',count($p['jobs'])===2&&$p['jobs'][$h['id']]['apply']===$h['apply_url']);
$meta=json_decode($p['jobs'][$j['id']]['metadata'],true,64,JSON_THROW_ON_ERROR);
migrationCheck('Legacy claims are private migration-only metadata, not verification',$meta['migration_only']===true&&$meta['legacy_record']===$j&&$meta['migration_snapshot_sha256']===$s['hashes']['jobs.json']&&!isset($p['jobs'][$j['id']]['last_verified_at']));
migrationCheck('Pending report mapped and markup sanitized',$p['reports'][$r1['id']]['state']==='new'&&$p['reports'][$r1['id']]['type']==='broken_link'&&$p['reports'][$r1['id']]['detail']==='Broken link');
migrationCheck('Resolved report chronology and independent hold preserved',$p['reports'][$r2['id']]['state']==='resolved'&&$p['reports'][$r2['id']]['resolved']==='2026-12-07 01:00:00'&&isset($p['holds'][$h['id']]));
migrationCheck('Plan output exposes counts and hashes, not report contents',$s['held_jobs']===2&&$s['reports']===2&&$s['legacy_holds']===1&&!str_contains(json_encode($s),'Broken link'));
migrationCheck('Snapshot changes produce different fingerprint',MasterLegacyImport::plan(array_replace($raw,['reports.json'=>$raw['reports.json']."\n"]),$now)['fingerprint']!==$p['fingerprint']);
migrationCheck('Missing required source file rejected',migrationReject(fn()=>MasterLegacyImport::plan(array_diff_key($raw,['reports.json'=>true]),$now)));
$bad=$jobs;$bad['jobs'][0]['from_fixture']=true;
migrationCheck('Individual fixture cannot be disguised by provider summary',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['jobs.json'=>json_encode($bad)]),$now)));
migrationCheck('Unknown report job rejected rather than discarded',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['reports.json'=>json_encode([array_replace($r1,['job_id'=>'provider:jobicy:unknown'])])]),$now)));
migrationCheck('Duplicate legacy report identity rejected',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['reports.json'=>json_encode([$r1,$r1,$r2])]),$now)));
migrationCheck('Orphan quarantine cannot be dropped',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['quarantine.json'=>json_encode(['provider:jobicy:missing'=>$holds[$h['id']]])]),$now)));
migrationCheck('Inconsistent report and hold states rejected',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['reports.json'=>json_encode([$r1,array_replace($r2,['state'=>'dismissed'])])]),$now)));
migrationCheck('Future or reversed report review rejected',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['reports.json'=>json_encode([$r1,array_replace($r2,['reviewed_at'=>'2026-12-06T00:00:00Z'])])]),$now)));
migrationCheck('Oversize complaint not silently truncated',migrationReject(fn()=>MasterLegacyImport::plan(array_replace($raw,['reports.json'=>json_encode([array_replace($r1,['details'=>str_repeat('x',1501)]),$r2])]),$now)));
$dir=sys_get_temp_dir().'/oj-import-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    foreach($raw as $name=>$value){file_put_contents($dir.'/'.$name,$value);chmod($dir.'/'.$name,0600);}
    migrationCheck('Read-only private snapshot input preserves exact bytes',MasterLegacyImport::read($dir)===$raw);
    chmod($dir.'/reports.json',0644);migrationCheck('World-readable report snapshot rejected',migrationReject(fn()=>MasterLegacyImport::read($dir)));chmod($dir.'/reports.json',0600);
    unlink($dir.'/reports.json');symlink($dir.'/jobs.json',$dir.'/reports.json');migrationCheck('Symlink input rejected',migrationReject(fn()=>MasterLegacyImport::read($dir)));
}finally{foreach(array_keys($raw) as $name)unlink($dir.'/'.$name);rmdir($dir);}
echo "$n legacy migration checks passed; no database or upstream calls.\n";
