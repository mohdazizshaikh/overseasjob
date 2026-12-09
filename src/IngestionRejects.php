<?php
declare(strict_types=1);
/** Private rejection evidence: no raw content, URL, token, title or applicant data is retained. */
final class IngestionRejects
{
    private const REASONS=['not_object','invalid_scalar','unsafe_apply','invalid_normalized','invalid_sql_mapping'];
    public const LIMIT=200;
    private array $entries=[];
    public static function rawReason(string $provider,mixed $raw):?string {
        if(!in_array($provider,['jobicy','himalayas'],true))throw new InvalidArgumentException('Unknown provider');
        if(!is_array($raw)||array_is_list($raw))return 'not_object';
        foreach($provider==='jobicy'?['jobGeo','salaryPeriod']:['salaryPeriod'] as $field)
            if(isset($raw[$field])&&!is_string($raw[$field]))return 'invalid_scalar';
        if($provider==='jobicy'&&!is_int($raw['id']??null)&&!is_string($raw['id']??null))return 'invalid_scalar';
        $apply=$provider==='jobicy'?Jobs::safeUrl($raw['url']??null,'jobicy.com'):Jobs::safeUrl($raw['applicationLink']??null);
        return $apply===null?'unsafe_apply':null;
    }
    public function add(mixed $raw,string $reason):void {
        if(!in_array($reason,self::REASONS,true)||count($this->entries)>=self::LIMIT)throw new RuntimeException('Reject evidence budget exceeded');
        $this->entries[]=['reason'=>$reason,'sha256'=>hash('sha256',json_encode($raw,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES))];
    }
    public function entries():array {return $this->entries;}
    public static function validate(array $entries):array {
        if(!array_is_list($entries)||count($entries)>self::LIMIT)throw new RuntimeException('Invalid private quarantine evidence');
        foreach($entries as $e)if(!is_array($e)||array_keys($e)!==['reason','sha256']||!in_array($e['reason'],self::REASONS,true)||!is_string($e['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$e['sha256']))throw new RuntimeException('Invalid private quarantine evidence');
        return $entries;
    }
}
