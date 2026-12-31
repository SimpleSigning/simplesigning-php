<?php

// What PHP's built-in web server answers for TransportTest: the call as it arrived, or what its path asks for.

declare(strict_types=1);

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/moved') {
    header('Location: /elsewhere', true, 302);
} elseif ($path === '/slow') {
    sleep(3);
} elseif ($path === '/cut-short') {
    header('Content-Length: 1000');
    echo 'only this';
} elseif ($path === '/refused') {
    http_response_code(409);
    header('Retry-After: 5');
    echo '{"message":"Not ready yet.","code":"not_ready"}';
} else {
    header('X-Content-SHA256: abc');
    header('Content-Type: application/json');
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'uri' => $_SERVER['REQUEST_URI'],
        'headers' => array_change_key_case(getallheaders()),
        'file' => isset($_FILES['file']) ? [
            'name' => $_FILES['file']['name'],
            'sha256' => hash_file('sha256', $_FILES['file']['tmp_name']),
        ] : null,
        'form' => $_POST,
        'body' => $_FILES === [] ? file_get_contents('php://input') : null,
    ]);
}
