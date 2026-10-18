<?php
declare(strict_types=1);

// 動作確認用: タグが生成するのと同じ /t の URL を作る
//   SDM_MAC_KEY=... php xserver/tools/make-tap-url.php [uid] [ctr(10進)] [base]
//   例) SDM_MAC_KEY=00112233445566778899AABBCCDDEEFF php xserver/tools/make-tap-url.php 04A1B2C3D4E5F6 1 https://www.nitacfesta.com/Bazaarforms
require __DIR__ . '/../bazaar-app/lib/cmac.php';

$key = parse_key(getenv('SDM_MAC_KEY') ?: null);
$uid = strtoupper($argv[1] ?? '04A1B2C3D4E5F6');
$ctr = sprintf('%06X', (int) ($argv[2] ?? 1));
$base = rtrim($argv[3] ?? 'http://localhost:8080/Bazaarforms', '/');

$cmac = strtoupper(bin2hex(compute_sdm_mac($key, $uid, $ctr)));
echo "$base/t?uid=$uid&ctr=$ctr&cmac=$cmac\n";
