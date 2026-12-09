<?php
declare(strict_types=1);
require_once __DIR__.'/Jobs.php';
require_once __DIR__.'/LegacyReportReceipt.php';
require_once __DIR__.'/MasterOwnerAuth.php';
/** Private provider-report workflow. No source activation, network, or automatic publication. */
final class MasterModeration
{
    private const TYPES=['scam'=>'scam','wrong_eligibility'=>'wrong_eligibility','broken_apply'=>'broken_link','expired'=>'closed','other'=>'other'];
    public function __construct(private PDO $pdo,private string $storage) {}
    public static function route(string $provider,string $pid):string {
        if($provider==='jobicy'&&preg_match('/^[A-Za-z0-9._-]{1,150}$/D',$pid))return 'provider:jobicy:'.$pid;
        if($provider==='himalayas'&&$pid!==''&&strlen($pid)<=300)return 'provider:himalayas:'.hash('sha256',$pid);
        throw new RuntimeException('Unsupported provider identity');
    }
    public static function reason(string $reason):string {return self::TYPES[$reason]??throw new InvalidArgumentException('Select a valid reason');}
    private static function clean(string $s,int $max):string {
        if(!preg_match('//u',$s)||strlen($s)>$max*4)throw new InvalidArgumentException('Invalid report text');
        $s=Jobs::text($s,$max);if(!preg_match('//u',$s))throw new InvalidArgumentException('Invalid report text');return $s;
    }
    private function tx(callable $f):mixed {
        $this->pdo->beginTransaction();try{$r=$f();$this->pdo->commit();return $r;}catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    private function job(string $route):array {
        if(!preg_match('/^provider:(jobicy|himalayas):([A-Za-z0-9._-]{1,150})$/D',$route,$m)||($m[1]==='himalayas'&&!preg_match('/^[a-f0-9]{64}$/D',$m[2])))throw new InvalidArgumentException('Known provider listing required');
        $expr=$m[1]==='himalayas'?'SHA2(j.provider_job_id,256)':'j.provider_job_id';
        $q=$this->pdo->prepare("SELECT j.*,p.slug FROM jobs j JOIN source_policies p ON p.id=j.source_policy_id WHERE j.origin='provider' AND p.slug=? AND BINARY $expr=BINARY ? LIMIT 2 FOR UPDATE");$q->execute([$m[1],$m[2]]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        if(count($rows)!==1||self::route($rows[0]['slug'],$rows[0]['provider_job_id'])!==$route)throw new InvalidArgumentException('Unknown provider listing');return $rows[0];
    }
    private function bucket(string $key,string $window,string $expiry,int $limit):void {
        $q=$this->pdo->prepare('INSERT INTO rate_limit_buckets(bucket_key,window_start,hits,expires_at) VALUES (?,?,0,?) ON DUPLICATE KEY UPDATE bucket_key=bucket_key');$q->execute([$key,$window,$expiry]);
        $q=$this->pdo->prepare('SELECT hits FROM rate_limit_buckets WHERE bucket_key=? AND window_start=? FOR UPDATE');$q->execute([$key,$window]);$hits=(int)$q->fetchColumn();$q->closeCursor();
        if($hits>=$limit)throw new RuntimeException('Report rate limit reached');
        $q=$this->pdo->prepare('UPDATE rate_limit_buckets SET hits=hits+1 WHERE bucket_key=? AND window_start=?');$q->execute([$key,$window]);
    }
    public function submit(string $route,string $reason,string $details,?string $ip,?string $secret,int $now):string {
        $type=self::reason($reason);$text=self::clean($details,600);
        if(!is_string($ip)||!filter_var($ip,FILTER_VALIDATE_IP)||!is_string($secret)||strlen($secret)<32)throw new RuntimeException('Private report rate limit unavailable');
        $window=gmdate('Y-m-d H:00:00',$now);$expiry=gmdate('Y-m-d H:00:00',$now+3600);$at=gmdate('Y-m-d H:i:s',$now);
        return $this->tx(function()use($route,$type,$text,$ip,$secret,$window,$expiry,$at){
            // A global, nonrotating lock row serializes queue capacity across hours and releases.
            $global=hash('sha256','overseasjob:provider-report:capacity:v1');
            $q=$this->pdo->prepare("INSERT INTO rate_limit_buckets(bucket_key,window_start,hits,expires_at) VALUES (?,'2000-01-01 00:00:00',0,'9999-12-31 00:00:00') ON DUPLICATE KEY UPDATE bucket_key=bucket_key");$q->execute([$global]);
            $q=$this->pdo->prepare("SELECT hits FROM rate_limit_buckets WHERE bucket_key=? AND window_start='2000-01-01 00:00:00' FOR UPDATE");$q->execute([$global]);$q->closeCursor();
            $this->bucket(hash('sha256','overseasjob:provider-report:hour:v1'),$window,$expiry,120);
            $this->bucket(hash_hmac('sha256','overseasjob:provider-report:client:v1:'.inet_pton($ip),$secret),$window,$expiry,6);
            if((int)$this->pdo->query("SELECT COUNT(*) FROM job_reports WHERE status IN ('new','triage')")->fetchColumn()>=200||(int)$this->pdo->query('SELECT COUNT(*) FROM job_reports')->fetchColumn()>=2000)throw new RuntimeException('Review queue capacity reached');
            $job=$this->job($route);
            $q=$this->pdo->prepare("INSERT INTO job_reports(job_id,report_type,detail_sanitized,status,created_at) VALUES (?,?,?,'new',?)");$q->execute([$job['id'],$type,$text===''?null:$text,$at]);$reportId=$this->pdo->lastInsertId();
            // Only already-expired rate buckets; never delete jobs, complaints or audit history.
            $q=$this->pdo->prepare('DELETE FROM rate_limit_buckets WHERE expires_at<=? ORDER BY expires_at,bucket_key,window_start LIMIT 200');$q->execute([$at]);
            return 'sql-report-'.$reportId;
        });
    }
    public function legacyReportsReconciled(?string $hash,array $original):bool {
        $rows=$this->pdo->query("SELECT detail_json FROM operational_audit WHERE event_code='legacy_master_import' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
        if(!$rows)return $original===[];
        if(count($rows)!==1)return false;
        $receipt=json_decode($rows[0],true,64,JSON_THROW_ON_ERROR);
        $expected=LegacyReportReceipt::mapping($receipt,$hash,$original);
        if(!$expected)return true;
        $q=$this->pdo->prepare("SELECT r.*,p.slug,j.provider_job_id FROM job_reports r JOIN jobs j ON j.id=r.job_id JOIN source_policies p ON p.id=j.source_policy_id WHERE j.origin='provider' AND r.id IN (".implode(',',array_fill(0,count($expected),'?')).")");
        $q->execute(array_map('strval',array_keys($expected)));$actual=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        if(count($actual)!==count($expected))return false;
        foreach($actual as $r)if(!isset($expected[$r['id']])||!LegacyReportReceipt::matches($expected[$r['id']],$r,self::route($r['slug'],$r['provider_job_id'])))return false;
        return true;
    }
    public function pending():array {
        $q=$this->pdo->query("SELECT r.*,p.slug,j.provider_job_id FROM job_reports r JOIN jobs j ON j.id=r.job_id JOIN source_policies p ON p.id=j.source_policy_id WHERE j.origin='provider' AND r.status IN ('new','triage') ORDER BY r.id LIMIT 201");$rows=$q->fetchAll(PDO::FETCH_ASSOC);if(count($rows)>200)throw new RuntimeException('Report capacity exceeded');
        return array_map(static fn($r)=>['id'=>'sql-report-'.$r['id'],'job_id'=>self::route($r['slug'],$r['provider_job_id']),'reason'=>$r['report_type'],'details'=>$r['detail_sanitized']??'','at'=>$r['created_at'],'state'=>'pending_review'],$rows);
    }
    public function holds():array {
        $q=$this->pdo->query("SELECT j.provider_job_id,p.slug,j.review_reason_code FROM jobs j JOIN source_policies p ON p.id=j.source_policy_id WHERE j.origin='provider' AND j.trust_hold=1 ORDER BY j.id LIMIT 20001");$rows=$q->fetchAll(PDO::FETCH_ASSOC);if(count($rows)>20000)throw new RuntimeException('Hold inventory capacity exceeded');$out=[];
        foreach($rows as $r)$out[self::route($r['slug'],$r['provider_job_id'])]=['reason'=>$r['review_reason_code']??'existing_trust_hold'];return $out;
    }
    private function actor(?array $session,int $now):string {
        if($session===null&&PHP_SAPI==='cli')return 'cli_operator';
        if($session===null)throw new RuntimeException('SQL owner session required');
        return (new MasterOwnerAuth($this->pdo))->assertForWrite($session,$now);
    }
    private function audit(array $job,string $target,string $code,string $note,string $at,string $actor,?string $report=null):void {
        $q=$this->pdo->prepare("INSERT INTO job_status_audit(job_id,from_status,to_status,actor_type,actor_ref,reason_code,occurred_at) VALUES (?,?,?,'admin',?,?,?)");$q->execute([$job['id'],$job['availability'].':'.$job['display_status'],$job['availability'].':'.$target,$actor,$code,$at]);
        $q=$this->pdo->prepare("INSERT INTO operational_audit(event_code,actor_type,actor_ref,detail_json,occurred_at) VALUES (?,'owner',?,?,?)");$q->execute([$code,$actor,json_encode(['job_id'=>(string)$job['id'],'report_id'=>$report,'review_note_sha256'=>hash('sha256',$note)],JSON_THROW_ON_ERROR),$at]);
    }
    public function decide(string $id,string $decision,string $note,int $now,?array $session=null):void {
        if(!preg_match('/^sql-report-([1-9][0-9]{0,19})$/D',$id,$m)||!in_array($decision,['quarantine','resolve','dismiss'],true)||($note=self::clean($note,280))==='')throw new InvalidArgumentException('Valid report and review reason required');$at=gmdate('Y-m-d H:i:s',$now);
        $this->tx(function()use($m,$decision,$note,$at,$session,$now){
            $actor=$this->actor($session,$now);
            $q=$this->pdo->prepare("SELECT r.status,j.*,p.slug FROM job_reports r JOIN jobs j ON j.id=r.job_id JOIN source_policies p ON p.id=j.source_policy_id WHERE r.id=? AND j.origin='provider' FOR UPDATE");$q->execute([$m[1]]);$job=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();if(!$job||!in_array($job['status'],['new','triage'],true))throw new RuntimeException('Pending provider report required');
            $target=$job['display_status'];
            if($decision==='quarantine'){
                $target='held';
                // Set reason before trust_hold, since MySQL evaluates single-table assignments left-to-right.
                $q=$this->pdo->prepare("UPDATE jobs SET review_reason_code=CASE WHEN trust_hold=0 THEN 'report_quarantine' ELSE review_reason_code END,trust_hold=1,display_status='held',revision=revision+1,updated_at=? WHERE id=?");$q->execute([$at,$job['id']]);
            }
            $q=$this->pdo->prepare('UPDATE job_reports SET status=?,resolved_at=? WHERE id=?');$q->execute([$decision==='dismiss'?'dismissed':'resolved',$at,$m[1]]);
            $this->audit($job,$target,'report_'.$decision,$note,$at,$actor,$m[1]);
            if($this->actor($session,$now)!==$actor)throw new RuntimeException('Owner authorization changed');
        });
    }
    public function reopen(string $route,string $note,int $now,?array $session=null):void {
        if(($note=self::clean($note,280))==='')throw new InvalidArgumentException('Review reason required');$at=gmdate('Y-m-d H:i:s',$now);
        $this->tx(function()use($route,$note,$at,$session,$now){
            $actor=$this->actor($session,$now);
            $job=$this->job($route);if((int)$job['trust_hold']!==1||$job['review_reason_code']!=='report_quarantine'||isset(Reports::legacyQuarantine($this->storage)[$route]))throw new RuntimeException('Independent or legacy hold requires separate reconciliation');
            $q=$this->pdo->prepare("SELECT COUNT(*) FROM job_reports WHERE job_id=? AND status IN ('new','triage')");$q->execute([$job['id']]);if((int)$q->fetchColumn()>0)throw new RuntimeException('Pending safety reports must be reviewed first');$q->closeCursor();
            $target=(int)$job['renewal_hold']===1?'held':'hidden';$q=$this->pdo->prepare('UPDATE jobs SET trust_hold=0,display_status=?,review_reason_code=NULL,revision=revision+1,updated_at=? WHERE id=?');$q->execute([$target,$at,$job['id']]);$this->audit($job,$target,'report_hold_released',$note,$at,$actor);
            if($this->actor($session,$now)!==$actor)throw new RuntimeException('Owner authorization changed');
        });
    }
}
