<?php

// A synthetic S3 endpoint for CronTest (php -S). It checks the signature and the body's SHA-256 with
// its own code, stores the object and answers with its MD5, as R2 does for a single upload.
// "locked" refuses to replace an object. "damage" stores one byte wrong.
$dir = getenv('BUCKET_DIR');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = $dir.$path;
$answer = function (int $code): never {
    http_response_code($code);
    exit;
};
preg_match('#^AWS4-HMAC-SHA256 Credential=synthetic/(\d{8})/auto/s3/aws4_request,SignedHeaders=(host;x-amz-content-sha256;x-amz-date),Signature=([0-9a-f]{64})$#', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m) || $answer(403);
$sha = $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'];
$date = $_SERVER['HTTP_X_AMZ_DATE'];
$canonical = $_SERVER['REQUEST_METHOD']."\n$path\n\nhost:{$_SERVER['HTTP_HOST']}\nx-amz-content-sha256:$sha\nx-amz-date:$date\n\n{$m[2]}\n$sha";
$key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', 'auto', hash_hmac('sha256', $m[1], 'AWS4synthetic-secret', true), true), true), true);
hash_equals(hash_hmac('sha256', "AWS4-HMAC-SHA256\n$date\n{$m[1]}/auto/s3/aws4_request\n".hash('sha256', $canonical), $key), $m[3]) || $answer(403);
if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
    is_file($file) && is_file("$dir/locked") && $answer(409);
    $body = file_get_contents('php://input');
    hash('sha256', $body) === $sha && strlen($body) === (int) $_SERVER['CONTENT_LENGTH'] || $answer(400);
    is_file("$dir/damage") && $body[0] = ~$body[0];
    is_dir(dirname($file)) || mkdir(dirname($file), 0700, true);
    file_put_contents($file, $body);
}
is_file($file) || $answer(404);
header('ETag: "'.md5_file($file).'"');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    header('Content-Length: '.filesize($file));
}
