<?php
// Prints a new VAPID key pair for Web Push. Run it yourself: php scripts/vapid.php
// Put the two values in Vercel as VAPID_PUBLIC_KEY and VAPID_PRIVATE_KEY. Keep the private one secret.
$key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
$d = openssl_pkey_get_details($key)['ec'];
$b64 = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
echo "VAPID_PUBLIC_KEY=" . $b64("\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT)) . PHP_EOL;
echo "VAPID_PRIVATE_KEY=" . $b64(str_pad($d['d'], 32, "\0", STR_PAD_LEFT)) . PHP_EOL;
