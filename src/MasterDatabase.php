<?php
declare(strict_types=1);
require_once __DIR__.'/Jobs.php';
/** Private, explicit scratch-only master schema installer and held cache importer.
 * No public read switch, no live source calls, no consent or observation creation.
 */
final class MasterDatabase
{
    public const SCHEMA_HASH='4e3fb3f97b7b15534f6a7e24720605e2bd472bb2f0f3ee892d659ec226252a80';
    private static ?WeakMap $installed=null;
    public const TABLES=['owner_accounts','source_policies','employer_orgs','employer_users','employer_verification_requests','jobs','partner_tokens','job_publication_consents','job_status_audit','api_idempotency','sync_runs','job_reports','daily_job_aggregates','employer_credentials','owner_sessions','employer_privacy_requests','job_review_evidence','job_expiry_reminders','notification_outbox','source_observations','operational_controls','operational_audit','rate_limit_buckets'];
    public static function statements(string $sql):array {
        if(!hash_equals(self::SCHEMA_HASH,hash('sha256',$sql)))throw new RuntimeException('Master schema checksum mismatch');
        $clean=preg_replace('/^--[^\r\n]*$/m','',$sql);
        $parts=array_values(array_filter(array_map('trim',explode(';',$clean)),fn($s)=>$s!==''));
        if(count($parts)!==25)throw new RuntimeException('Master schema statement count mismatch');
        foreach(self::TABLES as $i=>$table)if(!str_starts_with($parts[$i+2],'CREATE TABLE '.$table.' ('))throw new RuntimeException('Unexpected DDL');
        return $parts;
    }
    public static function scratchName(string $name):bool {return preg_match('/^oj_scratch_[a-z0-9_]{1,48}$/D',$name)===1;}
    public static function supported(string $version):bool {
        if(stripos($version,'MariaDB')!==false){$version=preg_replace('/^5\.5\.5-/','',$version);return preg_match('/^(\d+\.\d+\.\d+)/',$version,$m)===1&&version_compare($m[1],'10.6.0','>=');}
        return preg_match('/^(\d+\.\d+\.\d+)/',$version,$m)===1&&version_compare($m[1],'8.0.16','>=');
    }
    public static function connectScratch():PDO {
        $db=(string)getenv('OJ_SCRATCH_DB');$host=(string)(getenv('OJ_SCRATCH_HOST')?:'localhost');$port=(string)(getenv('OJ_SCRATCH_PORT')?:'3306');
        if(getenv('OJ_SCRATCH_REHEARSAL')!=='1'||!self::scratchName($db))throw new RuntimeException('Explicit scratch authorization and oj_scratch_* database required');
        if(!in_array($host,['localhost','127.0.0.1'],true)||!ctype_digit($port)||(int)$port<1||(int)$port>65535)throw new RuntimeException('Local scratch host/port only');
        if(!extension_loaded('pdo_mysql'))throw new RuntimeException('PDO MySQL driver unavailable');
        $pdo=new PDO('mysql:host='.$host.';port='.$port.';dbname='.$db.';charset=utf8mb4',(string)getenv('OJ_SCRATCH_USER'),(string)getenv('OJ_SCRATCH_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
        if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$db||!self::supported((string)$pdo->query('SELECT VERSION()')->fetchColumn()))throw new RuntimeException('Database identity or engine version unsupported');
        $pdo->exec("SET SESSION time_zone='+00:00'");
        $pdo->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE'");
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS=1');
        // MariaDB exposes check_constraint_checks; MySQL enforces CHECK by version.
        if(stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false)$pdo->exec('SET SESSION check_constraint_checks=ON');
        return $pdo;
    }
    private static function locked(PDO $pdo,callable $work):mixed {
        $name=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        if(getenv('OJ_SCRATCH_REHEARSAL')!=='1'||!self::scratchName($name)||$name!==(string)getenv('OJ_SCRATCH_DB'))throw new RuntimeException('Scratch identity mismatch');
        $key='oj-master:'.substr(hash('sha256',$name),0,48);$s=$pdo->prepare('SELECT GET_LOCK(?,0)');$s->execute([$key]);
        if((int)$s->fetchColumn()!==1)throw new RuntimeException('Scratch lock busy');
        try{return $work();}finally{$s=$pdo->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$key]);}
    }
    private static function inventory(PDO $pdo):array {
        return $pdo->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function install(PDO $pdo,string $sql):array {
        $statements=self::statements($sql);
        return self::locked($pdo,function()use($pdo,$statements){
            if(self::inventory($pdo)!==[])throw new RuntimeException('Scratch database must be empty; never overwrite or retry partial DDL');
            foreach($statements as $statement)$pdo->exec($statement);
            self::assertEmptyMaster($pdo);
            self::$installed??=new WeakMap();self::$installed[$pdo]=true;
            return ['tables'=>count(self::TABLES),'schema_sha256'=>self::SCHEMA_HASH,'native_scratch_only'=>true];
        });
    }
    private static function assertEmptyMaster(PDO $pdo):void {
        $rows=self::inventory($pdo);$names=array_column($rows,'TABLE_NAME');$expected=self::TABLES;sort($expected);sort($names);
        if($names!==$expected)throw new RuntimeException('Exact master table inventory required');
        foreach($rows as $row)if($row['TABLE_TYPE']!=='BASE TABLE'||strtolower((string)$row['ENGINE'])!=='innodb')throw new RuntimeException('Unexpected table engine/type');
        foreach(self::TABLES as $t)if((int)$pdo->query('SELECT COUNT(*) FROM `'.$t.'`')->fetchColumn()!==0)throw new RuntimeException('Only an empty scratch master schema is accepted');
    }
    private static function utc(mixed $s,int $now):string {
        if(!is_string($s)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$s)||Jobs::utc($s)!==$s||strtotime($s)>$now)throw new RuntimeException('Invalid or future cache chronology');
        return str_replace(['T','Z'],[' ',''],$s);
    }
    private static function txt(mixed $s,int $max,bool $required=false):?string {
        if($s===null&&!$required)return null;
        if(!is_string($s)||strlen($s)>$max||!preg_match('//u',$s)||preg_match('/[\x00-\x1f\x7f]/',$s)||($required&&trim($s)===''))throw new RuntimeException('Cache field exceeds lossless mapping bounds');
        return $s;
    }
    public static function plan(string $raw,int $now):array {
        if(strlen($raw)>16000000)throw new RuntimeException('Cache too large');
        $d=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(!is_array($d)||!is_array($d['jobs']??null)||!array_is_list($d['jobs'])||count($d['jobs'])>10000||!is_array($d['providers']??null))throw new RuntimeException('Invalid legacy cache shape');
        $jobs=[];$ids=[];
        foreach($d['jobs'] as $j){
            if(!is_array($j)||($j['origin']??null)!=='provider')throw new RuntimeException('Only provider-cache rows accepted');
            $p=$j['provider']??null;
            if(!in_array($p,['jobicy','himalayas'],true)||($d['providers'][$p]['from_fixture']??null)!==false)throw new RuntimeException('Provider provenance missing or fixture cache');
            $id=self::txt($j['provider_job_id']??null,300,true);
            $route='provider:'.$p.':'.($p==='himalayas'?hash('sha256',$id):$id);
            if(($j['id']??null)!==$route||isset($ids[$route]))throw new RuntimeException('Conflicting legacy identity');$ids[$route]=true;
            $title=self::txt($j['title']??null,250,true);$company=self::txt($j['company_name']??null,255);
            $source=self::txt($j['source_url']??null,1800,true);$apply=self::txt($j['apply_url']??null,1800,true);
            if(!Jobs::safeUrl($source,$p==='jobicy'?'jobicy.com':'himalayas.app')||!Jobs::safeUrl($apply)||($p==='jobicy'&&$source!==$apply))throw new RuntimeException('Invalid original source/application link');
            $first=self::utc($j['first_seen_at']??null,$now);$last=self::utc($j['last_seen_at']??null,$now);
            if($last<$first)throw new RuntimeException('Reversed cache chronology');
            // No legacy verification, eligibility, salary, permissions or freshness asserted in live columns.
            // Entire parsed legacy record retained for private reconciliation, and raw snapshot hash recorded.
            $metadata=json_encode(['migration_only'=>true,'legacy_record'=>$j],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $jobs[]=['provider'=>$p,'id'=>$id,'title'=>$title,'company'=>$company,'source'=>$source,'apply'=>$apply,'first'=>$first,'last'=>$last,'metadata'=>$metadata,'hash'=>hash('sha256',$metadata)];
        }
        return ['snapshot_sha256'=>hash('sha256',$raw),'jobs'=>$jobs];
    }
    public static function importHeld(PDO $pdo,string $raw,int $now):array {
        if(self::$installed===null||!isset(self::$installed[$pdo]))throw new RuntimeException('Install exact master in same fresh scratch session first');
        $plan=self::plan($raw,$now);$at=gmdate('Y-m-d H:i:s',$now);
        return self::locked($pdo,function()use($pdo,$plan,$at){
            self::assertEmptyMaster($pdo);
            $pdo->beginTransaction();
            try{
                $policy=$pdo->prepare('INSERT INTO source_policies (slug,policy_url,apply_field,created_at,updated_at,enabled,emergency_hold) VALUES (?,?,?,?,?,0,1)');
                $job=$pdo->prepare("INSERT INTO jobs (origin,source_policy_id,provider_job_id,title,company_name,source_url,apply_url,first_seen_at,last_seen_at,created_at,updated_at,source_metadata_json,content_hash,display_status,availability,trust_hold) VALUES ('provider',?,?,?,?,?,?,?,?,?,?,?,?,'held','unknown',1)");
                $sources=[];
                foreach($plan['jobs'] as $j){
                    $p=$j['provider'];if(!isset($sources[$p])){$policy->execute([$p,$p==='jobicy'?'https://jobicy.com/jobs-rss-feed':'https://himalayas.app/terms',$p==='jobicy'?'url':'applicationLink',$at,$at]);$sources[$p]=$pdo->lastInsertId();}
                    $job->execute([$sources[$p],$j['id'],$j['title'],$j['company'],$j['source'],$j['apply'],$j['first'],$j['last'],$at,$at,$j['metadata'],$j['hash']]);
                }
                $audit=$pdo->prepare("INSERT INTO operational_audit(event_code,actor_type,detail_json,occurred_at) VALUES ('legacy_cache_scratch_import','cron',?,?)");
                $audit->execute([json_encode(['snapshot_sha256'=>$plan['snapshot_sha256'],'held_count'=>count($plan['jobs']),'scratch_only'=>true],JSON_THROW_ON_ERROR),$at]);
                $pdo->commit();return ['held_count'=>count($plan['jobs']),'snapshot_sha256'=>$plan['snapshot_sha256'],'native_scratch_only'=>true];
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        });
    }
}
