<?php
declare(strict_types=1);
if(!isset($_SESSION['owner'],$db))exit;
class ImportIssue extends RuntimeException {}
function xfText($v,int $limit=100):string{
 if($v!==null&&!is_scalar($v))throw new ImportIssue('Unexpected field type');
 $s=(string)$v;
 if(strlen($s)>$limit)throw new ImportIssue("Field exceeds $limit bytes");
 return $s;
}
function xfId($v):string{
 if(!preg_match('/^[1-9][0-9]{0,19}$/D',xfText($v)))throw new ImportIssue('Invalid website ID');
 return "xframes:$v";
}
function xfArray($v):array{
 if($v===null||$v==='')return [];
 if(is_string($v))$v=json_decode($v,true,16);
 if(!is_array($v))throw new ImportIssue('Unreadable drilling details');
 return $v;
}
function xfValues(array $f,string $position):array{
 $pitch=[];
 foreach(['forward','reverse'] as $dir){
  $v=trim(xfText($f[$dir.'_pitch']??''));
  if($v!=='' && $v!=='0')$pitch[]="$v ".ucfirst($dir);
 }
 $lat=trim(xfText($f['lateral_pitch']??''));
 $dir=strtolower(trim(xfText($f['lateral_dir']??'')));
 if($lat!==''&&$lat!=='0'&&!in_array($dir,['left','right'],true))throw new ImportIssue("Check lateral direction ($position)");
 return [xfText($f['drill_size']??''),implode(' / ',$pitch)?:'0',
  $lat===''||$lat==='0'?'0':"$lat ".ucfirst($dir),xfText($f['insert']??'')];
}
function xfLayouts(array $b):array{
 $out=[];
 $grip=match($b['grip_type']??''){
  'conventional'=>'Conventional','fingertip'=>'Finger Tip','pap'=>'Two Handed',
  default=>xfText($b['grip_type']??'')
 };
 $hand=$b['dominant_hand']??'';
 foreach($hand==='both'?['left','right']:[$hand] as $h){
  if(!in_array($h,['left','right'],true))throw new ImportIssue('Check hand');
  $v=fn($key)=>$b[$h.'_'.$key]??'';
  $count=(int)$v('finger_count');
  $list=xfArray($v('fingers'));
  if($count<1||$count>4||count($list)<$count)throw new ImportIssue("Check $h finger count");
  $fingers=[];
  foreach(array_slice(array_values($list),0,$count) as $i=>$f){
   if(!is_array($f))throw new ImportIssue('Invalid finger');
   $span=xfText($f['span']??'');
   $fingers[]=['label'=>ucfirst(xfText($f['name']??'')?:'Finger '.($i+1)),
    'values'=>[$span!==''?$span:xfText($v('span')),...xfValues($f,"$h finger ".($i+1))]];
  }
  $thumb=null;
  if((int)$v('thumb_used')){
   $t=[];
   foreach(['forward_pitch','reverse_pitch','lateral_pitch','lateral_dir','insert','drill_size'] as $k)$t[$k]=$v('thumb_'.$k);
   [$size,$pitch,$lat,$insert]=xfValues($t,"$h thumb");
   $extra=xfArray(xfArray($b['thumb_details']??null)[$h]??null);
   $thumb=[$size,xfText($extra['actual']??''),$pitch,$lat,xfText($b['degree_of_oval']??''),xfText($b['oval_width']??''),empty($extra['offset'])?'—':'Yes',xfText($extra['mill']??''),$insert];
  }
  $bridge=xfText($v('bridge'));
  $spanType=$v('span_type')==='ctc'?'Cut to cut':'Overall';
  $pap=[xfText($b['pap_horizontal']??''),xfText($b['pap_vertical']??'')];
  $date=xfText(($b['drilled_date']??'')?:($b['created_at']??''));
  $out[$h]=xfText(json_encode(compact('grip','fingers','thumb','bridge','spanType','pap','date'),JSON_THROW_ON_ERROR),32000);
 }
 return $out;
}
function xfRead():array{
 $f=$_FILES['snapshot']??[];
 if(($f['error']??1)!==0||!is_uploaded_file($f['tmp_name']))throw new ImportIssue('Choose the .xft file and check PHP upload limits.');
 $raw=file_get_contents($f['tmp_name']);
 if(strlen($raw)<49||substr($raw,0,4)!=='XFT1')throw new ImportIssue('Select an encrypted XFrames export.');
 $key=hash_pbkdf2('sha256',xfText($_POST['pass']??'',4096),substr($raw,4,16),600000,32,true);
 $plain=openssl_decrypt(substr($raw,48),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,20,12),substr($raw,32,16),'XFT1');
 if($plain===false)throw new ImportIssue('Wrong passphrase or damaged export.');
 $data=json_decode($plain,true,32);
 if(($data['format']??0)!==1||!is_array($data['customers']??null)||!is_array($data['balls']??null))throw new ImportIssue('Unsupported export.');
 return [hash('sha256',$raw),$data];
}
function xfPlan(PDO $c,array $data,bool $write):array{
 $warnings=$reasons=$native=$nativeSerial=$prior=$owners=$seen=$serials=$issues=$sample=$ids=[];
 $counts=['Bowlers'=>0,'Balls'=>0,'Of those balls, labeled by website ID'=>0,'Drill sheets'=>0,'Already imported'=>0];
 $keys=fn($n,$e,$p)=>array_filter([strtolower(trim($n)),strtolower(trim($e)),preg_replace('/\D/','',(string)$p)],fn($v)=>$v!=='');
 foreach($c->query('SELECT id,source_id,full_name,email,phone,deleted_utc FROM customers') as $r){
  if($r['source_id'])$prior[$r['source_id']]=$r['deleted_utc']?false:$r['id'];
  foreach($keys($r['full_name'],$r['email']??'',$r['phone']) as $k=>$v){
   if(str_starts_with($r['source_id']??'','xframes:'))$seen[$k][$v]=$r['source_id'];
   else $native[$k][$v]=true;
  }
 }
 $old=[];
 foreach($c->query('SELECT source_id,serial_number FROM balls') as $r){
  if($r['source_id'])$old[$r['source_id']]=true;
  $key=strtolower(trim($r['serial_number']??''));
  if($key!==''){
   if(str_starts_with($r['source_id']??'','xframes:'))$serials[$key]=$r['source_id'];
   else $nativeSerial[$key]=true;
  }
 }
 $sql=['customer'=>'customers(id,source_id,full_name,email,phone,notes) VALUES(?,?,?,?,?,?)',
 'ball'=>'balls(id,source_id,customer_id,model_name,serial_number,weight_label,notes) VALUES(?,?,?,?,?,?,?)',
 'layout'=>'drill_layouts(id,ball_id,hand,measurements) VALUES(?,?,?,?)'];
 $statements=[];
 $log=$c->prepare("INSERT INTO change_log(mutation_id,device_id,staff_id,entity,record_id,revision,operation) VALUES(?,'xframes-import','owner',?,?,1,'upsert')");
 $add=function($entity,...$values)use($c,$write,$log,$sql,&$statements){
  if(!$write)return;
  $stmt=$statements[$entity]??=$c->prepare('INSERT INTO '.$sql[$entity]);
  $stmt->execute($values);
  $log->execute([bin2hex(random_bytes(16)),$entity,$values[0]]);
 };
 foreach(['customers','balls'] as $kind)foreach($data[$kind] as $i=>$r){
  if(!is_array($r))throw new ImportIssue('Invalid row');
  $src=xfId($r['id']??null);
  if(isset($ids[$kind][$src]))throw new ImportIssue("Repeated website ID in $kind ($src)");
  $ids[$kind][$src]=true;
  $id=bin2hex(random_bytes(16));
  try{
   if($kind==='customers'){
    if(array_key_exists($src,$prior)){
     $owners[$src]=$prior[$src];$counts['Already imported']++;continue;
    }
    $name=trim(xfText($r['name']??'',200));
    $email=xfText($r['email']??'',254);$phone=xfText($r['phone']??'',48);
    if($name==='')throw new ImportIssue('Missing name');
    $matches=$keys($name,$email,$phone);
    $shared=[];
    foreach($matches as $k=>$v){
     $field=['name','email','phone'][$k];
     if(isset($native[$k][$v]))throw new ImportIssue("Existing desktop customer shares $field");
     if(isset($seen[$k][$v]))$shared[]=$field.' with '.$seen[$k][$v];
    }
    $add('customer',$id,$src,$name,$email,$phone,xfText($r['notes']??'',60000));
    if($shared)$warnings[]="Customer $src shares ".implode(', ',$shared);
    foreach($matches as $k=>$v)$seen[$k][$v]??=$src;
    $owners[$src]=$id;$counts['Bowlers']++;
    if($counts['Bowlers']<=4)$sample[]=$name;
   }else{
    if(isset($old[$src])){$counts['Already imported']++;continue;}
    $parent=$owners[xfId($r['customer_id']??null)]??false;
    if(!$parent)throw new ImportIssue('Bowler missing or held for review');
    $model=trim(xfText($r['ball_style']??'',180));
    $unnamed=$model==='';
    if($unnamed)$model='Unnamed ball #'.$r['id'];
    $serial=trim(xfText($r['serial_number']??''));
    $key=strtolower($serial);
    if(isset($nativeSerial[$key]))throw new ImportIssue('Existing desktop ball shares serial number');
    $layouts=xfLayouts($r);
    $add('ball',$id,$src,$parent,$model,$serial,xfText($r['weight']??'',40),xfText($r['notes']??'',60000));
    if(isset($serials[$key]))$warnings[]="Ball $src shares serial with ".$serials[$key];
    if($key!=='')$serials[$key]??=$src;
    $counts['Balls']++;
    if($unnamed)$counts['Of those balls, labeled by website ID']++;
    if($counts['Balls']<=4)$sample[]=$model.' · '.implode(' + ',array_keys($layouts));
    foreach($layouts as $h=>$m){
     $add('layout',bin2hex(random_bytes(16)),$id,$h,$m);
     $counts['Drill sheets']++;
    }
   }
  }catch(ImportIssue $e){
   $reason=$kind.' · '.$e->getMessage();
   $reasons[$reason]=($reasons[$reason]??0)+1;
   $issues[]="$kind #".$r['id'].' · '.$e->getMessage();}
 }
 arsort($reasons);
 return compact('counts','issues','sample','warnings','reasons')+['sourceCounts'=>[count($data['customers']),count($data['balls'])]];
}
function xfRun():array{
 global $db;
 [$digest,$data]=xfRead();
 $commit=($_POST['mode']??'')==='commit';
 $pending=$_SESSION['xf']??[];
 unset($_SESSION['xf']);
 $db->beginTransaction();
 $link=query("SELECT c.shop,c.business_id,b.database_key FROM cloud_shops c JOIN businesses b ON b.id=c.business_id JOIN pilot_shops s ON s.id=c.shop WHERE c.online=1 AND b.enabled=1 AND s.enabled=1 AND (s.expires IS NULL OR s.expires>=UTC_DATE()) AND c.business_id='xframes' AND b.database_key='barnesps_xframes' FOR UPDATE")->fetch();
 if(!$link)throw new ImportIssue('Enable the XFrames license and cloud connection first.');
 $c=tenant('barnesps_xframes');
 $c->beginTransaction();
 try{
  if(!$c->query('SELECT singleton FROM sync_lock WHERE singleton=1 FOR UPDATE')->fetchColumn())throw new ImportIssue('Shop lock unavailable.');
  verifyTenant($c,'xframes');
  $seq=$c->query('SELECT COALESCE(MAX(seq),0) FROM change_log')->fetchColumn();
  $plan=xfPlan($c,$data,false);
  $stamp=hash('sha256',json_encode([$link,$seq,$digest,$plan],JSON_THROW_ON_ERROR));
  $ready=$plan['counts']['Bowlers']+$plan['counts']['Balls']>0;
  if($commit){
   if(!$ready||($pending['stamp']??'')!==$stamp||($pending['until']??0)<time()||($_POST['confirm']??'')!=='IMPORT XFRAMES')
    throw new ImportIssue('Preview again. Check the file, confirmation and current shop data.');
   if(!runBackup($link))throw new ImportIssue('Backup failed. Check backup.key and the private backups directory.');
   if(xfPlan($c,$data,true)!==$plan)throw new ImportIssue('Plan changed. Preview again.');
   audit((int)$link['shop'],'XFrames import approved');
   $db->commit();
   $c->commit();
  }else{
   $c->rollBack();$db->rollBack();
   if($ready)$_SESSION['xf']=['stamp'=>$stamp,'until'=>time()+600];
  }
  return $plan+compact('commit','ready');
 }finally{if($c->inTransaction())$c->rollBack();}
}
$result=null;$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{$result=xfRun();}
 catch(ImportIssue $ex){$error=$ex->getMessage();}
 catch(Throwable $ex){error_log('XFrames import line '.$ex->getLine());$error='Import interrupted. Check the server log and preview again.';}
 finally{if($db->inTransaction())$db->rollBack();}
}
$confirm=$result&&!$result['commit']&&$result['ready'];
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>XFrames bowler import</title><link rel="icon" type="image/svg+xml" href="/favicon.svg?v=1"><link rel="stylesheet" href="portal.css">
<main><a href="./">Back to administration</a><h1>XFrames bowler import</h1>
<p>Shared by Sheridan Lanes and Broken Arrow Lanes. Only import an export from the original XFrames website. Existing records stay unchanged. Plug jobs are excluded.</p>
<?php if($error):?><p role="alert"><?=e($error)?></p><?php endif?>
<?php if($result):?>
<section><h2><?=$result['commit']?'Import complete · backup verified':'Preview · nothing saved'?></h2>
<p>Website export · <?=$result['sourceCounts'][0]?> customers · <?=$result['sourceCounts'][1]?> balls</p>
<?php foreach($result['counts'] as $label=>$n):?><p><?=e($label)?> · <?=$n?></p><?php endforeach?>
<p><?=e(implode(' • ',$result['sample']))?></p>
<p>Missing model names use “Unnamed ball #” followed by the original website ball ID. All measurement checks still apply.</p>
<p>Different website IDs stay separate even when contact details or serial numbers match. Matches with existing desktop-only records are held for review.</p>
<details><summary>Included with warnings · <?=count($result['warnings'])?></summary>
<?php foreach($result['warnings'] as $warning):?><p><?=e($warning)?></p><?php endforeach?></details>
<h3>Skipped by reason</h3>
<?php foreach($result['reasons'] as $reason=>$n):?><p><?=e($reason)?> · <?=$n?></p><?php endforeach?>
<details><summary>Skipped for review · <?=count($result['issues'])?></summary>
<?php foreach($result['issues'] as $issue):?><p><?=e($issue)?></p><?php endforeach?></details>
<?php if($result['commit']):?><p>Sync each XFrames computer and compare drill sheets with the originals before drilling.</p>
<?php elseif(!$confirm):?><p>No new eligible records.</p><?php endif?></section>
<?php endif?>
<section><h2><?=$confirm?'Confirm eligible records':'Preview website export'?></h2>
<p><?=$confirm?'Select the same file and enter its passphrase again within ten minutes. Skipped rows will stay out. A verified backup is required before saving.':'Choose the encrypted .xft file from the website admin export.'?></p>
<form method="post" enctype="multipart/form-data" autocomplete="off">
<input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>">
<input type="hidden" name="mode" value="<?=$confirm?'commit':'preview'?>">
<label>Website export<input required type="file" name="snapshot" accept=".xft"></label>
<label>Export passphrase<input required type="password" name="pass" autocomplete="new-password"></label>
<?php if($confirm):?><label>Type IMPORT XFRAMES<input required name="confirm" pattern="IMPORT XFRAMES"></label><?php endif?>
<button><?=$confirm?'Back up and import':'Preview import'?></button></form></section></main></html>
