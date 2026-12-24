<?php
declare(strict_types=1);
function pilotStop(PDO $registry,string $reason):never{
    if($registry->inTransaction())$registry->rollBack();
    reply(200,['reason'=>$reason]);
}
function pilotShop(string $private,array $user,string $target):bool{
    $file=$private.'campaign-pilot.php';
    if(!is_readable($file)||!$target||$user['business_name']!=='Barnes Test Shop')return false;
    $config=require $file;
    return ($config['business']??null)===$user['business_id'];
}
