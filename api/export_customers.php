<?php
declare(strict_types=1);
require dirname(__DIR__) . '/auth_store.php';
require_once __DIR__.'/export_permission_policy.php';
require_once __DIR__.'/operations_scope.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function customer_respond(array $data, int $status=200): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); exit; }
function customer_text(mixed $v,int $max=1200): string { if(is_array($v)||is_object($v)) return ''; return substr(trim((string)$v),0,$max); }
function customer_bool(mixed $v): bool { return $v===true||$v===1||$v==='1'||in_array(strtolower(trim((string)$v)),['yes','true','on'],true); }
function customer_identity(string $value): string { return strtolower((string)preg_replace('/[^a-z0-9]+/i','',trim($value))); }
function customer_roles(string $roles): string {
    $items=preg_split('/\s*[;,\n]+\s*/',$roles)?:[]; $items=array_values(array_unique(array_filter(array_map('trim',$items))));
    if(!array_filter($items,fn($r)=>preg_match('/\bexport\s*buyer\b/i',$r))) array_unshift($items,'Export Buyer');
    return implode('; ',$items);
}
function customer_row(array $row): array {
    $v=array_values(is_array($row['values']??null)?$row['values']:[]); while(count($v)<22)$v[]='';
    $notifies=[]; if($v[9]!==''){ $d=json_decode((string)$v[9],true); if(is_array($d))$notifies=$d; }
    $advanced=[];$warnings=[];
    foreach([16=>'contacts',17=>'consignees',18=>'additionalNotifies',19=>'documentAddresses'] as $field=>$key){
        try{$advanced[$key]=tt_export_customer_collection($v[$field],$field);}catch(InvalidArgumentException $e){$advanced[$key]=[];$warnings[]=$e->getMessage();}
    }
    return $advanced+[
        'defaultCurrency'=>strtoupper(trim((string)$v[20])),'customerInstructions'=>(string)$v[21],'advancedWarnings'=>$warnings,
        'masterId'=>(string)($row['id']??''),'name'=>(string)$v[0],'code'=>(string)$v[1],'roles'=>(string)$v[2],
        'address'=>(string)$v[3],'country'=>(string)$v[4],'email'=>(string)$v[5],'phone'=>(string)$v[6],'tax'=>(string)$v[7],
        'packingDefault'=>(string)($v[8]?:'KG'),'notifies'=>$notifies,'status'=>(string)($v[10]?:'Active'),'notes'=>(string)$v[11],
        'showCountry'=>customer_bool($v[12]),'showEmail'=>customer_bool($v[13]),'showPhone'=>customer_bool($v[14]),'showTax'=>customer_bool($v[15]),
    ];
}
function customer_can_write(array $user): bool {
    if(($user['role']??'')==='Super Admin')return true; $g=$user['permissions']['Exports']??[]; if($g==='all')return true;if(!is_array($g))return false;
    if(in_array('Create',$g,true)||in_array('Edit',$g,true))return true;
    foreach(['customers','contracts','contract'] as $icon){$a=$g[$icon]??[];if($a==='all')return true;if(is_array($a)&&(in_array('Create',$a,true)||in_array('Edit',$a,true)))return true;}return false;
}
function customer_db_env(string $name): string { $c='TT_'.$name;if(defined($c))return(string)constant($c);$v=getenv($c);return$v===false?'':(string)$v; }
function customer_export_state(): ?array {
    try{
        $host=customer_db_env('DB_HOST');$name=customer_db_env('DB_NAME');$dbUser=customer_db_env('DB_USER');$pass=customer_db_env('DB_PASS');
        if($host!==''&&$name!==''&&$dbUser!==''){
            $db=new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4",$dbUser,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
            $q=$db->prepare('SELECT payload FROM tt_operation_records WHERE storage_key=? LIMIT 1');$q->execute(['transtrade_export_v3_operational']);$payload=$q->fetchColumn();
            if(is_string($payload)&&$payload!==''){ $root=json_decode($payload,true);return is_array($root)?$root:null; }
        }
    }catch(Throwable $e){}
    $path=rtrim((string)TT_DATA_DIR,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'operations.json'; if(!is_file($path))return null;$raw=@file_get_contents($path);if(!is_string($raw)||$raw==='')return null;
    $store=json_decode($raw,true);if(!is_array($store))return null;$payload=$store['values']['transtrade_export_v3_operational']??null;if(!is_string($payload)||$payload==='')return null;$root=json_decode($payload,true);return is_array($root)?$root:null;
}
function customer_is_used(array $masterRow): bool {
    $root=customer_export_state();if(!$root)return false;$v=$masterRow['values']??[];$mid=(string)($masterRow['id']??'');$name=strtolower(trim((string)($v[0]??'')));$code=strtoupper(trim((string)($v[1]??'')));$local=null;
    foreach((array)($root['customers']??[]) as $c){if(!is_array($c))continue;if(($mid!==''&&(string)($c['masterId']??'')===$mid)||($name!==''&&strtolower(trim((string)($c['name']??'')))===$name)||($code!==''&&strtoupper(trim((string)($c['code']??'')))===$code)){$local=$c;break;}}
    $localId=(string)($local['id']??'');foreach((array)($root['contracts']??[]) as $c){if(!is_array($c))continue;if(($localId!==''&&(string)($c['customerId']??'')===$localId)||($name!==''&&strtolower(trim((string)($c['customer']??'')))===$name))return true;}
    foreach((array)($root['shipments']??[]) as $s)if(is_array($s)&&$name!==''&&strtolower(trim((string)($s['buyer']??'')))===$name)return true;return false;
}
function customer_rows(): array { $m=tt_list_masters();$rows=is_array($m['export_customers']??null)?$m['export_customers']:[];$out=[];foreach($rows as $row)$out[]=customer_row($row);usort($out,fn($a,$b)=>strcasecmp($a['name'],$b['name']));return$out; }

function customer_register_bl_notifies(array $user,array $body): array {
    if(!ep_can($user,'bl','Create')&&!ep_can($user,'bl','Edit')){
        customer_respond(['ok'=>false,'error'=>'B/L Draft Create or Edit permission is required.'],403);
    }
    $shipmentId=customer_text($body['shipmentId']??'',120);
    $ids=$body['partyIds']??null;
    if($shipmentId===''||!is_array($ids)||!array_is_list($ids)||!$ids||array_filter($ids,static fn($id)=>!is_string($id)||$id==='')){
        throw new InvalidArgumentException('Select saved notify parties from the B/L Draft.');
    }
    $wanted=array_fill_keys($ids,true);
    $root=ep_operations_root();
    $lot=ep_index((array)($root['shipments']??[]))[$shipmentId]??null;
    if(!$lot||($lot['kind']??'')!=='lot'||!empty($lot['completed'])||!empty($lot['cancelled'])||empty($lot['bl']['draftSaved'])||!os_scope($user,$lot,$root,false)){
        customer_respond(['ok'=>false,'error'=>'The saved B/L Draft is unavailable. Reopen the shipment and retry.'],404);
    }
    $parties=[];
    foreach((array)($lot['bl']['additionalNotifyParties']??[]) as $party){
        if(is_array($party)&&isset($wanted[$party['id']??''])&&empty($party['masterId']))$parties[$party['id']]=$party;
    }
    if(count($parties)!==count($wanted))throw new InvalidArgumentException('The saved notify parties changed. Reopen the B/L Draft before retrying.');
    $masters=(array)(tt_list_masters()['export_customers']??[]);
    $contains=static function(array $rows,string $name): bool {
        $key=customer_identity($name);
        foreach($rows as $row)if($key===customer_identity((string)($row['values'][0]??'')))return true;
        return false;
    };
    $created=0;
    foreach($parties as $party){
        $name=customer_text($party['name']??'',220);$address=customer_text($party['address']??'',1200);
        if(customer_identity($name)===''||$address==='')throw new InvalidArgumentException('Notify party name and address are required.');
        if($contains($masters,$name))continue;
        if(!tt_user_can_master($user,'export_customers','Create')){
            customer_respond(['ok'=>false,'error'=>'Export Customer Master Create permission is required to register a new company.'],403);
        }
        $code=strtoupper(substr(preg_replace('/[^A-Za-z]/','',$name)?:'CUS',0,6).'-'.substr(hash('sha256',customer_identity($name)),0,8));
        $country=customer_text($party['country']??'',180);$email=customer_text($party['email']??'',220);$phone=customer_text($party['phone']??'',120);
        $values=[$name,$code,'Export Buyer; Notify Party',$address,$country,$email,$phone,'','KG','[]','Active','',$country!==''?'Yes':'No',$email!==''?'Yes':'No',$phone!==''?'Yes':'No','No','','','','','',''];
        try{tt_create_master('export_customers',$values);}
        catch(InvalidArgumentException $error){
            $masters=(array)(tt_list_masters()['export_customers']??[]);
            if($contains($masters,$name))continue; // Another request created this company first.
            throw $error;
        }
        $masters[]=['values'=>$values];$created++;
        tt_audit((int)$user['id'],(string)$user['username'],'Created B/L notify customer master '.$name);
    }
    return ['ok'=>true,'created'=>$created];
}

try{
    $user=tt_require_login();if(($user['role']??'')!=='Super Admin'&&!tt_user_can_open_module($user,'Exports'))customer_respond(['ok'=>false,'error'=>'Exports access required.'],403);
    if($_SERVER['REQUEST_METHOD']==='GET'){
        $view=tt_user_can_master($user,'export_customers','View');
        if(!$view&&!tt_user_can_master($user,'export_customers','Use'))customer_respond(['ok'=>false,'error'=>'Customer Master View or Use permission required.'],403);
        tt_release_read_session();$rows=customer_rows();
        if(!$view)foreach($rows as &$row){unset($row['notes'],$row['contacts'],$row['validationWarnings']);}unset($row);
        customer_respond(['ok'=>true,'customers'=>$rows]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')customer_respond(['ok'=>false,'error'=>'Method not allowed.'],405);
    $body=json_decode(file_get_contents('php://input')?:'{}',true);if(!is_array($body)||!tt_verify_csrf((string)($body['csrf']??'')))customer_respond(['ok'=>false,'error'=>'Your session expired. Refresh and try again.'],419);
    $action=(string)($body['action']??'');
    if($action==='register_bl_notifies')customer_respond(customer_register_bl_notifies($user,$body));
    if(!customer_can_write($user))customer_respond(['ok'=>false,'error'=>'Create or Edit permission for Customers / Sales Contracts is required.'],403);
    $masters=tt_list_masters();$partyRows=is_array($masters['export_customers']??null)?$masters['export_customers']:[];
    if($action==='upsert'){
        $input=is_array($body['customer']??null)?$body['customer']:[];$mode=(string)($body['mode']??'edit');$mid=customer_text($input['masterId']??'',80);$name=customer_text($input['name']??'',220);$address=customer_text($input['address']??'',1200);
        if($name===''||$address==='')throw new InvalidArgumentException('Customer name and address are required.');
        $code=strtoupper(preg_replace('/[^A-Z0-9-]/i','',customer_text($input['code']??'',24))?:'');if($code==='')$code=strtoupper(substr(preg_replace('/[^A-Za-z]/','',$name)?:'CUS',0,6));
        $incoming=[$name,$code,customer_roles(customer_text($input['roles']??'Export Buyer',500)),$address,customer_text($input['country']??'',180),customer_text($input['email']??'',220),customer_text($input['phone']??'',120),customer_text($input['tax']??'',220),strtoupper(customer_text($input['packingDefault']??'KG',8))==='LB'?'LB':'KG',tt_export_customer_notify_json($input['notifies']??[]),in_array(strtolower(customer_text($input['status']??'Active',20)),['inactive','archived'],true)?'Inactive':'Active',customer_text($input['notes']??'',1200),customer_bool($input['showCountry']??false)?'Yes':'No',customer_bool($input['showEmail']??false)?'Yes':'No',customer_bool($input['showPhone']??false)?'Yes':'No',customer_bool($input['showTax']??false)?'Yes':'No','','','','','',''];
        $match=null;foreach($partyRows as $row){$v=$row['values']??[];if(($mid!==''&&(string)($row['id']??'')===$mid)||($mid===''&&customer_identity((string)($v[0]??''))===customer_identity($name))||($mid===''&&$code!==''&&strcasecmp((string)($v[1]??''),$code)===0)){$match=$row;break;}}
        if(!tt_user_can_master($user,'export_customers',$match?'Edit':'Create'))customer_respond(['ok'=>false,'error'=>'The corresponding Export Customer Master permission is required.'],403);$created=false;if($match){$existing=array_values(is_array($match['values']??null)?$match['values']:[]);while(count($existing)<22)$existing[]='';for($i=0;$i<16;$i++){if($mode!=='sync'||($incoming[$i]!==''&&!($i===10&&$existing[$i]!=='')))$existing[$i]=$incoming[$i];}if($existing[2]==='')$existing[2]='Export Buyer';if($existing[8]==='')$existing[8]='KG';if($existing[10]==='')$existing[10]='Active';$values=$existing;tt_update_master('export_customers',(string)$match['id'],$values);$mid=(string)$match['id'];tt_audit((int)$user['id'],(string)$user['username'],'Updated Export customer master '.$name);}else{$mid=tt_create_master('export_customers',$incoming);$created=true;tt_audit((int)$user['id'],(string)$user['username'],'Created Export customer master '.$name);}
        customer_respond(['ok'=>true,'created'=>$created,'customer'=>customer_row(['id'=>$mid,'values'=>$values??$incoming]),'customers'=>customer_rows()]);
    }
    if($action==='delete'){
        if(!tt_user_can_master($user,'export_customers','Deactivate'))customer_respond(['ok'=>false,'error'=>'Export Customer Master Deactivate permission is required.'],403);
        $mid=customer_text($body['masterId']??'',80);if($mid==='')throw new InvalidArgumentException('Select a customer.');$match=null;foreach($partyRows as $row)if((string)($row['id']??'')===$mid){$match=$row;break;}if(!$match)throw new InvalidArgumentException('Customer master record not found.');
        $v=array_values(is_array($match['values']??null)?$match['values']:[]);while(count($v)<16)$v[]='';$used=customer_is_used($match)||!empty($body['used']);if($used){$v[10]='Inactive';tt_update_master('export_customers',$mid,$v);tt_audit((int)$user['id'],(string)$user['username'],'Archived used Export customer '.$v[0]);customer_respond(['ok'=>true,'archived'=>true,'message'=>'Customer is used in export history and was archived instead of erased.','customers'=>customer_rows()]);}
        tt_delete_master('export_customers',$mid);tt_audit((int)$user['id'],(string)$user['username'],'Deleted unused Export customer '.$v[0]);customer_respond(['ok'=>true,'deleted'=>true,'message'=>'Unused customer deleted.','customers'=>customer_rows()]);
    }
    customer_respond(['ok'=>false,'error'=>'Unknown action.'],400);
}catch(InvalidArgumentException $e){customer_respond(['ok'=>false,'error'=>$e->getMessage()],422);}catch(Throwable $e){error_log('Transtrade customer master: '.$e->getMessage());customer_respond(['ok'=>false,'error'=>'Customer master action could not be completed.'],500);}
