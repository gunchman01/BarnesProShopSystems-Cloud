<?php
declare(strict_types=1);

function campaignUrl(string $value):bool {
    return str_starts_with($value,'https://') && filter_var($value,FILTER_VALIDATE_URL)
        && parse_url($value,PHP_URL_USER)===null && !str_contains($value,'\\');
}

function campaignDesign(array $data):array {
    $out=[];
    foreach(['banner'=>90,'image'=>500,'alt'=>120,'button'=>45,'url'=>500,'contact'=>200] as $key=>$max){
        $v=$data[$key]??'';
        if(!is_string($v)||!preg_match('/^[^[:cntrl:]]{0,'.$max.'}$/uD',$v))throw new InvalidArgumentException();
        $out[$key]=trim($v);
    }
    foreach(['url','image'] as $key)if($out[$key]!==''&&!campaignUrl($out[$key]))throw new InvalidArgumentException();
    if(($out['button']==='')!==($out['url']===''))throw new InvalidArgumentException();
    return $out;
}

function campaignBrand(?array $page):array {
    $b=json_decode($page['brand']??'{}',true);
    $brand=['color'=>preg_match('/^#[a-f0-9]{6}$/iD',$b['color']??'')?$b['color']:'#5ce4d0'];
    foreach(['logo','website','facebook'] as $k)$brand[$k]=campaignUrl($b[$k]??'')?$b[$k]:'';
    $brand['leave']=isset($page['slug'])?'https://api.barnesproshopsystems.com/join/?path='.rawurlencode($page['slug']).'&leave=1':'';
    return $brand;
}

function composeCampaign($mail,string $name,array $draft,array $brand,bool $live=false,bool $tracked=false):void {
    $e=static fn($s)=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $name=trim(preg_replace('/[[:cntrl:]]/',' ',$name))?:'Pro Shop';
    $mail->setFrom($mail->From,($mail->FromName??'')?:$name);
    $mail->Subject=($live?'':'[TEST] ').$draft['subject'];
    $mail->isHTML(true);
    $d=campaignDesign($draft);
    $color=$brand['color'];
    $plain=[$name,$draft['subject']];
    $html='<!doctype html><html lang="en"><body style="margin:0;background:#edf2f7;font:16px Arial,sans-serif;color:#132339"><div style="max-width:600px;margin:20px auto;background:#fff;border-top:7px solid '.$color.'"><div style="background:#102039;color:white;padding:24px;font-size:22px">';
    if($brand['logo'])$html.='<img width="96" style="display:block;margin-bottom:16px" src="'.$e($brand['logo']).'" alt="">';
    $html.='<strong>'.$e($name).'</strong></div>';
    if($d['banner']!==''){
        $html.='<div style="padding:14px 24px;background:#eaf1fa;border-left:6px solid '.$color.'"><strong>'.$e($d['banner']).'</strong></div>';
        $plain[]=$d['banner'];
    }
    if(!empty($draft['photo'])){
        $mail->addStringEmbeddedImage(base64_decode($draft['photo'],true),'featured@barnesproshopsystems.com','featured.jpg','base64','image/jpeg');
        $d['image']='cid:featured@barnesproshopsystems.com';
    }
    if($d['image']){
        $html.='<img width="600" style="width:100%;height:auto;display:block" src="'.$e($d['image']).'" alt="'.$e($d['alt']).'">';
        $plain[]=$d['alt'];
    }
    $html.='<div style="padding:24px;line-height:1.6;overflow-wrap:anywhere"><h1 style="font-size:25px;margin:0 0 16px">'.$e($draft['subject']).'</h1>'.nl2br($e($draft['body']),false);
    $plain[]=$draft['body'];
    if($d['url']){
        $html.='<p><a style="display:inline-block;background:#102039;color:white;text-decoration:none;padding:12px 20px;border-bottom:4px solid '.$color.';border-radius:6px" href="'.$e($d['url']).'">'.$e($d['button']).'</a></p>';
        $plain[]=$d['button'].' — '.$d['url'];
    }
    $html.='</div><div style="padding:20px 24px;background:#f3f6fa;color:#384c62;font-size:14px;line-height:1.7"><strong>'.$e($name).'</strong><br>';
    if($d['contact']!==''){$html.=$e($d['contact']).'<br>';$plain[]=$d['contact'];}
    foreach(['website'=>'Website','facebook'=>'Facebook','leave'=>'Unsubscribe'] as $k=>$label){
        if(!$brand[$k])continue;
        $html.='<a style="color:#1954a5" href="'.$e($brand[$k]).'">'.$label.'</a> &nbsp; ';
        $plain[]=$label.' — '.$brand[$k];
    }
    $note=$live?'Advertisement from '.$e($name).'. You opted in through our signup page.'.($tracked?' Promotional links count clicks and expire in 30 days.':''):'Test preview only. No customers were emailed.';
    $mail->Body=$html.'<p>'.$note.'</p></div></div></body></html>';
    $plain[]=html_entity_decode($note,ENT_QUOTES,'UTF-8');
    $mail->AltBody=implode("\n\n",$plain);
}
