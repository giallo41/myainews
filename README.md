# myainews

AI 뉴스 큐레이터 — https://mydimage.com

최신 AI 논문(arXiv cs.AI)과 Gmail `AI_News` 레이블 뉴스레터를 날짜별로 모아 제목을 보여주고, 항목을 누르면 ChatGPT(OpenAI API)로 한글 요약·핵심 포인트·시사점(Implication)을 만들어 보여줍니다.

## 구조

```
public/                 ← Cafe24 웹 루트(FTP 홈)에 그대로 업로드됨
  index.html            화면 (로그인 → 날짜 / 출처 필터 / 목록 / 요약 패널)
  assets/app.js, style.css
  api/                  PHP API (PHP 7.4+)
    news.php            날짜 목록 + 해당 날짜 뉴스 (arXiv는 3시간마다 자동 갱신)
    summarize.php       한글 요약 생성 (OpenAI), 결과는 캐시
    ingest.php          Gmail Apps Script가 뉴스레터를 보내는 곳 (토큰 인증)
    login.php / logout.php / session.php
    health.php          서버 상태 (배포 후 자동 확인용)
    lib/                arXiv, OpenAI, 저장소, HTTP 도우미
    config.php          서버 설정 — 배포 시 GitHub Secrets로 생성, 커밋 안 함
  data/                 서버에서 생기는 데이터 (뉴스, 요약 캐시, 세션) — 커밋 안 함
tools/
  gmail-sync.gs         Gmail → 서버 동기화 (Google Apps Script, 1시간마다)
  write-config.php      config.php 생성 (배포 워크플로가 사용)
  smoke-test.sh         API 동작 테스트 (PR 검사가 사용)
```

데이터 흐름:

- **arXiv**: 누군가 앱을 열 때 마지막 수집 후 3시간이 지났으면 서버가 arXiv API에서 cs.AI 최신 논문 200편을 가져옵니다.
- **Gmail**: 내 Google 계정에서 도는 Apps Script가 `AI_News` 레이블 메일을 1시간마다 `api/ingest.php`로 보냅니다. Google Cloud 프로젝트나 OAuth 앱이 필요 없습니다.
- **요약**: 항목을 처음 누를 때 OpenAI API를 호출하고, 결과를 서버에 저장해 두 번째부터는 바로 보여줍니다 ("다시 요약"으로 새로 생성).
- 개인 메일 내용이 들어가므로 앱 전체가 비밀번호로 보호됩니다.

## 설정

### GitHub Secrets / Variables

Settings → Secrets and variables → Actions:

| Secret | 값 |
|---|---|
| `CAFE24_FTP_HOST` | `mydimage.com` |
| `CAFE24_FTP_USER` | Cafe24 FTP 아이디 |
| `CAFE24_FTP_PASSWORD` | Cafe24 FTP 비밀번호 |
| `APP_PASSWORD` | 앱 로그인 비밀번호 (직접 정함) |
| `OPENAI_API_KEY` | OpenAI API 키 |
| `INGEST_TOKEN` | Gmail 동기화용 임의의 긴 문자열 (예: `openssl rand -hex 32`) |

| Variable (선택) | 기본값 |
|---|---|
| `OPENAI_MODEL` | `gpt-4o-mini` |
| `FTP_REMOTE_DIR` | `.` (FTP 홈 = 웹 루트) |
| `SITE_URL` | `http://mydimage.com` |

`APP_PASSWORD`·`OPENAI_API_KEY`·`INGEST_TOKEN` 중 하나라도 없으면 배포 시 `api/config.php`를 만들지 않고 서버에 있던 설정을 그대로 둡니다.

### Gmail 동기화

1. https://script.google.com → 새 프로젝트 → `tools/gmail-sync.gs` 내용 붙여넣기
2. 프로젝트 설정 → 스크립트 속성 → `INGEST_TOKEN` = GitHub Secret과 같은 값
3. 함수 `setup` 실행 → Gmail 권한 승인 (1시간마다 실행되는 트리거 설치 + 최근 14일 동기화)

## 작업 방식 (PR)

1. 새 브랜치에서 작업 후 push → `main` 대상 PR 생성
2. PR이 열리면 `PR Check` 워크플로가 검사 (배포 없음)
   - `public/index.html` 존재, 비밀키·`.pem`·`.env` 커밋 여부
   - PHP·JavaScript 문법
   - API 동작 테스트 (`tools/smoke-test.sh`: PHP 내장 서버로 로그인·수집·목록·요약 호출)
   - HTML 검사 (`html-validate`, 설정: `.htmlvalidate.json`), 워크플로 문법 검사 (`actionlint`)
3. 검사 통과 + 리뷰 후 Merge → `main` 변경으로 Cafe24 자동 배포 (FTP 업로드 → 페이지·`api/health.php` 확인)
