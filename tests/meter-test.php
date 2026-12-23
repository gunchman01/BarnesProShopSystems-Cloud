<?php
if(PHP_SAPI!=="cli"||getenv("GITHUB_ACTIONS")!=="true"||getenv("RUNNER_ENVIRONMENT")!=="github-hosted")exit(2);
require 'barnes-private/campaign-policy.php';
function rows(PDO $db,string $sql,array $args=[]):array{
 $s=$db->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC);
}
function reply($status,$body){throw new RuntimeException($body['error'],$status);}
$db=new PDO('mysql:host=localhost;dbname=barnesps_management','barnesps_management',getenv('barnesps_management'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$today=gmdate('Y-m-d');
if(shopBudget($db,1,3,true,$today)['ai']['left']!==3)throw new Exception('legacy');
$db->exec('INSERT INTO campaign_policy(shop,ai_enabled,ai_day,ai_month,test_day,test_month) VALUES(1,1,5,1,10,10)');
reserveCampaign($db,1,'ai',0,true);
try{reserveCampaign($db,1,'ai',0,true);throw new Exception('monthly');}
catch(RuntimeException $e){if($e->getCode()!==429)throw $e;}
recordCampaignUsage($db,1,$today,['input_tokens'=>100,'input_tokens_details'=>['cached_tokens'=>30],'output_tokens'=>60]);
if(!rows($db,'SELECT * FROM campaign_meter WHERE shop=1 AND fresh=70 AND cached=30 AND output_count=60'))throw new Exception('cost');
$db->exec('UPDATE campaign_policy SET ai_enabled=0 WHERE shop=1');
if(shopBudget($db,1,5,true,$today)['ai']['daily']!==0)throw new Exception('disable');
foreach(['campaign_meter','campaign_policy','campaign_ai_usage'] as $table)$db->exec("DELETE FROM $table WHERE shop=1");
echo "AI policy and usage checks passed\n";
