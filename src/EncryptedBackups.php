<?php
declare(strict_types=1);
/** Complete encrypted generations of the existing private file state; no DB/host backup claim. */
final class EncryptedBackups
{
    private const MAGIC="OJBACKUP1\n";
    private const SOURCES=['jobs.json','coverage.ndjson','role_coverage.ndjson','reports.json','quarantine.json','moderation_audit.ndjson','report_rate.json','analytics_daily.json','owner_rate.json'];
    private const MAX_BYTES=16*1024*1024;
    private const MAX_CIPHER=24*1024*1024;

    public static function key(string $path,string $appRoot):string
    {
        if(!extension_loaded('sodium'))throw new RuntimeException('Sodium is required for encrypted backups');
        $root=realpath($appRoot);
        if($root===false||$path===''||realpath($path)!==$path||!is_file($path)||is_link($path)
            ||str_starts_with($path,$root.'/')||(fileperms($path)&0777)!==0600||filesize($path)>65)
            throw new RuntimeException('A canonical, external private 0600 key file is required');
        $hex=file_get_contents($path);
        if(!is_string($hex)||!preg_match('/\A[0-9a-fA-F]{64}\n?\z/D',$hex))throw new RuntimeException('Invalid private backup key');
        return hex2bin(trim($hex));
    }
    private static function dir(string $storage,bool $create):string
    {
        if(!is_dir($storage)||is_link($storage)||realpath($storage)!==$storage)throw new RuntimeException('Canonical private storage directory required');
        $dir=$storage.'/encrypted-backups';
        if(is_link($dir))throw new RuntimeException('Linked backup directory refused');
        if($create&&!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('Cannot create backup directory');
        if(!is_dir($dir)||(fileperms($dir)&0777)!==0700)throw new RuntimeException('Private 0700 backup directory required');
        return $dir;
    }
    private static function locked(string $dir,callable $fn):mixed
    {
        $path=$dir.'/.lock';
        if(is_link($path)|| (file_exists($path)&&!is_file($path)))throw new RuntimeException('Unsafe backup lock');
        $h=fopen($path,'c+b');
        if($h===false)throw new RuntimeException('Backup lock unavailable');
        try{
            if(!chmod($path,0600)||!flock($h,LOCK_EX))throw new RuntimeException('Backup lock unavailable');
            return $fn();
        }finally{flock($h,LOCK_UN);fclose($h);}
    }
    private static function generations(string $dir):array
    {
        $paths=glob($dir.'/snapshot-*.ojb');if($paths===false)throw new RuntimeException('Cannot enumerate generations');
        sort($paths,SORT_STRING);
        foreach($paths as $path)if(!preg_match('/\Asnapshot-[0-9]{12}\.ojb\z/D',basename($path))||is_link($path)||!is_file($path)||(fileperms($path)&0777)!==0600)
            throw new RuntimeException('Unsafe backup generation');
        return $paths;
    }
    private static function readBounded(string $path,int $max):string
    {
        if(is_link($path)||!is_file($path))throw new RuntimeException('Unsafe backup input');
        $raw=file_get_contents($path,false,null,0,$max+1);
        if(!is_string($raw)||strlen($raw)>$max)throw new RuntimeException('Backup size budget exceeded');
        return $raw;
    }
    private static function decode(string $path,string $key,?string $expectedName=null):array
    {
        $raw=self::readBounded($path,self::MAX_CIPHER);
        $offset=strlen(self::MAGIC);
        if(!str_starts_with($raw,self::MAGIC)||strlen($raw)<$offset+SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES)
            throw new RuntimeException('Invalid encrypted backup header');
        $nonce=substr($raw,$offset,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain=sodium_crypto_secretbox_open(substr($raw,$offset+SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$key);
        if($plain===false)throw new RuntimeException('Backup authentication failed');
        $doc=json_decode($plain,true,32,JSON_THROW_ON_ERROR);
        unset($plain);
        if(!is_array($doc)||($doc['format']??null)!==1||($doc['generation']??null)!==($expectedName??basename($path))||!is_array($doc['files']??null)||!$doc['files']||!is_string($doc['created_at']??null))throw new RuntimeException('Invalid backup manifest');
        $decoded=[];$total=0;
        foreach($doc['files'] as $name=>$row){
            if(!in_array($name,self::SOURCES,true)||!is_array($row)||!is_string($row['data']??null)||!is_string($row['sha256']??null))throw new RuntimeException('Invalid backup record');
            $bytes=base64_decode($row['data'],true);
            if($bytes===false||hash('sha256',$bytes)!==$row['sha256'])throw new RuntimeException('Backup record digest mismatch');
            $total+=strlen($bytes);if($total>self::MAX_BYTES)throw new RuntimeException('Restored bytes exceed limit');
            $decoded[$name]=$bytes;
        }
        return ['generation'=>$doc['generation'],'created_at'=>$doc['created_at'],'files'=>$decoded];
    }
    public static function create(string $storage,string $key):array
    {
        $dir=self::dir($storage,true);
        return self::locked($dir,function()use($storage,$dir,$key){
            $old=self::generations($dir);
            // Do not rotate previous generations if the current key cannot restore them.
            foreach($old as $path)self::decode($path,$key);
            $n=$old?(int)substr(basename(end($old)),9,12)+1:1;
            if($n>999999999999)throw new RuntimeException('Backup generation exhausted');
            $name=sprintf('snapshot-%012d.ojb',$n);$files=[];$total=0;
            foreach(self::SOURCES as $source){
                $path=$storage.'/'.$source;
                if(is_link($path))throw new RuntimeException('Linked source refused');
                if(!file_exists($path))continue;
                $bytes=self::readBounded($path,self::MAX_BYTES-$total);
                $total+=strlen($bytes);$files[$source]=['data'=>base64_encode($bytes),'sha256'=>hash('sha256',$bytes)];
                unset($bytes);
            }
            if(!$files)throw new RuntimeException('No private file state to snapshot');
            $created=gmdate('c');
            $plain=json_encode(['format'=>1,'generation'=>$name,'created_at'=>$created,'files'=>$files],JSON_THROW_ON_ERROR);
            $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher=self::MAGIC.$nonce.sodium_crypto_secretbox($plain,$nonce,$key);unset($plain);
            if(strlen($cipher)>self::MAX_CIPHER)throw new RuntimeException('Encrypted size budget exceeded');
            $tmp=tempnam($dir,'cipher-');if($tmp===false)throw new RuntimeException('Temporary encrypted file unavailable');
            try{
                if(!chmod($tmp,0600))throw new RuntimeException('Cannot protect encrypted file');
                $h=fopen($tmp,'wb');if($h===false)throw new RuntimeException('Cannot write encrypted backup');
                try{if(fwrite($h,$cipher)!==strlen($cipher)||!fflush($h)||!fsync($h))throw new RuntimeException('Encrypted backup write failed');}finally{fclose($h);}
                self::decode($tmp,$key,$name);
                if(file_exists($dir.'/'.$name)||!rename($tmp,$dir.'/'.$name))throw new RuntimeException('Cannot publish backup generation');
                // Retain two complete, authenticated generations, not per-file mixtures.
                foreach(array_slice($old,0,max(0,count($old)-1)) as $path)if(!unlink($path))throw new RuntimeException('Encrypted backup retention failed');
            }finally{if(is_file($tmp))unlink($tmp);}
            return ['generation'=>$name,'files'=>array_keys($files),'created_at'=>$created,'encrypted'=>true];
        });
    }
    public static function drill(string $storage,string $key):array
    {
        $dir=self::dir($storage,false);
        return self::locked($dir,function()use($dir,$key){
            $paths=self::generations($dir);if(!$paths)throw new RuntimeException('No encrypted restore points');
            $results=[];
            foreach($paths as $path){
                $doc=self::decode($path,$key);
                $tmp=sys_get_temp_dir().'/oj-encrypted-restore-'.bin2hex(random_bytes(12));
                if(!mkdir($tmp,0700))throw new RuntimeException('Cannot create isolated restore directory');
                try{
                    foreach($doc['files'] as $name=>$bytes){
                        $out=$tmp.'/'.$name;
                        $h=fopen($out,'xb');if($h===false)throw new RuntimeException('Cannot create restore file');
                        try{if(!chmod($out,0600)||fwrite($h,$bytes)!==strlen($bytes)||!fflush($h))throw new RuntimeException('Restore write failed');}finally{fclose($h);}
                        if(hash_file('sha256',$out)!==hash('sha256',$bytes))throw new RuntimeException('Restore digest mismatch');
                    }
                    $results[]=['generation'=>$doc['generation'],'files'=>array_keys($doc['files']),'created_at'=>$doc['created_at']];
                }finally{foreach(glob($tmp.'/*')?:[] as $file)unlink($file);rmdir($tmp);}
            }
            return $results;
        });
    }
}
