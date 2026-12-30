<?php
// Private config, not a public file. Use a separate BPS OpenAI project key.
return [
 'enabled'=>false,
 'key'=>'',
 // Random 32-byte hex secret, distinct from the API key.
 'capture_key'=>'',
 'model'=>'gpt-6-luna',
 // Explicit pilot-shop numeric ID => maximum attempts/day and month.
 'limits'=>[
  // 1=>['daily'=>20,'monthly'=>100],
 ],
];
