# myainews

AI 뉴스 큐레이터 — https://mydimage.com

최근 7일의 AI 뉴스(뉴스레터 메일)와 최신 연구 논문(arXiv cs.AI)을 한 목록으로 모으고, 내가 자주 열어 본 내용과 비슷한 항목을 위로 추천합니다.

- **목록**: 최근 7일 항목만, `뉴스` / `논문` 배지로 구분 (필터: 전체 / 뉴스 / 논문, 정렬: 추천순 / 최신순)
- **상세**: 논문은 Abstract(와 저자·소속), 뉴스는 메일에 소개된 내용(링크·구분선 제거)
- **번역·요약**: 버튼을 누르면 설정한 모델(ChatGPT 또는 Gemini)로 한국어 번역 요약·핵심 포인트·시사점을 만듭니다
- **추천**: 항목을 열 때마다 제목·Abstract(뉴스는 메일 앞부분)의 키워드를 기록하고, 최근 30일 클릭 기록과 키워드별 클릭률로 TF-IDF 관심 프로필을 만들어 새 항목을 코사인 유사도 순으로 정렬합니다. 아직 안 읽은 상위 10개에 `추천` 표시와 겹치는 관심 키워드를 보여줍니다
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
    views.php           화면에 보인 제목의 노출 기록 (로그인 필요)
    interests.php       최근 30일 관심 키워드·열어 본 항목, 클릭 기록 초기화
    settings.php        설정 (모델, 서비스별 모델 이름, 논문/뉴스 프롬프트, 뉴스 발신 도메인) 조회·저장
    models.php          ?provider=openai|gemini — 해당 API 키로 쓸 수 있는 모델 목록
    ingest.php          Gmail 수집기용 (토큰 인증): GET 발신 도메인 목록, POST 뉴스 메일 저장
    login.php / logout.php / session.php
    health.php          서버 상태 (배포 후 자동 확인용)
    lib/                arXiv(목록·HTML 저자 파서), 요약(llm.php: openai.php / gemini.php), 추천(recommend.php: 토큰화·TF-IDF·클릭 기록), 설정, 저장소, HTTP 도우미
    config.php          서버 설정 — 배포 시 GitHub Secrets로 생성, 커밋 안 함
  data/                 서버에서 생기는 데이터 (뉴스, 요약 캐시, 키워드 캐시, 클릭 기록, 세션) — 커밋 안 함
tools/
  gmail_imap.py         Gmail → 서버 동기화 (GitHub Actions 또는 로컬 Python 3.10+)
  gmail-sync.gs         대체 방식 (Google Apps Script)
  write-config.php      config.php 생성 (배포 워크플로가 사용)
  smoke-test.sh         API 동작 테스트 (PR 검사가 사용)
  test-arxiv-parser.php 저자·소속 파서 테스트 (fixtures/arxiv의 실제 논문 페이지 사용, 표시용 데이터에 이메일이 없는지도 확인)
  test-gmail-sync.js   Gmail 발신자·기간 필터 테스트 (모의 메일 사용)
  test-recommend.php    토큰화·메일 정리·TF-IDF 추천·발신 도메인 검사 테스트
