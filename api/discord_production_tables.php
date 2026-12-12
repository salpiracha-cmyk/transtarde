<?php
declare(strict_types=1);

require_once __DIR__.'/mill_recovery_core.php';

function tt_discord_production_label(string $label,int $width): string {
    $label=trim((string)preg_replace('/[\x00-\x1f\x7f`]+/u',' ',$label));
    return mb_strimwidth($label,0,$width,'…','UTF-8');
}

function tt_discord_production_wrap(string $label,int $width): array {
    $lines=[];
    while(mb_strwidth($label,'UTF-8')>$width){
        $part=mb_strimwidth($label,0,$width,'','UTF-8');
        $space=mb_strrpos($part,' ',0,'UTF-8');
        $slash=mb_strrpos($part,'/',0,'UTF-8');
        $break=max($space===false?0:$space,$slash===false?0:$slash+1);
        if($break>0)$part=mb_substr($part,0,$break,'UTF-8');
        $lines[]=$part;
        $label=ltrim(mb_substr($label,mb_strlen($part,'UTF-8'),null,'UTF-8'));
    }
    return [...$lines,$label];
}

/** Keep the table within a mobile Discord message gutter. */
function tt_discord_production_messages(array $run,string $heading='Production saved'): array {
    $input=mr_consumption_kg($run);
    $ready=[];$products=[];
    foreach(mr_output_rows($run) as $row){
        $name=(string)$row['product'];
        if($row['kind']==='finished')$ready[$name]=($ready[$name]??0.)+$row['kg'];
        else $products[$name]=($products[$name]??0.)+$row['kg'];
    }
    $rows=[['Input',$input]];
    if(count($ready)<=1){
        $brand=preg_replace('/^ready rice\s*[—-]?\s*/iu','',(string)array_key_first($ready));
        $rows[]=['Ready rice',array_sum($ready),$brand];
    }else{
        $rows[]=['Ready total',array_sum($ready)];
        foreach($ready as $name=>$kg)$rows[]=['Ready rice',$kg,preg_replace('/^ready rice\s*[—-]?\s*/iu','',$name)];
    }
    foreach($products as $name=>$kg){
        $name=preg_replace('/\s*[—-]\s*LOCAL$/iu',' Local',(string)$name);
        $rows[]=[preg_replace('/\s*\/\s*/u','/',$name),$kg];
    }
    $complete=$run['shiftEntriesComplete']??!mr_is_calculated($run);
    $date=(string)($run['date']??'');
    if(mr_valid_date($date))$date=(new DateTimeImmutable($date))->format('d M Y');
    $mill=$run['millName']??$run['locationName']??$run['entity']??'TTI';
    $details=array_filter([$mill,$date.(!empty($run['shift'])?' · '.$run['shift']:''),$run['sourceVariety']??$run['variety']??'']);
    $title='**'.$heading."**\n".implode("\n",array_map(static fn($text)=>tt_discord_production_label((string)$text,56),$details))
        ."\n".($complete?'Complete':'**Provisional**').' · '.(mr_is_calculated($run)?'Calculated input':'Recorded input');
    $header="```\nProduct          kg %input\n--------------------------\n";
    $messages=[];$page=$header;
    foreach($rows as $row){
        [$name,$kg]=$row;$brand=$row[2]??'';
        $kgText=$kg===null?'—':rtrim(rtrim(number_format($kg,3),'0'),'.');
        if(strlen($kgText)>7)$kgText=str_replace(',','',$kgText);
        $percent=$input>0&&$kg!==null?number_format(100*$kg/$input,2,'.','').'%':'—';
        $figures=str_repeat(' ',max(0,7-mb_strwidth($kgText))) . $kgText
            .' '.str_repeat(' ',max(0,7-mb_strwidth($percent))).$percent;
        $labelWidth=max(1,25-mb_strwidth($figures));
        $label=tt_discord_production_label($name,125);
        $lines=tt_discord_production_wrap($label,$labelWidth);
        $first=array_shift($lines);
        $line=$first.str_repeat(' ',$labelWidth-mb_strwidth($first)).' '.$figures."\n";
        foreach($lines as $continuation)$line.=' '.$continuation."\n";
        if($brand!==''){
            foreach(tt_discord_production_wrap(tt_discord_production_label($brand,125),24) as $brandLine)
                $line.='  '.$brandLine."\n";
        }
        if(mb_strlen($title."\n".$page.$line)>1750){
            $messages[]=$title."\n".$page."```";
            $page=$header;
        }
        $page.=$line;
    }
    $messages[]=$title."\n".$page."```";
    return $messages;
}

function tt_discord_production_table_jobs(string $key,string $hash,array $messages): iterable {
    if(count($messages)===1){
        yield ['key'=>$key,'hash'=>$hash,'text'=>$messages[0]];
        return;
    }
    $partKeys=[];
    foreach($messages as $index=>$message){
        $partKey='production-table-part|'.$key.'|'.$index;
        $partKeys[]=$partKey;
        yield ['key'=>$partKey,'hash'=>$hash,'text'=>$message];
    }
    yield ['key'=>$key,'hash'=>$hash,'markOnly'=>true,'requiresParts'=>$partKeys];
}
