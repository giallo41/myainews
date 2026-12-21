<?php
// Explicitly retire the endpoint on hosts where FTP deployment preserves old files.
require __DIR__ . '/_bootstrap.php';
fail('자동 수집 서비스가 종료되었습니다. 뉴스 메뉴에서 링크를 입력하세요.', 410);
