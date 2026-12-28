#!/usr/bin/env bash
# Runs after a deploy. Asks the site to clear its caches if the installed code
# changed (plugins/sarai-site/inc/deploy-cache.php). Goes over HTTP because the
# restricted deploy user cannot run WP-CLI.
set -euo pipefail

domain="$(jq -er .domain deploy/homeboy/projects/sarai-chinwag/sarai-chinwag.json)"
result="$(curl --fail --silent --show-error --max-time 60 --retry 3 --retry-delay 5 \
  -X POST "https://${domain}/wp-json/sarai-site/v1/deployed")" || {
  echo '::error::The deploy finished, but the cache purge request failed. Visitors may see old CSS until Breeze is purged.'
  exit 1
}
jq -er 'if (.purged | type) == "boolean" then "Cache purged: \(.purged)" else error("unexpected response") end' <<< "$result" | tee -a "${GITHUB_STEP_SUMMARY:-/dev/null}"
