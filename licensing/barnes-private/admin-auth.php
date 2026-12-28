<?php
declare(strict_types=1);
function adminAuthRow(bool $lock=false): array {
    $r=query('SELECT * FROM bps_admin_auth WHERE singleton=1'.($lock?' FOR UPDATE':''))->fetch();
    if(!$r)throw new RuntimeException('Admin authentication database unavailable.');
    return $r;
}
function adminAuthIdentity(array $r,string $legacy): string {
    return $r['password_hash']?hash('sha256','BPS owner password:'.$r['password_hash']):$legacy;
}
function adminAuthVerify(array $r,string $legacy,string $secret): bool {
    if(strlen($secret)>1024||str_contains($secret,"\0"))return false;
    if($r['password_hash'])return strlen($secret)<=72&&password_verify($secret,$r['password_hash']);
    return hash_equals($legacy,hash('sha256',trim($secret)));
}
function adminAuthCheck(array $r,string $legacy,string $secret): bool {
    if($r['locked_until']&&strtotime($r['locked_until'].' UTC')>time())return false;
    if(adminAuthVerify($r,$legacy,$secret)){
        query('UPDATE bps_admin_auth SET failed_attempts=0,locked_until=NULL WHERE singleton=1');
        return true;
    }
    $n=$r['locked_until']?1:(int)$r['failed_attempts']+1;
    query('UPDATE bps_admin_auth SET failed_attempts=?,locked_until=IF(? >= 5,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE),NULL) WHERE singleton=1',$n,$n);
    return false;
}
function adminAuthPassword(string $password,string $confirm): string {
    if($password!==$confirm)throw new DomainException('The new passwords do not match.');
    if(strlen($password)<15||strlen($password)>72||preg_match('/[[:cntrl:]]/',$password)||trim($password)==='')throw new DomainException('Choose a memorable passphrase of 15–72 bytes without control characters.');
    return password_hash($password,PASSWORD_DEFAULT);
}
