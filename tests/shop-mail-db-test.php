<?php
declare(strict_types=1);
require __DIR__.'/../production/shop-mail.php';
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
function rows(PDO $db,string $sql,array $args=[]):array{$s=$db->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC);}
function check($ok,$label){if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$db->exec("INSERT INTO pilot_shops(name,enabled,marketing,expires) VALUES('Core mail fixture',1,0,NULL)");$shop=(int)$db->lastInsertId();
$db->exec("INSERT INTO pilot_shops(name,enabled,marketing,expires) VALUES('Mail fixture 2',1,1,NULL)");$other=(int)$db->lastInsertId();
try{
 $settings=mailSave($db,__DIR__.'/',$shop,'fictional',['op'=>'save','mode'=>'managed','name'=>'Bowling shop','replyTo'=>'bowling@example.com','revision'=>0]);
 check($settings['revision']===1&&$settings['name']==='Bowling shop'&&!$settings['hasPassword'],'Core (no Marketing) managed settings persisted');
 check(mailRow($db,$shop,'another')===null&&mailRow($db,$other,'fictional')===null,'Policy tenant scope');
 try{mailSave($db,__DIR__.'/',$shop,'fictional',['mode'=>'managed','revision'=>0]);throw new RuntimeException('Stale save allowed');}catch(DomainException $e){check($e->getMessage()==='mail_changed','Stale write blocked');}
 for($i=0;$i<10;$i++)mailReserveTest($db,$shop);
 try{mailReserveTest($db,$shop);throw new RuntimeException('Exceeded test limit');}catch(DomainException $e){check($e->getMessage()==='mail_test_limit','Bounded test attempts');}
 mailReserveTest($db,$other);check(true,'Independent shop test limit');
 $db->prepare('UPDATE pilot_shops SET enabled=0 WHERE id=?')->execute([$other]);
 try{mailSave($db,__DIR__.'/',$other,'fictional',['mode'=>'managed','revision'=>0]);throw new RuntimeException('Inactive shop save allowed');}catch(DomainException $e){check($e->getMessage()==='mail_denied','Inactive shop save denied');}
 try{mailReserveTest($db,$other);throw new RuntimeException('Inactive shop test allowed');}catch(DomainException $e){check($e->getMessage()==='mail_denied','Inactive shop test denied');}
}finally{$db->prepare('DELETE FROM pilot_shops WHERE id IN (?,?)')->execute([$shop,$other]);}
