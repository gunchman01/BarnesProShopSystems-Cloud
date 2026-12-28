<?php
declare(strict_types=1);
function supportMediaReady():bool{
    try{query('SELECT message FROM bps_support_attachments LIMIT 1');return true;}
    catch(PDOException $e){return false;}
}
function supportScreenshotReady():bool{return supportMediaReady()&&function_exists('imagecreatefromstring')&&function_exists('imagejpeg');}
// Only bounded raster screenshots. Reencode to strip metadata and appended content.
function supportImage(string $raw):string{
    if(strlen($raw)>3145728||$raw==='')throw new DomainException('Screenshot must be a PNG or JPEG, up to 3 MB.');
    $info=@getimagesizefromstring($raw);
    if(!$info||!in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)||$info[0]<1||$info[1]<1||$info[0]>3000||$info[1]>3000||$info[0]*$info[1]>6000000)throw new DomainException('Screenshot must be PNG or JPEG, at most 3000 pixels on either side and 6 megapixels.');
    if(!function_exists('imagecreatefromstring')||!function_exists('imagejpeg'))throw new DomainException('Screenshot uploads are not enabled on this server.');
    $source=@imagecreatefromstring($raw);
    if(!$source)throw new DomainException('Could not decode screenshot.');
    $canvas=imagecreatetruecolor($info[0],$info[1]);
    if(!$canvas)throw new DomainException('Could not prepare screenshot.');
    imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255));
    imagecopy($canvas,$source,0,0,0,0,$info[0],$info[1]);
    $level=ob_get_level();ob_start();
    try{$ok=imagejpeg($canvas,null,82);$image=ob_get_clean();}
    finally{while(ob_get_level()>$level)ob_end_clean();imagedestroy($source);imagedestroy($canvas);}
    if(!$ok||!is_string($image)||$image===''||strlen($image)>1048576)throw new DomainException('Processed screenshot exceeds 1 MB. Crop or resize it first.');
    return $image;
}
function supportUpload(?array $file):?string{
    if($file===null||($file['error']??null)===UPLOAD_ERR_NO_FILE)return null;
    if(!supportScreenshotReady())throw new DomainException('Screenshot upload is not currently available.');
    if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))throw new DomainException('Screenshot upload failed. Check the file size.');
    $raw=file_get_contents($file['tmp_name'],false,null,0,3145729);
    if($raw===false)throw new DomainException('Could not read screenshot.');
    return supportImage($raw);
}
// Called inside the ticket transaction, after inserting the associated message.
function supportAttach(int $message,?string $image):void{
    if($image===null)return;
    if(!supportMediaReady())throw new DomainException('Screenshot storage is not available.');
    query('INSERT INTO bps_support_attachments(message,image,digest) VALUES(?,?,?)',$message,$image,hash('sha256',$image));
}
function supportAttachmentReplay(int $message,?string $image):void{
    if($image===null)return; // A browser may replay a request without its original file.
    if(!supportMediaReady()||query('SELECT digest FROM bps_support_attachments WHERE message=?',$message)->fetchColumn()!==hash('sha256',$image))throw new DomainException('This request already used a different screenshot. Refresh the form.');
}
function supportAttachment(int $message,int $ticket,?string $email,?int $shop):?string{
    if(!supportMediaReady())return null;
    if($email===null)$image=query('SELECT a.image FROM bps_support_attachments a JOIN bps_support_messages m ON m.id=a.message WHERE m.id=? AND m.ticket=? AND m.kind=\'public\'',$message,$ticket)->fetchColumn();
    else $image=query("SELECT a.image FROM bps_support_attachments a JOIN bps_support_messages m ON m.id=a.message JOIN bps_support_tickets t ON t.id=m.ticket JOIN pilot_shops s ON s.id=t.shop JOIN bps_billing_portal_access g ON g.shop=s.id AND g.enabled=1 JOIN bps_billing_profiles p ON p.shop=s.id AND LOWER(p.email)=g.email LEFT JOIN pilot_archive r ON r.shop=s.id WHERE m.id=? AND t.id=? AND t.shop=? AND g.email=? AND r.shop IS NULL AND m.kind='public'",$message,$ticket,$shop??0,strtolower(trim($email)))->fetchColumn();
    return is_string($image)?$image:null;
}
function supportAttachmentIds(array $messages):array{
    if(!$messages||!supportMediaReady())return [];
    $ids=array_map(static fn($m)=>(int)$m['id'],$messages);
    return query('SELECT message FROM bps_support_attachments WHERE message IN ('.implode(',',array_fill(0,count($ids),'?')).')',...$ids)->fetchAll(PDO::FETCH_COLUMN);
}
