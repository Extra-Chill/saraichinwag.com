#!/usr/bin/env bash
set -euo pipefail

case "${JOB_STATUS:-}" in
  success|failure) ;;
  *) exit 0 ;;
esac
[ "${DRY_RUN:-}" != true ] || exit 0
if [ -z "${DISCORD_DEPLOY_WEBHOOK:-}" ]; then
  echo 'Discord deploy webhook is not configured.'
  exit 0
fi

shopt -s nullglob
selection=() results=()
if [ -n "${RUNNER_TEMP:-}" ]; then
  selection=("${RUNNER_TEMP}"/homeboy-select/operations-*.json)
  results=("${RUNNER_TEMP}"/homeboy-output/operations-*.json)
fi

old_versions="$(jq -nc '
  reduce (inputs | .data.results[]? | select(.status == "planned")) as $row
    ({}; .[$row.id] = $row.remote_version)
' "${selection[@]}" </dev/null)"

# Keep partial results even when Homeboy reports success: false.
payload="$(jq -nc --argjson old "$old_versions" --arg job "$JOB_STATUS" \
  --arg report "${CODING_AGENTS_REPORT:-}" --arg url "${RUN_URL:-}" '
  def deployed:
    (.local_version // .remote_version // "unknown") as $new
    | (.previous_version // $old[.id]) as $prior
    | if $prior == null or $prior == "" or $prior == $new then "- \(.id) → \($new)"
      else "- \(.id) \($prior) → \($new)" end;
  def component_error:
    if .error != null and .error != "" then "- \(.id): \(.error)"
    elif .status == "failed" or .status == "error" then "- \(.id): \(.status)"
    else empty end;
  def completed_upgrade:
    test("^wp-coding-agents [0-9]+\\.[0-9]+\\.[0-9]+ → [0-9]+\\.[0-9]+\\.[0-9]+ \\(Roadie v?[0-9]+\\.[0-9]+\\.[0-9]+(, Homeboy [^)]+)?\\)$");
  # Count astral characters as two units without splitting them.
  def discord_limit:
    .[:4096] | explode
    | [foreach .[] as $cp (0; . + (if $cp > 65535 then 2 else 1 end);
         select(. <= 4096) | $cp)] | implode;

  ($job == "failure") as $failed
  | [inputs | .data.results[]?] as $rows
  | [$rows[] | select(.status == "deployed") | deployed]
    + [if $failed then $rows[] | component_error else empty end]
    + [$report | select(length > 0 and ($failed or completed_upgrade))]
  | if length == 0 and ($failed | not) then empty else
      {allowed_mentions: {parse: []}, embeds: [{
        title: (if $failed then "Deploy failed - saraichinwag.com" else "Deployed to saraichinwag.com" end),
        color: (if $failed then 15158332 else 3066993 end),
        url: $url,
        description: (if length == 0 then "See the workflow run for details." else join("\n") | discord_limit end)
      }]}
    end
' "${results[@]}" </dev/null)"

[ -n "$payload" ] || exit 0
if ! curl --disable --globoff --silent --fail --max-time 10 --output /dev/null \
  --header 'Content-Type: application/json' --data-binary "$payload" \
  --url "$DISCORD_DEPLOY_WEBHOOK" >/dev/null 2>&1; then
  echo '::warning::Could not send the Discord deploy notification.'
fi
