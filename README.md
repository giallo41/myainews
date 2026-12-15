# myainews

AI 뉴스 큐레이터 — https://mydimage.com

최신 AI 논문(arXiv cs.AI)과 Gmail `AI_News` 레이블 뉴스레터를 날짜별로 모아 제목을 보여줍니다. 항목을 누르면 논문은 초록과 저자·소속을, 뉴스레터는 본문 미리보기를 보여주고, "요약하기"를 누르면 기본 요약 모델(ChatGPT 또는 Gemini)로 한글 요약·핵심 포인트·시사점(Implication)을 만듭니다. 기본 요약 모델, 서비스별 모델 이름, 프롬프트는 앱의 설정 페이지에서 바꿀 수 있고, 다크 모드는 브라우저/OS 설정을 따릅니다.

## 구조

```
public/                 ← Cafe24 웹 루트(FTP 홈)에 그대로 업로드됨
  index.html            화면 (로그인 → 날짜 / 출처 필터 / 목록 / 상세·요약 패널, 설정 페이지 #settings)
  assets/app.js, style.css
  api/                  PHP API (PHP 7.4+)
    news.php            날짜 목록 + 해당 날짜 뉴스 (arXiv는 3시간마다 자동 갱신)
    item.php            상세: 논문 초록 + 저자·소속 (arXiv HTML 본문에서 추출, 이메일은 표시 안 함), 뉴스레터 본문 미리보기
    summarize.php       "요약하기": 기본 요약 모델(ChatGPT/Gemini)과 프롬프트로 한글 요약 생성 (결과 저장)
    settings.php        요약 설정 (기본 요약 모델, 서비스별 모델 이름, 논문/뉴스레터 프롬프트) 조회·저장
    models.php          ?provider=openai|gemini — 해당 API 키로 쓸 수 있는 모델 목록
    ingest.php          Gmail Apps Script가 뉴스레터를 보내는 곳 (토큰 인증)
    login.php / logout.php / session.php
    health.php          서버 상태 (배포 후 자동 확인용)
    lib/                arXiv(목록·HTML 저자 파서), 요약(llm.php: openai.php / gemini.php), 설정, 저장소, HTTP 도우미
    config.php          서버 설정 — 배포 시 GitHub Secrets로 생성, 커밋 안 함
  data/                 서버에서 생기는 데이터 (뉴스, 요약 캐시, 세션) — 커밋 안 함
tools/
  gmail-sync.gs         Gmail → 서버 동기화 (Google Apps Script, 1시간마다)
  write-config.php      config.php 생성 (배포 워크플로가 사용)
  smoke-test.sh         API 동작 테스트 (PR 검사가 사용)
  test-arxiv-parser.php 저자·소속 파서 테스트 (fixtures/arxiv의 실제 논문 페이지 사용, 표시용 데이터에 이메일이 없는지도 확인)
```

데이터 흐름:

- **arXiv**: 누군가 앱을 열 때 마지막 수집 후 3시간이 지났으면 서버가 arXiv API에서 cs.AI 최신 논문 200편을 가져옵니다.
- **Gmail**: 내 Google 계정에서 도는 Apps Script가 `AI_News` 레이블 메일을 1시간마다 `api/ingest.php`로 보냅니다. Google Cloud 프로젝트나 OAuth 앱이 필요 없습니다.
- **논문 상세**: 논문을 누르면 서버가 arXiv HTML 본문(`arxiv.org/html/<id>`)에서 저자 블록을 읽어 저자별 소속을 보여줍니다 (결과 저장, 이메일 주소는 빼고 표시). HTML 버전이 없는 논문은 저자 이름만 보여주고 PDF 링크를 안내합니다.
- **요약**: "요약하기"를 누를 때만 설정의 기본 요약 모델(ChatGPT 또는 Gemini) API를 호출합니다. 논문은 저자 소속 정보도 함께 보내 어느 기관 연구인지 요약에 포함됩니다. 결과는 저장되어 다음에는 바로 보이고, "다시 요약"으로 새로 만들 수 있습니다.
- **설정**: 상단 "설정"에서 기본 요약 모델(ChatGPT 요약 / Gemini 요약), 서비스별 모델 이름(사용 가능한 모델 목록 불러오기 지원), 논문용·뉴스레터용 프롬프트를 바꿉니다. API 키가 없는 서비스는 "API 키 없음"으로 표시됩니다. 응답 JSON 형식 안내는 앱이 프롬프트 끝에 자동으로 붙입니다.
- 개인 메일 내용이 들어가므로 앱 전체가 비밀번호로 보호됩니다.
- **HTTPS 전용**: Cafe24가 발급한 Let's Encrypt 인증서(mydimage.com, www.mydimage.com)를 씁니다. http로 연 페이지는 브라우저가 https로 옮기고, API는 http GET을 https로 301 리디렉션하고 그 밖의 http 요청(로그인 등)은 거부합니다. https 응답에는 HSTS 헤더를 붙여 다음부터는 브라우저가 처음부터 https로 접속합니다.

