<?php
// POST {password}: log in with the app password.
require __DIR__ . '/_bootstrap.php';
require_method('POST');

$credentials = login_credentials();
$hash = $credentials['hash'];
if (!$hash) {
    fail('서버에 앱 비밀번호가 설정되지 않았습니다.', 503);
}
$body = read_json_body();
if (!password_verify((string) ($body['password'] ?? ''), (string) $hash)) {
    sleep(1); // slow down guessing
    fail('비밀번호가 올바르지 않습니다.', 401);
}
start_session();
session_regenerate_id(true);
$_SESSION['auth'] = true;
$_SESSION['version'] = $credentials['version'];
json_out(['loggedIn' => true]);
