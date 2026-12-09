<?php
declare(strict_types=1);
require_once __DIR__.'/Jobs.php';
require_once __DIR__.'/Reports.php';

/** One bounded public read contract shared by legacy preview and explicit master SQL mode. */
final class Catalogue
{
    public const MAX_ROWS=10000;
    public const PAGE_SIZE=24;
    private const SOURCES=['jobicy'=>'jobicy.com','himalayas'=>'himalayas.app'];
    private const STATES=['allowed','not_allowed','unknown'];
    private static function text(mixed $v,int $max):bool {
        return is_string($v)&&strlen($v)<=$max&&preg_match('//u',$v)===1&&!preg_match('/[\x00-\x1f\x7f]/',$v);
    }
    private static function exactUtc(mixed $v):bool {
        return is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$v)===1&&Jobs::utc($v)===$v;
    }
    private static function evidence(array $j,int $now):array {
        $out=[];
        if(!is_array($j['eligibility_evidence']??null)||!array_is_list($j['eligibility_evidence']))return [];
        foreach($j['eligibility_evidence'] as $e){
            if(!is_array($e)||!self::text($e['provider_field']??null,100)||!self::text($e['fact']??null,1000))continue;
            $date=is_string($e['observed_at']??null)?Jobs::utc($e['observed_at']):null;
            if($date===null||strtotime($date)>$now)continue;
            $out[]=['provider_field'=>$e['provider_field'],'fact'=>$e['fact'],'observed_at'=>$date];
            if(count($out)===20)break;
        }
        return $out;
    }
    public static function project(array $j,array $permitted,int $now):?array {
        $p=$j['provider']??null;$id=$j['provider_job_id']??null;
        if(!is_string($p)||!isset(self::SOURCES[$p])||($permitted[$p]??false)!==true||($j['origin']??null)!=='provider'
            ||($j['source_policy_id']??null)!=='provider_'.$p.'_source_link_only'||!self::text($id,300)||$id===''||!self::text($j['title']??null,180)||trim($j['title'])===''
            ||($j['company_name']??null)!==null&&!self::text($j['company_name'],255)
            ||!in_array($j['work_mode']??null,['remote','onsite','hybrid','unknown'],true)
            ||!in_array($j['trust_hold']??false,[false,0,'0'],true)||!in_array($j['renewal_hold']??false,[false,0,'0'],true)
            ||($j['from_fixture']??false)!==false||($j['migration_only']??false)!==false||!Jobs::visible($j,$now))return null;
        $route=$p==='himalayas'?hash('sha256',$id):$id;
        if(!preg_match('/^[A-Za-z0-9._-]{1,150}$/D',$route)||($j['id']??null)!=='provider:'.$p.':'.$route)return null;
        $source=Jobs::safeUrl($j['source_url']??null,self::SOURCES[$p]);$apply=Jobs::safeUrl($j['apply_url']??null);
        if($source===null||$apply===null||($p==='jobicy'&&$source!==$apply))return null;
        if(!self::exactUtc($j['first_seen_at']??null)||!self::exactUtc($j['last_seen_at']??null)||!self::exactUtc($j['last_verified_at']??null)
            ||$j['last_seen_at']<$j['first_seen_at']||$j['last_verified_at']<$j['first_seen_at']||strtotime($j['last_seen_at'])>$now||strtotime($j['last_verified_at'])>$now)return null;
        $country=Countries::alpha2($j['work_country']??null);
        if(in_array($j['work_mode'],['onsite','hybrid'],true)&&$country===null)return null;
        $geo=in_array($j['location_eligibility']??null,self::STATES,true)?$j['location_eligibility']:'unknown';
        $tz=in_array($j['time_zone_eligibility']??null,self::STATES,true)?$j['time_zone_eligibility']:'unknown';
        if($p==='jobicy')$tz='unknown';
        $evidence=self::evidence($j,$now);
        if(!$evidence){$geo='unknown';$tz='unknown';}
        // v1.5 requires checking contradictory job text before any confirmed India label.
        // The recovered adapter has no validated full-text evidence review; do not promote it.
        $elig=($geo==='not_allowed'||$tz==='not_allowed'||($j['eligible_from_in']??null)==='not_allowed')?'not_allowed':'unknown';
        $rights=$j['rights']??null;
        if(!is_array($rights)||($rights['attribution_required']??null)!==true||($rights['allow_jobposting_schema']??null)!==false||($rights['allow_resyndication']??null)!==false)return null;
        $salary=['salary_min'=>null,'salary_max'=>null,'salary_currency'=>null,'salary_period'=>null];
        if(Jobs::salaryLabel($j)!==null){foreach($salary as $key=>$unused)$salary[$key]=$j[$key]??null;}
        $date=static fn($v)=>self::exactUtc($v)&&strtotime($v)<=$now?$v:null;
        // Old Himalayas dates remain unknown; current contract explicitly distinguishes source update.
        return ['id'=>$j['id'],'origin'=>'provider','provider'=>$p,'provider_job_id'=>$id,'provider_route_key'=>$route,
            'source_name'=>ucfirst($p),'source_url'=>$source,'apply_url'=>$apply,'title'=>$j['title'],'company_name'=>$j['company_name']??null,
            'description'=>Jobs::text($j['description']??'',300),'work_mode'=>$j['work_mode'],'work_country'=>$country,'employer_country'=>Countries::alpha2($j['employer_country']??null),
            'eligible_from_in'=>$elig,'location_eligibility'=>$geo,'time_zone_eligibility'=>$tz,'eligibility_evidence'=>$evidence,'visa_sponsorship'=>'unknown',
            'source_published_at'=>$p==='himalayas'?null:$date($j['source_published_at']??null),'source_updated_at'=>$p==='himalayas'&&($j['provider_contract']??null)==='himalayas_2026_12'?$date($j['source_updated_at']??null):null,
            'first_seen_at'=>$j['first_seen_at'],'last_seen_at'=>$j['last_seen_at'],'last_verified_at'=>$j['last_verified_at'],'valid_through'=>$j['valid_through']??null,
            'availability'=>'active','display_status'=>'visible','rights'=>['attribution_required'=>true,'allow_jobposting_schema'=>false,'allow_resyndication'=>false],'reason_tags'=>[],'employment_type'=>self::text($j['employment_type']??null,48)?$j['employment_type']:null]+$salary;
    }
    public static function fromCache(string $path,array $permitted,int $now):array {
        if(!$permitted)return [];
        try{
            if(is_link($path)||!is_file($path))return [];
            $raw=@file_get_contents($path,false,null,0,16000001);
            if(!is_string($raw)||strlen($raw)>16000000)return [];
            $d=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            if(!is_array($d['jobs']??null)||!array_is_list($d['jobs'])||count($d['jobs'])>self::MAX_ROWS||!is_array($d['providers']??null))return [];
            $holdPath=dirname($path).'/quarantine.json';if(is_link($holdPath)||(is_file($holdPath)&&filesize($holdPath)>1000000))return [];
            $holds=Reports::quarantine(dirname($path));$rows=[];$duplicate=[];$seen=[];
            foreach($d['jobs'] as $j){
                if(!is_array($j)||!is_string($j['provider']??null)||($d['providers'][$j['provider']]['from_fixture']??null)!==false)continue;
                $identity=$j['id']??null;if(is_string($identity)){if(isset($seen[$identity]))$duplicate[$identity]=true;$seen[$identity]=true;}
                $r=self::project($j,$permitted,$now);if($r===null||array_key_exists($r['id'],$holds))continue;
                $rows[$r['id']]=$r;
            }
            foreach($duplicate as $id=>$unused)unset($rows[$id]);
            return self::ordered(array_values($rows));
        }catch(Throwable){return [];}
    }
    public static function ordered(array $rows):array {
        usort($rows,static fn($a,$b)=>strcmp($b['last_seen_at']??'', $a['last_seen_at']??'')?:strcmp($a['id'],$b['id']));return $rows;
    }
    /** Group only exact nonempty title/company/work-location tuples across providers.
     * The returned IDs are display hints, never combined source/application records. */
    public static function duplicateHints(array $rows):array {
        $groups=[];$out=[];
        foreach($rows as $j){
            $country=$j['work_country']??null;$company=$j['company_name']??null;$title=$j['title']??null;
            if(!is_string($title)||!is_string($company)||trim($title)===''||trim($company)===''||!is_string($country)||Countries::alpha2($country)!==$country)continue;
            $key=json_encode([strtolower(trim($title)),strtolower(trim($company)),$country,$j['work_mode']??null]);
            $groups[$key][]=$j;
        }
        foreach($groups as $group){
            if(count(array_unique(array_column($group,'provider')))<2)continue;
            foreach($group as $j)$out[$j['id']]=array_values(array_map(fn($x)=>$x['id'],array_filter($group,fn($x)=>$x['provider']!==$j['provider'])));
        }
        return $out;
    }
    /** Optional country filters use actual job location, not candidate residence. */
    public static function filters(array $q):array {
        $s=static fn($key)=>is_string($q[$key]??null)?trim($q[$key]):'';
        $query=Jobs::text($s('q'),100);$path=$s('path');$country=strtoupper($s('country'));$source=$s('source');$salary=$s('salary');$page=$s('page');
        return ['q'=>$query,'path'=>in_array($path,['all','remote_from_india','remote_other','onsite_abroad'],true)?$path:'all',
            'country'=>$country===''?'':(Countries::alpha2($country)===$country?$country:'invalid'),
            'source'=>in_array($source,['jobicy','himalayas','direct'],true)?$source:'',
            'salary'=>$salary==='disclosed'?'disclosed':'','page'=>preg_match('/^[1-9][0-9]{0,5}$/D',$page)?(int)$page:1];
    }
    public static function search(array $jobs,array $direct,array $f):array {
        $all=[];
        foreach($jobs as $j){
            if($f['source']!==''&&$f['source']!==$j['provider'])continue;
            if($f['country']!==''&&$f['country']!==($j['work_country']??null))continue;
            if($f['salary']==='disclosed'&&Jobs::salaryLabel($j)===null)continue;
            if($f['path']==='onsite_abroad'&&($j['work_country']??null)==='IN')continue;
            if(Jobs::search([$j],$f['q'],$f['path']))$all[]=['kind'=>'provider','job'=>$j];
        }
        foreach($direct as $j){
            if($f['source']!==''&&$f['source']!=='direct')continue;
            if($f['country']!==''&&$f['country']!==($j['work_country']??null))continue;
            if($f['salary']==='disclosed'&&Jobs::salaryLabel($j)===null)continue;
            if($f['q']!==''&&!str_contains(strtolower($j['title'].' '.$j['company_name']),strtolower($f['q'])))continue;
            if($f['path']==='remote_from_india')continue;
            if($f['path']==='remote_other'&&$j['work_mode']!=='remote')continue;
            if($f['path']==='onsite_abroad'&&(!in_array($j['work_mode'],['onsite','hybrid'],true)||!is_string($j['work_country']??null)||Countries::alpha2($j['work_country'])!==$j['work_country']||$j['work_country']==='IN'))continue;
            $all[]=['kind'=>'direct','job'=>$j];
        }
        $total=count($all);$pages=max(1,(int)ceil($total/self::PAGE_SIZE));$page=min($f['page'],$pages);
        return ['total'=>$total,'pages'=>$pages,'page'=>$page,'rows'=>array_slice($all,($page-1)*self::PAGE_SIZE,self::PAGE_SIZE)];
    }
    /** A range is never coerced into a point estimate; no gross/net inference. */
    public static function salaryPrefill(array $j,string $tool):?array {
        if(Jobs::salaryLabel($j)===null||!in_array($j['salary_period'],['month','year'],true))return null;
        $min=$j['salary_min']??null;$max=$j['salary_max']??null;
        if($min===null||$max===null||(float)$min!==(float)$max||!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',(string)$min)||!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',(string)$max))return null;
        if(!in_array($tool,['salary','compare'],true))return null;
        return ['amount'=>(string)$min,'currency'=>$j['salary_currency'],'period'=>$j['salary_period']==='year'?'annual':'monthly','basis'=>'unknown'];
    }
    /** Fixed read query; MasterJobStore adds current policy-generation and local hold checks. */
    public const MASTER_QUERY="SELECT j.id AS db_id,j.origin,j.provider_job_id,j.title,j.company_name,j.description_sanitized,j.work_mode,j.work_country,j.employer_country,j.india_eligibility_state,j.timezone_eligibility_state,j.eligibility_evidence_json,j.salary_min,j.salary_max,j.salary_currency,j.salary_period,j.source_url,j.apply_url,j.source_published_at,j.source_updated_at,j.first_seen_at,j.last_seen_at,j.last_verified_at,j.valid_through,j.availability,j.display_status,j.trust_hold,j.renewal_hold,j.source_metadata_json,j.employment_type,p.slug AS provider,p.enabled AS policy_enabled,p.emergency_hold,p.requires_attribution,p.allow_jobposting_schema,p.allow_resyndication,p.terms_reviewed_at,p.terms_evidence_ref,p.policy_version,p.policy_url FROM jobs j JOIN source_policies p ON p.id=j.source_policy_id WHERE j.origin='provider' AND j.display_status='visible' AND j.availability='active' AND j.trust_hold=0 AND j.renewal_hold=0 AND p.enabled=1 AND p.emergency_hold=0 AND j.last_verified_at>=? AND j.last_verified_at<=? AND (j.valid_through IS NULL OR j.valid_through>?) ORDER BY j.last_seen_at DESC,j.id LIMIT 10001";
    public static function shadow(PDO $pdo,array $permitted,int $now):array {
        // Only aggregate row counts, never emit job records or evidence contents from this CLI boundary.
        $s=$pdo->prepare(self::MASTER_QUERY);$s->execute([gmdate('Y-m-d H:i:s',$now-Jobs::MAX_AGE_SECONDS),gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now)]);
        $count=0;$eligible=0;$ids=[];
        while($r=$s->fetch(PDO::FETCH_ASSOC)){
            if(++$count>self::MAX_ROWS)throw new RuntimeException('Master read bound exceeded');
            $p=self::projectMasterRow($r,$permitted,$now);
            if($p!==null){if(isset($ids[$p['id']]))throw new RuntimeException('Conflicting master identity');$ids[$p['id']]=true;$eligible++;}
        }
        return ['selected_rows'=>$count,'shape_eligible_rows'=>$eligible,'public_switch_enabled'=>false,'native_read_only_shadow'=>true];
    }
    public static function projectMasterRow(array $r,array $permitted,int $now):?array {
        $p=$r['provider']??null;$id=$r['provider_job_id']??null;
        if(!is_string($p)||!is_string($id)||!in_array($r['policy_enabled']??null,[1,'1'],true)||!in_array($r['emergency_hold']??null,[0,'0'],true)||!in_array($r['requires_attribution']??null,[1,'1'],true)||!in_array($r['allow_jobposting_schema']??null,[0,'0'],true)||!in_array($r['allow_resyndication']??null,[0,'0'],true))return null;
        foreach(['terms_evidence_ref','policy_version','policy_url'] as $key)if(!is_string($r[$key]??null)||trim($r[$key])==='')return null;
        $utc=static fn($v)=>is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$v)?str_replace(' ','T',$v).'Z':null;
        $review=$utc($r['terms_reviewed_at']??null);
        if(!self::exactUtc($review)||strtotime($review)>$now||strtotime($review)<$now-30*86400)return null;
        $meta=json_decode((string)($r['source_metadata_json']??''),true);
        // No imported legacy snapshot or fixture may qualify. Missing provenance is unknown.
        if(!is_array($meta)||($meta['fixture_only']??null)!==false||($meta['migration_only']??false)!==false)return null;
        $j=$r;$j['provider_contract']=$meta['normalized']['provider_contract']??null;$j['source_policy_id']='provider_'.$p.'_source_link_only';$j['id']='provider:'.$p.':'.($p==='himalayas'?hash('sha256',$id):$id);
        foreach(['source_published_at','source_updated_at','first_seen_at','last_seen_at','last_verified_at','valid_through'] as $key){$j[$key]=$utc($r[$key]??null);if(($r[$key]??null)!==null&&(!self::exactUtc($j[$key])))return null;}
        $j['description']=$r['description_sanitized']??'';$j['location_eligibility']=$r['india_eligibility_state']??'unknown';$j['time_zone_eligibility']=$r['timezone_eligibility_state']??'unknown';
        $j['eligibility_evidence']=json_decode((string)($r['eligibility_evidence_json']??''),true)?:[];
        $j['rights']=['attribution_required'=>true,'allow_jobposting_schema'=>false,'allow_resyndication'=>false];
        return self::project($j,$permitted,$now);
    }
}
