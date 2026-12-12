<?php
declare(strict_types=1);

require_once __DIR__.'/mill_recovery_core.php';

function tt_discord_production_label(string $label,int $width): string {
    $label=trim((string)preg_replace('/[\x00-\x1f\x7f`]+/u',' ',$label));
    return mb_strimwidth($label,0,$width,'…','UTF-8');
}

/** Discord renders fixed-width tables inside code blocks. Keep every part inline. */
function tt_discord_production_messages(array $run,string $heading='Production saved'): array {
    $outputs=mr_output_rows($run);
    $input=mr_consumption_kg($run);
    $products=[];$ready=0.;
    foreach($outputs as $row){
        if($row['kind']==='finished')$ready+=$row['kg'];
        $name=(string)$row['product'];
        $products[$name]=($products[$name]??0.)+$row['kg'];
    }
    $inputLabel=mr_is_calculated($run)?'Input (calculated)':'Input (recorded)';
    $rows=[[$inputLabel,$input],['Ready rice total',$ready]];
    foreach($products as $name=>$kg)$rows[]=[(string)$name,$kg];
    $complete=$run['shiftEntriesComplete']??!mr_is_calculated($run);
    $details=implode(' | ',array_filter([
        $run['entity']??'TTI',$run['millName']??$run['locationName']??'', $run['date']??'', $run['shift']??'',
        $run['sourceVariety']??$run['variety']??'',
    ]));
    $title=$heading."\n".tt_discord_production_label($details,130)."\n"
        .($complete?'Complete':'Provisional — shift in progress');
    $header="```\nProduct                         Weight kg   % input\n---------------------------------------------------\n";
    $messages=[];$page=$header;
    foreach($rows as [$name,$kg]){
        $name=tt_discord_production_label($name,29);
        $kgText=$kg===null?'—':rtrim(rtrim(number_format($kg,3),'0'),'.');
        $percent=$input>0&&$kg!==null?number_format(100*$kg/$input,2).'%':'—';
        $line=$name.str_repeat(' ',30-mb_strwidth($name,'UTF-8'))
            .str_pad($kgText,12,' ',STR_PAD_LEFT).str_pad($percent,10,' ',STR_PAD_LEFT)."\n";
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
