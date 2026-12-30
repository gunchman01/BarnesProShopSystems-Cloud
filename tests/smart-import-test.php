<?php
declare(strict_types=1);
require __DIR__.'/../production/smart-import.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $fn,string $label):void{try{$fn();}catch(Throwable $e){check(true,$label);return;}throw new RuntimeException('FAIL: '.$label);}
$keys=smartFields();
check(count($keys)===count(array_unique($keys))&&in_array('Thumb pitch',$keys,true)&&in_array('Index Lateral',$keys,true),'Schema contains unique named drilling fields');
$image=imagecreatetruecolor(400,600);ob_start();imagejpeg($image);$raw=ob_get_clean();imagedestroy($image);
$photo=base64_encode($raw);
check(smartPhoto($photo)===$raw,'JPEG validated');
rejects(fn()=>smartPhoto(base64_encode('bad file')),'Non-JPEG rejected');
rejects(fn()=>smartPhoto(str_repeat('A',2800001)),'Oversize input rejected');
$key=bin2hex(random_bytes(32));$cipher=smartSeal($raw,$key,'capture-id');
check($cipher!==$raw&&smartOpen($cipher,$key,'capture-id')===$raw,'Encrypted temporary capture round trip');
rejects(fn()=>smartOpen($cipher,$key,'another-id'),'Capture bound to job ID');
rejects(fn()=>smartOpen($cipher,bin2hex(random_bytes(32)),'capture-id'),'Wrong capture key rejected');
$r=smartRequest('gpt-6-luna',$photo);
check($r['store']===false&&$r['input'][0]['content'][1]['image_url']==='data:image/jpeg;base64,'.$photo&&$r['text']['format']['strict']===true,'Vision request uses private structured draft');
$fields=array_fill_keys($keys,'');$fields['Full name']='Fictional Bowler';$fields['Middle Pitch']='1/8 Reverse';$fields['Middle Span']='4 3/16';
$answer=['status'=>'completed','output'=>[['content'=>[['type'=>'output_text','text'=>json_encode(['is_drill_sheet'=>true,'fields'=>$fields,'uncertain'=>['Middle Pitch']])]]]]];
$d=smartResult($answer,$metrics);
check($d['fields']['Middle Pitch']===''&&$d['fields']['Middle Span']==='4 3/16','Uncertain values cleared and exact fractions retained');
check($metrics===['raw'=>3,'accepted'=>2,'uncertain'=>1,'cleared'=>1],'Raw and retained field counts distinguish model blanks from BPS filtering');
check(str_contains($r['instructions'],'Brunswick Custom Fitting Chart')&&str_contains($r['instructions'],'upper-left hole is Middle, upper-right is Ring')&&str_contains($r['instructions'],'Left Hand mirrors')&&str_contains($r['instructions'],'up means Forward, down means Reverse')&&str_contains($r['instructions'],'never mix rows'),'Brunswick profile specifies handedness, span mode and thumb/finger arrow conventions');
check(str_contains($r['instructions'],'single bare 31 in the upper drill-size position = 31/32')&&str_contains($r['instructions'],"BELOW the divider is that finger's insert size")&&str_contains($r['instructions'],'CIRCLED arrowhead'),'Confirmed Brunswick drill-size shorthand and insert/arrow rules are in the model prompt');
$example=array_fill_keys($keys,'');
$example['Full name']='Fictional Example';$example['Hand']='Right';$example['Span type']='Cut to cut';$example['Bridge']='3/8';
$example['Middle Drill size']='31/32';$example['Ring Drill size']='31/32';$example['Middle Insert']='Lifts 5/8';$example['Ring Insert']='Lifts 11/16';
$example['Middle Span']='4 1/4';$example['Ring Span']='4 3/8';$example['Middle Pitch']='1/8 Reverse';$example['Ring Pitch']='1/4 Forward';
$example['Middle Lateral']='1/4 Left';$example['Ring Lateral']='1/2 Right';$example['Thumb bit size']='27/32';$example['Thumb pitch']='1/8 Forward';$example['Uses thumb']='Yes';
$example['Ball notes']='Alternate Full spans: Middle 4 7/16, Ring 4 9/16; thumb lateral notation requires review.';
$template=['status'=>'completed','output'=>[['content'=>[['type'=>'output_text','text'=>json_encode(['is_drill_sheet'=>true,'fields'=>$example,'uncertain'=>['Thumb lateral']])]]]]];
$recognized=smartResult($template,$templateCounts);
check($recognized['fields']['Middle Span']==='4 1/4'&&$recognized['fields']['Ring Span']==='4 3/8'&&$recognized['fields']['Thumb pitch']==='1/8 Forward'&&$recognized['fields']['Thumb lateral']===''&&$recognized['fields']['Index Span']===''&&$recognized['fields']['Middle Drill size']==='31/32'&&$recognized['fields']['Ring Drill size']==='31/32'&&$recognized['fields']['Middle Insert']==='Lifts 5/8'&&$recognized['fields']['Ring Insert']==='Lifts 11/16'&&$templateCounts['accepted']===18,'Template draft preserves distinct finger measurements and leaves unknown thumb lateral blank');
check($r['reasoning']['effort']==='medium'&&$r['max_output_tokens']>=3500&&str_contains($r['instructions'],'EVERY clearly readable entry'),'Handwriting prompt prioritizes partial readable results');
check(smartRequest('gpt-6-luna',$photo,'high','original')['input'][0]['content'][1]['detail']==='original','Explicit supported image detail can be configured');
$all=$answer;
$all['output'][0]['content'][0]['text']=json_encode(['is_drill_sheet'=>true,'fields'=>$fields,'uncertain'=>['Full name','Middle Pitch','Middle Span','Middle Span']]);
rejects(function()use($all,&$metrics){smartResult($all,$metrics);},'All uncertain nonblank values cannot create an empty review');
check($metrics===['raw'=>3,'accepted'=>0,'uncertain'=>3,'cleared'=>3],'Duplicate uncertainty counted only once');
$all['output'][0]['content'][0]['text']=json_encode(['is_drill_sheet'=>true,'fields'=>array_fill_keys($keys,''),'uncertain'=>[]]);
rejects(function()use($all,&$metrics){smartResult($all,$metrics);},'Completely blank model response is not a successful draft');
check($metrics===['raw'=>0,'accepted'=>0,'uncertain'=>0,'cleared'=>0],'Empty provider output distinguished from filtering');
$zero=array_fill_keys($keys,'');$zero['Middle Pitch']='0';
$all['output'][0]['content'][0]['text']=json_encode(['is_drill_sheet'=>true,'fields'=>$zero,'uncertain'=>[]]);
check(smartResult($all,$metrics)['fields']['Middle Pitch']==='0'&&$metrics['accepted']===1,'Explicit zero retained as nonblank');
rejects(fn()=>smartResult(['status'=>'incomplete']),'Incomplete response rejected');
rejects(fn()=>smartResult(['status'=>'completed','output'=>[['content'=>[['type'=>'refusal','refusal'=>'test']]]]]),'Refusal rejected');
$answer['output'][0]['content'][0]['text']=json_encode(['is_drill_sheet'=>false,'fields'=>$fields,'uncertain'=>[]]);
rejects(fn()=>smartResult($answer),'Non-sheet rejected');
check(smartConfig(__DIR__.'/does-not-exist/',1)===[],'Missing config fails closed');

