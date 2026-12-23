<?php
declare(strict_types=1);

function trackTestLinks(PDO $db,int $shop,array &$draft,array &$brand):string {
    $message=bin2hex(random_bytes(16));
    $db->prepare('DELETE FROM campaign_test_links WHERE created<=UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 500')->execute();
    $insert=$db->prepare('INSERT INTO campaign_test_links(token_hash,shop,draft,revision,message_id,label,destination,created) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())');
    $link=function(string $url,string $label)use($insert,$message,$draft,$shop){
        if(!campaignUrl($url))throw new InvalidArgumentException();
        $token=bin2hex(random_bytes(24));
        $insert->execute([hash('sha256',$token,true),$shop,$draft['id'],$draft['revision'],$message,$label,$url]);
        return 'https://api.barnesproshopsystems.com/campaign-click.php?t='.$token;
    };
    if($draft['url']!=='')$draft['url']=$link($draft['url'],'Button · '.$draft['button']);
    foreach(['website'=>'Website','facebook'=>'Facebook'] as $key=>$label){
        if($brand[$key]!=='')$brand[$key]=$link($brand[$key],$label);
    }
    return $message;
}

function testLinkReport(PDO $db,int $shop,string $draft):array {
    $filter=' FROM campaign_test_links WHERE shop=? AND draft=? AND accepted=1 AND created>UTC_TIMESTAMP()-INTERVAL 30 DAY';
    $totals=rows($db,'SELECT COUNT(DISTINCT message_id) AS messages, COUNT(DISTINCT CASE WHEN clicks>0 THEN message_id END) AS engaged, COALESCE(SUM(clicks),0) AS clicks'.$filter,[$shop,$draft])[0];
    $links=rows($db,'SELECT label,destination,COUNT(*) AS messages,SUM(clicks>0) AS engaged,SUM(clicks) AS clicks,MAX(last_click) AS latest'.$filter.' GROUP BY label,destination ORDER BY clicks DESC,label,destination',[$shop,$draft]);
    return compact('totals','links');
}
