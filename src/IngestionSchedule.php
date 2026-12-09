<?php
declare(strict_types=1);
require_once __DIR__.'/HimalayasFeed.php';

/** Durable bounded sampling state stored privately in sync_runs, never public output. */
final class IngestionSchedule
{
    public const FAILURE_DELAY=3600;
    public const CURSOR_TTL=172800;
    public static function interval(string $provider):int {
        return match($provider){'jobicy'=>43200,'himalayas'=>86400,default=>throw new InvalidArgumentException('Unknown provider')};
    }
    private static function decode(mixed $value):array {
        if($value===null)return [];
        if(!is_string($value)||strlen($value)>2000)throw new RuntimeException('Invalid private scheduler state');
        $d=json_decode($value,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($d)||($d['v']??null)!==1||!is_int($d['retry_at']??null)||$d['retry_at']<0)throw new RuntimeException('Invalid private scheduler state');
        return $d;
    }
    private static function encode(array $d):string {
        $s=json_encode(['v'=>1]+$d,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if(strlen($s)>2000)throw new RuntimeException('Scheduler state exceeds bound');return $s;
    }
    /** Failed attempts preserve the previous successful cursor. Changed rights restart discovery. */
    public static function plan(string $provider,?array $latest,?array $success,string $policyHash,int $now):array {
        $interval=self::interval($provider);$retry=0;
        if($latest){
            $at=strtotime((string)$latest['completed_at'].' UTC');if($at===false||$at>$now)throw new RuntimeException('Invalid scheduler receipt time');
            $state=self::decode($latest['cursor_checkpoint']??null);
            $retry=max($at+(($latest['outcome']??null)==='failed'?self::FAILURE_DELAY:$interval),$state['retry_at']??0);
        }
        $plan=['due'=>$now>=$retry,'retry_at'=>$retry,'cursor'=>null,'history'=>[],'cycle_started'=>$now,'resumed'=>false];
        if($provider!=='himalayas'||!$success)return $plan;
        $d=self::decode($success['cursor_checkpoint']??null);
        if(($d['policy']??null)!==$policyHash||!isset($d['next']))return $plan;
        $start=$d['cycle_started']??null;$history=$d['history']??null;$cursor=is_string($d['next'])?base64_decode($d['next'],true):false;
        if(!is_int($start)||$start>$now||!is_array($history)||!array_is_list($history)||count($history)>5||count(array_unique($history))!==count($history)||!HimalayasFeed::validCursor($cursor))throw new RuntimeException('Invalid stored continuation');
        foreach($history as $h)if(!is_string($h)||!preg_match('/^[a-f0-9]{32}$/D',$h))throw new RuntimeException('Invalid continuation history');
        if($now-$start>=self::CURSOR_TTL)return $plan;
        if(!in_array(self::cursorHash($cursor),$history,true))throw new RuntimeException('Unbound stored continuation');
        return array_replace($plan,['cursor'=>$cursor,'history'=>$history,'cycle_started'=>$start,'resumed'=>true]);
    }
    public static function cursorHash(string $cursor):string {return substr(hash('sha256',$cursor),0,32);}
    /** One continuation batch at most before returning to the recent head; never a full crawl. */
    public static function success(string $provider,array $plan,?array $sample,string $policyHash,int $retryAt=0):string {
        $d=['retry_at'=>max(0,$retryAt),'policy'=>$policyHash];
        if($provider==='himalayas'&&!$plan['resumed']&&isset($sample['next_cursor'])){
            $cursor=$sample['next_cursor'];$history=$sample['cursor_history']??null;
            if(!HimalayasFeed::validCursor($cursor)||!is_array($history)||count($history)>5||!in_array(self::cursorHash($cursor),$history,true))throw new RuntimeException('Invalid continuation receipt');
            $d+=['next'=>base64_encode($cursor),'history'=>$history,'cycle_started'=>$plan['cycle_started']];
        }
        return self::encode($d);
    }
    public static function failure(int $retryAt):string {return self::encode(['retry_at'=>max(0,$retryAt)]);}
}
