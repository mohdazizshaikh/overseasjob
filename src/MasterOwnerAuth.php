<?php
declare(strict_types=1);
/** SQL-backed owner sessions. Account provisioning remains an explicit private operator action. */
final class MasterOwnerAuth
{
    public const TTL=1200;
    public function __construct(private PDO $pdo) {}
    public static function configured():bool {
        $name=getenv('OWNER_LOGIN_NAME');$secret=getenv('OWNER_RATE_SECRET');
        return getenv('OWNER_PANEL_ENABLED')==='1'&&is_string($name)&&preg_match('/^[A-Za-z0-9._-]{1,120}$/D',$name)===1&&is_string($secret)&&strlen($secret)>=32;
    }
    public static function tokenHash(string $token,string $credential,string $secret):string {
        if(!preg_match('/^[a-f0-9]{64}$/D',$token)||strlen($secret)<32||strlen($credential)<50)throw new InvalidArgumentException('Invalid session material');
        return hash_hmac('sha256','oj-owner-session-v1:'.$token,hash_hmac('sha256',$credential,$secret,true));
    }
    private function account(bool $lock=false):?array {
        $q=$this->pdo->prepare('SELECT id,password_hash,enabled FROM owner_accounts WHERE login_name=?'.($lock?' FOR UPDATE':''));$q->execute([(string)getenv('OWNER_LOGIN_NAME')]);$a=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $a?:null;
    }
    private static function usable(?array $a):bool {
        return $a!==null&&(int)$a['enabled']===1&&is_string($a['password_hash'])&&strlen($a['password_hash'])>=50&&password_get_info($a['password_hash'])['algo']!==null;
    }
    private function audit(string $event,string $owner,int $now):void {
        $q=$this->pdo->prepare("INSERT INTO operational_audit(event_code,actor_type,actor_ref,occurred_at) VALUES (?,'owner',?,?)");$q->execute([$event,'owner:'.$owner,gmdate('Y-m-d H:i:s',$now)]);
    }
    private function reserve(string $key,string $window,string $expires,int $limit):bool {
        $q=$this->pdo->prepare('INSERT INTO rate_limit_buckets(bucket_key,window_start,hits,expires_at) VALUES (?,?,0,?) ON DUPLICATE KEY UPDATE bucket_key=bucket_key');$q->execute([$key,$window,$expires]);
        $q=$this->pdo->prepare('SELECT hits FROM rate_limit_buckets WHERE bucket_key=? AND window_start=? FOR UPDATE');$q->execute([$key,$window]);$hits=(int)$q->fetchColumn();$q->closeCursor();
        if($hits>=$limit)return false;
        $q=$this->pdo->prepare('UPDATE rate_limit_buckets SET hits=hits+1 WHERE bucket_key=? AND window_start=?');$q->execute([$key,$window]);return true;
    }
    public function login(string $password,string $ip,int $now):array {
        if(!self::configured()||!filter_var($ip,FILTER_VALIDATE_IP)||strlen($password)>1024)return ['status'=>'denied'];
        $this->pdo->beginTransaction();
        try{
            // Lock the configured account before reserving attempts, including successful attempts.
            $a=$this->account(true);if(!self::usable($a)){$this->pdo->rollBack();return ['status'=>'denied'];}
            $secret=(string)getenv('OWNER_RATE_SECRET');$base='oj-owner-login-v1:'.$a['id'];$tick=intdiv($now,900)*900;
            $window=gmdate('Y-m-d H:i:s',$tick);$expiry=gmdate('Y-m-d H:i:s',$tick+900);
            if(!$this->reserve(hash_hmac('sha256',$base.':global',$secret),$window,$expiry,30)||!$this->reserve(hash_hmac('sha256',$base.':ip:'.inet_pton($ip),$secret),$window,$expiry,5)){$this->pdo->rollBack();return ['status'=>'limited'];}
            if(!password_verify($password,$a['password_hash'])){$this->pdo->commit();return ['status'=>'denied'];}
            $at=gmdate('Y-m-d H:i:s',$now);
            // Bound active sessions; preserve historical session rows until retention is approved.
            $q=$this->pdo->prepare('SELECT COUNT(*) FROM owner_sessions WHERE owner_id=? AND revoked_at IS NULL AND expires_at>?');$q->execute([$a['id'],$at]);$count=(int)$q->fetchColumn();$q->closeCursor();
            if($count>=10){$this->pdo->commit();return ['status'=>'limited'];}
            $token=bin2hex(random_bytes(32));$hash=self::tokenHash($token,$a['password_hash'],$secret);
            $q=$this->pdo->prepare('INSERT INTO owner_sessions(secret_hash,owner_id,issued_at,expires_at) VALUES (?,?,?,?)');$q->execute([$hash,$a['id'],$at,gmdate('Y-m-d H:i:s',$now+self::TTL)]);
            $this->audit('owner_session_login',(string)$a['id'],$now);$this->pdo->commit();return ['status'=>'ok','token'=>$token];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
    public function active(array $session,int $now):bool {
        if(!self::configured()||!is_string($token=$session['master_owner_token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
        $a=$this->account();if(!self::usable($a))return false;
        $at=gmdate('Y-m-d H:i:s',$now);$hash=self::tokenHash($token,$a['password_hash'],(string)getenv('OWNER_RATE_SECRET'));
        $q=$this->pdo->prepare('SELECT COUNT(*) FROM owner_sessions s JOIN owner_accounts a ON a.id=s.owner_id WHERE s.secret_hash=? AND s.owner_id=? AND s.issued_at<=? AND s.expires_at>? AND s.revoked_at IS NULL AND a.enabled=1 AND BINARY a.password_hash=BINARY ?');$q->execute([$hash,$a['id'],$at,$at,$a['password_hash']]);return (int)$q->fetchColumn()===1;
    }
    /** Acquire account and session row locks on the SAME connection as the privileged write.
     * A concurrent revoke/disable/credential rotation must serialize with that write. */
    public function assertForWrite(array $session,int $now):string {
        if(!$this->pdo->inTransaction()||!self::configured()||!is_string($token=$session['master_owner_token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new RuntimeException('Active SQL owner session required');
        $a=$this->account(true);if(!self::usable($a))throw new RuntimeException('Active SQL owner account required');
        $hash=self::tokenHash($token,$a['password_hash'],(string)getenv('OWNER_RATE_SECRET'));
        $q=$this->pdo->prepare('SELECT issued_at,expires_at,revoked_at FROM owner_sessions WHERE secret_hash=? AND owner_id=? FOR UPDATE');
        $q->execute([$hash,$a['id']]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        // In web requests use the clock AFTER waiting for locks, not the request start time.
        $at=gmdate('Y-m-d H:i:s',PHP_SAPI==='cli'?$now:time());
        if(!$row||$row['revoked_at']!==null||$row['issued_at']>$at||$row['expires_at']<=$at||!self::configured())throw new RuntimeException('Active SQL owner session required');
        return 'owner:'.$a['id'];
    }
    public function logout(array $session,int $now):void {
        if(!self::configured()||!is_string($token=$session['master_owner_token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$token))return;
        $this->pdo->beginTransaction();try{
            $a=$this->account(true);if(self::usable($a)){
                $hash=self::tokenHash($token,$a['password_hash'],(string)getenv('OWNER_RATE_SECRET'));
                $q=$this->pdo->prepare('UPDATE owner_sessions SET revoked_at=? WHERE secret_hash=? AND owner_id=? AND revoked_at IS NULL');$q->execute([gmdate('Y-m-d H:i:s',$now),$hash,$a['id']]);if($q->rowCount()===1)$this->audit('owner_session_logout',(string)$a['id'],$now);
            }
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
}
