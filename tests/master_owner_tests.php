<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/MasterOwnerAuth.php';
$n=0;function ownerCheck(string $label,bool $ok):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";$n++;}
function ownerReject(callable $f):bool{try{$f();return false;}catch(InvalidArgumentException){return true;}}
putenv('OWNER_PANEL_ENABLED=0');putenv('OWNER_LOGIN_NAME=owner');putenv('OWNER_RATE_SECRET='.str_repeat('a',40));ownerCheck('Master owner panel remains opt-in',!MasterOwnerAuth::configured());
putenv('OWNER_PANEL_ENABLED=1');putenv('OWNER_LOGIN_NAME');ownerCheck('No implicit owner account',!MasterOwnerAuth::configured());
putenv('OWNER_LOGIN_NAME=bad/name');ownerCheck('Invalid login selector refused',!MasterOwnerAuth::configured());
putenv('OWNER_LOGIN_NAME=owner');ownerCheck('Explicit master owner configuration',MasterOwnerAuth::configured());
$t=str_repeat('b',64);$c=password_hash('synthetic secret',PASSWORD_DEFAULT);$s=str_repeat('a',40);$h=MasterOwnerAuth::tokenHash($t,$c,$s);
ownerCheck('Only deterministic 64-character session digest stored',preg_match('/^[a-f0-9]{64}$/D',$h)===1&&$h!==$t&&$h===MasterOwnerAuth::tokenHash($t,$c,$s));
ownerCheck('Password rotation changes session binding',$h!==MasterOwnerAuth::tokenHash($t,password_hash('new synthetic secret',PASSWORD_DEFAULT),$s));
ownerCheck('Rate secret rotation changes session binding',$h!==MasterOwnerAuth::tokenHash($t,$c,str_repeat('d',40)));
ownerCheck('Invalid token rejected',ownerReject(fn()=>MasterOwnerAuth::tokenHash('bad',$c,$s)));
ownerCheck('Weak secret rejected',ownerReject(fn()=>MasterOwnerAuth::tokenHash($t,$c,'bad')));
ownerCheck('Fixed session lifetime 20 minutes',MasterOwnerAuth::TTL===1200);
echo "$n master owner contract checks passed; no database connection.\n";
