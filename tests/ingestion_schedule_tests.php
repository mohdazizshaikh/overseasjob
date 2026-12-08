<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/IngestionSchedule.php';
$n=0;
function scheduleCheck(string $name,bool $ok):void {global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);$n++;echo 'PASS '.$name."\n";}
function scheduleReject(callable $f):bool {try{$f();return false;}catch(Throwable){return true;}}
$now=1796774400;$policy=str_repeat('a',64);$other=str_repeat('b',64);
$initial=IngestionSchedule::plan('himalayas',null,null,$policy,$now);
scheduleCheck('First run starts at recent head',$initial['due']&&$initial['cursor']===null);
$cursor=str_repeat('x',1024);$history=[IngestionSchedule::cursorHash($cursor)];
$encoded=IngestionSchedule::success('himalayas',$initial,['next_cursor'=>$cursor,'cursor_history'=>$history],$policy);
$receipt=['id'=>1,'outcome'=>'partial','completed_at'=>gmdate('Y-m-d H:i:s',$now),'cursor_checkpoint'=>$encoded];
scheduleCheck('Maximum-size cursor fits private SQL checkpoint',strlen($encoded)<=2000);
scheduleCheck('Daily provider cadence blocks early invocation',!IngestionSchedule::plan('himalayas',$receipt,$receipt,$policy,$now+86399)['due']);
$resume=IngestionSchedule::plan('himalayas',$receipt,$receipt,$policy,$now+86400);
scheduleCheck('Next eligible run resumes committed opaque cursor',$resume['due']&&$resume['resumed']&&$resume['cursor']===$cursor&&$resume['history']===$history);
$urls=[];$sample=HimalayasFeed::sample(function($url)use(&$urls){$urls[]=$url;return ['jobs'=>[['guid'=>'synthetic-second-page']],'nextCursor'=>'next-token'];},1,$resume['cursor'],$resume['history']);
scheduleCheck('Worker resumes using exact encoded cursor',$urls===[HimalayasFeed::browseUrl($cursor)]);
scheduleCheck('Cross-batch cursor cycle rejected',scheduleReject(fn()=>HimalayasFeed::sample(fn($url)=>['jobs'=>[['guid'=>'synthetic']],'nextCursor'=>$cursor],1,$cursor,$history)));
$reset=IngestionSchedule::success('himalayas',$resume,$sample,$policy);
scheduleCheck('Continuation batch returns to recent head on next cycle',!isset(json_decode($reset,true)['next']));
scheduleCheck('Expired cursor resets safely',IngestionSchedule::plan('himalayas',$receipt,$receipt,$policy,$now+172800)['cursor']===null);
scheduleCheck('Changed approval generation resets cursor',IngestionSchedule::plan('himalayas',$receipt,$receipt,$other,$now+86400)['cursor']===null);
$failed=['id'=>2,'outcome'=>'failed','completed_at'=>gmdate('Y-m-d H:i:s',$now+86400),'cursor_checkpoint'=>IngestionSchedule::failure($now+90000)];
scheduleCheck('Failed receipt cannot advance committed cursor',IngestionSchedule::plan('himalayas',$failed,$receipt,$policy,$now+90000)['cursor']===$cursor);
scheduleCheck('Durable cooldown survives process restart',!IngestionSchedule::plan('himalayas',$failed,$receipt,$policy,$now+89999)['due']);
scheduleCheck('Jobicy cadence is twelve hours and no cursor',!IngestionSchedule::plan('jobicy',$receipt,$receipt,$policy,$now+43199)['due']&&IngestionSchedule::plan('jobicy',$receipt,$receipt,$policy,$now+43200)['cursor']===null);
scheduleCheck('Malformed checkpoint fails closed',scheduleReject(fn()=>IngestionSchedule::plan('himalayas',array_replace($receipt,['cursor_checkpoint'=>'{}']),$receipt,$policy,$now)));
scheduleCheck('Provider Retry-After beyond local budget preserved',ProviderHttp::retryAt(429,['Retry-After: 100000'],$now)===$now+100000);
$retry=0;try{ProviderHttp::request('https://himalayas.app/jobs/api?limit=20',100,fn()=>['status'=>429,'headers'=>['Retry-After: 100000'],'body'=>''],fn()=>null);}catch(ProviderRetryLater $e){$retry=$e->retryAt;}
scheduleCheck('Transport propagates durable retry deadline',$retry>=time()+99998);
$source=file_get_contents(dirname(__DIR__).'/scripts/sync_jobs.php');
scheduleCheck('Worker only persists continuation privately and never counts observation',str_contains($source,"'private_sample'=>\$sample??null")&&str_contains($source,"'qualifying_observation'=>false")&&!str_contains($source,"\$summary['private_sample']"));
echo "$n scheduler checks passed; synthetic transport only.\n";
