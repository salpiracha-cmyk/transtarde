<?php
declare(strict_types=1);

const ALB_CACHE_BYTES = 2 * 1024 * 1024;

/** Sixteen private slots bound total storage; a collision is simply a miss. */
function alb_cache_path(string $directory, string $key): string {
    return $directory.'/'.substr($key, 0, 1).'.cache';
}

function alb_cache_read(string $directory, string $key, int $page): ?string {
    $path=alb_cache_path($directory,$key);
    if(is_link(dirname($directory))||is_link($directory)||is_link($path))return null;
    $handle=@fopen($path,'rb');
    if(!$handle)return null;
    try{
        $line=fgets($handle,2048);
        $index=$line===false?null:json_decode($line,true);
        if(($index['key']??null)!==$key||($index['expires']??0)<time())return null;
        [$offset,$length]=$index['pages'][$page]??[null,null];
        if(!is_int($offset)||!is_int($length)||$offset<0||$length<1||$offset+$length>ALB_CACHE_BYTES)return null;
        if(fseek($handle,$offset,SEEK_CUR)!==0)return null;
        $result=stream_get_contents($handle,$length);
        return is_string($result)&&strlen($result)===$length?$result:null;
    }finally{fclose($handle);}
}

function alb_cache_write(string $directory, string $key, array $pages): void {
    $payload='';$offsets=[];
    foreach($pages as $page=>$body){
        $length=strlen($body);
        if($length===0||strlen($payload)+$length>ALB_CACHE_BYTES)break;
        $offsets[$page]=[strlen($payload),$length];
        $payload.=$body;
    }
    if(count($offsets)<2||is_link(dirname($directory))||is_link($directory))return;
    if(!is_dir($directory)&&!@mkdir($directory,0700,true)&&!is_dir($directory))return;
    $tmp=@tempnam($directory,'.ledger-');
    if($tmp===false)return;
    try{
        if(dirname($tmp)!==realpath($directory)||!@chmod($tmp,0600))return;
        $data=json_encode(['key'=>$key,'expires'=>time()+120,'pages'=>$offsets])."\n".$payload;
        if(@file_put_contents($tmp,$data)===strlen($data))@rename($tmp,alb_cache_path($directory,$key));
    }finally{if(is_file($tmp))@unlink($tmp);}
}
