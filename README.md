# myainews

AI 뉴스 큐레이터 — https://mydimage.com

최근 7일의 AI 뉴스(뉴스레터 메일)와 최신 연구 논문(arXiv cs.AI)을 한 목록으로 모으고, 내가 자주 열어 본 내용과 비슷한 항목을 위로 추천합니다.

- **목록**: 최근 7일 항목만, `뉴스` / `논문` 배지로 구분 (필터: 전체 / 뉴스 / 논문, 정렬: 추천순 / 최신순)
- **상세**: 논문은 Abstract(와 저자·소속), 뉴스는 메일에 소개된 내용(링크·구분선 제거)
- **번역·요약**: 버튼을 누르면 설정한 모델(ChatGPT 또는 Gemini)로 한국어 번역 요약·핵심 포인트·시사점을 만듭니다
- **추천**: 항목을 열 때마다 제목·Abstract(뉴스는 메일 앞부분)의 키워드를 기록하고, 최근 30일 기록으로 TF-IDF 관심 프로필을 만들어 새 항목을 코사인 유사도 순으로 정렬합니다. 아직 안 읽은 상위 10개에 `추천` 표시와 겹치는 관심 키워드를 보여줍니다
- 모델·프롬프트·뉴스 발신 도메인·클릭 기록 초기화는 설정 페이지에서, 다크 모드는 브라우저/OS 설정을 따릅니다

## 구조

```
public/                 ← Cafe24 웹 루트(FTP 홈)에 그대로 업로드됨
  index.html            화면 (로그인 → 날짜 / 출처 필터 / 목록 / 상세·요약 패널, 설정 페이지 #settings)
  assets/app.js, style.css
  api/                  PHP API (PHP 7.4+)
    news.php            최근 7일 뉴스·논문 + 항목별 추천 점수·관심 키워드 (arXiv는 3시간마다 자동 갱신)
    item.php            상세: 논문 초록 + 저자·소속, 뉴스 메일 내용. 열면 클릭으로 기록 (추천용)
    summarize.php       "번역·요약": 설정한 모델(ChatGPT/Gemini)과 프롬프트로 한국어 요약 생성 (결과 저장)
    interests.php       최근 30일 관심 키워드·열어 본 항목, 클릭 기록 초기화
    settings.php        설정 (모델, 서비스별 모델 이름, 논문/뉴스 프롬프트, 뉴스 발신 도메인) 조회·저장
    models.php          ?provider=openai|gemini — 해당 API 키로 쓸 수 있는 모델 목록
    ingest.php          Gmail Apps Script용 (토큰 인증): GET 발신 도메인 목록, POST 뉴스 메일 저장
    login.php / logout.php / session.php
    health.php          서버 상태 (배포 후 자동 확인용)
    lib/                arXiv(목록·HTML 저자 파서), 요약(llm.php: openai.php / gemini.php), 추천(recommend.php: 토큰화·TF-IDF·클릭 기록), 설정, 저장소, HTTP 도우미
    config.php          서버 설정 — 배포 시 GitHub Secrets로 생성, 커밋 안 함
  data/                 서버에서 생기는 데이터 (뉴스, 요약 캐시, 키워드 캐시, 클릭 기록, 세션) — 커밋 안 함
tools/
  gmail-sync.gs         Gmail → 서버 동기화 (Google Apps Script, 1시간마다)
  write-config.php      config.php 생성 (배포 워크플로가 사용)
  smoke-test.sh         API 동작 테스트 (PR 검사가 사용)
  test-arxiv-parser.php 저자·소속 파서 테스트 (fixtures/arxiv의 실제 논문 페이지 사용, 표시용 데이터에 이메일이 없는지도 확인)
  test-recommend.php    토큰화·메일 정리·TF-IDF 추천·발신 도메인 검사 테스트
```

데이터 흐름:

