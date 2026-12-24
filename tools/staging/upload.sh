#!/usr/bin/env bash
set -euo pipefail
[[ "$GITHUB_REF" == refs/heads/staging && "$GITHUB_EVENT_NAME" == push ]]
[[ "$FTP_HOST" =~ ^[a-zA-Z0-9.-]+$ && "$FTP_PORT" =~ ^[0-9]+$ ]]
[[ -n "$FTP_USER" && -n "$LFTP_PASSWORD" ]]
cd "$RUNNER_TEMP/site/staging"
test -f staging-owner.txt
grep -q 'STAGING' index.html
# Only the dedicated subdirectory is writable by these commands. Never sync or delete the web root.
cat > ~/.lftprc <<'EOF'
set ftp:passive-mode yes
set ftp:prefer-epsv no
set net:timeout 20
set net:max-retries 2
set net:reconnect-interval-base 5
set cmd:fail-exit yes
EOF
stage_ftp() {
  lftp --env-password -u "$FTP_USER" -p "$FTP_PORT" "$FTP_HOST" -e "$1; bye"
}
# Refuse a pre-existing folder that wasn't provisioned by this workflow.
if stage_ftp 'get staging/staging-owner.txt -o ../remote-owner.txt'; then
  cmp staging-owner.txt ../remote-owner.txt
else
  stage_ftp 'mkdir staging'
  stage_ftp 'put staging-owner.txt -o staging/staging-owner.txt'
  stage_ftp 'get staging/staging-owner.txt -o ../new-owner.txt'
  cmp staging-owner.txt ../new-owner.txt
fi
stage_ftp 'mirror --reverse --no-perms --parallel=2 --exclude="^index\.html$" ./ staging'
stage_ftp 'put index.html -o staging/index.html'
