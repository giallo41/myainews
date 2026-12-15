# myainews
AI news curator

## 배포 (Cafe24)

`main` 브랜치에 push하면 GitHub Actions(`.github/workflows/deploy.yml`)가 `public/` 폴더를 Cafe24 웹호스팅의 FTP 홈 폴더(= 웹 루트)로 FTP 업로드합니다.

필요한 GitHub Secrets (Settings → Secrets and variables → Actions):

| 이름 | 값 |
|---|---|
| `CAFE24_FTP_HOST` | FTP 호스트 (예: `mydimage.com`) |
| `CAFE24_FTP_USER` | Cafe24 FTP 아이디 |
| `CAFE24_FTP_PASSWORD` | Cafe24 FTP 비밀번호 |
| `CAFE24_FTP_PORT` | (선택) 기본 21 |

선택 Variables: `FTP_REMOTE_DIR` (기본 `.` = FTP 홈 폴더), `SITE_URL` (기본 `http://mydimage.com`).

Cafe24 호스팅 관리에서 **해외 IP 차단을 해제**해야 GitHub Actions에서 FTP 접속이 됩니다.

## 작업 방식 (PR)

1. 새 브랜치에서 작업 후 push → `main` 대상 PR 생성
2. PR이 열리면 `PR Check` 워크플로가 검사 (배포 없음)
   - `public/index.html` 존재 여부
   - 비밀키·`.pem`·`.env` 커밋 여부
   - HTML 검사 (`html-validate`, 설정: `.htmlvalidate.json`)
   - 워크플로 문법 검사 (`actionlint`)
3. 검사 통과 + 리뷰 후 Merge → `main` 변경으로 Cafe24 자동 배포