```

데이터 흐름:

- **arXiv**: 누군가 앱을 열 때 마지막 수집 후 3시간이 지났으면 서버가 arXiv API에서 cs.AI 최신 논문을 가져옵니다. 이전 수집 시점(처음에는 7일 전)까지 200편씩 최대 1,000편을 넘겨 가며 가져옵니다.
- **Gmail**: GitHub Actions에서 실행하는 IMAP 수집기 또는 Apps Script가 1시간마다 서버에서 발신 도메인 목록을 받아 `from:(deeplearning.ai OR aiweekly.co OR …)` 메일을 `api/ingest.php`로 보냅니다. 같은 스레드의 답장도 발신자와 기간을 개별 검사한 뒤 허용된 메일의 본문만 읽습니다. 서버도 발신 도메인(하위 도메인 포함)을 다시 확인해 목록에 없는 메일은 버립니다. 기본 목록: `deeplearning.ai`, `aiweekly.co`, `substack.com`, `aimakerspace.io`, `tldrnewsletter.com`, `machinelearningmastery.com` (설정 페이지에서 수정). IMAP은 전체보관함을 읽기 전용으로 열고 Apps Script는 Gmail 고급 서비스의 읽기 전용 권한을 사용합니다.
- **목록 기간**: 오늘(KST)을 포함한 최근 7일. 기간 밖의 항목은 새로 저장하지 않으며 목록·상세·요약에서 제외합니다. 기존 서버 파일은 유지합니다.
- **추천 (TF-IDF)**: 항목 상세를 열면 그 항목의 단어(제목은 2배, 논문 Abstract / 메일 앞 4,000자)를 `data/clicks`에 기록합니다 (같은 항목을 30분 안에 다시 열면 1번). 목록을 불러올 때 최근 30일 클릭 항목의 TF-IDF 벡터(sublinear TF, 많이 연 항목일수록 가중치↑, 최대 5)를 더해 관심 프로필을 만들고, 7일 목록의 각 항목과 코사인 유사도를 계산합니다. IDF는 현재 목록 + 클릭 항목 전체로 계산하므로 어디에나 나오는 단어("model", "learning")는 거의 영향이 없습니다. 영어 불용어·논문/뉴스레터 상투어는 빼고, 간단한 복수형 정리(models→model)를 합니다. 항목별 단어는 날짜별로 캐시합니다 (`data/terms`).
- **키워드별 클릭률**은 브라우저에서 제목이 50% 이상 보인 항목을 기준으로 계산합니다. 같은 항목의 노출과 클릭은 각각 30분에 한 번만 집계합니다. 최근 30일간 키워드별로 해당 단어가 포함된 항목의 클릭과 노출을 합산합니다(항목당 상위 80개 단어, 노출 누락 시 최소 클릭 수만큼 노출로 인정). 관심 프로필의 각 단어 가중치에 `1 + (클릭 수 + 1) / (노출 수 + 2)`를 곱한 뒤 코사인 유사도를 계산합니다. 설정에서 노출과 클릭 기록을 함께 초기화할 수 있습니다.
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
| `GMAIL_ADDRESS` | IMAP 수집용 Gmail 주소 |
| `GMAIL_APP_PASSWORD` | Google에서 발급한 앱 비밀번호. 사이트 로그인용 APP_PASSWORD와 구분 |
| `INGEST_TOKEN` | Gmail 동기화용 임의의 긴 문자열 (예: `openssl rand -hex 32`) |

| Variable (선택) | 기본값 |
|---|---|
| `OPENAI_MODEL` | `gpt-4o-mini` (설정 페이지에서 ChatGPT 모델을 비워 두었을 때의 기본값) |
| `GEMINI_MODEL` | `gemini-2.5-flash` (설정 페이지에서 Gemini 모델을 비워 두었을 때의 기본값) |
| `FTP_REMOTE_DIR` | `.` (FTP 홈 = 웹 루트) |
| `SITE_URL` | `https://mydimage.com` |

`APP_PASSWORD`·`INGEST_TOKEN` 중 하나라도 없으면 배포 시 `api/config.php`를 만들지 않고 서버에 있던 설정을 그대로 둡니다. `OPENAI_API_KEY`·`GEMINI_API_KEY`는 쓰려는 쪽만 있어도 됩니다 (둘 다 없으면 요약 불가).

### Gmail 동기화용 IMAP 설정

