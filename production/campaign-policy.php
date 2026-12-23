<?php
declare(strict_types=1);

function shopBudget(PDO $db,int $shop,int $legacy,bool $configured,string $today):array{
    $p=rows($db,'SELECT * FROM campaign_policy WHERE shop=?',[$shop])[0]??null;
    $ai=$configured?($p?($p['ai_enabled']?(int)$p['ai_day']:0):$legacy):0;
    $start=substr($today,0,7).'-01';
    $result=[];
    foreach(['ai'=>['campaign_ai_usage',$ai,(int)($p['ai_month']??1550)],
             'test'=>['campaign_tests',(int)($p['test_day']??10),(int)($p['test_month']??310)]] as $kind=>[$table,$daily,$monthly]){
        $counts=rows($db,"SELECT SUM(IF(day_utc=?,attempts,0)) today,SUM(attempts) mtd FROM $table WHERE shop=? AND day_utc BETWEEN ? AND ?",[$today,$shop,$start,$today])[0];
        $used=(int)$counts['today'];
        $mtd=(int)$counts['mtd'];
        $left=max(0,min($daily-$used,$monthly-$mtd));
        $result[$kind]=compact('daily','monthly','used','mtd','left');
    }
    return $result;
}

function reserveCampaign(PDO $db,int $shop,string $kind,int $legacy,bool $configured):string{
    $db->beginTransaction();
    $license=rows($db,'SELECT marketing FROM pilot_shops WHERE id=? AND enabled=1 AND (expires IS NULL OR expires>=UTC_DATE()) FOR UPDATE',[$shop]);
    if(empty($license[0]['marketing'])){$db->rollBack();reply(403,['error'=>'marketing_disabled']);}
    $date=gmdate('Y-m-d');
    $quota=shopBudget($db,$shop,$legacy,$configured,$date)[$kind];
    if(!$quota['left']){
        $db->rollBack();
        if($kind==='ai'&&!$quota['daily'])reply(403,['error'=>'ai_disabled']);
        reply(429,['error'=>$kind.'_limit']);
    }
    $table=$kind==='ai'?'campaign_ai_usage':'campaign_tests';
    $db->prepare("INSERT INTO $table(shop,day_utc,attempts) VALUES(?,?,1) ON DUPLICATE KEY UPDATE attempts=attempts+1")->execute([$shop,$date]);
    $db->commit();
    return $date;
}

function recordCampaignUsage(PDO $db,int $shop,string $day,array $usage):void{
    if(!isset($usage['input_tokens'],$usage['output_tokens']))return;
    $input=max(0,(int)$usage['input_tokens']);
    $cached=min($input,max(0,(int)($usage['input_tokens_details']['cached_tokens']??0)));
    $output=max(0,(int)$usage['output_tokens']);
    try{
        $db->prepare('INSERT INTO campaign_meter VALUES(?,?,1,?,?,?) ON DUPLICATE KEY UPDATE measured=measured+1,fresh=fresh+?,cached=cached+?,output_count=output_count+?')
           ->execute([$shop,$day,$input-$cached,$cached,$output,$input-$cached,$cached,$output]);
    }catch(Throwable $e){error_log('AI token usage unavailable');}
}
