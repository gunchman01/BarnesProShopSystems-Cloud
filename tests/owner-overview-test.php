<?php
declare(strict_types=1);
require __DIR__.'/../licensing/barnes-private/owner-overview-data.php';
$db=new PDO('mysql:host=127.0.0.1;dbname=barnesps_management;charset=utf8mb4','billing_test','billing_test',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function query(string $sql,...$args):PDOStatement{global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function e($s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function form($op,$id=0):void{echo '<form method="post">';}
function stop(int $status,string $text):never{throw new RuntimeException($text);}
$today=gmdate('Y-m-d');
$past=billingDate($today)->modify('-1 day')->format('Y-m-d');$soon=billingDate($today)->modify('+15 days')->format('Y-m-d');
$packages=['custom'=>['Custom',[],'',''],'core'=>['Core',[0,0,0],'24.99','249.99'],'professional'=>['Professional',[1,1,0],'44.99','449.99'],'complete'=>['Complete',[1,1,1],'59.99','599.99']];
$aggregate=overviewCoreTotals([['business_id'=>'a'],['business_id'=>'a'],['business_id'=>'b'],['business_id'=>'missing']],static function(array $b):array{
    if($b['business_id']==='missing')throw new RuntimeException();
    return ['customers'=>3,'layouts'=>5];
});
check($aggregate===['customers'=>6,'layouts'=>10,'shops'=>2,'unavailable'=>1],'Production totals count unique tenants and report partial coverage');
$old=ownerOverviewLoad($packages,$today);
check($old['revenue']!==null&&$old['ledger']!==null&&$old['upgrades']!==null,'All dashboard queries work with current schema');
function shop(string $name,int $enabled,?string $expires,string $package,string $cycle):int{
    global $db;
    query('INSERT INTO pilot_shops(name,enabled,expires) VALUES(?,?,?)',$name,$enabled,$expires);
    $id=(int)$db->lastInsertId();
    query('INSERT INTO pilot_plans(shop,package_name,cycle) VALUES(?,?,?)',$id,$package,$cycle);
    return $id;
}
function profile(int $shop,string $date):void{
    query("INSERT INTO bps_billing_profiles(shop,email,next_date,anchor_day,terms_days,enabled,updated_at) VALUES(?,'overview@example.com',?,1,0,1,UTC_TIMESTAMP())",$shop,$date);
}
function invoice(int $shop,string $status,int $amount,string $due,?string $hide=null):int{
    global $db,$today;
    $id=billingCreateAdhoc($shop,'overview@example.com','Overview fixture',number_format($amount/100,2,'.',''),$today,$today,bin2hex(random_bytes(32)));
    query('UPDATE bps_billing_invoices SET status=?,due_date=?,paid_at=IF(?=\'paid\',UTC_TIMESTAMP(),NULL) WHERE id=?',$status,$due,$status,$id);
    if($hide)query('INSERT INTO bps_billing_hidden(invoice,kind,hidden_at) VALUES(?,?,UTC_TIMESTAMP())',$id,$hide);
    return $id;
}
$db->beginTransaction();
try{
    $monthly=shop('Overview <monthly>',1,$soon,'core','monthly');profile($monthly,$today);
    $annual=shop('Overview annual',1,'2199-01-01','complete','annual');profile($annual,$today);
    $trial=shop('Overview trial',1,$soon,'core','trial');profile($trial,$today);
    $expired=shop('Overview expired',1,$past,'core','monthly');profile($expired,$today);
    $suspended=shop('Overview suspended',0,$soon,'core','monthly');profile($suspended,$today);
    $archived=shop('Overview archived',1,$soon,'core','monthly');profile($archived,$today);
    query('INSERT INTO pilot_archive(shop,archived_utc,confirmation) VALUES(?,UTC_TIMESTAMP(),?)',$archived,bin2hex(random_bytes(16)));
    $custom=shop('Overview custom',1,'2199-01-01','custom','manual');profile($custom,$today);
    query("INSERT INTO bps_billing_custom_rates(shop,cycle,amount_cents,updated_at) VALUES(?,'annual',10001,UTC_TIMESTAMP())",$custom);
    $invalid=shop('Overview invalid rate',1,'2199-01-01','custom','manual');profile($invalid,$today);
    foreach([[$monthly,0],[$archived,0],[$monthly,1]] as [$s,$revoked]){
        query('INSERT INTO pilot_devices(shop,label,code_hash,token_hash,issued,last_seen,version,revoked) VALUES(?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?,?)',$s,'Overview workstation',random_bytes(32),random_bytes(32),'99.1.0',$revoked);
    }
    query("INSERT INTO pilot_audit(shop,event,occurred) VALUES(?,'Overview audit',UTC_TIMESTAMP()),(?,'Archived audit',UTC_TIMESTAMP())",$monthly,$archived);
    query("INSERT INTO bps_billing_upgrade_requests(shop,requested_by,from_package,from_cycle,requested_package,requested_cycle,created_at) VALUES(?,'overview@example.com','core','monthly','complete','annual',UTC_TIMESTAMP()),(?,'overview@example.com','core','monthly','complete','annual',UTC_TIMESTAMP())",$monthly,$archived);
    invoice($monthly,'sent',2345,$past,'archived'); // Archived issued balances remain payable.
    invoice($monthly,'paid',3333,$today);
    invoice($monthly,'draft',4444,$today,'deleted');
    invoice($monthly,'draft',5555,$today);
    $n=ownerOverviewLoad($packages,$today);
    check($n['total']-$old['total']===7,'Archived shop excluded from license counts');
    foreach(['active'=>4,'trial'=>1,'expired'=>1,'suspended'=>1] as $status=>$expected)check($n['counts'][$status]-$old['counts'][$status]===$expected,'License count: '.$status);
    check($n['packages']['core']-$old['packages']['core']===2,'Package counts only currently active licenses including trial');
    check($n['revenue']['arr']-$old['revenue']['arr']===2499*12+59999+10001,'Exact annualized revenue excludes trial, suspended, expired and archived shops');
    check($n['revenue']['mrr']===(int)round($n['revenue']['arr']/12),'Monthly recurring revenue rounded after aggregation');
    check($n['revenue']['invalid']-$old['revenue']['invalid']===1,'Invalid pricing flagged and excluded');
    check($n['revenue']['due']-$old['revenue']['due']===3,'Only valid active schedules counted due');
    check((int)$n['ledger']['overdue']-(int)$old['ledger']['overdue']===2345,'Archived unpaid balance counted as overdue');
    check((int)$n['ledger']['paid_month']-(int)$old['ledger']['paid_month']===3333,'Only paid invoice contributes to recorded receipts');
    check((int)$n['ledger']['drafts']-(int)$old['ledger']['drafts']===1,'Deleted drafts excluded from ledger count');
    check((int)$n['devices']['total']-(int)$old['devices']['total']===1,'Archived and revoked computers excluded');
    check($n['upgrades']['count']-$old['upgrades']['count']===1,'Archived pending request excluded');
    check(in_array('Overview audit',array_column($n['activity'],'event'),true)&&!in_array('Archived audit',array_column($n['activity'],'event'),true),'Shop audit excludes archived shops');
    $_SESSION=['owner'=>'unit-test'];
    ob_start();require __DIR__.'/../licensing/barnes-private/owner-overview.php';$html=ob_get_clean();
    check(str_contains($html,'Business overview')&&str_contains($html,'Overview &lt;monthly&gt;')&&!str_contains($html,'Overview <monthly>'),'Overview renders and escapes shop names');
    check(!str_contains($html,'Archived audit'),'Archived activity never rendered');
}finally{$db->rollBack();}
