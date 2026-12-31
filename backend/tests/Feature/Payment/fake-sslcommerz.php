<?php

/*
 * Stand-in for SSLCommerz, run by PHP's built-in web server. Appends each
 * request it receives to the file named in FAKE_GATEWAY_LOG, one JSON per line.
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/ready') {
    exit('ok');
}

file_put_contents(getenv('FAKE_GATEWAY_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'type' => $_SERVER['CONTENT_TYPE'] ?? null,
    'query' => $_GET,
    'form' => $_POST,
])."\n", FILE_APPEND);

header('Content-Type: application/json');

if ($path === '/gwprocess/v4/api.php') {
    exit(json_encode($_POST['store_id'] === 'test-store'
        ? ['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.example/session', 'sessionkey' => 'KEY-1']
        : ['status' => 'FAILED', 'failedreason' => 'Store Credential Error']));
}

$valid = ['status' => 'VALID', 'tran_id' => 'TRX-1', 'amount' => '10000.50', 'currency' => 'BDT', 'card_type' => 'BKASH-BKASH'];

switch ($_GET['val_id'] ?? '') {
    case 'good':
        exit(json_encode($valid));
    case 'other-transaction':
        exit(json_encode(['tran_id' => 'TRX-2'] + $valid));
    case 'invalid':
        exit(json_encode(['status' => 'INVALID_TRANSACTION']));
    default:
        http_response_code(503);
        exit('{}');
}
