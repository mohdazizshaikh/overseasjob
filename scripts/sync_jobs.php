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
try {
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
        $sample=HimalayasFeed::sample(static fn($url)=>ProviderHttp::fetchJson($url,1200000));
        $targeted=HimalayasFeed::indiaSample(static fn($url)=>ProviderHttp::fetchJson($url,1200000));
        $indiaPages=count($targeted);
        $payloads=array_merge($sample['pages'],$targeted);$partial=true;
    }
    $new=[];$invalid=0;$duplicates=0;$rawFetched=0;$rawApplyFailures=0;
    foreach ($payloads as $data){
        if(!is_array($data['jobs']??null))throw new RuntimeException('Provider response lacks jobs');
        foreach($data['jobs'] as $job){
            $rawFetched++;
            if(!is_array($job)){$invalid++;continue;}
            $safeRawApply=$provider==='jobicy'
                ?Jobs::safeUrl($job['url']??null,'jobicy.com')
                :Jobs::safeUrl($job['applicationLink']??null);
            if($safeRawApply===null)$rawApplyFailures++;
            $normal=$provider==='jobicy'?Jobs::fromJobicy($job):($fixture!==null?Jobs::fromHimalayas($job):HimalayasFeed::normalize($job,time()));
            if(!$normal){$invalid++;continue;}
            $normal['from_fixture']=$fixture!==null;
            if(isset($new[$normal['id']]))$duplicates++;
            $new[$normal['id']]=$normal;
        }
    }
    if(!$new)throw new RuntimeException('Zero valid listings: preserve last good snapshot');
    if(count($new)<3 && !$fixture)throw new RuntimeException('Suspicious provider dataset size: snapshot preserved');
    $file=$base.'/storage/'.($fixture!==null?'fixture_jobs.json':'jobs.json');
    $old=is_file($file)?json_decode((string)file_get_contents($file),true):null;
    if(is_file($file)&&!is_array($old))throw new RuntimeException('Existing cache corrupt: refusing overwrite');
    $existing=[];
    foreach (($old['jobs']??[]) as $job)if(is_array($job)&&isset($job['id']))$existing[$job['id']]=$job;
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
    $statusChecked=0;$statusErrors=0;
    if($provider==='himalayas'&&$fixture===null){
        $detail=HimalayasFeed::refreshDetails($existing,static fn($url)=>ProviderHttp::request($url,1200000),time());
        $existing=$detail['rows'];$statusChecked=$detail['checked'];$statusErrors=$detail['errors'];
    }
    // Missing from a bounded feed does NOT imply closed. Retention is visibility-limited by 72h freshness.
    $now=time();
    $existing=array_filter($existing,static function($j)use($now){
        return (strtotime($j['last_seen_at']??'')?:0)>$now-30*86400;
    });
    $summary=['provider'=>$provider,'success_at'=>gmdate('c'),'seen'=>count($new),
        'raw_fetched'=>$rawFetched,'invalid'=>$invalid,'duplicates'=>$duplicates,
        'raw_apply_link_failures'=>$rawApplyFailures,
        'updated'=>$updated,'from_fixture'=>$fixture!==null,
        'partial_provider_sample'=>$partial,
        'pagination_mode'=>$provider==='himalayas'?($fixture!==null?'historical_fixture':'opaque_cursor_bounded'):'bounded_recent_feed',
        'status_checks'=>$statusChecked,'status_errors'=>$statusErrors,'india_search_pages'=>$indiaPages,'qualifying_observation'=>$provider==='jobicy'&&$fixture===null,'continuation_present'=>$sample['continuation_present']??null];
    $oldStats=is_array($old['providers']??null)?$old['providers']:[];
    $oldStats[$provider]=$summary;
    $output=['synced_at'=>gmdate('c'),'providers'=>$oldStats,'jobs'=>array_values($existing)];
    if($fixture===null){
        $current=json_decode((string)file_get_contents($base.'/config/provider_policy.json'),true);
        if(!SourcePermissionGate::publicDisplayAllowed($base,$provider,is_array($current)?$current:[],SourcePermissionGate::runtimeFlags(),time()))
            throw new RuntimeException('Source approval withdrawn before publication');
    }
    $encoded=json_encode($output,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    if(count($existing)>10000||strlen($encoded)>16000000)throw new RuntimeException('Cache capacity exceeded');
    $temp=tempnam($base.'/storage','jobs-');
    if(!$temp)throw new RuntimeException('Cannot create cache temp file');
    if(file_put_contents($temp,$encoded,LOCK_EX)===false)throw new RuntimeException('Cannot write cache');
    chmod($temp,0600);
    if(!rename($temp,$file))throw new RuntimeException('Atomic cache publish failed');
    if($fixture===null&&$provider==='jobicy'){
        // Record only an actually completed *live* sync, never fixture data or retroactive days.
        // The schema makes local log shape auditable; it is not external source authentication.
        $coverage=SourceCoverage::newLiveObservation($provider,$new,$invalid,$partial,
            (string)($policy['checked_at']??''),time());
        $written=file_put_contents($base.'/storage/coverage.ndjson',
            json_encode($coverage,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n",
            FILE_APPEND|LOCK_EX);
        if($written===false)throw new RuntimeException('Published cache, but audit coverage log could not be written; source evidence incomplete');
        $summary['coverage_logged_v2']=true;
        // Role evidence is recorded ONLY after an authorised live source sync.
        // Offline fixtures can never add any retrospective observation dates.
        $roles=RoleCoverage::newLiveObservation($provider,array_values($new),
            $rawFetched,$invalid,$duplicates,$rawApplyFailures,$partial,!$partial,
            (string)($policy['checked_at']??''),time());
        $roleWritten=file_put_contents($base.'/storage/role_coverage.ndjson',
            json_encode($roles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n",
            FILE_APPEND|LOCK_EX);
        if($roleWritten===false)throw new RuntimeException('Published cache, but role-cohort log unavailable; release evidence incomplete');
        $summary['role_coverage_logged_v1']=true;
    } elseif($fixture===null){
        // Current bounded JSON sample is not a qualifying SQL/cron observation.
        $summary['observation_status']='withheld_until_sql_runtime_and_scheduled_acceptance';
    }
    echo json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
} catch(Throwable $e){fwrite(STDERR,"Sync failed safely: ".$e->getMessage()."\n");exit(1);}finally{flock($lock,LOCK_UN);fclose($lock);}
