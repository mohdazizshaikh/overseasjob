<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/MasterDatabase.php';
$n=0;
function ok(bool $v,string $name):void{global $n;if(!$v)throw new RuntimeException($name);$n++;echo "PASS $name\n";}
function denies(callable $f,string $name):void{try{$f();}catch(Throwable){ok(true,$name);return;}ok(false,$name);}
$sql=file_get_contents(dirname(__DIR__).'/database/master/overseasjob_core_v15.sql');
ok(count(MasterDatabase::statements($sql))===25,'exact 23-table schema plus session setup');
denies(fn()=>MasterDatabase::statements($sql.' '),'tampered master denied');
foreach(['production','oj_scratch_','oj_scratch_a;DROP','oj_scratch_test-1'] as $name)ok(!MasterDatabase::scratchName($name),'reject invalid scratch name '.$name);
ok(MasterDatabase::scratchName('oj_scratch_test_1'),'valid scratch identifier');
foreach(['8.0.15','5.7.99','10.5.22-MariaDB','invalid'] as $v)ok(!MasterDatabase::supported($v),'reject old/invalid version '.$v);
foreach(['8.0.16','8.4.1','10.6.0-MariaDB','5.5.5-10.11.8-MariaDB'] as $v)ok(MasterDatabase::supported($v),'allow supported version '.$v);
$now=strtotime('2026-11-27T00:00:00Z');
$j=['origin'=>'provider','provider'=>'jobicy','provider_job_id'=>'fixture-test-1','id'=>'provider:jobicy:fixture-test-1','title'=>'Synthetic engineer','company_name'=>'Example','source_url'=>'https://jobicy.com/jobs/1','apply_url'=>'https://jobicy.com/jobs/1','first_seen_at'=>'2026-11-26T00:00:00Z','last_seen_at'=>'2026-11-26T01:00:00Z','display_status'=>'visible','availability'=>'active','eligible_from_in'=>'allowed','last_verified_at'=>'2026-11-26T01:00:00Z'];
// Test-only fake nonfixture-shaped cache, never submitted to the native writer.
$d=['providers'=>['jobicy'=>['from_fixture'=>false]],'jobs'=>[$j]];
$raw=json_encode($d);$p=MasterDatabase::plan($raw,$now);
ok(count($p['jobs'])===1&&$p['snapshot_sha256']===hash('sha256',$raw),'cache plan and raw hash');
ok(json_decode($p['jobs'][0]['metadata'],true)['legacy_record']===$j,'exact parsed legacy record retained');
ok(!isset($p['jobs'][0]['last_verified_at'])&&!isset($p['jobs'][0]['eligible_from_in']),'legacy claims not mapped as trusted columns');
ok($p['jobs'][0]['first']==='2026-11-26 00:00:00','UTC conversion');
foreach(['origin'=>'direct_employer','id'=>'wrong','provider'=>'other','title'=>'','provider_job_id'=>str_repeat('x',301),'source_url'=>'https://other.example/1','apply_url'=>'https://other.example/1','last_seen_at'=>'2026-11-25T00:00:00Z','first_seen_at'=>'2026-02-30T00:00:00Z','last_seen_at'=>'2026-11-28T00:00:00Z'] as $key=>$v){$bad=$d;$bad['jobs'][0][$key]=$v;denies(fn()=>MasterDatabase::plan(json_encode($bad),$now),'invalid '.$key.' denied');}
$bad=$d;$bad['providers']['jobicy']['from_fixture']=true;denies(fn()=>MasterDatabase::plan(json_encode($bad),$now),'fixture provenance denied');
$bad=$d;$bad['jobs'][]=$j;denies(fn()=>MasterDatabase::plan(json_encode($bad),$now),'duplicate identity denied');
$bad=$d;unset($bad['providers']);denies(fn()=>MasterDatabase::plan(json_encode($bad),$now),'missing provenance denied');
$h=$j;$h['provider']='himalayas';$h['provider_job_id']='opaque-123';$h['id']='provider:himalayas:'.hash('sha256','opaque-123');$h['source_url']='https://himalayas.app/jobs';$h['apply_url']='https://example.com/apply';$p=MasterDatabase::plan(json_encode(['providers'=>['himalayas'=>['from_fixture'=>false]],'jobs'=>[$h]]),$now);ok($p['jobs'][0]['id']==='opaque-123','opaque Himalayas identity preserved');
putenv('OJ_SCRATCH_REHEARSAL=0');putenv('OJ_SCRATCH_DB=production');denies(fn()=>MasterDatabase::connectScratch(),'native connection refuses production before driver access');
echo "$n master database contract checks passed\n";
