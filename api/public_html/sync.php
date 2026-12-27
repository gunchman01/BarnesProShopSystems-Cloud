<?php
declare(strict_types=1);
if(!isset($context,$db,$route,$write))exit;
$models=[
 'customer'=>['customers',['full_name'=>200,'email'=>254,'phone'=>48,'notes'=>60000],null],
 'ball'=>['balls',['model_name'=>180,'vendor'=>120,'serial_number'=>100,'weight_label'=>40,'notes'=>60000,'customer_id'=>36],['customer_id','customers']],
 'layout'=>['drill_layouts',['hand'=>5,'measurements'=>32000,'ball_id'=>36],['ball_id','balls']]
];
function validId($value): bool {
    return is_string($value)&&preg_match('/^[A-Za-z0-9_-]{1,36}$/D',$value);
}
function record(array $row,string $type): array {
    if($type==='layout')$row['measurements']=json_decode($row['measurements'],false,512,JSON_THROW_ON_ERROR);
    $row['revision']=(int)$row['revision'];
    return ['entity'=>$type,'data'=>$row];
}
if($route==='snapshot'){
    $cursor=(string)rows($db,'SELECT COALESCE(MAX(seq),0) AS n FROM change_log')[0]['n'];
    // Stream the same snapshot shape inside the existing transaction.
    $large=($user['environment']??'')==='production' && ($user['business_id']??'')==='xframes';
    $limit=$large?'':' LIMIT 1001';
    if($large){
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        echo '{"records":[';
        $separator='';
    }
    $records=[];
    foreach($models as $type=>[$table]){
        $filter=match($type){
            'customer'=>'1',
            'ball'=>'customer_id IN (SELECT id FROM customers WHERE deleted_utc IS NULL)',
            'layout'=>'ball_id IN (SELECT b.id FROM balls b JOIN customers c ON c.id=b.customer_id WHERE b.deleted_utc IS NULL AND c.deleted_utc IS NULL)'
        };
        $q=$db->query("SELECT * FROM $table WHERE deleted_utc IS NULL AND $filter ORDER BY id$limit");
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            if($large){
                echo $separator,json_encode(record($row,$type),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $separator=',';
                continue;
            }
            if(count($records)>=1000)reply(413,['error'=>'demo_limit']);
            $records[]=record($row,$type);
        }
    }
    if($large)exit('],"cursor":'.json_encode($cursor).'}');
    reply(200,compact('records','cursor'));
}
if($route==='changes'){
    $cursor=$_GET['cursor']??'0';
    if(!is_string($cursor)||!preg_match('/^[0-9]{1,20}$/D',$cursor))reply(400,['error'=>'cursor']);
    $changes=rows($db,'SELECT seq,entity,record_id FROM change_log WHERE seq>? ORDER BY seq LIMIT 51',[$cursor]);
    $more=count($changes)>50;
    if($more)array_pop($changes);
    $records=[];
    foreach($changes as $change){
        $type=$change['entity'];
        [$table]=$models[$type];
        $r=rows($db,"SELECT * FROM $table WHERE id=? AND deleted_utc IS NULL",[$change['record_id']]);
        if(!$r)reply(409,['error'=>'refresh_required']);
        $records[]=record($r[0],$type);
        $cursor=(string)$change['seq'];
    }
    reply(200,compact('records','cursor','more'));
}
if(!$write)reply(405,['error'=>'post_required']);
$user=$context[0];
if(!empty($user['birthday_supported']))$models['customer'][1]['birthday']=5;
if(!(int)$user['can_write']||!$writes)reply(403,['error'=>'write_disabled']);
if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')reply(415,['error'=>'json_required']);
$raw=file_get_contents('php://input',false,null,0,131073);
if(strlen($raw)>131072)reply(413,['error'=>'size']);
$m=json_decode($raw,false,32);
if(!is_object($m)||!is_string($m->entity??null)||!isset($models[$m->entity])||
 !validId($m->id??null)||!validId($m->mutation??null)||!is_int($m->base??null)||$m->base<0||
 !is_object($m->fields??null))reply(422,['error'=>'invalid_request']);
[$table,$allowed,$parent]=$models[$m->entity];
$digest=hash('sha256',$raw,true);
$old=rows($db,'SELECT request_digest,device_id,staff_id,revision FROM change_log WHERE mutation_id=?',[$m->mutation]);
if($old){
    $o=$old[0];
    if($o['device_id']!==$user['device_id']||$o['staff_id']!==$user['staff_id']||$o['request_digest']!==$digest)reply(409,['error'=>'mutation_reused']);
    reply(200,['revision'=>(int)$o['revision'],'replayed'=>true]);
}
$f=(array)$m->fields;
if(!$f||array_diff_key($f,$allowed))reply(422,['error'=>'invalid_fields']);
foreach($f as $k=>$v){
    if($k==='measurements'){
        if(!is_object($v)||!(array)$v)reply(422,['error'=>'measurements']);
        $f[$k]=$v=json_encode($v,JSON_THROW_ON_ERROR);
    }
    if(!is_string($v)||strlen($v)>$allowed[$k]||
        (in_array($k,['full_name','model_name'],true)&&trim($v)==='')||
        ($k==='hand'&&!in_array($v,['left','right'],true))||
        ($k==='email'&&$v!==''&&!filter_var($v,FILTER_VALIDATE_EMAIL))||
        ($k==='birthday'&&$v!==''&&(!preg_match('~^(\d\d)/(\d\d)$~D',$v,$birthdayParts)||!checkdate((int)$birthdayParts[1],(int)$birthdayParts[2],2000))))reply(422,['error'=>'invalid_value','field'=>$k]);
}
$current=rows($db,"SELECT * FROM $table WHERE id=?",[$m->id])[0]??null;
if(($current && $current['deleted_utc']!==null)||(int)($current['revision']??0)!==$m->base)reply(409,['error'=>'revision_conflict','revision'=>(int)($current['revision']??0)]);
if(!$current && (!isset($f[array_key_first($allowed)])||($m->entity==='layout'&&!isset($f['measurements']))))reply(422,['error'=>'missing_fields']);
if($parent){
    [$fk,$pt]=$parent;
    $pid=$f[$fk]??$current[$fk]??null;
    if(!validId($pid)||($current && $pid!==$current[$fk])||!rows($db,"SELECT id FROM $pt WHERE id=? AND deleted_utc IS NULL",[$pid]))reply(422,['error'=>'invalid_parent']);
}
$set=implode(',',array_map(fn($k)=>"`$k`=?",array_keys($f)));
$sql=$current?"UPDATE $table SET $set, revision=revision+1 WHERE id=?":"INSERT INTO $table SET $set,id=?";
$db->prepare($sql)->execute([...array_values($f),$m->id]);
$revision=$m->base+1;
$db->prepare("INSERT INTO change_log(mutation_id,device_id,staff_id,entity,record_id,revision,operation,request_digest) VALUES (?,?,?,?,?,?,'upsert',?)")
   ->execute([$m->mutation,$user['device_id'],$user['staff_id'],$m->entity,$m->id,$revision,$digest]);
$db->commit();
reply(200,['revision'=>$revision,'replayed'=>false]);
