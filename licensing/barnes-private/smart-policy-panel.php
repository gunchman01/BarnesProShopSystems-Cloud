<?php
declare(strict_types=1);
// Only called inside the authenticated central admin page and its shop transaction.
function smartPolicyAdminRow(int $shop):?array {
 try{return query('SELECT * FROM smart_scan_policy WHERE shop=?',$shop)->fetch()?:null;}
 catch(PDOException $e){if((int)($e->errorInfo[1]??0)===1146)throw new RuntimeException('Import smart-policy.sql first.');throw $e;}
}
function smartPolicySave(int $shop):void {
 try{$row=smartPolicyAdminRow($shop);}catch(RuntimeException $e){problem('Smart Import settings unavailable. Apply smart-policy.sql and check database access.');}
 $rev=filter_var($_POST['smart_policy_revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
 if($rev===false||$rev!==(int)($row['revision']??0))problem('Smart Import settings changed. Refresh before saving.');
 $enabled=(int)isset($_POST['smart_enabled']);
 $daily=filter_var($_POST['smart_daily']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>500]]);
 $monthly=filter_var($_POST['smart_monthly']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
 if($daily===false||$monthly===false||($enabled&&(!$daily||!$monthly)))problem('Enter valid scan limits: daily 1–500 and monthly 1–10,000 when enabled.');
 if($row)query('UPDATE smart_scan_policy SET enabled=?,daily_limit=?,monthly_limit=?,revision=revision+1,updated_utc=UTC_TIMESTAMP() WHERE shop=?',$enabled,$daily,$monthly,$shop);
 else query('INSERT INTO smart_scan_policy(shop,enabled,daily_limit,monthly_limit) VALUES(?,?,?,?)',$shop,$enabled,$daily,$monthly);
 audit($shop,'Smart Import '.($enabled?'enabled':'disabled').' · daily '.$daily.' · monthly '.$monthly);
}
function smartPolicyPanel(int $shop,bool $active):void {
 echo '<details><summary>Smart Import · AI drill sheet scanner</summary>';
 try{$row=smartPolicyAdminRow($shop);}catch(Throwable $e){echo '<p>Install smart-policy.sql in the management database to manage this module.</p></details>';return;}
 echo '<p>'.(!$row?'Not configured in the console; existing private API allowance, if any, remains in effect. Saving here overrides it.':($row['enabled']?'Enabled':'Disabled')).($active?'':' · License inactive; scanning unavailable.').'</p>';
 echo '<p>Optional module, independent of subscription pricing. OpenAI must also be enabled in private API configuration. Limits count extraction attempts and reset at midnight UTC / start of month UTC.</p>';
 try{
  $u=query('SELECT COALESCE(SUM(IF(day_utc=UTC_DATE(),attempts,0)),0) today,COALESCE(SUM(attempts),0) month FROM smart_scan_usage WHERE shop=? AND day_utc BETWEEN DATE_FORMAT(UTC_DATE(),\'%Y-%m-01\') AND UTC_DATE()',$shop)->fetch();
  echo '<p>Usage: '.e($u['today']).' today · '.e($u['month']).' this month.</p>';
 }catch(Throwable $e){echo '<p>Usage unavailable; check Smart Import database migration.</p>';}
 form('smartPolicy',$shop);
 echo '<input type="hidden" name="smart_policy_revision" value="'.e($row['revision']??0).'"><label><input type="checkbox" name="smart_enabled" '.(!empty($row['enabled'])?'checked':'').'> Enable Smart Import module</label><label>Daily scan limit<input type="number" name="smart_daily" min="0" max="500" required value="'.e($row['daily_limit']??20).'"></label><label>Monthly scan limit<input type="number" name="smart_monthly" min="0" max="10000" required value="'.e($row['monthly_limit']??100).'"></label><button>Save Smart Import settings</button></form></details>';
}
