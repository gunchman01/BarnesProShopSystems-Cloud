<?php
declare(strict_types=1);

function marketingSave(int $shop):void{
    $p=query('SELECT * FROM campaign_policy WHERE shop=? FOR UPDATE',$shop)->fetch();
    if((string)($p['revision']??0)!==($_POST['policy_revision']??null))problem('Marketing settings changed. Refresh and try again.');
    $limits=[];
    foreach(['ai_day'=>50,'ai_month'=>1550,'test_day'=>10,'test_month'=>310,'customer_day'=>10000,'customer_month'=>310000] as $key=>$max){
        $n=filter_var($_POST[$key]??'',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>$max]]);
        if($n===false)problem('Check the daily and monthly limits.');
        $limits[$key]=$n;
    }
    $ai=(int)isset($_POST['allow_ai']);
    $customer=(int)isset($_POST['customer_allowed']);
    if($ai&&(!$limits['ai_day']||!$limits['ai_month']))problem('Enter positive AI limits or turn AI off.');
    if($customer&&(!$limits['customer_day']||!$limits['customer_month']))problem('Enter positive customer email limits or turn permission off.');
    $args=[$ai,...array_values($limits),$customer,$shop];
    if($p)query('UPDATE campaign_policy SET ai_enabled=?,ai_day=?,ai_month=?,test_day=?,test_month=?,customer_day=?,customer_month=?,customer_allowed=?,revision=revision+1 WHERE shop=?',...$args);
    else query('INSERT INTO campaign_policy(ai_enabled,ai_day,ai_month,test_day,test_month,customer_day,customer_month,customer_allowed,shop) VALUES(?,?,?,?,?,?,?,?,?)',...$args);
    audit($shop,'Marketing settings updated');
}

function marketingPanel(int $shop,bool $licensed):void{
    try{
        $p=query('SELECT * FROM campaign_policy WHERE shop=?',$shop)->fetch();
        $since=gmdate('Y-m-01');
        $usage=[];
        foreach(['ai'=>'campaign_ai_usage','test'=>'campaign_tests'] as $k=>$table){
            $usage[$k]=query("SELECT COALESCE(SUM(IF(day_utc=UTC_DATE(),attempts,0)),0) today,COALESCE(SUM(attempts),0) mtd FROM $table WHERE shop=? AND day_utc BETWEEN ? AND UTC_DATE()",$shop,$since)->fetch();
        }
        $meter=query('SELECT SUM(measured) n,SUM(fresh) f,SUM(cached) c,SUM(output_count) g FROM campaign_meter WHERE shop=? AND day_utc BETWEEN ? AND UTC_DATE()',$shop,$since)->fetch();
        $estimate=($meter['f']*0.75+$meter['c']*0.075+$meter['g']*4.5)/1000000;
        $accepted=query('SELECT SUM(total) FROM campaign_accepted WHERE shop=? AND day_utc BETWEEN ? AND UTC_DATE()',$shop,$since)->fetchColumn();
        $live=query("SELECT COUNT(*) m,COUNT(IF(DATE(t)=UTC_DATE(),1,NULL)) d FROM (SELECT created t FROM campaign_delivery WHERE shop=? AND created>=? UNION ALL SELECT attempted FROM campaign_outbox WHERE shop=? AND attempted>=?) usage20",$shop,$since,$shop,$since)->fetch();
        $queued=query("SELECT COUNT(*) FROM campaign_outbox WHERE shop=? AND state='queued'",$shop)->fetchColumn();
        $drafts=query('SELECT COUNT(*) FROM campaign_drafts WHERE shop=?',$shop)->fetchColumn();
        $links=query('SELECT COUNT(DISTINCT message_id) sent,COUNT(DISTINCT IF(clicks>0,message_id,NULL)) engaged,SUM(clicks) hits FROM campaign_test_links WHERE shop=? AND accepted=1 AND created>UTC_TIMESTAMP()-INTERVAL 30 DAY',$shop)->fetch();
    }catch(Throwable $e){
        echo '<p>Marketing controls unavailable. Check the beta.15 and beta.16 database updates.</p>';return;
    }
    $field=static function($key,$label,$default,$max)use($p){
        echo '<label>'.$label.'<input type="number" required min="0" max="'.$max.'" name="'.$key.'" value="'.(int)($p[$key]??$default).'"></label>';
    };
?>
<details><summary>Marketing administration · <?= $p?($p['ai_enabled']?'AI allowed':'AI off'):'Using API settings' ?></summary>
<?php if(!$licensed):?><p>Marketing requires an active license with Marketing enabled. Saved limits alone do not grant access.</p><?php endif?>
<?php if(!$p):?><p>Current AI access follows campaign-ai.php. The form shows suggested settings. Saving replaces the file allowance for this shop. Check Enable AI writing to keep AI available.</p><?php endif?>
<h3>Usage · UTC</h3>
<?php foreach(['ai'=>'AI attempts','test'=>'Test email attempts'] as $k=>$name):
 $a=$usage[$k];?>
<p><b><?=$name?></b> · <?=$a['today']?> today · <?=$a['mtd']?> this month
<?php if($p):$left=max(0,min($p[$k.'_day']-$a['today'],$p[$k.'_month']-$a['mtd']));?>
 · <?=(!$licensed||($k==='ai'&&!$p['ai_enabled']))?0:$left?> remaining under policy
<?php endif?></p>
<?php endforeach?>
<p>Estimated AI cost this month · $<?=number_format($estimate,5)?> · <?=(int)$meter['n']?> responses with recorded token usage</p>
<small>GPT-5.4 mini estimate since metering began. Prior usage and responses without token counts are excluded. Attempts include failures.</small>
<p><b>Customer email attempts</b> · <?=(int)$live['d']?> today · <?=(int)$live['m']?> this month · <?=(int)$queued?> queued</p>
<p><?=$drafts?> drafts · <?=(int)$accepted?> tests accepted by SMTP this month</p>
<p>Last 30 days · <?=(int)$links['sent']?> tracked tests · <?=(int)$links['engaged']?> emails clicked · <?=(int)$links['hits']?> clicks</p>
<small>Reload this page for updated usage. Automated checks may count as clicks.</small>
<h3>Allowances</h3>
<?php form('marketingPolicy',$shop)?>
<input type="hidden" name="policy_revision" value="<?=(int)($p['revision']??0)?>">
<label><input type="checkbox" name="allow_ai" <?=!empty($p['ai_enabled'])?'checked':''?>>Enable AI writing</label>
<?php $field('ai_day','AI per day',5,50);$field('ai_month','AI per month',100,1550);
$field('test_day','Test emails per day',10,10);$field('test_month','Test emails per month',310,310);?>
<p>Beta.20 allows only verified subscribers on the designated test shop pilot list. Limits count recipients. All other shops remain test-only.</p>
<label><input type="checkbox" name="customer_allowed" <?=!empty($p['customer_allowed'])?'checked':''?>>Allow restricted customer delivery</label>
<?php $field('customer_day','Customer emails per day',0,10000);$field('customer_month','Customer emails per month',0,310000);?>
<button>Save marketing settings</button></form>
<small>Limits reset at midnight UTC and on the first of each month. A zero test limit blocks test mail. AI still requires a working server key.</small>
</details>
<?php
}
