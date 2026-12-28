<?php
// Copy to billing-stripe-config.php in barnes-private. Never commit real keys.
// Test and live keys and webhook secrets must belong to the same Stripe account/environment.
return [
    'enabled'=>false,
    'saved_cards_enabled'=>false, // sandbox only; set true after importing billing-saved-cards.sql
    'mode'=>'test', // change to live only after successful sandbox testing
    'test'=>['secret_key'=>'','webhook_secret'=>''],
    'live'=>['secret_key'=>'','webhook_secret'=>''],
];