1. [GitHub Actions Secrets](https://github.com/giallo41/myainews/settings/secrets/actions)에 `GMAIL_ADDRESS`와 `GMAIL_APP_PASSWORD`를 각각 Repository secret으로 등록합니다. 서버와 공유하는 기존 `INGEST_TOKEN`은 유지합니다. 앱 비밀번호는 Gmail 전체에 접근할 수 있어 코드, 로그, 채팅에 남기지 않습니다. 신뢰할 수 있는 사용자만 워크플로와 저장소를 수정할 수 있도록 합니다.
2. 변경 사항이 main에 반영되면 [Gmail IMAP sync](https://github.com/giallo41/myainews/actions/workflows/gmail-imap.yml) → Run workflow에서 연결 테스트 옵션을 선택해 실행합니다. 이 옵션은 수동 실행에만 적용됩니다. 예약 실행은 비밀번호 등록 후 매시 17분에 자동으로 동기화를 시도합니다. 실행은 지연될 수 있습니다.
3. 즉시 수집하려면 연결 테스트 옵션을 해제하고 다시 실행합니다. 로그에서 Sent, added, skipped와 사이트의 뉴스 탭을 확인합니다. Apps Script 트리거는 함께 실행할 필요가 없습니다.
4. 중지하려면 GitHub에서 워크플로를 비활성화하고 필요시 Google에서 앱 비밀번호를 폐기합니다.

로컬 연결 확인은 터미널에서 `python3 -I tools/gmail_imap.py --check`를 실행하고 Gmail 주소와 앱 비밀번호를 입력합니다. 비밀번호는 표시되지 않습니다. 옵션 없이 실행하면 서버의 INGEST_TOKEN도 입력받아 실제 동기화합니다. Gmail IMAP 설정에서 전체보관함이 표시되어야 합니다.

Gmail 전체보관함에서 한국 시간 기준 오늘 포함 7일을 조회합니다. IMAP의 X-GM-MSGID를 16진수로 바꿔 기존 Gmail API와 같은 ID를 사용합니다. 수신일과 발신 도메인을 검사하고 저장된 ID를 제외한 후 본문을 가져옵니다. GitHub 실행 환경에서 메일을 처리하고 본문 텍스트를 최대 30,000자까지 mydimage.com에 전송합니다. 앱 비밀번호는 Cafe24에 배포하지 않습니다.

### 대체 방식으로 Google Apps Script 사용

1. 뉴스레터 수신 계정으로 [Apps Script](https://script.google.com/home)의 뉴스 전용 프로젝트를 엽니다. 기존 수집 코드를 `tools/gmail-sync.gs` 전체로 교체합니다.
2. 프로젝트 설정에서 편집기에 `appsscript.json` 매니페스트 파일 표시를 켭니다. 편집기에서 `appsscript.json`을 `tools/appsscript.json` 내용으로 교체하고 저장합니다. 다른 기능과 공유하는 프로젝트라면 기존 설정을 보존하고 Gmail 서비스 및 필요한 권한만 병합합니다.
3. 서비스 목록에 Gmail이 있는지 확인합니다. 표준 Google Cloud 프로젝트를 직접 연결한 경우 해당 프로젝트에서도 Gmail API를 활성화합니다.
4. 프로젝트 설정 → 스크립트 속성에서 기존 `INGEST_TOKEN`을 유지합니다. 새 프로젝트라면 서버와 같은 값으로 설정합니다.
5. `setup`을 실행해 Gmail 읽기, 외부 요청, 트리거 관리 권한을 승인합니다. 최근 7일 동기화가 성공하면 시간별 `syncAiNews` 트리거를 등록합니다. 실행 로그의 전송 건수와 트리거 목록을 확인합니다. 웹 앱 배포는 필요 없습니다.

읽기 전용 권한도 계정 전체 메일을 읽을 수 있으며 Google이 차단할 수 있습니다. 차단 시 승인을 진행하지 말고 전용 메일함으로 필터 전달하는 방법을 검토하세요. 전용 메일함 수집기는 별도 구현이 필요합니다.

## 작업 방식 (PR)

1. 새 브랜치에서 작업 후 push → `main` 대상 PR 생성
2. PR이 열리면 `PR Check` 워크플로가 검사 (배포 없음)
   - `public/index.html` 존재, 비밀키·`.pem`·`.env` 커밋 여부
   - PHP·JavaScript 문법
   - arXiv 저자 파서 테스트 (`tools/test-arxiv-parser.php`), 추천 테스트 (`tools/test-recommend.php`)
   - API 동작 테스트 (`tools/smoke-test.sh`: PHP 내장 서버로 로그인·발신 도메인 필터·7일 목록·상세·클릭/추천·설정, ChatGPT·Gemini 요약 호출)
   - HTML 검사 (`html-validate`, 설정: `.htmlvalidate.json`), 워크플로 문법 검사 (`actionlint`)
3. 검사 통과 + 리뷰 후 Merge → `main` 변경으로 Cafe24 자동 배포 (FTP 업로드 → 페이지·`api/health.php`·HTTPS 리디렉션·HSTS 확인)
