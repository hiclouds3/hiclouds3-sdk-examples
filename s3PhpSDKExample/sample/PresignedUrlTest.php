<?php

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/S3V2Presigner.php';

use Aws\S3\S3Client;

// hicloud S3 設定
$endpoint = 'https://s3.hicloud.net.tw';
$accessKey = 'Enter Your AccessKey Here';
$secretKey = 'Enter Your SecretKey Here';

$bucketName = 'your-bucket-name';
$objectKey = 'test.txt';
$expireMinutes = 15;

try {
    // 建立使用 Signature V2 的 S3 Client
    $presigner = new S3V2Presigner(parse_url($endpoint, PHP_URL_HOST));
    $client = new S3Client([
        'region' => 'us-east-1',
        'endpoint' => $endpoint,
        'credentials' => [
            'key' => $accessKey,
            'secret' => $secretKey,
        ],
        'signature_provider' => static fn($version, $service, $region) => $presigner,
    ]);

    // 產生 GetObject Presigned URL
    $command = $client->getCommand('GetObject', [
        'Bucket' => $bucketName,
        'Key' => $objectKey,
    ]);
    $request = $client->createPresignedRequest($command, '+' . $expireMinutes . ' minutes');
    $presignedUrl = (string) $request->getUri();

    echo "Presigned URL:\n" . $presignedUrl . "\n";
    echo "\nURL Expiration: " . $expireMinutes . " minutes\n";
} catch (Exception $e) {
    fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
    exit(1);
}
