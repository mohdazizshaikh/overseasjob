<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Jobs.php';
require_once dirname(__DIR__).'/src/IngestionRejects.php';
$n=0;
function rejectCheck(string $name,bool $ok):void {global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);$n++;echo "PASS $name\n";}
function rejectThrows(callable $f):bool {try{$f();return false;}catch(RuntimeException|InvalidArgumentException){return true;}}
$valid=['id'=>123,'url'=>'https://jobicy.com/jobs/123','jobGeo'=>'Worldwide'];
rejectCheck('Valid Jobicy input proceeds to normalization',IngestionRejects::rawReason('jobicy',$valid)===null);
rejectCheck('Non-object provider rows rejected',IngestionRejects::rawReason('jobicy','bad')==='not_object'&&IngestionRejects::rawReason('jobicy',[1,2])==='not_object');
rejectCheck('Malformed scalar fields rejected before string casts',IngestionRejects::rawReason('jobicy',array_replace($valid,['jobGeo'=>[]]))==='invalid_scalar'&&IngestionRejects::rawReason('jobicy',array_replace($valid,['id'=>true]))==='invalid_scalar');
rejectCheck('Unsafe source Apply rejected',IngestionRejects::rawReason('jobicy',array_replace($valid,['url'=>'https://example.com/jobs/123']))==='unsafe_apply');
rejectCheck('Himalayas Apply must be safe HTTPS',IngestionRejects::rawReason('himalayas',['applicationLink'=>'http://example.com/apply'])==='unsafe_apply');
rejectCheck('Unknown provider rejected',rejectThrows(fn()=>IngestionRejects::rawReason('unknown',$valid)));
$q=new IngestionRejects();$bad=['applicationLink'=>'https://example.com/?token=SYNTHETIC_PRIVATE','title'=>'SYNTHETIC_PRIVATE'];$q->add($bad,'invalid_normalized');$entries=$q->entries();
rejectCheck('Quarantine preserves only reason and digest',array_keys($entries[0])===['reason','sha256']&&!str_contains(json_encode($entries),'SYNTHETIC_PRIVATE')&&IngestionRejects::validate($entries)===$entries);
rejectCheck('Reject digest reproducible',$entries[0]['sha256']===hash('sha256',json_encode($bad,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES)));
rejectCheck('Raw fields cannot be injected into evidence',rejectThrows(fn()=>IngestionRejects::validate([$entries[0]+['payload'=>$bad]])));
rejectCheck('Unknown reason or invalid hash rejected',rejectThrows(fn()=>IngestionRejects::validate([['reason'=>'invalid_sql_mapping','sha256'=>'bad']]))&&rejectThrows(fn()=>$q->add($bad,'unknown')));
for($i=1;$i<IngestionRejects::LIMIT;$i++)$q->add(null,'not_object');
rejectCheck('Quarantine evidence bounded without silent truncation',count($q->entries())===200&&rejectThrows(fn()=>$q->add(null,'not_object'))&&rejectThrows(fn()=>IngestionRejects::validate(array_fill(0,201,$entries[0]))));
$source=file_get_contents(dirname(__DIR__).'/scripts/sync_jobs.php');
rejectCheck('Worker keeps quarantine private and forwards failed-run evidence',str_contains($source,"'private_rejects'=>\$rejects->entries()")&&str_contains($source,'$rejects?->entries()??[]')&&!str_contains($source,"\$summary['private_rejects']"));
echo "$n deterministic quarantine checks passed. No upstream or database calls.\n";
