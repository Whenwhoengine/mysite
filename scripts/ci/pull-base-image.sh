#!/usr/bin/env bash
# 取得基底映像（Docker Official Images，tag@digest 固定），來源被限流時改用另一個 digest 相同的來源（ADR-004）。
# 成功時在標準輸出印出實際拉到的完整參照（<registry>/<ref>），供後續 docker run／Trivy 使用。
set -Eeuo pipefail

usage() {
  cat <<'USAGE'
用法：scripts/ci/pull-base-image.sh <映像參照>
  <映像參照>  不含來源的參照，必須帶 digest，例如 composer:2.11.1@sha256:<64 位 hex>
依序嘗試 $MYSITE_BASE_IMAGE_REGISTRY（未設定時用 public.ecr.aws/docker/library）與另一個來源
（docker.io/library 與 public.ecr.aws/docker/library 互為備援）；兩者內容以 digest 保證相同。
每個來源最多拉 2 次（間隔 5 秒），每次上限 300 秒（暫定）。
exit code：0 成功（標準輸出為完整參照）；10 參數錯誤；20 所有來源都拉不到（外部問題，例如限流）。
USAGE
}

case "${1:-}" in
  -h|--help) usage; exit 0 ;;
  "") usage >&2; exit 10 ;;
esac
[[ $# -eq 1 ]] || { usage >&2; exit 10; }
ref="$1"
if [[ ! "$ref" =~ ^[a-z0-9][a-z0-9._/-]*:[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$ ]]; then
  printf '映像參照格式不符（需 名稱:tag@sha256:<64 位 hex>，不含來源）：%s\n' "$ref" >&2
  exit 10
fi

primary="${MYSITE_BASE_IMAGE_REGISTRY:-public.ecr.aws/docker/library}"
sources=("$primary")
for alt in docker.io/library public.ecr.aws/docker/library; do
  [[ "$alt" != "$primary" ]] && sources+=("$alt")
done

for registry in "${sources[@]}"; do
  for attempt in 1 2; do
    if out="$(timeout 300 docker pull -q "${registry}/${ref}" 2>&1)"; then
      printf '%s/%s\n' "$registry" "$ref"
      exit 0
    fi
    reason="$(printf '%s' "$out" | tr '\n' ' ' | cut -c1-200)"
    printf '拉取失敗（%s，第 %s 次）：%s\n' "$registry" "$attempt" "$reason" >&2
    [[ "$attempt" -eq 1 ]] && sleep 5
  done
done
printf '所有來源都拉不到 %s（外部問題，例如來源限流）\n' "$ref" >&2
exit 20
