<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/MasterModeration.php';
require_once dirname(__DIR__).'/src/Reports.php';
$n=0;
function modCheck(string $name,bool $ok):void {global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);$n++;echo "PASS $name\n";}
function modReject(callable $f):bool {try{$f();return false;}catch(Throwable){return true;}}
modCheck('Exact Jobicy route identity',MasterModeration::route('jobicy','id-123')==='provider:jobicy:id-123');
modCheck('Himalayas GUID remains opaque and hashed',MasterModeration::route('himalayas','https://himalayas.app/jobs/abc')==='provider:himalayas:'.hash('sha256','https://himalayas.app/jobs/abc'));
modCheck('Unsupported provider rejected',modReject(fn()=>MasterModeration::route('direct','abc')));
modCheck('Invalid Jobicy identity rejected',modReject(fn()=>MasterModeration::route('jobicy','../../wrong')));
modCheck('Legacy reasons mapped to exact SQL enums',MasterModeration::reason('expired')==='closed'&&MasterModeration::reason('broken_apply')==='broken_link'&&MasterModeration::reason('scam')==='scam'&&MasterModeration::reason('wrong_eligibility')==='wrong_eligibility'&&MasterModeration::reason('other')==='other');
modCheck('Unexpected reason rejected',modReject(fn()=>MasterModeration::reason('unknown')));
$dir=sys_get_temp_dir().'/oj-mod-'.bin2hex(random_bytes(6));mkdir($dir,0700);mkdir($dir.'/storage',0700);$storage=$dir.'/storage';$prior=getenv('OJ_JOB_STORE');
try{
 putenv('OJ_JOB_STORE=legacy_preview');$rid=Reports::submit($storage,'provider:jobicy:123','scam','Synthetic');
 modCheck('Legacy report behavior retained',str_starts_with($rid,'report-')&&count(Reports::read($storage))===1);
 Reports::decide($storage,$rid,'quarantine','Synthetic review');modCheck('Legacy quarantine remains available',isset(Reports::legacyQuarantine($storage)['provider:jobicy:123']));
 $hash=hash_file('sha256',$storage.'/reports.json');putenv('OJ_JOB_STORE=master');putenv('OJ_MASTER_DB=invalid');
 modCheck('Unavailable SQL never falls back to legacy report write',modReject(fn()=>Reports::submit($storage,'provider:jobicy:123','scam','No fallback','192.0.2.1',str_repeat('s',40)))&&hash_file('sha256',$storage.'/reports.json')===$hash);
 modCheck('Internal legacy hold remains readable without SQL',isset(Reports::legacyQuarantine($storage)['provider:jobicy:123']));
 modCheck('Unavailable SQL queue fails closed',modReject(fn()=>Reports::read($storage)));
 modCheck('Unavailable SQL cannot clear legacy hold',modReject(fn()=>Reports::reopen($storage,'provider:jobicy:123','No fallback'))&&isset(Reports::legacyQuarantine($storage)['provider:jobicy:123']));
}finally{if($prior===false)putenv('OJ_JOB_STORE');else putenv('OJ_JOB_STORE='.$prior);putenv('OJ_MASTER_DB');foreach(glob($storage.'/*') as $f)unlink($f);rmdir($storage);rmdir($dir);}
echo "$n deterministic moderation checks passed; native transaction tests require PDO MySQL.\n";
