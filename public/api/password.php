<?php
require __DIR__ . '/_bootstrap.php';
require_method('POST');
require __DIR__ . '/lib/recovery.php';
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    fail('JSON 요청이 필요합니다.', 415);
}
$input = read_json_body();
$recovery = ($input['recovery'] ?? false) === true;
if (!$recovery && !is_logged_in()) {
    fail('로그인이 필요합니다.', 401);
}
foreach (['current', 'password', 'confirm'] as $field) {
    if (!is_string($input[$field] ?? null) || $input[$field] === '') {
        fail('비밀번호를 모두 입력하세요.', 422);
    }
}
$new = $input['password'];
if ($new !== $input['confirm']) {
    fail('새 비밀번호가 일치하지 않습니다.', 422);
}
if (mb_strlen($new) < 12 || strlen($new) > 72 || trim($new) === '' || strpos($new, "\0") !== false) {
    fail('새 비밀번호는 12자 이상, UTF-8 기준 72바이트 이하여야 합니다.', 422);
}
try {
    // Verify and replace under one lock so concurrent changes cannot overwrite each other.
    $auth = store_update('login-password', function ($saved) use ($input, $new, $recovery) {
        $hash = $saved['hash'] ?? '';
        if ($recovery) {
            if (!$hash || !recovery_valid($saved, $input['current'])) {
                throw new InvalidArgumentException('임시 비밀번호가 잘못되었거나 만료되었습니다.');
            }
            if (trim($input['current']) === trim($new)) {
                throw new InvalidArgumentException('임시 비밀번호와 다른 비밀번호를 선택하세요.');
            }
        } elseif (!$hash || !password_verify($input['current'], $hash)) {
            throw new InvalidArgumentException('현재 비밀번호가 올바르지 않습니다.');
        }
        if (password_verify($new, $hash)) {
            throw new InvalidArgumentException('현재와 다른 새 비밀번호를 입력하세요.');
        }
        return ['hash'=>password_hash($new, PASSWORD_DEFAULT), 'version'=>bin2hex(random_bytes(16)), 'changedAt'=>time()];
    }, initial_credentials());
} catch (InvalidArgumentException $e) {
    sleep(1);
    fail($e->getMessage(), 422);
} catch (Throwable $e) {
    fail('비밀번호를 저장하지 못했습니다. 다시 시도하세요.', 500);
}
if (!$recovery) {
    session_regenerate_id(true);
    $_SESSION['version'] = $auth['version'];
}
json_out(['changed'=>true]);
