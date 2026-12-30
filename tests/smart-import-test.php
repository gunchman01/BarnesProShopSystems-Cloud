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
$d=smartResult($answer);
check($d['fields']['Middle Pitch']===''&&$d['fields']['Middle Span']==='4 3/16','Uncertain values cleared and exact fractions retained');
rejects(fn()=>smartResult(['status'=>'incomplete']),'Incomplete response rejected');
rejects(fn()=>smartResult(['status'=>'completed','output'=>[['content'=>[['type'=>'refusal','refusal'=>'test']]]]]),'Refusal rejected');
$answer['output'][0]['content'][0]['text']=json_encode(['is_drill_sheet'=>false,'fields'=>$fields,'uncertain'=>[]]);
rejects(fn()=>smartResult($answer),'Non-sheet rejected');
check(smartConfig(__DIR__.'/does-not-exist/',1)===[],'Missing config fails closed');
