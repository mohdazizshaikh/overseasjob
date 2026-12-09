<?php
declare(strict_types=1);
/** Included only by disposable GitHub Actions mysql-pilot-integration. No source calls. */
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('OJ_MYSQL_INTEGRATION')!=='1'||!isset($pdo)||$pdo->query('SELECT DATABASE()')->fetchColumn()!=='oj_test')throw new RuntimeException('Disposable CI database required');
require_once dirname(__DIR__).'/src/MasterDatabase.php';
require_once dirname(__DIR__).'/src/MasterJobStore.php';
require_once dirname(__DIR__).'/src/HimalayasFeed.php';
$pdo->exec('CREATE DATABASE oj_master_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$masterPdo=new PDO('mysql:host=127.0.0.1;dbname=oj_master_ci;charset=utf8mb4',(string)getenv('PARTNER_DB_USER'),(string)getenv('PARTNER_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach(MasterDatabase::statements((string)file_get_contents(dirname(__DIR__).'/database/master/overseasjob_core_v15.sql')) as $statement)$masterPdo->exec($statement);
checkDb((int)$masterPdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB'")->fetchColumn()===23,'Exact v1.5 master schema installed in separate disposable MySQL');
foreach(['OJ_JOB_STORE'=>'master','OJ_MASTER_DB'=>'oj_master_ci','OJ_MASTER_HOST'=>'127.0.0.1','OJ_MASTER_USER'=>(string)getenv('PARTNER_DB_USER'),'OJ_MASTER_PASSWORD'=>(string)getenv('PARTNER_DB_PASSWORD'),'SOURCE_LIVE_SYNC_ENABLED'=>'1','SOURCE_HIMALAYAS_RIGHTS_REVIEWED'=>'1'] as $k=>$v)putenv($k.'='.$v);
$root=sys_get_temp_dir().'/oj-master-native-'.bin2hex(random_bytes(8));mkdir($root,0700);mkdir($root.'/config',0700);mkdir($root.'/storage',0700);mkdir($root.'/storage/provider_rights',0700);
try{
    $now=time();$day=gmdate('Y-m-d',$now);$at=gmdate('Y-m-d H:i:s',$now);
    $policy=['enabled'=>true,'checked_at'=>$day,'terms_url'=>'https://himalayas.app/terms','canonical_source_required'=>true,'allow_resyndication'=>false,'allow_jobposting_schema'=>false];
    file_put_contents($root.'/config/provider_policy.json',json_encode(['himalayas'=>$policy],JSON_THROW_ON_ERROR));
    $approval=$root.'/storage/provider_rights/himalayas.json';file_put_contents($approval,json_encode(['schema_version'=>1,'provider'=>'himalayas','reviewed_at'=>$day,'terms_url'=>$policy['terms_url'],'reviewer_role'=>'owner','scope'=>'source_linked_listing_only','approved_for_single_source_display'=>true,'review_notes'=>'Synthetic isolated CI test approval only, no legal permission or live source use.'],JSON_THROW_ON_ERROR));chmod($approval,0600);
    $proof=MasterJobStore::proof($root,'himalayas',$now);
    $q=$masterPdo->prepare("INSERT INTO source_policies(slug,policy_url,terms_reviewed_at,enabled,apply_field,created_at,updated_at,policy_version,terms_evidence_ref,emergency_hold) VALUES ('himalayas',?,?,1,'applicationLink',?,?,?,?,0)");$q->execute([$proof['url'],$at,$at,$at,$proof['version'],$proof['evidence']]);
    $store=MasterJobStore::connect($root);$permitted=['himalayas'=>true];$summary=['provider'=>'himalayas','from_fixture'=>false,'raw_fetched'=>1];
    $raw=['title'=>'Synthetic SQL role','guid'=>'https://himalayas.app/companies/sample/jobs/sql-role','applicationLink'=>'https://example.com/apply?a=1','companyName'=>'Synthetic','locationRestrictions'=>[],'timezoneRestrictions'=>[],'pubDate'=>$now-60,'expiryDate'=>$now+3600];
    $job=HimalayasFeed::normalize($raw,$now);$id=$job['id'];$snapshot=$store->snapshot('himalayas',$now);$rows=[$id=>$job];
    $receipt=$store->persist('himalayas',$snapshot,$rows,$summary,$now);
    checkDb($receipt['inserted']===1&&(int)$masterPdo->query('SELECT COUNT(*) FROM sync_runs')->fetchColumn()===1,'SQL job and sync receipt committed together');
    $public=$store->catalogue($permitted,$now);checkDb(count($public)===1&&$public[0]['id']===$id&&$public[0]['apply_url']===$raw['applicationLink'],'Actual master catalogue preserves source identity and Apply');
    checkDb($store->persist('himalayas',$snapshot,$rows,$summary,$now)['replay']===true&&(int)$masterPdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'Exact generation replay idempotent');
    $snapshot=$store->snapshot('himalayas',$now);$second=HimalayasFeed::normalize(array_replace($raw,['guid'=>'https://himalayas.app/companies/sample/jobs/second']),$now);$bad=array_replace($second,['id'=>'bad']);
    try{$store->persist('himalayas',$snapshot,[$second['id']=>$second,'bad'=>$bad],$summary,$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed&&(int)$masterPdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1&&(int)$masterPdo->query('SELECT COUNT(*) FROM sync_runs')->fetchColumn()===1,'Invalid later row rolls back earlier write and receipt');
    $masterPdo->exec('UPDATE jobs SET revision=revision+1');
    try{$store->persist('himalayas',$snapshot,[$second['id']=>$second],$summary,$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Stale snapshot rejected after concurrent mutation');
    $snapshot=$store->snapshot('himalayas',$now);$closed=HimalayasFeed::reconcile($snapshot['rows'][$id],['status'=>410,'body'=>''],$now);
    $store->persist('himalayas',$snapshot,[$id=>$closed],$summary,$now);
    checkDb($store->catalogue($permitted,$now)===[]&&$masterPdo->query('SELECT availability FROM jobs')->fetchColumn()==='closed','410 closure removes SQL catalogue row');
    checkDb((int)$masterPdo->query("SELECT COUNT(*) FROM job_status_audit WHERE to_status='closed:hidden'")->fetchColumn()===1,'Closure transition audited');
    $snapshot=$store->snapshot('himalayas',$now);$store->persist('himalayas',$snapshot,[$id=>$job],$summary,$now);
    checkDb($store->catalogue($permitted,$now)===[],'Stale browse cannot resurrect SQL closed row');
    $snapshot=$store->snapshot('himalayas',$now);$store->persist('himalayas',$snapshot,[$second['id']=>$second],$summary,$now);
    file_put_contents($root.'/storage/quarantine.json',json_encode([$second['id']=>['held'=>true]],JSON_THROW_ON_ERROR));
    checkDb($store->catalogue($permitted,$now)===[],'Legacy moderation hold still suppresses SQL catalogue');unlink($root.'/storage/quarantine.json');
    // Actual Reports facade selects SQL, and owner decisions share the job transaction.
    $moderation=$store->moderation();$client='192.0.2.1';$secret=str_repeat('s',40);
    $beforeReport=$store->snapshot('himalayas',$now);
    $rid=$moderation->submit($second['id'],'broken_apply','Synthetic broken link',$client,$secret,$now);
    checkDb(str_starts_with($rid,'sql-report-')&&count(Reports::read($root.'/storage'))===1&&!is_file($root.'/storage/reports.json'),'Canonical SQL report is visible through actual facade without JSON fallback');
    checkDb($masterPdo->query('SELECT report_type FROM job_reports')->fetchColumn()==='broken_link','Legacy form reason maps to canonical SQL enum');
    checkDb(count($store->catalogue($permitted,$now))===1,'Anonymous report alone cannot take down a listing');
    try{$moderation->submit('provider:jobicy:unknown','scam','Synthetic',$client,$secret,$now);$failed=false;}catch(InvalidArgumentException){$failed=true;}
    checkDb($failed&&(int)$masterPdo->query('SELECT COUNT(*) FROM job_reports')->fetchColumn()===1,'Unknown job report fails without orphan row');
    $moderation->decide($rid,'quarantine','Synthetic owner review',$now);
    checkDb($store->catalogue($permitted,$now)===[]&&isset(Reports::quarantine($root.'/storage')[$second['id']])&&$masterPdo->query('SELECT status FROM job_reports')->fetchColumn()==='resolved','Owner quarantine atomically resolves report and hides SQL listing');
    checkDb((int)$masterPdo->query("SELECT COUNT(*) FROM job_status_audit WHERE reason_code='report_quarantine'")->fetchColumn()===1&&(int)$masterPdo->query("SELECT COUNT(*) FROM operational_audit WHERE event_code='report_quarantine'")->fetchColumn()===1,'Native moderation has linked status and operational audit');
    try{$moderation->decide($rid,'dismiss','Duplicate decision',$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Repeated report decision rejected');
    try{$store->persist('himalayas',$beforeReport,[$second['id']=>$second],$summary,$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Stale ingestion snapshot cannot undo concurrent moderation hold');
    $fresh=$store->snapshot('himalayas',$now);$store->persist('himalayas',$fresh,[$second['id']=>$second],$summary,$now);
    checkDb($store->catalogue($permitted,$now)===[],'Fresh provider sync cannot clear trust hold');
    $newReport=$moderation->submit($second['id'],'scam','Synthetic second report',$client,$secret,$now);
    try{$moderation->reopen($second['id'],'Attempt with pending report',$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Pending safety report prevents release');
    $moderation->decide($newReport,'dismiss','Synthetic false positive',$now);
    file_put_contents($root.'/storage/quarantine.json',json_encode([$second['id']=>['held'=>true]],JSON_THROW_ON_ERROR));
    try{$moderation->reopen($second['id'],'Legacy hold exists',$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Native release cannot clear an independent legacy hold');unlink($root.'/storage/quarantine.json');
    $moderation->reopen($second['id'],'Synthetic review complete',$now);
    checkDb($store->catalogue($permitted,$now)===[]&&!isset($moderation->holds()[$second['id']]),'Hold release does not republish without fresh provider validation');
    for($i=0;$i<4;$i++)$moderation->submit($second['id'],'other','Synthetic rate fixture',$client,$secret,$now);
    try{$moderation->submit($second['id'],'other','Seventh request',$client,$secret,$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed&&(int)$masterPdo->query('SELECT COUNT(*) FROM job_reports')->fetchColumn()===6,'SQL rate bucket rejects seventh request and failed orphan did not consume quota');
    checkDb((int)$masterPdo->query('SELECT COUNT(*) FROM source_observations')->fetchColumn()===0,'Moderation does not create qualifying source observation');
    // Digest-only quarantine is committed with the successful generation or not at all.
    $rejects=new IngestionRejects();$rejects->add(['title'=>'SYNTHETIC_PRIVATE_PAYLOAD'],'invalid_normalized');
    $rejectSummary=$summary+['invalid'=>1,'private_rejects'=>$rejects->entries()];
    $snap=$store->snapshot('himalayas',$now);$beforeAudit=(int)$masterPdo->query("SELECT COUNT(*) FROM operational_audit WHERE event_code='provider_record_quarantine'")->fetchColumn();
    $rc=$store->persist('himalayas',$snap,$snap['rows'],$rejectSummary,$now);
    $audit=json_decode($masterPdo->query("SELECT detail_json FROM operational_audit WHERE event_code='provider_record_quarantine' ORDER BY id DESC LIMIT 1")->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
    checkDb((int)$audit['sync_run_id']===$rc['run_id']&&$audit['records']===$rejects->entries()&&!str_contains(json_encode($audit),'SYNTHETIC_PRIVATE_PAYLOAD'),'Malformed provider record digest linked to committed receipt without raw payload');
    checkDb($store->persist('himalayas',$snap,$snap['rows'],$rejectSummary,$now)['replay']===true&&(int)$masterPdo->query("SELECT COUNT(*) FROM operational_audit WHERE event_code='provider_record_quarantine'")->fetchColumn()===$beforeAudit+1,'Quarantine receipt replay cannot duplicate evidence');
    $snap=$store->snapshot('himalayas',$now);
    try{$store->persist('himalayas',$snap,['bad'=>['id'=>'bad']],$rejectSummary,$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed&&(int)$masterPdo->query("SELECT COUNT(*) FROM operational_audit WHERE event_code='provider_record_quarantine'")->fetchColumn()===$beforeAudit+1,'Invalid generation cannot commit quarantine separately from receipt');
    try{$store->persist('himalayas',$snap,$snap['rows'],$summary+['invalid'=>2,'private_rejects'=>$rejects->entries()],$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Malformed-record counter must match private rejection evidence');
    // Expired rate entries only; current buckets and the global queue lock are retained.
    $expired=hash('sha256','expired-native-fixture');$current=hash('sha256','current-native-fixture');
    $bucket=$masterPdo->prepare('INSERT INTO rate_limit_buckets(bucket_key,window_start,hits,expires_at) VALUES (?,?,1,?)');
    $bucket->execute([$expired,'2001-01-01 00:00:00','2001-01-01 01:00:00']);
    $bucket->execute([$current,$at,gmdate('Y-m-d H:i:s',$now+3600)]);
    $moderation->submit($second['id'],'other','Synthetic cleanup trigger','192.0.2.2',$secret,$now);
    $q=$masterPdo->prepare('SELECT COUNT(*) FROM rate_limit_buckets WHERE bucket_key=?');$q->execute([$expired]);$removed=(int)$q->fetchColumn()===0;$q->execute([$current]);$kept=(int)$q->fetchColumn()===1;
    checkDb($removed&&$kept&&(int)$masterPdo->query('SELECT COUNT(*) FROM job_reports')->fetchColumn()===7,'Expired rate bucket cleanup preserves current buckets and reports');
    // Scheduler tests use a synthetic advancing clock and a second native DB connection.
    $tick=$now+86400;$scheduled=$store->scheduledSnapshot('himalayas',$tick);
    checkDb($scheduled['schedule']['due'],'Master scheduler is due after daily interval');
    $otherStore=MasterJobStore::connect($root);
    try{$otherStore->scheduledSnapshot('himalayas',$tick);$blocked=false;}catch(RuntimeException){$blocked=true;}
    checkDb($blocked,'Database lease blocks overlapping workers across release directories');
    $sample=['next_cursor'=>'private-opaque-cursor','cursor_history'=>[IngestionSchedule::cursorHash('private-opaque-cursor')]];
    $store->persist('himalayas',$scheduled,$scheduled['rows'],$summary+['private_sample'=>$sample],$tick);
    $store->releaseSchedule('himalayas');
    $early=$otherStore->scheduledSnapshot('himalayas',$tick+1);
    checkDb(!$early['schedule']['due'],'Persisted cadence prevents another immediate source run');$otherStore->releaseSchedule('himalayas');
    $next=$store->scheduledSnapshot('himalayas',$tick+86400);
    checkDb($next['schedule']['cursor']==='private-opaque-cursor','Committed SQL checkpoint resumes on next eligible run');
    $before=$masterPdo->query('SELECT cursor_checkpoint FROM sync_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
    try{$store->persist('himalayas',$next,['bad'=>['id'=>'bad']],$summary,$tick+86400);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed&&$before===$masterPdo->query('SELECT cursor_checkpoint FROM sync_runs ORDER BY id DESC LIMIT 1')->fetchColumn(),'Failed SQL transaction cannot advance cursor');
    $store->recordFailure('himalayas',$next,$tick+86400,$tick+90000);$store->releaseSchedule('himalayas');
    $retry=$otherStore->scheduledSnapshot('himalayas',$tick+90000);
    checkDb($retry['schedule']['due']&&$retry['schedule']['cursor']==='private-opaque-cursor','Failure receipt preserves prior committed cursor after cooldown');
    $otherStore->persist('himalayas',$retry,$retry['rows'],$summary,$tick+90000);$otherStore->releaseSchedule('himalayas');
    $reset=$store->scheduledSnapshot('himalayas',$tick+176400);
    checkDb($reset['schedule']['due']&&$reset['schedule']['cursor']===null,'Completed continuation returns to recent head');$store->releaseSchedule('himalayas');
    $failedRun=$store->scheduledSnapshot('himalayas',$tick+176400);
    $store->recordFailure('himalayas',$failedRun,$tick+176400,0,$rejects->entries());$store->releaseSchedule('himalayas');
    $failureId=$masterPdo->query("SELECT id FROM sync_runs WHERE outcome='failed' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $failureAudit=json_decode($masterPdo->query("SELECT detail_json FROM operational_audit WHERE event_code='provider_record_quarantine' ORDER BY id DESC LIMIT 1")->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
    checkDb((string)$failureAudit['sync_run_id']===(string)$failureId&&$failureAudit['records']===$rejects->entries(),'Failed generation retains private quarantine linked to failure receipt');
    $masterPdo->exec('UPDATE source_policies SET hold_generation=hold_generation+1');
    checkDb($store->catalogue($permitted,$now)===[],'Old generation hidden after policy revision');
    unlink($approval);try{$store->catalogue($permitted,$now);$failed=false;}catch(RuntimeException){$failed=true;}
    checkDb($failed,'Revoked private approval fails closed');
    checkDb((int)$masterPdo->query('SELECT COUNT(*) FROM source_observations')->fetchColumn()===0,'Synthetic transactions never count as source observations');
    // Owner credentials are synthetic and confined to this disposable master database.
    require_once dirname(__DIR__).'/src/OwnerAuth.php';
    $ownerEnv=['OWNER_PANEL_ENABLED','OWNER_LOGIN_NAME','OWNER_RATE_SECRET','OWNER_PASSWORD_HASH'];$oldOwnerEnv=[];foreach($ownerEnv as $k)$oldOwnerEnv[$k]=getenv($k);
    try{
        putenv('OWNER_PANEL_ENABLED=1');putenv('OWNER_LOGIN_NAME=synthetic_owner');putenv('OWNER_RATE_SECRET='.str_repeat('s',40));putenv('OWNER_PASSWORD_HASH='.password_hash('legacy fixture secret',PASSWORD_DEFAULT));
        $auth=$store->ownerAuth();$clock=intdiv(time(),900)*900+10;$secret='synthetic native owner password';$hash=password_hash($secret,PASSWORD_DEFAULT);
        checkDb(OwnerAuth::configured()&&!OwnerAuth::verifyPassword('legacy fixture secret')&&!OwnerAuth::active(['owner_logged_in'=>true,'owner_until'=>$clock+100],$clock),'Master mode rejects legacy environment credential and session flag');
        checkDb($auth->login($secret,'192.0.2.1',$clock)['status']==='denied','No automatic owner account provisioned');
        $q=$masterPdo->prepare("INSERT INTO owner_accounts(login_name,password_hash,enabled,created_at) VALUES ('synthetic_owner',?,0,?)");$q->execute([$hash,gmdate('Y-m-d H:i:s',$clock)]);$ownerId=$masterPdo->lastInsertId();
        checkDb($auth->login($secret,'192.0.2.1',$clock)['status']==='denied','Disabled SQL account cannot log in');
        $masterPdo->exec('UPDATE owner_accounts SET enabled=1 WHERE id='.(int)$ownerId);
        for($i=0;$i<5;$i++)checkDb($auth->login('wrong synthetic password','192.0.2.1',$clock)['status']==='denied','Invalid SQL owner credential denied');
        checkDb($store->ownerAuth()->login($secret,'192.0.2.1',$clock)['status']==='limited','Persisted rate limit rejects correct password after five attempts');
        $login=$auth->login($secret,'192.0.2.2',$clock);$session=['master_owner_token'=>$login['token']??''];
        checkDb($login['status']==='ok'&&$auth->active($session,$clock),'Correct SQL owner credential issues active session');
        $row=$masterPdo->query('SELECT secret_hash,expires_at FROM owner_sessions')->fetch(PDO::FETCH_ASSOC);
        checkDb($row['secret_hash']!==$session['master_owner_token']&&$row['secret_hash']===MasterOwnerAuth::tokenHash($session['master_owner_token'],$hash,str_repeat('s',40)),'SQL persists credential-bound digest rather than raw token');
        checkDb($auth->active($session,$clock+1199)&&!$auth->active($session,$clock+1200),'Fixed SQL expiry enforced at exact boundary');
        checkDb(!$auth->active(['master_owner_token'=>str_repeat('0',64)],$clock),'Forged session token denied');
        // Web-equivalent owner mutations use the same SQL transaction as session authorization.
        $moderation=$store->moderation();$actionNow=max($now,$clock);
        $rid=$moderation->submit($id,'other','Synthetic authorized review','192.0.2.20',str_repeat('r',40),$actionNow);
        $rejectWrite=static function(callable $f):bool{try{$f();return false;}catch(RuntimeException){return true;}};
        checkDb($rejectWrite(fn()=>$auth->assertForWrite($session,$actionNow)),'Privileged write authorization requires an open transaction');
        $before=(int)$masterPdo->query('SELECT COUNT(*) FROM operational_audit')->fetchColumn();
        checkDb($rejectWrite(fn()=>$moderation->decide($rid,'quarantine','Forged session',$actionNow,['master_owner_token'=>str_repeat('0',64)]))&&$rejectWrite(fn()=>$moderation->decide($rid,'quarantine','Empty session',$actionNow,[])),'Invalid or empty owner session cannot mutate a report');
        checkDb($rejectWrite(fn()=>$moderation->decide($rid,'quarantine','Expired session',$clock+1200,$session)),'Expired owner cannot mutate a report');
        checkDb((int)$masterPdo->query('SELECT COUNT(*) FROM operational_audit')->fetchColumn()===$before,'Denied writes leave operational audit unchanged');
        $moderation->decide($rid,'quarantine','Authorized synthetic quarantine',$actionNow,$session);
        $q=$masterPdo->prepare('SELECT actor_ref FROM job_status_audit WHERE reason_code=? ORDER BY id DESC LIMIT 1');$q->execute(['report_quarantine']);$actor=$q->fetchColumn();$q->closeCursor();
        checkDb($actor==='owner:'.$ownerId&&$masterPdo->query("SELECT actor_ref FROM operational_audit WHERE event_code='report_quarantine' ORDER BY id DESC LIMIT 1")->fetchColumn()==='owner:'.$ownerId,'Both native moderation audit trails identify the authenticated SQL owner');
        checkDb($rejectWrite(fn()=>$moderation->reopen($id,'Expired release',$clock+1200,$session)),'Expired owner cannot release quarantine');
        $moderation->reopen($id,'Authorized synthetic hold release',$actionNow,$session);
        checkDb($masterPdo->query("SELECT actor_ref FROM operational_audit WHERE event_code='report_hold_released' ORDER BY id DESC LIMIT 1")->fetchColumn()==='owner:'.$ownerId,'Authorized hold release records actual SQL owner');
        // Prove lock serialization using another connection, not two calls on one connection.
        $lockPdo=new PDO('mysql:host=127.0.0.1;dbname=oj_master_ci;charset=utf8mb4',(string)getenv('PARTNER_DB_USER'),(string)getenv('PARTNER_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $lockPdo->exec('SET SESSION innodb_lock_wait_timeout=1');$lockAuth=new MasterOwnerAuth($masterPdo);
        $masterPdo->beginTransaction();try{
            $lockedActor=$lockAuth->assertForWrite($session,$actionNow);
            $blocked=false;try{$lockPdo->exec('UPDATE owner_accounts SET enabled=0 WHERE id='.(int)$ownerId);}catch(PDOException $e){$blocked=(int)($e->errorInfo[1]??0)===1205;}
            checkDb($lockedActor==='owner:'.$ownerId&&$blocked,'Concurrent account disable waits for authorized write transaction');
            $blocked=false;try{$q=$lockPdo->prepare('UPDATE owner_sessions SET revoked_at=? WHERE secret_hash=?');$q->execute([gmdate('Y-m-d H:i:s',$actionNow),$row['secret_hash']]);}catch(PDOException $e){$blocked=(int)($e->errorInfo[1]??0)===1205;}
            checkDb($blocked,'Concurrent session revocation waits for authorized write transaction');
        }finally{$masterPdo->rollBack();}
        $rid2=$moderation->submit($id,'other','Synthetic pending review','192.0.2.21',str_repeat('r',40),$actionNow);
        $masterPdo->exec('UPDATE owner_accounts SET enabled=0 WHERE id='.(int)$ownerId);
        checkDb(!$auth->active($session,$clock),'Disabling SQL owner denies existing session');
        checkDb($rejectWrite(fn()=>$moderation->decide($rid2,'dismiss','Disabled owner',$actionNow,$session)),'Disabled owner cannot execute pending report decision');

        $masterPdo->exec('UPDATE owner_accounts SET enabled=1 WHERE id='.(int)$ownerId);
        $auth->logout($session,$clock+1);
        checkDb(!$auth->active($session,$clock+1)&&(int)$masterPdo->query("SELECT COUNT(*) FROM operational_audit WHERE event_code='owner_session_logout'")->fetchColumn()===1,'Logout revokes session with native audit');
        checkDb($rejectWrite(fn()=>$moderation->decide($rid2,'dismiss','Revoked session',$actionNow,$session)),'Revoked session cannot execute pending report decision');

        $next=$auth->login($secret,'192.0.2.3',$clock+2);$newSession=['master_owner_token'=>$next['token']??''];
        $q=$masterPdo->prepare('UPDATE owner_accounts SET password_hash=? WHERE id=?');$q->execute([password_hash('rotated synthetic password',PASSWORD_DEFAULT),$ownerId]);
        checkDb($next['status']==='ok'&&!$auth->active($newSession,$clock+2),'Password rotation invalidates existing credential-bound session');
        checkDb($rejectWrite(fn()=>$moderation->decide($rid2,'dismiss','Rotated password',$actionNow,$newSession)),'Credential rotation blocks privileged write');
        $q=$masterPdo->prepare('SELECT status FROM job_reports WHERE id=?');$q->execute([substr($rid2,11)]);checkDb($q->fetchColumn()==='new','Denied moderation leaves pending complaint intact');$q->closeCursor();

        putenv('OWNER_PANEL_ENABLED=0');checkDb(!$auth->active($newSession,$clock+2)&&$auth->login('rotated synthetic password','192.0.2.4',$clock+2)['status']==='denied','Global owner panel switch remains authoritative');
    }finally{foreach($oldOwnerEnv as $k=>$v){if($v===false)putenv($k);else putenv($k.'='.$v);}}

}finally{
    foreach([$root.'/storage/quarantine.json',$root.'/storage/provider_rights/himalayas.json',$root.'/config/provider_policy.json'] as $file)if(is_file($file))unlink($file);
    rmdir($root.'/storage/provider_rights');rmdir($root.'/storage');rmdir($root.'/config');rmdir($root);
}

require __DIR__.'/master_legacy_native.php';
