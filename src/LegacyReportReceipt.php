<?php
declare(strict_types=1);
require_once __DIR__.'/Jobs.php';

/** Verify the imported complaint identities against the retained private snapshot.
 * A historical receipt alone does not establish that a restored database is complete. */
final class LegacyReportReceipt
{
    public static function mapping(array $receipt,?string $hash,array $original):array {
        if(!array_is_list($original)||count($original)>200||!is_int($receipt['reports']??null)||$receipt['reports']!==count($original))throw new RuntimeException('Legacy report count mismatch');
        if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||($receipt['hashes']['reports.json']??null)!==$hash)throw new RuntimeException('Legacy report snapshot mismatch');
        $ids=$receipt['report_ids']??null;
        if(!is_array($ids)||count($ids)!==count($original))throw new RuntimeException('Legacy report mapping missing');
        $expected=[];
        foreach($original as $r){
            if(!is_array($r)||!is_string($id=$r['id']??null)||!preg_match('/^report-[a-f0-9]{20}$/D',$id)||!is_string($sql=$ids[$id]??null)||!preg_match('/^[1-9][0-9]{0,19}$/D',$sql)||isset($expected[$sql]))throw new RuntimeException('Legacy report identity mismatch');
            $expected[$sql]=$r;
        }
        return $expected;
    }
    private static function date(mixed $v):string {
        if(!is_string($v)||($d=Jobs::utc($v))===null)throw new RuntimeException('Invalid report chronology');
        return str_replace(['T','Z'],[' ',''],$d);
    }
    /** Pending reports may subsequently be reviewed; historical decisions must not regress. */
    public static function matches(array $original,array $sql,string $route):bool {
        $type=match($original['reason']??null){'scam'=>'scam','wrong_eligibility'=>'wrong_eligibility','broken_apply'=>'broken_link','expired'=>'closed','other'=>'other',default=>null};
        if($type===null||($original['job_id']??null)!==$route||($sql['report_type']??null)!==$type||($sql['created_at']??null)!==self::date($original['at']??null)||($sql['detail_sanitized']??'')!==Jobs::text($original['details']??'',2400))return false;
        $state=$sql['status']??null;$resolved=$sql['resolved_at']??null;
        return match($original['state']??null){
            'pending_review'=>in_array($state,['new','triage'],true)?$resolved===null:(in_array($state,['resolved','dismissed'],true)&&is_string($resolved)&&$resolved>=$sql['created_at']),
            'quarantined','resolved'=>$state==='resolved'&&$resolved===self::date($original['reviewed_at']??null),
            'dismissed'=>$state==='dismissed'&&$resolved===self::date($original['reviewed_at']??null),
            default=>false
        };
    }
}
