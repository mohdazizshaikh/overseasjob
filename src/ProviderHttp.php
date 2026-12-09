<?php
declare(strict_types=1);
final class ProviderRetryLater extends RuntimeException
{
    public function __construct(public readonly int $retryAt){parent::__construct('Provider temporarily unavailable; retry deferred');}
}
/** Bounded, source-host-only HTTP client. No redirects, arbitrary hosts or unbounded retries. */
final class ProviderHttp
{
    public const MAX_ATTEMPTS=3;
    public const RETRY_BUDGET_SECONDS=12;

    private static function allowed(string $url):bool
    {
        $parts=parse_url($url);
        if(!is_array($parts)||($parts['scheme']??'')!=='https'
           ||!in_array($parts['host']??null,['jobicy.com','himalayas.app'],true)
           ||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])
           ||isset($parts['fragment'])||strlen($url)>4096)return false;
        // Exact documented endpoints; never accept arbitrary provider paths.
        $path=$parts['path']??'';
        $query=$parts['query']??null;
        if($parts['host']==='jobicy.com')
            return $path==='/api/v2/remote-jobs'&&$query==='count=100';
        if(preg_match('#^/jobs/api/companies/[a-z0-9-]{1,150}/jobs/[a-z0-9-]{1,150}$#D',$path))return $query===null;
        if($path==='/jobs/api/search')return in_array($query,['country=IN&page=1','country=IN&page=2'],true);
        if($path!=='/jobs/api')return false;
        if($query==='limit=20')return true;
        if(is_string($query)&&str_starts_with($query,'limit=20&cursor=')){
            $encoded=substr($query,16);$token=rawurldecode($encoded);
            return strlen($token)<=1024&&preg_match('/^[\x21-\x7e]+$/D',$token)===1&&rawurlencode($token)===$encoded;
        }
        if($query===null)return true; // documented browse endpoint, default page
        if(!preg_match('/^limit=20&offset=(0|[1-9][0-9]{0,6})$/D',$query,$m))return false;
        return (int)$m[1]<=10_000;
    }

    /** Parse Retry-After seconds or RFC-compliant HTTP date; never retry too early. */
    public static function retryDelay(int $status,array $headers,int $attempt,int $spent=0,?int $now=null):?int
    {
        if(!in_array($status,[429,500,502,503,504],true)
            || $attempt>=self::MAX_ATTEMPTS-1 || $spent>=self::RETRY_BUDGET_SECONDS)return null;
        $value=null;
        foreach($headers as $header)if(is_string($header)&&preg_match('/^Retry-After:\s*(.*?)\s*$/i',$header,$m)){$value=$m[1];break;}
        $backoff=min(8,1<<$attempt);
        if($value!==null){
            if(preg_match('/^[0-9]{1,9}$/D',$value))$wait=(int)$value;
            elseif(($until=strtotime($value))!==false)$wait=max(0,$until-($now??time()));
            else return null; // Malformed Retry-After: no speculative early retry.
            $backoff=max($backoff,$wait);
        }
        return ($spent+$backoff<=self::RETRY_BUDGET_SECONDS)?$backoff:null;
    }

    /** Preserve a provider cooldown even when it exceeds the in-process retry budget. */
    public static function retryAt(int $status,array $headers,int $now):int {
        if(!in_array($status,[429,500,502,503,504],true))return $now+3600;
        foreach($headers as $header)if(is_string($header)&&preg_match('/^Retry-After:\s*(.*?)\s*$/i',$header,$m)){
            if(preg_match('/^[0-9]{1,9}$/D',$m[1]))return $now+max(3600,(int)$m[1]);
            $until=strtotime($m[1]);return $until===false?$now+86400:max($now+3600,$until);
        }
        return $now+3600;
    }

    private static function liveTransport(string $url,int $maxBytes):array
    {
        $auth='';
        if(parse_url($url,PHP_URL_HOST)==='himalayas.app'){
            $key=getenv('HIMALAYAS_API_KEY');
            if(is_string($key)&&$key!==''){
                if(strlen($key)>512||!preg_match('/^[A-Za-z0-9._~-]+$/D',$key))throw new InvalidArgumentException('Invalid provider key format');
                $auth="Authorization: Bearer ".$key."\r\n";
            }
        }
        $ctx=stream_context_create(['http'=>[
            'timeout'=>20,'follow_location'=>0,'ignore_errors'=>true,
            'header'=>"Accept: application/json\r\nUser-Agent: OverseasJob.in/0.9 (+https://overseasjob.in; source-linked cache)\r\n".$auth,
        ],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
        $fp=@fopen($url,'rb',false,$ctx);
        if(!$fp)throw new RuntimeException('Provider connection unavailable');
        try{
            $metadata=stream_get_meta_data($fp);
            $headers=$metadata['wrapper_data']??[];
            $headers=is_array($headers)?$headers:[];
            if(!preg_match('/^HTTP\/\S+\s+([0-9]{3})\b/',(string)($headers[0]??''),$m))
                throw new RuntimeException('Unrecognised provider HTTP response');
            $body=stream_get_contents($fp,$maxBytes+1);
            if(!is_string($body)||strlen($body)>$maxBytes)throw new RuntimeException('Provider payload too large');
            return ['status'=>(int)$m[1],'headers'=>$headers,'body'=>$body];
        }finally{fclose($fp);}
    }

    /**
     * $transport/$sleeper are test-only injection hooks. Retry budget is bounded
     * and a Retry-After greater than budget fails closed for next scheduled run.
     */
    public static function request(string $url,int $maxBytes=2000000,?callable $transport=null,?callable $sleeper=null):array
    {
        if(!self::allowed($url)||$maxBytes<1||$maxBytes>2000000)throw new InvalidArgumentException('Forbidden provider request');
        $transport??=static fn(string $url,int $limit):array=>self::liveTransport($url,$limit);
        $sleeper??=static function(int $seconds):void{sleep($seconds);};
        $spent=0;
        for($attempt=0;$attempt<self::MAX_ATTEMPTS;$attempt++){
            try{$r=$transport($url,$maxBytes);}catch(RuntimeException $e){
                // Connection/timeout failures are transient, but retries remain bounded.
                $delay=self::retryDelay(503,[],$attempt,$spent);
                if($delay===null)throw new RuntimeException('Provider connection unavailable; healthy cache preserved',0,$e);
                $sleeper($delay);$spent+=$delay;continue;
            }
            if(!is_array($r)||!is_int($r['status']??null)||!is_array($r['headers']??null)
                ||!is_string($r['body']??null)||strlen($r['body'])>$maxBytes)
                throw new RuntimeException('Malformed provider transport result');
            $status=$r['status'];
            if(in_array($status,[200,404,410],true))return $r;
            $delay=self::retryDelay($status,$r['headers'],$attempt,$spent);
            if($delay===null)throw new ProviderRetryLater(self::retryAt($status,$r['headers'],time()));
            $sleeper($delay);$spent+=$delay;
        }
        throw new RuntimeException('Provider retries exhausted');
    }

    public static function fetchJson(string $url,int $maxBytes=2000000,?callable $transport=null,?callable $sleeper=null):array
    {
        $r=self::request($url,$maxBytes,$transport,$sleeper);
        if($r['status']!==200)throw new RuntimeException('Provider did not return a job feed (HTTP '.$r['status'].')');
        $data=json_decode($r['body'],true,64);
        if(!is_array($data))throw new RuntimeException('Invalid provider JSON');
        return $data;
    }
}
