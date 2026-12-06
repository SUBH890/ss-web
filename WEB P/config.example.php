<?php
// Copy to config.php and enter your Hostinger MySQL + PayPal credentials.
return [
 'db'=>['host'=>'localhost','name'=>'YOUR_DATABASE','user'=>'YOUR_DB_USER','pass'=>'YOUR_DB_PASSWORD'],
 'site_url'=>'https://yourdomain.com',
 'currency'=>'USD',
 'admin_email'=>'support@yourdomain.com',
 'admin_session_timeout_seconds'=>1800,
 'paypal'=>['client_id'=>'','secret'=>'','webhook_id'=>'','mode'=>'sandbox'], // change to live only after sandbox verification
 'smtp'=>['host'=>'','port'=>587,'username'=>'','password'=>'','from'=>'orders@yourdomain.com','from_name'=>'RENDERX'],
 'download_expiry_hours'=>72,
 'max_downloads_per_order'=>5,
 'checkout_attempts_per_hour'=>10
];
