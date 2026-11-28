<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/EncryptedBackups.php';
$n=0;
function check(string $label,bool $value):void {global $n;if(!$value)throw new RuntimeException('FAIL '.$label);++$n;echo 'PASS '.$label."\n";}
function refused(callable $fn):bool {try{$fn();return false;}catch(Throwable){return true;}}
function clean(string $p):void{if(is_link($p)||is_file($p)){unlink($p);return;}if(is_dir($p)){foreach(scandir($p) as $name)if($name!=='.'&&$name!=='..')clean($p.'/'.$name);rmdir($p);}}
$base=sys_get_temp_dir().'/oj-enc-test-'.bin2hex(random_bytes(8));mkdir($base,0700);$base=realpath($base);mkdir($base.'/app',0700);mkdir($base.'/app/storage',0700);$storage=$base.'/app/storage';$dir=$storage.'/encrypted-backups';
$key=random_bytes(32);$keyFile=$base.'/key';file_put_contents($keyFile,bin2hex($key)."\n");chmod($keyFile,0600);
try{
 check('External private key accepted',EncryptedBackups::key($keyFile,$base.'/app')===$key);
 chmod($keyFile,0644);check('World-readable key refused',refused(fn()=>EncryptedBackups::key($keyFile,$base.'/app')));chmod($keyFile,0600);
 copy($keyFile,$base.'/app/key');chmod($base.'/app/key',0600);check('Key under application root refused',refused(fn()=>EncryptedBackups::key($base.'/app/key',$base.'/app')));
 symlink($keyFile,$base.'/alias');check('Linked key refused',refused(fn()=>EncryptedBackups::key($base.'/alias',$base.'/app')));
 $payload='PRIVATE-TEST-PAYLOAD-'.bin2hex(random_bytes(8));file_put_contents($storage.'/jobs.json',$payload);file_put_contents($storage.'/reports.json','[]');
 $one=EncryptedBackups::create($storage,$key);$first=$dir.'/'.$one['generation'];
 check('Full generation includes both files',count($one['files'])===2&&is_file($first));
 check('Ciphertext never contains literal test payload or its base64',!str_contains(file_get_contents($first),$payload)&&!str_contains(file_get_contents($first),base64_encode($payload)));
 check('Private archive and directory modes',(fileperms($first)&0777)===0600&&(fileperms($dir)&0777)===0700);
 check('Authenticated isolated restore',count(EncryptedBackups::drill($storage,$key))===1);
 check('Wrong key cannot restore',refused(fn()=>EncryptedBackups::drill($storage,random_bytes(32))));
 check('Wrong key cannot rotate old generations',refused(fn()=>EncryptedBackups::create($storage,random_bytes(32)))&&is_file($first));
 file_put_contents($storage.'/jobs.json','second');$two=EncryptedBackups::create($storage,$key);
 file_put_contents($storage.'/jobs.json','third');$three=EncryptedBackups::create($storage,$key);
 check('Two whole generations retained',!is_file($first)&&count(glob($dir.'/*.ojb'))===2);
 check('Both retained restore points authenticate',array_column(EncryptedBackups::drill($storage,$key),'generation')===[$two['generation'],$three['generation']]);
 check('Live storage remains unchanged by drill',file_get_contents($storage.'/jobs.json')==='third');
 symlink($storage.'/jobs.json',$storage.'/quarantine.json');check('Linked source rejected with generations preserved',refused(fn()=>EncryptedBackups::create($storage,$key))&&count(glob($dir.'/*.ojb'))===2);unlink($storage.'/quarantine.json');
 $new=$dir.'/'.$three['generation'];$original=file_get_contents($new);$bad=$original;$bad[-1]=chr(ord($bad[-1])^1);file_put_contents($new,$bad);
 check('Ciphertext corruption refused',refused(fn()=>EncryptedBackups::drill($storage,$key)));
 check('Corrupt previous archive blocks rotation',refused(fn()=>EncryptedBackups::create($storage,$key))&&count(glob($dir.'/*.ojb'))===2);file_put_contents($new,$original);
 $old=$dir.'/'.$two['generation'];$older=file_get_contents($old);file_put_contents($old,$original);check('Generation substitution refused',refused(fn()=>EncryptedBackups::drill($storage,$key)));file_put_contents($old,$older);
 $f=fopen($storage.'/coverage.ndjson','wb');ftruncate($f,16*1024*1024+1);fclose($f);check('Oversized snapshot refused before rotation',refused(fn()=>EncryptedBackups::create($storage,$key))&&count(glob($dir.'/*.ojb'))===2);unlink($storage.'/coverage.ndjson');
 check('Good archives still restore after rejected operations',count(EncryptedBackups::drill($storage,$key))===2);
}finally{clean($base);}
echo "$n encrypted backup checks passed.\n";