## 설정

### GitHub Secrets / Variables

Settings → Secrets and variables → Actions:

| Secret | 값 |
|---|---|
| `CAFE24_FTP_HOST` | `mydimage.com` |
| `CAFE24_FTP_USER` | Cafe24 FTP 아이디 |
| `CAFE24_FTP_PASSWORD` | Cafe24 FTP 비밀번호 |
| `APP_PASSWORD` | 앱 로그인 비밀번호 (직접 정함) |
| `OPENAI_API_KEY` | OpenAI API 키 (ChatGPT 요약) |
| `GEMINI_API_KEY` | Google AI Studio의 Gemini API 키 (Gemini 요약) — https://aistudio.google.com/apikey |
| `INGEST_TOKEN` | Gmail 동기화용 임의의 긴 문자열 (예: `openssl rand -hex 32`) |

| Variable (선택) | 기본값 |
|---|---|
| `OPENAI_MODEL` | `gpt-4o-mini` (설정 페이지에서 ChatGPT 모델을 비워 두었을 때의 기본값) |
| `GEMINI_MODEL` | `gemini-2.5-flash` (설정 페이지에서 Gemini 모델을 비워 두었을 때의 기본값) |
| `FTP_REMOTE_DIR` | `.` (FTP 홈 = 웹 루트) |
| `SITE_URL` | `https://mydimage.com` |

`APP_PASSWORD`·`INGEST_TOKEN` 중 하나라도 없으면 배포 시 `api/config.php`를 만들지 않고 서버에 있던 설정을 그대로 둡니다. `OPENAI_API_KEY`·`GEMINI_API_KEY`는 쓰려는 쪽만 있어도 됩니다 (둘 다 없으면 요약 불가).

### Gmail 동기화

1. https://script.google.com → 새 프로젝트 → `tools/gmail-sync.gs` 내용 붙여넣기
2. 프로젝트 설정 → 스크립트 속성 → `INGEST_TOKEN` = GitHub Secret과 같은 값
3. 함수 `setup` 실행 → Gmail 권한 승인 (1시간마다 실행되는 트리거 설치 + 최근 14일 동기화)

## 작업 방식 (PR)

1. 새 브랜치에서 작업 후 push → `main` 대상 PR 생성
2. PR이 열리면 `PR Check` 워크플로가 검사 (배포 없음)
   - `public/index.html` 존재, 비밀키·`.pem`·`.env` 커밋 여부
   - PHP·JavaScript 문법
   - arXiv 저자 파서 테스트 (`tools/test-arxiv-parser.php`)
   - API 동작 테스트 (`tools/smoke-test.sh`: PHP 내장 서버로 로그인·수집·목록·상세·설정, ChatGPT·Gemini 요약 호출)
   - HTML 검사 (`html-validate`, 설정: `.htmlvalidate.json`), 워크플로 문법 검사 (`actionlint`)
3. 검사 통과 + 리뷰 후 Merge → `main` 변경으로 Cafe24 자동 배포 (FTP 업로드 → 페이지·`api/health.php`·HTTPS 리디렉션·HSTS 확인)
