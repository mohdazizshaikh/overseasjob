<?php
declare(strict_types=1);
require_once __DIR__.'/Jobs.php';
require_once __DIR__.'/ProviderHttp.php';

/** Current December 2026 provider contract. Bounded sampling, never a full mirror. */
final class HimalayasFeed
{
    public const MAX_PAGES=5;
    public const MAX_STATUS=4;
    public const MAX_INDIA_PAGES=2;
    private const BASE='https://himalayas.app';
    public static function validCursor(mixed $cursor):bool {
        return is_string($cursor)&&strlen($cursor)<=1024&&preg_match('/^[\x21-\x7e]+$/D',$cursor)===1;
    }
    public static function browseUrl(?string $cursor=null):string {
        if($cursor!==null&&!self::validCursor($cursor))throw new RuntimeException('Invalid upstream cursor');
        return self::BASE.'/jobs/api?limit=20'.($cursor===null?'':'&cursor='.rawurlencode($cursor));
    }
    /** Fetch all pages in a bounded sample before returning anything for publication. */
    public static function sample(callable $fetch,int $maxPages=self::MAX_PAGES,?string $startCursor=null,array $history=[]):array {
        if($maxPages<1||$maxPages>self::MAX_PAGES)throw new InvalidArgumentException('Invalid page budget');
        $pages=[];$cursors=array_fill_keys($history,true);$ids=[];$cursor=$startCursor;
        if(count($history)>self::MAX_PAGES||($cursor!==null&&(!self::validCursor($cursor)||!isset($cursors[substr(hash('sha256',$cursor),0,32)]))))throw new InvalidArgumentException('Invalid continuation history');
        for($i=0;$i<$maxPages;$i++){
            $data=$fetch(self::browseUrl($cursor));
            if(!is_array($data)||!is_array($data['jobs']??null)||!array_is_list($data['jobs'])||count($data['jobs'])>20)
                throw new RuntimeException('Malformed Himalayas response');
            $next=$data['nextCursor']??null;
            if($next!==null&&(!self::validCursor($next)||isset($cursors[substr(hash('sha256',$next),0,32)])||$data['jobs']===[]))
                throw new RuntimeException('Invalid or cyclic Himalayas continuation');
            foreach($data['jobs'] as $j){
                $id=is_array($j)?($j['guid']??null):null;
                if(is_string($id)&&$id!==''){
                    if(isset($ids[$id]))throw new RuntimeException('Repeated Himalayas identity across sample');
                    $ids[$id]=true;
                }
            }
            $pages[]=$data;
            if($next===null)break;
            $cursors[substr(hash('sha256',$next),0,32)]=true;$cursor=$next;
        }
        return ['pages'=>$pages,'continuation_present'=>$next!==null,'partial'=>true,'next_cursor'=>$next,'cursor_history'=>array_keys($cursors)];
    }
    /** Search is page-based, not cursor-based. Country filter is discovery, not proof of eligibility. */
    public static function indiaSample(callable $fetch):array {
        $pages=[];$ids=[];
        for($page=1;$page<=self::MAX_INDIA_PAGES;$page++){
            $data=$fetch(self::BASE.'/jobs/api/search?country=IN&page='.$page);
            if(!is_array($data)||!is_array($data['jobs']??null)||!array_is_list($data['jobs'])||count($data['jobs'])>20)
                throw new RuntimeException('Malformed Himalayas India search');
            foreach($data['jobs'] as $j){
                $id=is_array($j)?($j['guid']??null):null;
                if(is_string($id)&&$id!==''){
                    if(isset($ids[$id]))throw new RuntimeException('Repeated Himalayas India search identity');
                    $ids[$id]=true;
                }
            }
            $pages[]=$data;
            if(count($data['jobs'])<20)break;
        }
        return $pages;
    }
    /** Current numeric dates are seconds; older recorded fixtures remain historical. */
    public static function normalize(array $raw,int $now):?array {
        foreach(['pubDate','expiryDate'] as $field){
            $v=$raw[$field]??null;
            if($v!==null&&(!is_int($v)||$v<=0||$v>253402300799))return null;
        }
        if(isset($raw['pubDate'])&&$raw['pubDate']>$now+300)return null;
        // Unknown expiry is not safe for provider display under the current removal terms.
        if(!isset($raw['expiryDate']))return null;
        $j=Jobs::fromHimalayas($raw);
        if($j===null)return null;
        $j['source_published_at']=null;
        $j['source_updated_at']=isset($raw['pubDate'])?gmdate('Y-m-d\TH:i:s\Z',$raw['pubDate']):null;
        $j['valid_through']=gmdate('Y-m-d\TH:i:s\Z',$raw['expiryDate']);
        $j['first_seen_at']=$j['last_seen_at']=$j['last_verified_at']=gmdate('Y-m-d\TH:i:s\Z',$now);
        $j['from_fixture']=false;
        $j['provider_contract']='himalayas_2026_12';
        if($raw['expiryDate']<=$now){$j['availability']='stale';$j['display_status']='hidden';}
        return $j;
    }
    public static function statusUrl(mixed $guid):?string {
        if(!is_string($guid)||!preg_match('#^https://himalayas\.app/companies/([a-z0-9-]{1,150})/jobs/([a-z0-9-]{1,150})$#D',$guid,$m))return null;
        return self::BASE.'/jobs/api/companies/'.$m[1].'/jobs/'.$m[2];
    }
    /** A matching detail 200 is necessary to refresh verification. 404 is unknown, 410 closed. */
    public static function reconcile(array $old,array $result,int $now):array {
        $status=$result['status']??null;$stamp=gmdate('Y-m-d\TH:i:s\Z',$now);
        if(!in_array($status,[200,404,410],true))throw new RuntimeException('Uncertain status response');
        if($status===200){
            $doc=json_decode((string)($result['body']??''),true,64,JSON_THROW_ON_ERROR);
            $raw=$doc['job']??null;
            if(!is_array($raw)||($raw['guid']??null)!==($old['source_guid']??null))throw new RuntimeException('Detail identity mismatch');
            $fresh=self::normalize($raw,$now);
            if($fresh===null||$fresh['id']!==($old['id']??null))throw new RuntimeException('Invalid detail record');
            $fresh['first_seen_at']=$old['first_seen_at'];$fresh['last_seen_at']=$old['last_seen_at'];
            foreach(['trust_hold','renewal_hold','migration_only'] as $flag)if(array_key_exists($flag,$old))$fresh[$flag]=$old[$flag];
            // Explicit status 200 can refresh an ordinary row, not override a confirmed close.
            if(($old['availability']??null)==='closed'||($old['trust_hold']??false)||($old['renewal_hold']??false))$fresh['display_status']='hidden';
            if(($old['availability']??null)==='closed')$fresh['availability']='closed';
            $fresh['last_verified_at']=$stamp;$old=$fresh;
        }else{
            if(($old['availability']??null)!=='closed')$old['availability']=$status===410?'closed':'unknown';
            $old['display_status']='hidden';
        }
        $old['last_status_checked_at']=$stamp;$old['last_status_http']=$status;
        return $old;
    }
    /** Oldest due status checks first; preserve successful closure evidence on a later transient failure. */
    public static function refreshDetails(array $rows,callable $request,int $now):array {
        $due=array_filter($rows,static fn($j)=>is_array($j)&&($j['provider']??null)==='himalayas'
            &&in_array($j['availability']??null,['active','unknown'],true)
            &&($j['from_fixture']??false)===false&&($j['migration_only']??false)===false
            &&self::statusUrl($j['source_guid']??null)!==null
            &&is_string($j['first_seen_at']??null)&&is_string($j['last_seen_at']??null)
            &&(strtotime($j['last_status_checked_at']??'')?:0)<=$now-900);
        uasort($due,static fn($a,$b)=>strcmp($a['last_status_checked_at']??'', $b['last_status_checked_at']??'')?:strcmp($a['id'],$b['id']));
        $checked=0;$errors=0;$retryAt=0;
        foreach(array_slice($due,0,self::MAX_STATUS,true) as $id=>$old){
            try{$result=$request(self::statusUrl($old['source_guid']));$rows[$id]=self::reconcile($old,$result,$now);$checked++;}
            catch(RuntimeException|JsonException|InvalidArgumentException $e){$errors++;if($e instanceof ProviderRetryLater)$retryAt=$e->retryAt;break;}
        }
        return ['rows'=>$rows,'checked'=>$checked,'errors'=>$errors,'retry_at'=>$retryAt];
    }
    /** Never allow a stale browse page to resurrect a previously confirmed closed record. */
    public static function preserveClosed(array $old,array $new):array {
        foreach(['trust_hold','renewal_hold','migration_only','last_status_checked_at','last_status_http'] as $flag)
            if(array_key_exists($flag,$old))$new[$flag]=$old[$flag];
        if(($old['availability']??null)==='closed'||($old['last_status_http']??null)===404){
            $new['availability']=$old['availability']??'unknown';$new['display_status']='hidden';
        }
        return $new;
    }
}