// Configuration messages do not include key material or PHP source.
$dir=sys_get_temp_dir().'/bps-smart-config-'.bin2hex(random_bytes(8)).'/';
mkdir($dir,0700);
$path=$dir.'smart-import-config.php';
$secret='sk-test-'.bin2hex(random_bytes(10));
$capture=bin2hex(random_bytes(32));
$cfg=['enabled'=>true,'key'=>$secret,'capture_key'=>$capture,'model'=>'gpt-6-luna','limits'=>[5=>['daily'=>20,'monthly'=>100]]];
function putConfig(string $path,array $cfg):void{file_put_contents($path,'<?php return '.var_export($cfg,true).';');}
try{
 check(smartConfig($dir,5,$issue)===[]&&str_contains($issue,'missing or unreadable'),'Missing file diagnosed');
 file_put_contents($path,'<?php return [');
 check(smartConfig($dir,5,$issue)===[]&&str_contains($issue,'PHP error'),'Malformed PHP diagnosed');
 file_put_contents($path,$secret);
 ob_start();$result=smartConfig($dir,5,$issue);$leak=ob_get_clean();
 check($result===[]&&$leak===''&&str_contains($issue,'return an array'),'Non-PHP content does not leak');
 putConfig($path,array_replace($cfg,['enabled'=>'true']));
 check(smartConfig($dir,5,$issue)===[]&&str_contains($issue,'boolean true'),'String enabled diagnosed');
 putConfig($path,array_replace($cfg,['capture_key'=>'incorrect']));
 check(smartConfig($dir,5,$issue)===[]&&str_contains($issue,'64 lowercase'),'Invalid capture key diagnosed');
 putConfig($path,array_replace($cfg,['key'=>$secret.' ']));
 check(smartConfig($dir,5,$issue)===[]&&str_contains($issue,'whitespace'),'Whitespace in API key diagnosed');
 putConfig($path,$cfg);
 if(function_exists('curl_init')&&function_exists('openssl_encrypt')){
  check(smartConfig($dir,6,$issue)===[]&&str_contains($issue,'numeric shop ID'),'Incorrect shop ID diagnosed');
  check(smartConfig($dir,5,$issue)['daily']===20&&$issue===null,'Correct shop configuration accepted');
  putConfig($path,array_replace($cfg,['limits'=>[5=>['daily'=>0,'monthly'=>100]]]));
  check(smartConfig($dir,5,$issue)===[]&&str_contains($issue,'greater than zero'),'Zero allowance diagnosed');
 }
 smartWriteStatus($dir,5,$issue);
 $status=file_get_contents($dir.'smart-import-status.txt');
 check(str_contains($status,'Shop ID: 5')&&!str_contains($status,$secret)&&!str_contains($status,$capture),'Private status includes shop ID but no secrets');
 smartWriteExtractionStatus($dir,5,['model'=>'gpt-6-luna','effort'=>'medium','detail'=>'high'],[400,600],1000,200,['raw'=>3,'accepted'=>2,'uncertain'=>1,'cleared'=>1],['input_tokens'=>402,'output_tokens'=>100],'completed');
 $extraction=file_get_contents($dir.'smart-extraction-status.txt');
 check(str_contains($extraction,'Nonblank returned: 3')&&str_contains($extraction,'Retained: 2')&&!str_contains($extraction,$secret)&&!str_contains($extraction,$capture)&&!str_contains($extraction,'Fictional Bowler'),'Extraction status contains counts only, not keys or sample field values');
 smartWriteStatus($dir,5,null);
 check(str_contains(file_get_contents($dir.'smart-import-status.txt'),'Configuration passed'),'Successful diagnostic status replaces prior failure');
}finally{foreach(glob($dir.'*') as $file)unlink($file);rmdir($dir);}
