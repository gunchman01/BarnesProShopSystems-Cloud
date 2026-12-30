<?php
declare(strict_types=1);
require __DIR__.'/../production/smart-import.php';
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
function rows(PDO $db,string $sql,array $args=[]):array{$s=$db->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC);}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
$db->prepare("INSERT INTO pilot_shops(name,enabled,expires) VALUES('Smart meter fixture',1,NULL)")->execute();
$shop=(int)$db->lastInsertId();
try{
 $cfg=['daily'=>2,'monthly'=>5];
 check(smartBudget($db,$shop,$cfg)['remaining']===2,'Initial allowance');
 $day=smartReserve($db,$shop,$cfg);smartMeter($db,$shop,$day,['input_tokens'=>3000,'output_tokens'=>1000,'input_tokens_details'=>['cached_tokens'=>80]]);
 smartReserve($db,$shop,$cfg);
 check(smartBudget($db,$shop,$cfg)['remaining']===0,'Daily allowance counts attempts, including unsuccessful requests');
 try{smartReserve($db,$shop,$cfg);throw new RuntimeException('Exceeded budget');}catch(DomainException $e){check($e->getMessage()==='smart_limit','Over-budget request denied');}
 $u=rows($db,'SELECT * FROM smart_scan_usage WHERE shop=?',[$shop])[0];
 check((int)$u['attempts']===2&&(int)$u['measured']===1&&(int)$u['input_tokens']===3000&&(int)$u['cached_tokens']===80&&(int)$u['output_tokens']===1000,'Actual provider usage tracked separately from attempts');
 check(smartBudget($db,$shop+99999,$cfg)['remaining']===2,'Usage isolation');
 $db->prepare('INSERT INTO smart_scan_policy(shop,enabled,daily_limit,monthly_limit) VALUES(?,0,5,10)')->execute([$shop]);
 try{smartReserve($db,$shop,['daily'=>20,'monthly'=>100]);throw new RuntimeException('Disabled policy allowed');}catch(DomainException $e){check($e->getMessage()==='smart_disabled','Explicit console disable overrides private allowance');}
 $db->prepare('UPDATE smart_scan_policy SET enabled=1 WHERE shop=?')->execute([$shop]);
 check(smartApplyPolicy($cfg,smartPolicy($db,$shop))===['daily'=>5,'monthly'=>10],'Console limits override config');
 smartReserve($db,$shop,$cfg);
 check(smartPolicy($db,$shop+99999)===null,'Policy isolation');
}finally{
 $db->prepare('DELETE FROM smart_scan_policy WHERE shop=?')->execute([$shop]);
 $db->prepare('DELETE FROM smart_scan_usage WHERE shop=?')->execute([$shop]);$db->prepare('DELETE FROM pilot_shops WHERE id=?')->execute([$shop]);
}
