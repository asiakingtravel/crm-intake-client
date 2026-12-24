<?php

/*
 * Router cho `php -S`: ghi lại mọi request vào REQUEST_LOG (mỗi dòng một JSON)
 * rồi trả status, header Location và body theo file RESPONSE_FILE.
 *
 * Chỉ request tới đúng path intake nhận response đã cấu hình; mọi path khác trả
 * 200 kèm submission_ulid hợp lệ, để client nào lỡ đi theo redirect sẽ tưởng là
 * thành công và test bắt được.
 */

$headers = [];

foreach ($_SERVER as $key => $value) {
    if (strpos($key, 'HTTP_') === 0) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}

file_put_contents(getenv('REQUEST_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'authorization' => $headers['authorization'] ?? null,
    'body' => file_get_contents('php://input'),
])."\n", FILE_APPEND | LOCK_EX);

$file = getenv('RESPONSE_FILE');
$intake = $_SERVER['REQUEST_URI'] === '/api/v1/crm/intake-submissions';
$response = $intake && is_file($file) ? json_decode(file_get_contents($file), true) : [
    'status' => 200,
    'body' => '{"submission_ulid":"01K63V8Q9R7YB1C2D3E4F5G6H7"}',
];

http_response_code($response['status']);
header('Content-Type: '.($response['content_type'] ?? 'application/json'));

if (isset($response['location'])) {
    header('Location: '.$response['location'], true, $response['status']);
}

echo $response['body'] ?? '';
