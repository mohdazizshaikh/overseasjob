<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/LegacyReportReceipt.php';
$n=0;
function receiptCheck(string $name,bool $ok):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$name);$n++;echo "PASS $name\n";}
function receiptReject(callable $f):bool{try{$f();return false;}catch(RuntimeException){return true;}}
$id='report-'.str_repeat('a',20);$other='report-'.str_repeat('b',20);$hash=str_repeat('c',64);$route='provider:jobicy:123';
$r=['id'=>$id,'job_id'=>$route,'reason'=>'broken_apply','details'=>'<b>Example</b>','at'=>'2026-12-08T00:00:00Z','state'=>'pending_review'];
$receipt=['reports'=>1,'hashes'=>['reports.json'=>$hash],'report_ids'=>[$id=>'7']];
$s=['report_type'=>'broken_link','detail_sanitized'=>'Example','created_at'=>'2026-12-08 00:00:00','status'=>'new','resolved_at'=>null];
receiptCheck('Exact receipt maps original complaint to SQL identity',LegacyReportReceipt::mapping($receipt,$hash,[$r])===[7=>$r]);
receiptCheck('Missing retained snapshot rejected',receiptReject(fn()=>LegacyReportReceipt::mapping($receipt,null,[])));
receiptCheck('Changed snapshot rejected',receiptReject(fn()=>LegacyReportReceipt::mapping($receipt,str_repeat('d',64),[$r])));
receiptCheck('Missing mapped report rejected',receiptReject(fn()=>LegacyReportReceipt::mapping(array_replace($receipt,['report_ids'=>[]]),$hash,[$r])));
receiptCheck('Duplicate SQL report mapping rejected',receiptReject(fn()=>LegacyReportReceipt::mapping(array_replace($receipt,['reports'=>2,'report_ids'=>[$id=>'7',$other=>'7']]),$hash,[$r,array_replace($r,['id'=>$other])])));
receiptCheck('Original complaint matches canonical normalized text',LegacyReportReceipt::matches($r,$s,$route));
receiptCheck('Wrong job association rejected',!LegacyReportReceipt::matches($r,$s,'provider:jobicy:999'));
receiptCheck('Wrong report type or content rejected',!LegacyReportReceipt::matches($r,array_replace($s,['report_type'=>'scam']),$route)&&!LegacyReportReceipt::matches($r,array_replace($s,['detail_sanitized'=>'Different']),$route));
receiptCheck('Changed creation date rejected',!LegacyReportReceipt::matches($r,array_replace($s,['created_at'=>'2026-12-09 00:00:00']),$route));
receiptCheck('Legitimate subsequent decision remains reconciled',LegacyReportReceipt::matches($r,array_replace($s,['status'=>'dismissed','resolved_at'=>'2026-12-09 00:00:00']),$route));
$reviewed=array_replace($r,['state'=>'quarantined','reviewed_at'=>$r['at']]);
receiptCheck('Historical decision cannot regress or change disposition',!LegacyReportReceipt::matches($reviewed,$s,$route)&&!LegacyReportReceipt::matches($reviewed,array_replace($s,['status'=>'dismissed','resolved_at'=>$s['created_at']]),$route));
receiptCheck('Historical resolved complaint matches exact review time',LegacyReportReceipt::matches($reviewed,array_replace($s,['status'=>'resolved','resolved_at'=>$s['created_at']]),$route));
echo "$n receipt checks passed. No database or upstream calls.\n";
