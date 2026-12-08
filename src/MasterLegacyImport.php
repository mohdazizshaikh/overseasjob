<?php
declare(strict_types=1);
require_once __DIR__.'/MasterDatabase.php';
require_once __DIR__.'/MasterModeration.php';

/** One-time offline import into an empty canonical master. Original snapshots stay private and unchanged. */
final class MasterLegacyImport
{
    private const FILES=['jobs.json'=>16000000,'reports.json'=>300000,'quarantine.json'=>1000000];
    public static function read(string $dir):array {
        if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)throw new RuntimeException('Private snapshot directory required');
        $raw=[];
        foreach(self::FILES as $name=>$limit){
            $path=$dir.'/'.$name;
            if(!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0)throw new RuntimeException('Explicit private snapshot files required');
            $s=file_get_contents($path,false,null,0,$limit+1);
            if(!is_string($s)||strlen($s)>$limit)throw new RuntimeException('Snapshot exceeds size bound');$raw[$name]=$s;
        }
        return $raw;
    }
    private static function date(mixed $v,int $now):string {
        if(!is_string($v)||($d=Jobs::utc($v))===null||strtotime($d)>$now)throw new RuntimeException('Invalid legacy report chronology');
        return str_replace(['T','Z'],[' ',''],$d);
    }
    public static function plan(array $raw,int $now):array {
        if(array_diff_key(self::FILES,$raw)||array_diff_key($raw,self::FILES))throw new RuntimeException('Complete snapshot set required');
        $hashes=[];foreach(self::FILES as $name=>$limit){if(!is_string($raw[$name])||strlen($raw[$name])>$limit)throw new RuntimeException('Invalid snapshot size');$hashes[$name]=hash('sha256',$raw[$name]);}
        $plan=MasterDatabase::plan($raw['jobs.json'],$now);$jobs=[];
        foreach($plan['jobs'] as $j){
            $meta=json_decode($j['metadata'],true,64,JSON_THROW_ON_ERROR);$record=$meta['legacy_record'];
            if(($record['from_fixture']??false)!==false||($record['fixture_only']??false)!==false)throw new RuntimeException('Fixture row cannot be imported');
            $route=MasterModeration::route($j['provider'],$j['id']);if($route!==$record['id'])throw new RuntimeException('Invalid legacy route');
            $meta['migration_snapshot_sha256']=$hashes['jobs.json'];$meta['legacy_record_sha256']=$j['hash'];
            $j['metadata']=json_encode($meta,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$j['hash']=hash('sha256',$j['metadata']);$jobs[$route]=$j;
        }
        $reports=json_decode($raw['reports.json'],true,64,JSON_THROW_ON_ERROR);
        $holds=json_decode($raw['quarantine.json'],true,64,JSON_THROW_ON_ERROR);
        if(!is_array($reports)||!array_is_list($reports)||count($reports)>200||!is_array($holds)||($holds!==[]&&array_is_list($holds))||count($holds)>10000)throw new RuntimeException('Invalid legacy moderation snapshot');
        $mapped=[];
        foreach($reports as $r){
            if(!is_array($r)||!is_string($id=$r['id']??null)||!preg_match('/^report-[a-f0-9]{20}$/D',$id)||isset($mapped[$id])||!is_string($route=$r['job_id']??null)||!isset($jobs[$route])||!is_string($r['reason']??null))throw new RuntimeException('Unmatched or duplicate legacy report');
            $state=match($r['state']??null){'pending_review'=>'new','quarantined','resolved'=>'resolved','dismissed'=>'dismissed',default=>throw new RuntimeException('Unknown legacy report state')};
            $at=self::date($r['at']??null,$now);$resolved=$state==='new'?null:self::date($r['reviewed_at']??null,$now);
            if(($resolved!==null&&$resolved<$at)||($state==='new'&&isset($r['reviewed_at'])))throw new RuntimeException('Conflicting report chronology');
            $detail=$r['details']??'';if(!is_string($detail)||strlen($detail)>2400||!preg_match('//u',$detail))throw new RuntimeException('Invalid legacy report detail');
            // Do not silently truncate historical complaints. Original text remains in the private source snapshot.
            $clean=Jobs::text($detail,2400);if(strlen($clean)>1500||!preg_match('//u',$clean)||preg_match('/[\x00-\x1f\x7f]/',$clean))throw new RuntimeException('Legacy report needs private manual reconciliation');
            $mapped[$id]=['route'=>$route,'type'=>MasterModeration::reason($r['reason']),'detail'=>$clean,'state'=>$state,'at'=>$at,'resolved'=>$resolved,'legacy_state'=>$r['state']];
        }
        foreach($holds as $route=>$h){
            if(!isset($jobs[$route])||!is_array($h)||!is_string($id=$h['report_id']??null)||!isset($mapped[$id])||$mapped[$id]['route']!==$route||$mapped[$id]['legacy_state']!=='quarantined')throw new RuntimeException('Unmatched legacy quarantine; no hold dropped');
            if(self::date($h['held_at']??null,$now)<$mapped[$id]['resolved'])throw new RuntimeException('Invalid legacy hold chronology');
        }
        if(!$jobs)throw new RuntimeException('No legacy provider rows to import');
        return ['fingerprint'=>hash('sha256',implode(':',$hashes)),'hashes'=>$hashes,'jobs'=>$jobs,'reports'=>$mapped,'holds'=>$holds];
    }
    public static function summary(array $p):array {
        return ['fingerprint'=>$p['fingerprint'],'hashes'=>$p['hashes'],'held_jobs'=>count($p['jobs']),'reports'=>count($p['reports']),'legacy_holds'=>count($p['holds'])];
    }
    public static function apply(PDO $pdo,array $raw,string $expected,int $now):array {
        if(PHP_SAPI!=='cli'||getenv('OJ_LEGACY_IMPORT')!=='1'||getenv('OJ_JOB_STORE')!=='master'||getenv('SOURCE_LIVE_SYNC_ENABLED')!=='0'||getenv('RELEASE_READY')!=='0')throw new RuntimeException('Explicit offline migration mode required');
        $db=$pdo->query('SELECT DATABASE()')->fetchColumn();
        if($db!==getenv('OJ_MASTER_DB')||!is_string($db)||!preg_match('/^(?:[a-z0-9_]{1,32}_)?oj_master(?:_[a-z0-9_]{1,20})?$/D',$db))throw new RuntimeException('Dedicated master identity required');
        $p=self::plan($raw,$now);$summary=self::summary($p);if(!hash_equals($p['fingerprint'],$expected))throw new RuntimeException('Snapshot fingerprint differs from reviewed plan');
        $key='oj-legacy:'.substr(hash('sha256',$db),0,48);$q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$key]);$locked=(int)$q->fetchColumn()===1;$q->closeCursor();if(!$locked)throw new RuntimeException('Migration already running');
        try{
            $inventory=$pdo->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
            $names=array_column($inventory,'TABLE_NAME');$tables=MasterDatabase::TABLES;sort($names);sort($tables);if($names!==$tables)throw new RuntimeException('Exact master schema required');
            foreach($inventory as $row)if($row['TABLE_TYPE']!=='BASE TABLE'||strtolower((string)$row['ENGINE'])!=='innodb')throw new RuntimeException('Master must use InnoDB');
            $pdo->beginTransaction();
            $old=$pdo->query("SELECT detail_json FROM operational_audit WHERE event_code='legacy_master_import' ORDER BY id LIMIT 2 FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
            if($old){
                $receipt=json_decode($old[0],true,64,JSON_THROW_ON_ERROR);
                if(count($old)!==1||($receipt['fingerprint']??null)!==$expected)throw new RuntimeException('Different or ambiguous previous migration');
                $pdo->commit();return $summary+['replay'=>true,'historical_receipt_only'=>true];
            }
            foreach($tables as $t)if((int)$pdo->query('SELECT COUNT(*) FROM `'.$t.'`')->fetchColumn()!==0)throw new RuntimeException('Migration requires empty master database');
            $at=gmdate('Y-m-d H:i:s',$now);$sources=[];$jobIds=[];$reportIds=[];
            $policy=$pdo->prepare('INSERT INTO source_policies(slug,policy_url,apply_field,created_at,updated_at,enabled,emergency_hold) VALUES (?,?,?,?,?,0,1)');
            $job=$pdo->prepare("INSERT INTO jobs(origin,source_policy_id,provider_job_id,title,company_name,source_url,apply_url,first_seen_at,last_seen_at,created_at,updated_at,source_metadata_json,content_hash,review_reason_code,display_status,availability,trust_hold) VALUES ('provider',?,?,?,?,?,?,?,?,?,?,?,?,?,'held','unknown',1)");
            $audit=$pdo->prepare("INSERT INTO job_status_audit(job_id,from_status,to_status,actor_type,reason_code,occurred_at) VALUES (?,NULL,'unknown:held','admin',?,?)");
            foreach($p['jobs'] as $route=>$j){
                $provider=$j['provider'];if(!isset($sources[$provider])){$policy->execute([$provider,$provider==='jobicy'?'https://jobicy.com/jobs-rss-feed':'https://himalayas.app/terms',$provider==='jobicy'?'url':'applicationLink',$at,$at]);$sources[$provider]=$pdo->lastInsertId();}
                $reason=isset($p['holds'][$route])?'legacy_quarantine':'legacy_import';
                $job->execute([$sources[$provider],$j['id'],$j['title'],$j['company'],$j['source'],$j['apply'],$j['first'],$j['last'],$at,$at,$j['metadata'],$j['hash'],$reason]);$jobIds[$route]=$pdo->lastInsertId();$audit->execute([$jobIds[$route],$reason,$at]);
            }
            $report=$pdo->prepare('INSERT INTO job_reports(job_id,report_type,detail_sanitized,status,created_at,resolved_at) VALUES (?,?,?,?,?,?)');
            foreach($p['reports'] as $id=>$r){$report->execute([$jobIds[$r['route']],$r['type'],$r['detail']===''?null:$r['detail'],$r['state'],$r['at'],$r['resolved']]);$reportIds[$id]=$pdo->lastInsertId();}
            $q=$pdo->prepare("INSERT INTO operational_audit(event_code,actor_type,actor_ref,detail_json,occurred_at) VALUES ('legacy_master_import','owner','offline_migration',?,?)");
            $q->execute([json_encode($summary+['report_ids'=>$reportIds],JSON_THROW_ON_ERROR),$at]);$pdo->commit();return $summary+['replay'=>false,'historical_receipt_only'=>false];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$key]);$q->closeCursor();}
    }
}
