#!/usr/bin/env bash
# Decide whether one Dependabot PR may be merged. Pure function of the files in <dir>;
# no network, no PR code. Prints exactly one line:
#   merge
#   wait: <reason>          (not decidable yet, or outside the merge window; retried by the hourly sweep)
#   needs-person: <reason>  (a person must look; the workflow labels and comments)
#
# <dir> holds: deps.json (fetch-metadata updated-dependencies-json), files.txt (one path per
# line), checks.json (check runs: name,status,conclusion), statuses.json (latest commit
# status per context: context,state), ci.txt (status/conclusion of the main CI run, or "none").
# Env: WINDOW=true limits merging to Mon-Thu 09:00-17:00 MYT. NOW="<weekday 1-7> <hour>" overrides the clock (tests).
set -euo pipefail
dir=${1:?dir}; list=${2:?needs-person list}
say() { echo "$1"; exit 0; }
join() { paste -sd, - | sed 's/,/, /g'; }

# 1. metadata
jq -e 'type=="array" and length>0' "$dir/deps.json" >/dev/null 2>&1 || say "needs-person: no Dependabot metadata for this PR"

# 2. patch/minor only, every dependency; 0.x minors are breaking by semver convention
bad=$(jq -r '.[]|select(.updateType!="version-update:semver-patch" and .updateType!="version-update:semver-minor")|"\(.dependencyName) (\(.updateType // "unknown"))"' "$dir/deps.json" | join)
[ -z "$bad" ] || say "needs-person: not a patch or minor update: $bad"
zero=$(jq -r '.[]|select(.updateType=="version-update:semver-minor" and ((.prevVersion // "")|test("^v?0\\.")))|.dependencyName' "$dir/deps.json" | join)
[ -z "$zero" ] || say "needs-person: minor bump of a 0.x package (can break): $zero"
off=$(jq -r '.[]|select((.directory // "/") != "/")|.dependencyName' "$dir/deps.json" | join)
[ -z "$off" ] || say "needs-person: dependency outside the repository root: $off"

# 3. needs-person package list (one place: $list)
hit=""
while IFS= read -r name; do
  n=$(echo "$name" | tr 'A-Z' 'a-z')
  while IFS= read -r p; do
    p=${p%%#*}; p=$(echo "$p" | tr -d '[:space:]'); [ -n "$p" ] || continue
    # shellcheck disable=SC2053
    if [[ $n == $p ]]; then hit="$hit $name"; break; fi
  done < "$list"
done < <(jq -r '.[].dependencyName' "$dir/deps.json")
hit=$(echo "$hit" | xargs -r -n1 2>/dev/null | join || true)
[ -z "$hit" ] || say "needs-person: package on the needs-a-person list: $hit"

# 4. only dependency files changed
[ -s "$dir/files.txt" ] || say "needs-person: PR has no changed files"
if jq -e 'map(.packageEcosystem)|any(. != "github_actions")' "$dir/deps.json" >/dev/null; then
  re='^(composer\.(json|lock)|package(-lock)?\.json)$'
  if jq -e 'map(.packageEcosystem)|any(. == "github_actions")' "$dir/deps.json" >/dev/null; then
    re='^(composer\.(json|lock)|package(-lock)?\.json|\.github/(workflows|actions)/[^ ]+\.ya?ml)$'
  fi
else
  re='^\.github/(workflows|actions)/[^ ]+\.ya?ml$'
fi
other=$(grep -Ev "$re" "$dir/files.txt" | join || true)
[ -z "$other" ] || say "needs-person: touches files other than dependency manifests: $other"

# 5. every check run and commit status on the head commit
ci=$(tr -d '[:space:]' < "$dir/ci.txt")
case "$ci" in
  success) ;;
  none|""|queued|in_progress|waiting|pending|requested) say "wait: main CI has not finished ($ci)" ;;
  *) say "needs-person: main CI run concluded $ci" ;;
esac
jq -e 'length>0' "$dir/checks.json" >/dev/null || say "needs-person: no check runs on the head commit"
pending=$(jq -r '.[]|select(.status!="completed")|.name' "$dir/checks.json" | join)
[ -z "$pending" ] || say "wait: checks still running: $pending"
pend_s=$(jq -r '.[]|select(.state=="pending")|.context' "$dir/statuses.json" | join)
[ -z "$pend_s" ] || say "wait: statuses still pending: $pend_s"
red=$(jq -r '.[]|select(.conclusion!="success" and .conclusion!="skipped" and .conclusion!="neutral")|"\(.name) (\(.conclusion))"' "$dir/checks.json" | join)
[ -z "$red" ] || say "needs-person: checks not green: $red"
red_s=$(jq -r '.[]|select(.state!="success")|"\(.context) (\(.state))"' "$dir/statuses.json" | join)
[ -z "$red_s" ] || say "needs-person: statuses not green: $red_s"

# 6. merge window, only where a merge to the default branch deploys
if [ "${WINDOW:-false}" = "true" ]; then
  read -r dow hour <<< "${NOW:-$(TZ=Asia/Kuala_Lumpur date '+%u %H')}"
  hour=$((10#$hour))
  if [ "$dow" -gt 4 ] || [ "$hour" -lt 9 ] || [ "$hour" -ge 17 ]; then
    say "wait: outside the merge window (Mon-Thu 09:00-17:00 MYT)"
  fi
fi
say merge
