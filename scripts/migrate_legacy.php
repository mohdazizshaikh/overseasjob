<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(1);}
require_once dirname(__DIR__).'/src/MasterLegacyImport.php';
require_once dirname(__DIR__).'/src/MasterJobStore.php';
try{
    $root=dirname(__DIR__);$action=$argv[1]??'';
    if(!in_array($action,['plan','import'],true)||count($argv)!==($action==='plan'?2:3))throw new InvalidArgumentException('Use plan or import with exact reviewed fingerprint');
    $raw=MasterLegacyImport::read($root.'/storage/legacy_import');$now=time();
    $result=$action==='plan'?MasterLegacyImport::summary(MasterLegacyImport::plan($raw,$now)):MasterJobStore::connect($root)->importLegacy($raw,$argv[2],$now);
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,'Legacy migration stopped safely ('.get_class($e).'); no successful import claimed. Inspect private input and target offline.'."\n");exit(2);}