- **arXiv**: 누군가 앱을 열 때 마지막 수집 후 3시간이 지났으면 서버가 arXiv API에서 cs.AI 최신 논문을 가져옵니다. 이전 수집 시점(처음에는 7일 전)까지 200편씩 최대 1,000편을 넘겨 가며 가져옵니다.
- **Gmail**: 뉴스레터를 받는 Google 계정에서 도는 Apps Script가 1시간마다 서버에서 발신 도메인 목록을 받아 `from:(deeplearning.ai OR aiweekly.co OR …)` 메일을 `api/ingest.php`로 보냅니다. 서버도 발신 도메인(하위 도메인 포함)을 다시 확인해 목록에 없는 메일은 버립니다. 기본 목록: `deeplearning.ai`, `aiweekly.co`, `substack.com`, `aimakerspace.io`, `tldrnewsletter.com`, `machinelearningmastery.com` (설정 페이지에서 수정). Google Cloud 프로젝트나 OAuth 앱이 필요 없습니다.
- **목록 기간**: 오늘(KST)을 포함한 최근 7일. 그보다 오래된 항목은 목록에 나오지 않습니다 (데이터는 서버에 남음).
- **추천 (TF-IDF)**: 항목 상세를 열면 그 항목의 단어(제목은 2배, 논문 Abstract / 메일 앞 4,000자)를 `data/clicks`에 기록합니다 (같은 항목을 30분 안에 다시 열면 1번). 목록을 불러올 때 최근 30일 클릭 항목의 TF-IDF 벡터(sublinear TF, 많이 연 항목일수록 가중치↑, 최대 5)를 더해 관심 프로필을 만들고, 7일 목록의 각 항목과 코사인 유사도를 계산합니다. IDF는 현재 목록 + 클릭 항목 전체로 계산하므로 어디에나 나오는 단어("model", "learning")는 거의 영향이 없습니다. 영어 불용어·논문/뉴스레터 상투어는 빼고, 간단한 복수형 정리(models→model)를 합니다. 항목별 단어는 날짜별로 캐시합니다 (`data/terms`).
- **논문 상세**: 논문을 누르면 서버가 arXiv HTML 본문(`arxiv.org/html/<id>`)에서 저자 블록을 읽어 저자별 소속을 보여줍니다 (결과 저장, 이메일 주소는 빼고 표시). HTML 버전이 없는 논문은 저자 이름만 보여주고 PDF 링크를 안내합니다.
- **번역·요약**: "번역·요약"을 누를 때만 설정의 기본 요약 모델(ChatGPT 또는 Gemini) API를 호출합니다. 논문은 저자 소속 정보도 함께 보내 어느 기관 연구인지 요약에 포함됩니다. 결과는 저장되어 다음에는 바로 보이고, "다시 요약"으로 새로 만들 수 있습니다.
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
3. 함수 `setup` 실행 → Gmail 권한 승인 (1시간마다 실행되는 트리거 설치 + 최근 7일 동기화)

뉴스레터를 받는 Gmail 계정에서 만들어야 합니다. 이전 버전(`AI_News` 레이블 방식)을 쓰고 있었다면 스크립트 내용을 새 `tools/gmail-sync.gs`로 바꾸고 `setup`을 한 번 다시 실행하세요. 이제 레이블은 필요 없습니다.

## 작업 방식 (PR)

1. 새 브랜치에서 작업 후 push → `main` 대상 PR 생성
2. PR이 열리면 `PR Check` 워크플로가 검사 (배포 없음)
   - `public/index.html` 존재, 비밀키·`.pem`·`.env` 커밋 여부
   - PHP·JavaScript 문법
   - arXiv 저자 파서 테스트 (`tools/test-arxiv-parser.php`), 추천 테스트 (`tools/test-recommend.php`)
   - API 동작 테스트 (`tools/smoke-test.sh`: PHP 내장 서버로 로그인·발신 도메인 필터·7일 목록·상세·클릭/추천·설정, ChatGPT·Gemini 요약 호출)
   - HTML 검사 (`html-validate`, 설정: `.htmlvalidate.json`), 워크플로 문법 검사 (`actionlint`)
3. 검사 통과 + 리뷰 후 Merge → `main` 변경으로 Cafe24 자동 배포 (FTP 업로드 → 페이지·`api/health.php`·HTTPS 리디렉션·HSTS 확인)
