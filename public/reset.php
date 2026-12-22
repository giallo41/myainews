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
  <title>비밀번호 재설정 · AI News</title>
  <link rel="stylesheet" href="assets/style.css?v=4">
  <script src="assets/reset.js" defer></script>
</head>
<body>
  <main>
    <section class="card narrow">
      <h1>AI News · 비밀번호 재설정</h1>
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
