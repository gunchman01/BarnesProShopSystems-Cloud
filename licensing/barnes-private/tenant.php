<?php
declare(strict_types=1);
function shopPool():array{
 return array_filter(require(__DIR__.'/shops.php'),fn($pw,$key)=>is_string($pw)&&$pw!==''&&preg_match('/^barnesps_[a-z0-9_]{1,55}$/D',$key)&&!in_array($key,['barnesps_management','barnesps_staging'],true),ARRAY_FILTER_USE_BOTH);
}
function tenant(string $key):PDO{
 $pool=shopPool();
 if(!isset($pool[$key]))throw new RuntimeException('Unconfigured');
 $c=new PDO("mysql:host=localhost;dbname=$key;charset=utf8mb4",$key,$pool[$key],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
 if($c->query('SELECT DATABASE()')->fetchColumn()!==$key||$c->query("SELECT SUBSTRING_INDEX(CURRENT_USER(),'@',1)")->fetchColumn()!==$key)throw new RuntimeException('Invalid account');
 return $c;
}
function verifyTenant(PDO $c,string $id):void{
 if($c->query("SELECT business_id FROM business_identity WHERE singleton=1 AND environment_name='production' AND schema_version=1")->fetchAll(PDO::FETCH_COLUMN)!==[$id])throw new RuntimeException('Wrong shop');
}
