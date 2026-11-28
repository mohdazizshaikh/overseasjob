<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require_once dirname(__DIR__).'/src/MasterDatabase.php';
require_once dirname(__DIR__).'/src/Catalogue.php';
require_once dirname(__DIR__).'/src/SourcePermissionGate.php';
try{
    $cmd=$argv[1]??'probe';$schema=file_get_contents(dirname(__DIR__).'/database/master/overseasjob_core_v15.sql');
    if($schema===false)throw new RuntimeException('Schema missing');
    $statements=MasterDatabase::statements($schema);
    if($cmd==='probe'){
        if(count($argv)>2)throw new RuntimeException('Unexpected argument');
        echo json_encode(['schema_sha256'=>MasterDatabase::SCHEMA_HASH,'tables'=>count($statements)-2,'pdo_mysql'=>extension_loaded('pdo_mysql'),'native_accepted'=>false],JSON_PRETTY_PRINT)."\n";
        exit(extension_loaded('pdo_mysql')?0:2);
    }
    if($cmd==='shadow-catalogue'){
        if(count($argv)!==2)throw new RuntimeException('Unexpected shadow arguments');
        $root=dirname(__DIR__);$now=time();$policies=json_decode((string)file_get_contents($root.'/config/provider_policy.json'),true)?:[];$flags=SourcePermissionGate::runtimeFlags();$permitted=[];
        foreach(['jobicy','himalayas'] as $p)if(SourcePermissionGate::publicDisplayAllowed($root,$p,$policies,$flags,$now))$permitted[$p]=true;
        echo json_encode(Catalogue::shadow(MasterDatabase::connectScratch(),$permitted,$now),JSON_PRETTY_PRINT)."\n";exit(0);
    }
    if(!in_array($cmd,['plan','install-scratch','rehearse-cache'],true))throw new RuntimeException('Usage: probe | shadow-catalogue | plan /private/jobs.json | install-scratch | rehearse-cache /private/jobs.json');
    $raw=null;
    if($cmd!=='install-scratch'){
        $path=$argv[2]??'';
        if(count($argv)!==3||basename($path)!=='jobs.json'||!is_file($path)||is_link($path)||filesize($path)>16000000)throw new RuntimeException('Explicit private regular jobs.json input required; fixture filename not accepted');
        $raw=file_get_contents($path,false,null,0,16000001);if($raw===false)throw new RuntimeException('Cannot read snapshot');
        $plan=MasterDatabase::plan($raw,time());
        if($cmd==='plan'){echo json_encode(['snapshot_sha256'=>$plan['snapshot_sha256'],'held_count'=>count($plan['jobs']),'native_accepted'=>false,'writes'=>false],JSON_PRETTY_PRINT)."\n";exit(0);}
    }elseif(count($argv)!==2)throw new RuntimeException('Unexpected argument');
    $pdo=MasterDatabase::connectScratch();
    $result=['installation'=>MasterDatabase::install($pdo,$schema)];
    if($raw!==null)$result['migration']=MasterDatabase::importHeld($pdo,$raw,time());
    echo json_encode($result,JSON_PRETTY_PRINT)."\n";
}catch(Throwable $e){
    // Never expose PDO DSN, DB user, passwords or cache data in diagnostics.
    fwrite(STDERR,($e instanceof PDOException?'Native SQL operation failed; inspect disposable scratch DB privately':$e->getMessage())."\n");exit(2);
}
