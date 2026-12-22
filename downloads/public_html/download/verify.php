<?php
declare(strict_types=1);
function checkInvitation(string $code,string $version):int{
 $nonce=bin2hex(random_bytes(16));
 $token=bin2hex(random_bytes(32));
 // Deliberately omit "code". Only the non-consuming preview request is allowed.
 $body=json_encode(['setupCode'=>$code,'action'=>'preview','token'=>$token,'nonce'=>$nonce,'version'=>$version],JSON_THROW_ON_ERROR);
 $ch=curl_init('https://admin.barnesproshopsystems.com/license.php');
 curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_FOLLOWLOCATION=>false,
  CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
  CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],CURLOPT_RETURNTRANSFER=>true]);
 $raw=curl_exec($ch);
 $http=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 if($http!==200)return in_array($http,[403,409,429],true)?$http:503;
 if(!is_string($raw)||strlen($raw)>16384)return 503;
 $packet=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
 $payload=$packet['payload']??null;
 if(!is_string($payload))return 503;
 $claims=json_decode($payload,true,8,JSON_THROW_ON_ERROR);
 // The fixed endpoint and verified TLS authenticate the service.
 return ($claims['action']??null)==='preview'&&($claims['state']??null)==='active'&&
  ($claims['nonce']??null)===$nonce&&($claims['device']??null)===hash('sha256',$token)&&
  is_int($claims['until']??null)&&$claims['until']>time()?200:503;
}
