<?php
// A stand-in for Zotero's local API in the browser test: php -S 127.0.0.1:PORT fake-zotero.php
// serves the fixtures at the paths Zotero would.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$files = [
    '/api/users/0/items/top' => 'search.json',
    '/api/users/0/items/ABCD2345' => 'item-ABCD2345.json',
    '/api/users/0/items/SMTH2019' => 'item-SMTH2019.json',
    '/api/users/0/items/ABCD2345/children' => 'children-ABCD2345.json',
    '/api/users/0/items/PDF23456/children' => 'children-PDF23456.json',
];
if (!isset($files[$path])) {
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'No endpoint found';
    return true;
}
header('Content-Type: application/json');
readfile(__DIR__ . '/fixtures/' . $files[$path]);
return true;
