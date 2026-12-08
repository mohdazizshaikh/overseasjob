<?php
declare(strict_types=1);
/** Only the disposable native GitHub CI job may run this test. */
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('OJ_MYSQL_INTEGRATION')!=='1'||!isset($pdo)||$pdo->query('SELECT DATABASE()')->fetchColumn()!=='oj_test')throw new RuntimeException('Disposable CI database required');
require_once dirname(__DIR__).'/src/MasterLegacyImport.php';
require_once dirname(__DIR__).'/src/MasterJobStore.php';
require_once dirname(__DIR__).'/src/HimalayasFeed.php';
$pdo->exec('CREATE DATABASE oj_master_migration_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mdb=new PDO('mysql:host=127.0.0.1;dbname=oj_master_migration_ci;charset=utf8mb4',(string)getenv('PARTNER_DB_USER'),(string)getenv('PARTNER_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach(MasterDatabase::statements((string)file_get_contents(dirname(__DIR__).'/database/master/overseasjob_core_v15.sql')) as $statement)$mdb->exec($statement);
foreach(['OJ_JOB_STORE'=>'master','OJ_MASTER_DB'=>'oj_master_migration_ci','OJ_LEGACY_IMPORT'=>'1','SOURCE_LIVE_SYNC_ENABLED'=>'0','RELEASE_READY'=>'0'] as $k=>$v)putenv($k.'='.$v);
$root=sys_get_temp_dir().'/oj-legacy-native-'.bin2hex(random_bytes(6));mkdir($root,0700);mkdir($root.'/storage',0700);mkdir($root.'/storage/provider_rights',0700);mkdir($root.'/config',0700);
try{
    $now=time();$at=gmdate('Y-m-d H:i:s',$now);$day=gmdate('Y-m-d',$now);$stamp=gmdate('Y-m-d\TH:i:s\Z',$now-60);
    $rawJob=['title'=>'Synthetic migration role','guid'=>'https://himalayas.app/companies/sample/jobs/migrate','applicationLink'=>'https://example.com/apply?a=1','companyName'=>'Synthetic','locationRestrictions'=>[],'timezoneRestrictions'=>[],'pubDate'=>$now-60,'expiryDate'=>$now+3600];
    $job=HimalayasFeed::normalize($rawJob,$now);$second=HimalayasFeed::normalize(array_replace($rawJob,['guid'=>'https://himalayas.app/companies/sample/jobs/migrate-two']),$now);$id=$job['id'];
    $job['first_seen_at']=$job['last_seen_at']=$stamp;$second['first_seen_at']=$second['last_seen_at']=$stamp;
    $a=['id'=>'report-'.str_repeat('a',20),'at'=>$stamp,'job_id'=>$id,'reason'=>'scam','details'=>'Synthetic pending complaint','state'=>'pending_review'];
    $b=['id'=>'report-'.str_repeat('b',20),'at'=>$stamp,'job_id'=>$second['id'],'reason'=>'broken_apply','details'=>'Synthetic reviewed complaint','state'=>'quarantined','reviewed_at'=>$stamp];
    $raw=['jobs.json'=>json_encode(['providers'=>['himalayas'=>['from_fixture'=>false]],'jobs'=>[$job,$second]],JSON_THROW_ON_ERROR),'reports.json'=>json_encode([$a,$b],JSON_THROW_ON_ERROR),'quarantine.json'=>json_encode([$second['id']=>['held_at'=>$stamp,'report_id'=>$b['id'],'reason'=>'Synthetic hold']],JSON_THROW_ON_ERROR)];
    $plan=MasterLegacyImport::plan($raw,$now);$fingerprint=$plan['fingerprint'];$store=MasterJobStore::connect($root);
    $reject=static function(callable $f):bool{try{$f();return false;}catch(Throwable){return true;}};
    checkDb($reject(fn()=>$store->importLegacy($raw,str_repeat('0',64),$now)),'Native import rejects unmatched reviewed fingerprint');
    putenv('SOURCE_LIVE_SYNC_ENABLED=1');checkDb($reject(fn()=>$store->importLegacy($raw,$fingerprint,$now)),'Native import refuses live source mode');putenv('SOURCE_LIVE_SYNC_ENABLED=0');
    $mdb->exec("INSERT INTO operational_audit(event_code,actor_type,occurred_at) VALUES ('synthetic_existing','owner','2000-01-01 00:00:00')");
    checkDb($reject(fn()=>$store->importLegacy($raw,$fingerprint,$now)),'Native migration refuses nonempty master');$mdb->exec("DELETE FROM operational_audit WHERE event_code='synthetic_existing'");
    // Force a failure after jobs and holds have already been inserted inside the transaction.
    $mdb->exec("CREATE TRIGGER synthetic_import_failure BEFORE INSERT ON job_reports FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic import failure'");
    $failed=$reject(fn()=>$store->importLegacy($raw,$fingerprint,$now));$mdb->exec('DROP TRIGGER synthetic_import_failure');
    checkDb($failed&&(int)$mdb->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0&&(int)$mdb->query('SELECT COUNT(*) FROM source_policies')->fetchColumn()===0&&(int)$mdb->query('SELECT COUNT(*) FROM job_status_audit')->fetchColumn()===0&&(int)$mdb->query('SELECT COUNT(*) FROM operational_audit')->fetchColumn()===0,'Native SQL failure rolls back migration jobs, source policies and audit');
    $receipt=$store->importLegacy($raw,$fingerprint,$now);
    checkDb($receipt['held_jobs']===2&&$receipt['reports']===2&&$receipt['legacy_holds']===1&&!$receipt['replay'],'Native migration commits reviewed jobs, reports and holds together');
    checkDb((int)$mdb->query("SELECT COUNT(*) FROM jobs WHERE display_status='held' AND trust_hold=1 AND availability='unknown' AND last_verified_at IS NULL AND india_eligibility_state='unknown'")->fetchColumn()===2&&(int)$mdb->query('SELECT COUNT(*) FROM source_policies WHERE enabled=0 AND emergency_hold=1 AND terms_evidence_ref IS NULL')->fetchColumn()===1,'Migrated records and sources remain held and unverified');
    checkDb((int)$mdb->query("SELECT COUNT(*) FROM jobs WHERE review_reason_code='legacy_quarantine'")->fetchColumn()===1&&(int)$mdb->query("SELECT COUNT(*) FROM job_reports WHERE status='new'")->fetchColumn()===1&&(int)$mdb->query("SELECT COUNT(*) FROM job_reports WHERE status='resolved'")->fetchColumn()===1,'Legacy safety hold and report states preserved');
    checkDb($mdb->query('SELECT apply_url FROM jobs ORDER BY id LIMIT 1')->fetchColumn()===$rawJob['applicationLink']&&(int)$mdb->query('SELECT COUNT(*) FROM job_status_audit')->fetchColumn()===2,'Original Apply links and native status history retained');
    checkDb($store->importLegacy($raw,$fingerprint,$now)['historical_receipt_only']===true&&(int)$mdb->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===2&&(int)$mdb->query('SELECT COUNT(*) FROM job_reports')->fetchColumn()===2,'Exact legacy import replay is read-only and duplicate-free');
    $changed=array_replace($raw,['reports.json'=>$raw['reports.json']."\n"]);$newHash=MasterLegacyImport::plan($changed,$now)['fingerprint'];
    checkDb($reject(fn()=>$store->importLegacy($changed,$newHash,$now)),'Different snapshot cannot overwrite completed migration');
    file_put_contents($root.'/storage/reports.json',$raw['reports.json']);chmod($root.'/storage/reports.json',0600);
    file_put_contents($root.'/storage/quarantine.json',$raw['quarantine.json']);chmod($root.'/storage/quarantine.json',0600);
    $pending=Reports::read($root.'/storage');checkDb(count($pending)===1&&$pending[0]['job_id']===$id&&str_starts_with($pending[0]['id'],'sql-report-'),'Exact legacy report receipt unblocks canonical SQL moderation queue');
    file_put_contents($root.'/storage/reports.json',$changed['reports.json']);checkDb($reject(fn()=>Reports::read($root.'/storage')),'Changed legacy report snapshot fails closed');file_put_contents($root.'/storage/reports.json',$raw['reports.json']);
    // A valid historical receipt cannot hide incomplete or mis-associated restored complaints.
    $pendingId=$mdb->query("SELECT id FROM job_reports WHERE status='new'")->fetchColumn();
    $otherJob=$mdb->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
    $firstJob=$mdb->query('SELECT id FROM jobs ORDER BY id LIMIT 1')->fetchColumn();
    $mdb->exec("UPDATE job_reports SET job_id=".(int)$otherJob." WHERE id=".(int)$pendingId);
    checkDb($reject(fn()=>Reports::read($root.'/storage')),'Wrong migrated SQL report association blocks queue despite valid receipt');
    $mdb->exec("UPDATE job_reports SET job_id=".(int)$firstJob." WHERE id=".(int)$pendingId);
    rename($root.'/storage/reports.json',$root.'/storage/reports.offline');
    checkDb($reject(fn()=>Reports::read($root.'/storage'))&&$reject(fn()=>Reports::decide($root.'/storage','sql-report-'.$pendingId,'dismiss','Synthetic missing snapshot')),'Missing original complaint snapshot blocks queue and owner decision');
    rename($root.'/storage/reports.offline',$root.'/storage/reports.json');
    $mdb->beginTransaction();
    $mdb->exec("DELETE FROM job_reports WHERE id=".(int)$pendingId);$missing=(new MasterModeration($mdb,$root.'/storage'))->legacyReportsReconciled(hash('sha256',$raw['reports.json']),[$a,$b])===false;
    $mdb->rollBack();
    checkDb($missing,'Missing imported SQL complaint detected even with intact receipt');
    Reports::decide($root.'/storage','sql-report-'.$pendingId,'dismiss','Synthetic legitimate subsequent review');
    checkDb(Reports::read($root.'/storage')===[],'Legitimate subsequent SQL review preserves reconciliation');
    checkDb((int)$mdb->query('SELECT COUNT(*) FROM sync_runs')->fetchColumn()===0&&(int)$mdb->query('SELECT COUNT(*) FROM source_observations')->fetchColumn()===0,'Migration creates no live sync or source observations');
    // Synthetic independent approval, only in disposable CI, proves subsequent refresh preserves holds and provenance.
    $policy=['enabled'=>true,'checked_at'=>$day,'terms_url'=>'https://himalayas.app/terms','canonical_source_required'=>true,'allow_resyndication'=>false,'allow_jobposting_schema'=>false];
    file_put_contents($root.'/config/provider_policy.json',json_encode(['himalayas'=>$policy],JSON_THROW_ON_ERROR));
    $approval=$root.'/storage/provider_rights/himalayas.json';file_put_contents($approval,json_encode(['schema_version'=>1,'provider'=>'himalayas','reviewed_at'=>$day,'terms_url'=>$policy['terms_url'],'reviewer_role'=>'owner','scope'=>'source_linked_listing_only','approved_for_single_source_display'=>true,'review_notes'=>'Synthetic isolated migration regression only. Not real provider rights.'],JSON_THROW_ON_ERROR));chmod($approval,0600);
    putenv('SOURCE_LIVE_SYNC_ENABLED=1');putenv('SOURCE_HIMALAYAS_RIGHTS_REVIEWED=1');$proof=MasterJobStore::proof($root,'himalayas',$now);
    $q=$mdb->prepare("UPDATE source_policies SET enabled=1,emergency_hold=0,terms_reviewed_at=?,policy_version=?,terms_evidence_ref=? WHERE slug='himalayas'");$q->execute([$at,$proof['version'],$proof['evidence']]);
    $snapshot=$store->snapshot('himalayas',$now);checkDb($snapshot['rows']===[],'Held legacy records are not treated as normalized live feed rows');
    $fresh=HimalayasFeed::normalize($rawJob,$now);$store->persist('himalayas',$snapshot,[$id=>$fresh],['provider'=>'himalayas','from_fixture'=>false,'raw_fetched'=>1],$now);
    $meta=json_decode($mdb->query('SELECT source_metadata_json FROM jobs ORDER BY id LIMIT 1')->fetchColumn(),true,64,JSON_THROW_ON_ERROR);
    checkDb($meta['migration_snapshot_sha256']===$plan['hashes']['jobs.json']&&$meta['legacy_record_sha256']===json_decode($plan['jobs'][$id]['metadata'],true)['legacy_record_sha256']&&$store->catalogue(['himalayas'=>true],$now)===[],'Fresh provider verification preserves migration provenance and cannot release migration hold');
}finally{
    foreach([$root.'/storage/reports.json',$root.'/storage/quarantine.json',$root.'/storage/provider_rights/himalayas.json',$root.'/config/provider_policy.json'] as $f)if(is_file($f))unlink($f);
    rmdir($root.'/storage/provider_rights');rmdir($root.'/storage');rmdir($root.'/config');rmdir($root);
    putenv('SOURCE_LIVE_SYNC_ENABLED=0');putenv('OJ_LEGACY_IMPORT=0');
}
