<?php
require __DIR__.'/api/_bootstrap.php';
require __DIR__.'/api/lib/recovery.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
$active = recovery_available(login_credentials());
?>
<!DOCTYPE html>
<html lang="ko">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>비밀번호 재설정 · N's Agent</title>
  <link rel="icon" href="/favicon.ico" sizes="16x16 32x32 48x48">
  <link rel="icon" type="image/png" sizes="32x32" href="/assets/agent-32.png">
  <link rel="icon" type="image/svg+xml" sizes="any" href="/assets/agent.svg">
  <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-title" content="N's Agent">
  <link rel="stylesheet" href="assets/style.css?v=4">
  <script src="assets/reset.js" defer></script>
</head>
<body>
  <main>
    <section class="card narrow">
      <h1>N's Agent · 비밀번호 재설정</h1>
      <?php if ($active): ?>
      <form id="reset" method="post">
        <label for="code">이메일로 받은 임시 비밀번호</label>
        <input type="password" id="code" autocomplete="one-time-code" required>
        <label for="new">새 비밀번호</label>
        <input type="password" id="new" autocomplete="new-password" minlength="12" required>
        <p>12자 이상, 최대 72바이트입니다.</p>
        <label for="confirm">새 비밀번호 확인</label>
        <input type="password" id="confirm" autocomplete="new-password" minlength="12" required>
        <button class="primary" type="submit">새 비밀번호 저장</button>
      </form>
      <p id="notice" role="status"></p>
      <?php else: ?>
      <p>사용할 수 있는 임시 비밀번호가 없거나 유효 시간이 지났습니다.</p>
      <?php endif; ?>
      <a href="/">로그인 화면으로</a>
    </section>
  </main>
</body>
</html>
