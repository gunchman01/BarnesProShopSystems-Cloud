<?php
function branding(array $input):array{
 $b=[];
 foreach(['welcome'=>300,'offer'=>160,'logo'=>500,'website'=>500,'facebook'=>500,'color'=>7] as $k=>$max){
  $v=trim($input[$k]??'');
  if(strlen($v)>$max)throw new InvalidArgumentException();
  if($v&&in_array($k,['logo','facebook','website'])&&(!filter_var($v,FILTER_VALIDATE_URL)||!str_starts_with($v,'https://')||parse_url($v,PHP_URL_USER)!==null))throw new InvalidArgumentException();
  if($k==='color'&&!preg_match('/^#[0-9a-f]{6}$/iD',$v))$v='#5ce4d0';
  $b[$k]=$v;
 }
 return $b;
}
