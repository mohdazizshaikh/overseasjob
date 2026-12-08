<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Jobs.php';
require dirname(__DIR__).'/src/ProviderHttp.php';
require_once dirname(__DIR__).'/src/HimalayasFeed.php';
require dirname(__DIR__).'/src/SourceCoverage.php';
require dirname(__DIR__).'/src/RoleCoverage.php';
require dirname(__DIR__).'/src/SourcePermissionGate.php';

/** Server-side scheduled ingestion. Run only by PHP CLI or cron, never from a web route. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$base=dirname(__DIR__);
$provider=$argv[1]??'jobicy';
if (!in_array($provider,['jobicy','himalayas'],true)) {fwrite(STDERR,"Usage: php scripts/sync_jobs.php jobicy|himalayas [--fixture=path]\n");exit(2);}
$fixture=null;
foreach ($argv as $arg) if(str_starts_with($arg,'--fixture='))$fixture=substr($arg,10);
$config=json_decode((string)file_get_contents($base.'/config/provider_policy.json'),true);
if (!is_array($config)||!is_array($config[$provider]??null)) {fwrite(STDERR,"Missing source-policy config\n");exit(2);}
$policy=$config[$provider];
if($fixture===null){
    // Legal rights are not established by a JSON enabled flag or a recent date.
    // Never issue any LIVE outbound request without independent operator intent
    // and a non-public attestation specific to this provider and policy revision.
    $activation=SourcePermissionGate::readiness($base,$provider,$policy,
        SourcePermissionGate::runtimeFlags(),time());
    if(!$activation['ready']){
        fwrite(STDERR,'Live source access blocked: '.implode(',',$activation['blockers'])."\n");
        exit(3);
    }
}
if (!$fixture && !$policy['enabled']) {fwrite(STDERR,"Provider disabled in policy configuration\n");exit(3);}
if (!$fixture && strtotime((string)($policy['checked_at']??'')) < time()-30*86400){fwrite(STDERR,"Provider rights need re-review (>30 days); sync blocked\n");exit(3);}
$lock=fopen($base.'/storage/sync.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){fwrite(STDERR,"Concurrent sync blocked\n");exit(4);}
$store=null;$snapshot=null;$scheduled=false;$rejects=null;
try {
    if($fixture===null){
        require_once $base.'/src/MasterJobStore.php';
        $rejects=new IngestionRejects();
        if(!MasterJobStore::enabled())throw new RuntimeException('Master SQL runtime required for live ingestion');
        $store=MasterJobStore::connect($base);$snapshot=$store->scheduledSnapshot($provider,time());$scheduled=true;
        if(!$snapshot['schedule']['due']){echo json_encode(['provider'=>$provider,'outcome'=>'not_due','qualifying_observation'=>false])."\n";return;}
    }
    $payloads=[]; $indiaPages=0;
    // A recent-window Jobicy feed is never a full source inventory.
    $partial=($provider==='jobicy');
    if($fixture!==null){
        $data=json_decode((string)file_get_contents($fixture),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)||!is_array($data['jobs']??null))throw new RuntimeException('Invalid fixture shape');
        $payloads=[$data];
    } elseif($provider==='jobicy'){
        $payloads=[ProviderHttp::fetchJson('https://jobicy.com/api/v2/remote-jobs?count=100')];
    } else {
        $sample=HimalayasFeed::sample(static fn($url)=>ProviderHttp::fetchJson($url,1200000),HimalayasFeed::MAX_PAGES,$snapshot['schedule']['cursor'],$snapshot['schedule']['history']);
        $targeted=HimalayasFeed::indiaSample(static fn($url)=>ProviderHttp::fetchJson($url,1200000));
        $indiaPages=count($targeted);
        $payloads=array_merge($sample['pages'],$targeted);$partial=true;
    }
    $new=[];$invalid=0;$duplicates=0;$rawFetched=0;$rawApplyFailures=0;
    foreach ($payloads as $data){
        if(!is_array($data['jobs']??null)||($fixture===null&&(!array_is_list($data['jobs'])||count($data['jobs'])>100)))throw new RuntimeException('Provider response lacks bounded jobs list');
        foreach($data['jobs'] as $job){
            $rawFetched++;
            if($rejects!==null&&($reason=IngestionRejects::rawReason($provider,$job))!==null){
                $rejects->add($job,$reason);$invalid++;if($reason==='unsafe_apply')$rawApplyFailures++;continue;
            }
            if(!is_array($job)){$invalid++;continue;}
            $safeRawApply=$provider==='jobicy'
                ?Jobs::safeUrl($job['url']??null,'jobicy.com')
                :Jobs::safeUrl($job['applicationLink']??null);
            if($safeRawApply===null)$rawApplyFailures++;
            $normal=$provider==='jobicy'?Jobs::fromJobicy($job):($fixture!==null?Jobs::fromHimalayas($job):HimalayasFeed::normalize($job,time()));
            if(!$normal){$invalid++;if($rejects!==null)$rejects->add($job,'invalid_normalized');continue;}
            $normal['from_fixture']=$fixture!==null;
            if($rejects!==null){
                try{MasterJobStore::mapped($provider,$normal,time());}
                catch(RuntimeException){$rejects->add($job,'invalid_sql_mapping');$invalid++;continue;}
            }
            if(isset($new[$normal['id']]))$duplicates++;
            $new[$normal['id']]=$normal;
        }
    }
    if(!$new)throw new RuntimeException('Zero valid listings: preserve last good snapshot');
    if(count($new)<3 && !$fixture)throw new RuntimeException('Suspicious provider dataset size: snapshot preserved');
    $file=$base.'/storage/fixture_jobs.json';
    $old=null;$existing=$snapshot['rows']??[];
    if($fixture!==null){
        $old=is_file($file)?json_decode((string)file_get_contents($file),true):null;
        if(is_file($file)&&!is_array($old))throw new RuntimeException('Existing fixture cache corrupt: refusing overwrite');
        foreach (($old['jobs']??[]) as $job)if(is_array($job)&&isset($job['id']))$existing[$job['id']]=$job;
    }
    $updated=0;
    foreach($new as $id=>$job){
        if(isset($existing[$id])){
            $job['first_seen_at']=$existing[$id]['first_seen_at']??$job['first_seen_at'];
            if($provider==='himalayas')$job=HimalayasFeed::preserveClosed($existing[$id],$job);
            $updated++;
        }
        $existing[$id]=$job;
    }
    // Bounded detail reconciliation is separate from discovery. No absence implies closure.
    $statusChecked=0;$statusErrors=0;$retryAt=0;
    if($provider==='himalayas'&&$fixture===null){
        $detail=HimalayasFeed::refreshDetails($existing,static fn($url)=>ProviderHttp::request($url,1200000),time());
        $existing=$detail['rows'];$statusChecked=$detail['checked'];$statusErrors=$detail['errors'];$retryAt=$detail['retry_at'];
    }
    // Missing from a bounded feed does NOT imply closed. Retention is visibility-limited by 72h freshness.
    $now=time();
    if($fixture!==null)$existing=array_filter($existing,static function($j)use($now){
        return (strtotime($j['last_seen_at']??'')?:0)>$now-30*86400;
    });
    $summary=['provider'=>$provider,'success_at'=>gmdate('c'),'seen'=>count($new),
        'raw_fetched'=>$rawFetched,'invalid'=>$invalid,'duplicates'=>$duplicates,
        'raw_apply_link_failures'=>$rawApplyFailures,
        'updated'=>$updated,'from_fixture'=>$fixture!==null,
        'partial_provider_sample'=>$partial,
        'pagination_mode'=>$provider==='himalayas'?($fixture!==null?'historical_fixture':'opaque_cursor_bounded'):'bounded_recent_feed',
        'status_checks'=>$statusChecked,'status_errors'=>$statusErrors,'india_search_pages'=>$indiaPages,'qualifying_observation'=>false,'continuation_present'=>$sample['continuation_present']??null];
    if($fixture===null){
        $summary['sql_receipt']=$store->persist($provider,$snapshot,$existing,$summary+['private_sample'=>$sample??null,'private_retry_at'=>$retryAt,'private_rejects'=>$rejects->entries()],$now);
        $summary['observation_status']='withheld_until_scheduled_acceptance';
    }else{
        $oldStats=is_array($old['providers']??null)?$old['providers']:[];
        $oldStats[$provider]=$summary;
        $output=['synced_at'=>gmdate('c'),'providers'=>$oldStats,'jobs'=>array_values($existing)];
        $encoded=json_encode($output,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if(count($existing)>10000||strlen($encoded)>16000000)throw new RuntimeException('Fixture cache capacity exceeded');
        $temp=tempnam($base.'/storage','jobs-');
        if(!$temp)throw new RuntimeException('Cannot create fixture cache temp file');
        try{
            if(file_put_contents($temp,$encoded,LOCK_EX)===false)throw new RuntimeException('Cannot write fixture cache');
            chmod($temp,0600);
            if(!rename($temp,$file))throw new RuntimeException('Atomic fixture cache publish failed');
        }finally{if(is_file($temp))unlink($temp);}
    }
    echo json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $e){
    if($scheduled&&$snapshot['schedule']['due']){
        try{$store->recordFailure($provider,$snapshot,time(),$e instanceof ProviderRetryLater?$e->retryAt:0,$rejects?->entries()??[]);}catch(Throwable){fwrite(STDERR,"Failed-run receipt unavailable; inspect private runtime health\n");}
    }
    fwrite(STDERR,"Sync failed safely; no successful SQL generation claimed (".get_class($e).")\n");exit(1);
}finally{if($scheduled)$store->releaseSchedule($provider);flock($lock,LOCK_UN);fclose($lock);}
