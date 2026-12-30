<?php

declare(strict_types=1);

use Aws\S3\S3Client;

// Exercise the extracted SDK without credentials from the environment, network traffic or bucket writes.
require $argv[1].'/vendor/autoload.php';

$client = new S3Client([
    'version' => 'latest',
    'region' => 'us-east-005',
    'endpoint' => 'https://storage.example.invalid',
    'use_path_style_endpoint' => true,
    'credentials' => ['key' => 'fixture', 'secret' => 'fixture'],
]);
foreach (['PutObject', 'HeadObject', 'ListObjectVersions', 'DeleteObject', 'GetObject'] as $operation) {
    $command = $client->getCommand($operation, ['Bucket' => 'fixture', 'Key' => 'example.pdf']);
}
$request = $client->createPresignedRequest($command, '+5 minutes');
if ($request->getUri()->getPath() !== '/fixture/example.pdf' || ! str_contains($request->getUri()->getQuery(), 'X-Amz-Signature=')) {
    throw new RuntimeException('Reservation storage SDK check failed.');
}
echo "RESERVATION_STORAGE_RUNTIME_OK\n";
