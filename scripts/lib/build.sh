#!/usr/bin/env bash
# 映像建置唯一入口（Compose 只引用映像，不自行建置）。CI、Claude VM、release 共用。
# shellcheck shell=bash

# ms_build_targets <env>：輸出「target image」清單
ms_build_targets() {
  case "$1" in
    development) printf '%s\n' "app-dev laravel-dev" "app-web-dev app-web-dev" "wp-runtime wordpress" "wp-web wp-web" "gateway gateway" ;;
    testing|release) printf '%s\n' "app-runtime laravel" "app-test laravel-test" "app-web app-web" "wp-runtime wordpress" "wp-web wp-web" "gateway gateway" ;;
    *) ms_die "$EXIT_USAGE" "未知建置環境：$1" ;;
  esac
}

# ms_build_images <root> <env> [<tag>]
ms_build_images() {
  local root="$1" env="$2" tag="${3:-${MYSITE_IMAGE_TAG:-local}}" prefix="${MYSITE_IMAGE_PREFIX:-mysite}"
  local registry="${MYSITE_EFFECTIVE_REGISTRY:-$BASE_IMAGE_REGISTRY}"
  local -a common=(
    -f "$root/infra/images/php/Dockerfile"
    --build-context "dist=${MYSITE_DIST_DIR:-$root/.runtime/dist}"
    --build-arg "BASE_IMAGE_REGISTRY=$registry"
    --build-arg "PHP_FPM_IMAGE_REF=$PHP_FPM_IMAGE_REF"
    --build-arg "NGINX_IMAGE_REF=$NGINX_IMAGE_REF"
    --build-arg "COMPOSER_IMAGE_REF=$COMPOSER_IMAGE_REF"
    --build-arg "NODE_IMAGE_REF=$NODE_IMAGE_REF"
    --build-arg "WPCLI_IMAGE_REF=$WPCLI_IMAGE_REF"
    --build-arg "WORDPRESS_VERSION=$WORDPRESS_VERSION"
    --build-arg "WORDPRESS_ZIP_SHA256=$WORDPRESS_ZIP_SHA256"
    --build-arg "TWO_FACTOR_ZIP_SHA256=$TWO_FACTOR_ZIP_SHA256"
    --build-arg "WP_ZH_TW_LANGPACK_SHA256=$WP_ZH_TW_LANGPACK_SHA256"
    --build-arg "WP_CORE_CHECKSUMS_SHA256=$WP_CORE_CHECKSUMS_SHA256"
    --build-arg "PCOV_VERSION=$PCOV_VERSION"
    --build-arg "PCOV_TGZ_URL=$PCOV_TGZ_URL"
    --build-arg "PCOV_TGZ_SHA256=$PCOV_TGZ_SHA256"
    --build-arg "COMPOSER_PREFER=${COMPOSER_PREFER:-dist}"
    --build-arg "SOURCE_COMMIT=${MYSITE_SOURCE_COMMIT:-unknown}"
  )
  if ms_has_proxy_ca; then
    common+=(--network host --build-arg "https_proxy=$HTTPS_PROXY" --build-arg "HTTPS_PROXY=$HTTPS_PROXY"
             --secret "id=build_ca,src=/root/.ccr/ca-bundle.crt")
  fi
  local line target name log alt switched=0 i
  while read -r target name; do
    log="$root/.runtime/build-${name}.log"
    ms_info "建置 ${prefix}/${name}:${tag}（target ${target}）"
    if docker build "${common[@]}" --target "$target" -t "${prefix}/${name}:${tag}" "$root" > "$log" 2>&1; then
      continue
    fi
    # 基底映像來源被限流（ECR Public 匿名流量額度、Docker Hub 429）時，改用另一個來源重試一次。
    # 兩個來源是 digest 相同的 Docker Official Images（ADR-004），內容定址，換來源不改變建置內容。
    alt="$(ms_build_alt_registry "$registry")"
    if (( ! switched )) && [[ -n "$alt" ]] && ms_build_throttled "$log"; then
      ms_warn "基底映像來源 ${registry} 限流（HTTP 429／流量額度），改用 digest 相同的 ${alt} 重試：${name}"
      for i in "${!common[@]}"; do
        [[ "${common[$i]}" == "BASE_IMAGE_REGISTRY=$registry" ]] && common[$i]="BASE_IMAGE_REGISTRY=$alt"
      done
      registry="$alt"; switched=1
      if docker build "${common[@]}" --target "$target" -t "${prefix}/${name}:${tag}" "$root" > "$log" 2>&1; then
        continue
      fi
    fi
    tail -30 "$log" | ms_redact >&2
    ms_die "$EXIT_TEST_FAIL" "映像建置失敗：${name}（完整 log：$log）"
  done < <(ms_build_targets "$env")
}

# ms_build_throttled <log>：建置失敗是否因為映像來源限流（不是程式或 Dockerfile 錯誤）
ms_build_throttled() {
  grep -qiE 'toomanyrequests|429 Too Many Requests|Data limit exceeded|You have reached your (unauthenticated )?pull rate limit' "$1"
}

# ms_build_alt_registry <registry>：另一個 digest 相同的官方映像來源（Docker Hub 與 ECR Public 互為備援）
ms_build_alt_registry() {
  local c
  for c in docker.io/library "${BASE_IMAGE_REGISTRY_FALLBACK:-public.ecr.aws/docker/library}"; do
    if [[ "$c" != "$1" ]]; then printf '%s' "$c"; return 0; fi
  done
}
