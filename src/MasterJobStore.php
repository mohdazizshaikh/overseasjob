<?php
declare(strict_types=1);
require_once __DIR__.'/Jobs.php';
require_once __DIR__.'/SourcePermissionGate.php';
require_once __DIR__.'/Reports.php';
require_once __DIR__.'/IngestionSchedule.php';
require_once __DIR__.'/IngestionRejects.php';

/** Provider-only canonical SQL runtime. No DDL, permission creation or source calls. */
final class MasterJobStore
{
    private const LIMIT=10000;
    private function __construct(private PDO $pdo,private string $root) {}
    public static function enabled():bool {return getenv('OJ_JOB_STORE')==='master';}
    public static function connect(string $root):self {
        $db=(string)getenv('OJ_MASTER_DB');$host=(string)(getenv('OJ_MASTER_HOST')?:'localhost');
        if(!self::enabled()||!preg_match('/^(?:[a-z0-9_]{1,32}_)?oj_master(?:_[a-z0-9_]{1,20})?$/D',$db)||!in_array($host,['localhost','127.0.0.1'],true))
            throw new RuntimeException('Dedicated master database configuration required');
        require_once __DIR__.'/MasterDatabase.php';
        $pdo=new PDO('mysql:host='.$host.';dbname='.$db.';charset=utf8mb4',(string)getenv('OJ_MASTER_USER'),(string)getenv('OJ_MASTER_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
        if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$db||!MasterDatabase::supported((string)$pdo->query('SELECT VERSION()')->fetchColumn()))throw new RuntimeException('Master database identity or engine invalid');
        $pdo->exec("SET SESSION time_zone='+00:00'");
        $pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE'");
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS=1');
        if(stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false)$pdo->exec('SET SESSION check_constraint_checks=ON');
        return new self($pdo,$root);
    }
    public function importLegacy(array $raw,string $expected,int $now):array {
        require_once __DIR__.'/MasterLegacyImport.php';return MasterLegacyImport::apply($this->pdo,$raw,$expected,$now);
    }
    public function ownerAuth():MasterOwnerAuth {
        require_once __DIR__.'/MasterOwnerAuth.php';return new MasterOwnerAuth($this->pdo);
    }
    public function moderation():MasterModeration {
        require_once __DIR__.'/MasterModeration.php';return new MasterModeration($this->pdo,$this->root.'/storage');
    }
    private static function json(mixed $value):string {return json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
    private static function digest(mixed $value):string {return hash('sha256',self::json($value));}
    /** Existing operator approval must bind exactly to SQL policy, never create rights here. */
    public static function proof(string $root,string $provider,int $now):array {
        $config=json_decode((string)file_get_contents($root.'/config/provider_policy.json'),true,16,JSON_THROW_ON_ERROR);
        $p=$config[$provider]??null;
        if(!is_array($p)||!SourcePermissionGate::publicDisplayAllowed($root,$provider,$config,SourcePermissionGate::runtimeFlags(),$now))throw new RuntimeException('Source approval absent');
        $file=$root.'/storage/provider_rights/'.$provider.'.json';$hash=hash_file('sha256',$file);
        if(!is_string($hash))throw new RuntimeException('Source evidence unavailable');
        ksort($p);
        return ['version'=>self::digest($p),'evidence'=>'sha256:'.$hash,'url'=>$p['terms_url'],'date'=>$p['checked_at']];
    }
    private function policy(string $provider,int $now,bool $lock=false):array {
        $proof=self::proof($this->root,$provider,$now);
        $q=$this->pdo->prepare('SELECT * FROM source_policies WHERE slug=?'.($lock?' FOR UPDATE':''));$q->execute([$provider]);$p=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$p||(int)$p['enabled']!==1||(int)$p['emergency_hold']!==0||(int)$p['requires_attribution']!==1||(int)$p['allow_jobposting_schema']!==0||(int)$p['allow_resyndication']!==0||$p['apply_field']!==($provider==='jobicy'?'url':'applicationLink')||$p['policy_url']!==$proof['url']||substr((string)$p['terms_reviewed_at'],0,10)!==$proof['date']||strtotime((string)$p['terms_reviewed_at'].' UTC')>$now||$p['policy_version']!==$proof['version']||$p['terms_evidence_ref']!==$proof['evidence'])throw new RuntimeException('SQL source policy not independently bound to current approval');
        return $p;
    }
    private function holds():array {
        $file=$this->root.'/storage/quarantine.json';if(is_link($file)||(is_file($file)&&filesize($file)>1000000))throw new RuntimeException('Unsafe legacy quarantine');
        return Reports::legacyQuarantine($this->root.'/storage');
    }
    private function rawRows(array $p,bool $lock=false):array {
        $q=$this->pdo->prepare("SELECT * FROM jobs WHERE origin='provider' AND source_policy_id=? ORDER BY id LIMIT 10001".($lock?' FOR UPDATE':''));$q->execute([$p['id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>self::LIMIT)throw new RuntimeException('Master source capacity exceeded');return $rows;
    }
    public function snapshot(string $provider,int $now):array {
        $p=$this->policy($provider,$now);$raw=$this->rawRows($p);$rows=[];
        foreach($raw as $r){
            $meta=json_decode((string)$r['source_metadata_json'],true,32,JSON_THROW_ON_ERROR);$j=$meta['normalized']??null;
            if(!is_array($j))continue; // held legacy migrations remain held in SQL
            $id='provider:'.$provider.':'.($provider==='himalayas'?hash('sha256',$r['provider_job_id']):$r['provider_job_id']);
            if(($j['id']??null)!==$id||($j['provider_job_id']??null)!==$r['provider_job_id'])throw new RuntimeException('Stored provider identity mismatch');
            foreach(['availability','display_status'] as $k)$j[$k]=$r[$k];
            foreach(['first_seen_at','last_seen_at','last_verified_at'] as $k)$j[$k]=$r[$k]===null?null:str_replace(' ','T',$r[$k]).'Z';
            foreach(['trust_hold','renewal_hold'] as $k)$j[$k]=(bool)$r[$k];
            $rows[$id]=$j;
        }
        return ['policy_hash'=>self::digest($p),'rows_hash'=>self::digest($raw),'rows'=>$rows,'started_at'=>$now];
    }
    private function latestReceipt(array $p,bool $success=false):?array {
        $q=$this->pdo->prepare("SELECT id,completed_at,outcome,cursor_checkpoint FROM sync_runs WHERE source_policy_id=? AND completed_at IS NOT NULL".($success?" AND outcome IN ('completed','partial')":"")." ORDER BY id DESC LIMIT 1");
        $q->execute([$p['id']]);$r=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $r?:null;
    }
    private function leaseKey(string $provider):string {
        IngestionSchedule::interval($provider);return 'oj-ingest:'.substr(hash('sha256',(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn().':'.$provider),0,48);
    }
    public function releaseSchedule(string $provider):void {
        $q=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$this->leaseKey($provider)]);$q->closeCursor();
    }
    private function assertLease(string $provider):void {
        $q=$this->pdo->prepare('SELECT IS_USED_LOCK(?)=CONNECTION_ID()');$q->execute([$this->leaseKey($provider)]);$held=(int)$q->fetchColumn()===1;$q->closeCursor();
        if(!$held)throw new RuntimeException('Scheduler lease lost');
    }
    /** Nonblocking cross-process and cross-release lock, held through the outbound run. */
    public function scheduledSnapshot(string $provider,int $now):array {
        $q=$this->pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$this->leaseKey($provider)]);$ok=(int)$q->fetchColumn()===1;$q->closeCursor();
        if(!$ok)throw new RuntimeException('Concurrent database sync blocked');
        try{
            $p=$this->policy($provider,$now);$snapshot=$this->snapshot($provider,$now);
            if(self::digest($p)!==$snapshot['policy_hash'])throw new RuntimeException('Policy changed during scheduling');
            $latest=$this->latestReceipt($p);$snapshot['receipt_id']=(string)($latest['id']??'');
            $snapshot['schedule']=IngestionSchedule::plan($provider,$latest,$this->latestReceipt($p,true),$snapshot['policy_hash'],$now);
            return $snapshot;
        }catch(Throwable $e){$this->releaseSchedule($provider);throw $e;}
    }
    /** Rejected records are held as private digest-only audit evidence, never fake job rows. */
    private function auditRejects(string $provider,string $run,array $entries,string $at):void {
        if(!$entries)return;
        $q=$this->pdo->prepare("INSERT INTO operational_audit(event_code,actor_type,actor_ref,detail_json,occurred_at) VALUES ('provider_record_quarantine','cron',?,?,?)");
        $q->execute([$provider,self::json(['sync_run_id'=>$run,'count'=>count($entries),'records'=>$entries]),$at]);
    }
    /** Failed attempts cannot advance the last committed continuation or qualify as observation. */
    public function recordFailure(string $provider,array $snapshot,int $now,int $retryAt,array $rejects=[]):void {
        $rejects=IngestionRejects::validate($rejects);
        $this->assertLease($provider);$this->pdo->beginTransaction();
        try{
            $p=$this->policy($provider,$now,true);
            if(self::digest($p)!==$snapshot['policy_hash']||(string)($this->latestReceipt($p)['id']??'')!==$snapshot['receipt_id'])throw new RuntimeException('Scheduler receipt changed');
            $q=$this->pdo->prepare("INSERT INTO sync_runs(source_policy_id,started_at,completed_at,outcome,cursor_checkpoint,error_code,policy_generation) VALUES (?,?,?,'failed',?,'provider_run_failed',?)");
            $q->execute([$p['id'],gmdate('Y-m-d H:i:s',$snapshot['started_at']),gmdate('Y-m-d H:i:s',$now),IngestionSchedule::failure($retryAt),$p['hold_generation']]);
            $this->auditRejects($provider,$this->pdo->lastInsertId(),$rejects,gmdate('Y-m-d H:i:s',$now));$this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private static function date(mixed $v,int $now,bool $future=false):?string {
        if($v===null)return null;
        if(!is_string($v)||!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$v)||Jobs::utc($v)!==$v||(!$future&&strtotime($v)>$now))throw new RuntimeException('Invalid provider chronology');
        return str_replace(['T','Z'],[' ',''],$v);
    }
    /** Strict mapping, exposed for deterministic tests. No provider text treated as HTML. */
    public static function mapped(string $provider,array $j,int $now):array {
        $pid=$j['provider_job_id']??null;$title=$j['title']??null;$source=$j['source_url']??null;$apply=$j['apply_url']??null;
        if(!in_array($provider,['jobicy','himalayas'],true)||($j['provider']??null)!==$provider||($j['origin']??null)!=='provider'||($j['from_fixture']??null)!==false||($j['migration_only']??false)!==false||!is_string($pid)||strlen($pid)>300||$pid===''||preg_match('/[\x00-\x20\x7f]/',$pid)||($provider==='jobicy'&&!preg_match('/^[A-Za-z0-9._-]{1,150}$/D',$pid))||($j['id']??null)!=='provider:'.$provider.':'.($provider==='himalayas'?hash('sha256',$pid):$pid)||!is_string($title)||trim($title)===''||strlen($title)>250||!Jobs::safeUrl($source,$provider==='jobicy'?'jobicy.com':'himalayas.app')||!Jobs::safeUrl($apply)||strlen($source)>1800||strlen($apply)>1800||($provider==='jobicy'&&$source!==$apply))throw new RuntimeException('Invalid normalized provider row');
        if(($j['source_policy_id']??null)!=='provider_'.$provider.'_source_link_only')throw new RuntimeException('Source policy identity mismatch');
        $rights=$j['rights']??[];if(($rights['attribution_required']??null)!==true||($rights['allow_jobposting_schema']??null)!==false||($rights['allow_resyndication']??null)!==false)throw new RuntimeException('Provider rights mismatch');
        $first=self::date($j['first_seen_at']??null,$now);$last=self::date($j['last_seen_at']??null,$now);$verified=self::date($j['last_verified_at']??null,$now);
        if(!$first||!$last||!$verified||$last<$first||$verified<$first)throw new RuntimeException('Missing or reversed observation dates');
        $state=$j['availability']??null;if(!in_array($state,['active','closed','stale','unknown'],true))throw new RuntimeException('Invalid availability');
        $display=$j['display_status']??null;if(!in_array($display,['visible','hidden','held'],true))throw new RuntimeException('Invalid display status');
        $expiry=self::date($j['valid_through']??null,$now,true);
        if($provider==='himalayas'&&$expiry===null)throw new RuntimeException('Himalayas expiry required');
        $tz=in_array($j['time_zone_eligibility']??null,['allowed','not_allowed'],true)?$j['time_zone_eligibility']:'unknown';
        $geo=($j['location_eligibility']??null)==='not_allowed'||$tz==='not_allowed'||($j['eligible_from_in']??null)==='not_allowed'?'not_allowed':'unknown';
        $salary=['salary_min'=>null,'salary_max'=>null,'salary_currency'=>null,'salary_period'=>null];
        if(Jobs::salaryLabel($j)!==null){
            $valid=true;foreach(['salary_min','salary_max'] as $k){$n=$j[$k]??null;if($n!==null&&(!is_numeric($n)||abs((float)$n-round((float)$n,2))>0.0000001))$valid=false;}
            if($valid)foreach($salary as $k=>$v)$salary[$k]=$j[$k]??null;
        }
        $mode=$j['work_mode']??'unknown';$country=Countries::alpha2($j['work_country']??null);
        if(!in_array($mode,['remote','onsite','hybrid','unknown'],true)||(in_array($mode,['onsite','hybrid'],true)&&$country===null))throw new RuntimeException('Invalid work location');
        return ['provider_job_id'=>$pid,'title'=>$title,'company_name'=>Jobs::text($j['company_name']??'',255)?:null,'description_sanitized'=>Jobs::text($j['description']??'',300),'work_mode'=>$mode,'work_country'=>$country,'employer_country'=>Countries::alpha2($j['employer_country']??null),'india_eligibility_state'=>$geo,'timezone_eligibility_state'=>$tz,'eligibility_evidence_json'=>self::json($j['eligibility_evidence']??[]),'source_url'=>$source,'apply_url'=>$apply,'source_published_at'=>$provider==='himalayas'?null:self::date($j['source_published_at']??null,$now),'source_updated_at'=>$provider==='himalayas'?self::date($j['source_updated_at']??null,$now):null,'first_seen_at'=>$first,'last_seen_at'=>$last,'last_verified_at'=>$verified,'valid_through'=>$expiry,'availability'=>$state,'display_status'=>Jobs::visible($j,$now)?'visible':($display==='held'?'held':'hidden')]+$salary;
    }
    /** Full generation commit: jobs, status audit and sync-run receipt or none. */
    public function persist(string $provider,array $snapshot,array $rows,array $summary,int $now):array {
        if(count($rows)>self::LIMIT||strlen(self::json($rows))>16000000||($summary['from_fixture']??null)!==false||($summary['provider']??null)!==$provider)throw new RuntimeException('Invalid SQL generation');
        $started=$snapshot['started_at']??null;if(!is_int($started)||$started>$now||$started<$now-600)throw new RuntimeException('Expired generation');
        $checkpoint=null;
        if(isset($snapshot['schedule'])){
            $this->assertLease($provider);
            if(!$snapshot['schedule']['due'])throw new RuntimeException('Scheduler cooldown active');
            $checkpoint=IngestionSchedule::success($provider,$snapshot['schedule'],$summary['private_sample']??null,$snapshot['policy_hash'],(int)($summary['private_retry_at']??0));
        }
        $rejects=IngestionRejects::validate($summary['private_rejects']??[]);
        if(count($rejects)!==($summary['invalid']??0))throw new RuntimeException('Reject count mismatch');
        $key=self::digest([$provider,$snapshot['policy_hash'],$snapshot['rows_hash'],$started,$rows,$checkpoint,$rejects]);
        $at=gmdate('Y-m-d H:i:s',$now);$holds=$this->holds();
        $this->pdo->beginTransaction();
        try{
            $p=$this->policy($provider,$now,true);$raw=$this->rawRows($p,true);
            $q=$this->pdo->prepare('SELECT id FROM sync_runs WHERE run_key=? AND source_policy_id=?');$q->execute([$key,$p['id']]);$replay=$q->fetchColumn();$q->closeCursor();
            if($replay!==false){$this->pdo->commit();return ['run_id'=>(int)$replay,'replay'=>true];}
            if(self::digest($p)!==$snapshot['policy_hash']||self::digest($raw)!==$snapshot['rows_hash'])throw new RuntimeException('Master generation conflict');
            if(isset($snapshot['schedule'])&&(string)($this->latestReceipt($p)['id']??'')!==$snapshot['receipt_id'])throw new RuntimeException('Scheduler receipt changed');
            $old=array_column($raw,null,'provider_job_id');$inserted=0;$updated=0;
            foreach($rows as $id=>$j){
                if(!is_array($j)||($j['id']??null)!==$id)throw new RuntimeException('Invalid generation identity');
                if(($snapshot['rows'][$id]??null)===$j)continue;
                $f=self::mapped($provider,$j,$now);$prev=$old[$f['provider_job_id']]??null;
                $trust=(int)($prev['trust_hold']??0)||(bool)($j['trust_hold']??false)||isset($holds[$id]);$renewal=(int)($prev['renewal_hold']??0)||(bool)($j['renewal_hold']??false);
                if($prev){$f['first_seen_at']=$prev['first_seen_at'];if($f['last_seen_at']<$prev['last_seen_at']||$f['last_verified_at']<($prev['last_verified_at']??''))throw new RuntimeException('Observation regression');}
                if(($prev['availability']??null)==='closed')$f['availability']='closed';
                if($trust||$renewal)$f['display_status']='held';elseif($f['availability']!=='active')$f['display_status']='hidden';
                $f['trust_hold']=(int)$trust;$f['renewal_hold']=(int)$renewal;
                $f['closed_at']=$f['availability']==='closed'?($prev['closed_at']??$at):null;
                $meta=['fixture_only'=>false,'migration_only'=>false,'policy_generation'=>(string)$p['hold_generation'],'policy_version'=>$p['policy_version'],'normalized'=>$j];
                if($prev){
                    $previous=$prev['source_metadata_json']===null?[]:json_decode((string)$prev['source_metadata_json'],true,64,JSON_THROW_ON_ERROR);
                    foreach(['migration_snapshot_sha256','legacy_record_sha256'] as $field)if(isset($previous[$field])){
                        if(!is_string($previous[$field])||!preg_match('/^[a-f0-9]{64}$/D',$previous[$field]))throw new RuntimeException('Invalid migration provenance');
                        $meta[$field]=$previous[$field];
                    }
                }
                $f['source_metadata_json']=self::json($meta);
                $f['content_hash']=self::digest(array_diff_key($f,array_flip(['first_seen_at','last_seen_at','last_verified_at','source_metadata_json','eligibility_evidence_json'])));
                $f['updated_at']=$at;
                if($prev){
                    $f['revision']=(int)$prev['revision']+($prev['content_hash']!==$f['content_hash']?1:0);
                    $sql='UPDATE jobs SET '.implode(',',array_map(static fn($k)=>'`'.$k.'`=?',array_keys($f))).' WHERE id=?';$q=$this->pdo->prepare($sql);$q->execute([...array_values($f),$prev['id']]);$jobId=$prev['id'];$updated++;
                }else{
                    $f+=['origin'=>'provider','source_policy_id'=>$p['id'],'created_at'=>$at];
                    $sql='INSERT INTO jobs (`'.implode('`,`',array_keys($f)).'`) VALUES ('.implode(',',array_fill(0,count($f),'?')).')';$q=$this->pdo->prepare($sql);$q->execute(array_values($f));$jobId=$this->pdo->lastInsertId();$inserted++;
                }
                if(!$prev||$prev['availability']!==$f['availability']||$prev['display_status']!==$f['display_status']){
                    $q=$this->pdo->prepare("INSERT INTO job_status_audit(job_id,from_status,to_status,actor_type,reason_code,occurred_at) VALUES (?,?,?,'cron','provider_generation',?)");$q->execute([$jobId,$prev?$prev['availability'].':'.$prev['display_status']:null,$f['availability'].':'.$f['display_status'],$at]);
                }
            }
            if(count($raw)+$inserted>self::LIMIT)throw new RuntimeException('Master source capacity exceeded');
            if(self::digest($this->policy($provider,time(),true))!==$snapshot['policy_hash'])throw new RuntimeException('Source approval changed before commit');
            $q=$this->pdo->prepare("INSERT INTO sync_runs(source_policy_id,started_at,completed_at,outcome,fetched_count,inserted_count,updated_count,run_key,policy_generation,cursor_checkpoint) VALUES (?,?,?,'partial',?,?,?,?,?,?)");$q->execute([$p['id'],gmdate('Y-m-d H:i:s',$started),$at,(int)($summary['raw_fetched']??0),$inserted,$updated,$key,$p['hold_generation'],$checkpoint]);
            $run=$this->pdo->lastInsertId();$this->auditRejects($provider,$run,$rejects,$at);$this->pdo->commit();return ['run_id'=>(int)$run,'inserted'=>$inserted,'updated'=>$updated,'replay'=>false];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function catalogue(array $permitted,int $now):array {
        require_once __DIR__.'/Catalogue.php';$policies=[];
        foreach($permitted as $provider=>$allowed)if($allowed===true)$policies[$provider]=$this->policy($provider,$now);
        if(!$policies)return [];
        $q=$this->pdo->prepare(Catalogue::MASTER_QUERY);$q->execute([gmdate('Y-m-d H:i:s',$now-Jobs::MAX_AGE_SECONDS),gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now)]);
        $holds=$this->holds();$rows=[];$count=0;
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            if(++$count>self::LIMIT)throw new RuntimeException('Catalogue capacity exceeded');
            $p=$policies[$r['provider']]??null;if(!$p)continue;
            $meta=json_decode((string)$r['source_metadata_json'],true,32,JSON_THROW_ON_ERROR);
            if(($meta['policy_generation']??null)!==(string)$p['hold_generation']||($meta['policy_version']??null)!==$p['policy_version'])continue;
            $j=Catalogue::projectMasterRow($r,$permitted,$now);if(!$j||isset($holds[$j['id']]))continue;
            if(isset($rows[$j['id']]))throw new RuntimeException('Duplicate master route');$rows[$j['id']]=$j;
        }
        $q->closeCursor();foreach($policies as $provider=>$p)if(self::digest($p)!==self::digest($this->policy($provider,time())))throw new RuntimeException('Source approval changed during read');
        return Catalogue::ordered(array_values($rows));
    }
}
