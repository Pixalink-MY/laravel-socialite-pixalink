#!/usr/bin/env bash
# Dry run of the merge gate: bash .github/dependabot-merge/test.sh  (needs bash + jq, no network)
set -uo pipefail
here=$(cd "$(dirname "$0")" && pwd)
fail=0
GREEN='[{"name":"tests","status":"completed","conclusion":"success"},{"name":"lint","status":"completed","conclusion":"skipped"}]'
# case <name> <expected prefix> <env assignments...>; builds a fixture in a temp dir from the DEPS/FILES/... variables
run() {
  local name=$1 want=$2; shift 2
  local d; d=$(mktemp -d)
  printf '%s' "${DEPS:-}" > "$d/deps.json"
  printf '%s\n' "${FILES:-composer.json
composer.lock}" > "$d/files.txt"
  printf '%s' "${CHECKS-$GREEN}" > "$d/checks.json"
  printf '%s' "${STATUSES-[]}" > "$d/statuses.json"
  printf '%s' "${CI:-success}" > "$d/ci.txt"
  local got; got=$(env "$@" "$here/decide.sh" "$d" "$here/needs-person.txt")
  rm -rf "$d"
  if [[ $got == "$want"* ]]; then echo "ok    $name -> $got"; else echo "FAIL  $name: want '$want' got '$got'"; fail=1; fi
}
dep() { # name type [ecosystem] [prev]
  printf '[{"dependencyName":"%s","updateType":"version-update:semver-%s","packageEcosystem":"%s","prevVersion":"%s","directory":"/"}]' "$1" "$2" "${3:-composer}" "${4:-2.1.0}"
}
unset DEPS FILES CHECKS STATUSES CI
export DEPS; DEPS=$(dep spatie/laravel-data minor)
run "green minor merges" merge
DEPS=$(dep spatie/laravel-data patch); run "green patch merges" merge
DEPS=$(dep spatie/laravel-data major); run "major is refused" "needs-person: not a patch or minor"
DEPS=$(dep spatie/laravel-data minor composer 0.4.1); run "0.x minor is refused" "needs-person: minor bump of a 0.x"
DEPS=$(dep laravel/framework major); run "laravel/framework major is refused" "needs-person: not a patch or minor"
DEPS=$(dep laravel/framework minor); run "laravel/framework minor is on the list" "needs-person: package on the needs"
for p in laravel/passport laravel/socialite lcobucci/jwt firebase/php-jwt web-auth/webauthn-lib spomky-labs/cbor-php laravel/cashier-stripe stripe/stripe-php saloonphp/saloon league/oauth2-server acme/payment-kit Laravel/Passport; do
  DEPS=$(dep "$p" patch); run "needs-person list: $p" "needs-person: package on the needs"
done
DEPS='[{"dependencyName":"spatie/laravel-data","updateType":"version-update:semver-minor","packageEcosystem":"composer","prevVersion":"2.1.0","directory":"/"},{"dependencyName":"league/oauth2-client","updateType":"version-update:semver-patch","packageEcosystem":"composer","prevVersion":"2.1.0","directory":"/"}]'
run "one listed package blocks the whole group" "needs-person: package on the needs"
DEPS='[{"dependencyName":"a/b","updateType":"version-update:semver-minor","packageEcosystem":"composer","prevVersion":"2.1.0","directory":"/"},{"dependencyName":"c/d","updateType":"version-update:semver-major","packageEcosystem":"composer","prevVersion":"2.1.0","directory":"/"}]'
run "one major blocks the whole group" "needs-person: not a patch or minor"
DEPS=$(dep spatie/laravel-data minor)
CHECKS='[{"name":"tests","status":"completed","conclusion":"failure"}]'; run "red check is refused" "needs-person: checks not green"
CHECKS='[{"name":"tests","status":"in_progress","conclusion":null}]'; run "running check waits" "wait: checks still running"
CHECKS='[]'; run "no checks is refused" "needs-person: no check runs"
unset CHECKS
STATUSES='[{"context":"ci/x","state":"failure"}]'; run "red commit status is refused" "needs-person: statuses not green"
STATUSES='[{"context":"ci/x","state":"pending"}]'; run "pending status waits" "wait: statuses still pending"
unset STATUSES
CI=failure; run "red main CI is refused" "needs-person: main CI run concluded failure"
CI=none; run "main CI missing waits" "wait: main CI"
unset CI
FILES=$'composer.json\napp/Foo.php'; run "app code in the PR is refused" "needs-person: touches files other"
FILES=$'composer.json\n.github/workflows/ci.yml'; run "workflow change in a composer PR is refused" "needs-person: touches files other"
FILES=$'package.json\nsub/package-lock.json'; DEPS=$(dep left-pad patch npm_and_yarn); run "lockfile in a subfolder is refused" "needs-person: touches files other"
FILES=$'package.json\npackage-lock.json'; run "npm patch merges" merge
FILES=$'.github/workflows/ci.yml'; DEPS=$(dep actions/checkout minor github_actions 4.1.0); run "github-actions minor merges" merge
FILES=$'.github/workflows/ci.yml\ncomposer.json'; run "composer file in a github-actions PR is refused" "needs-person: touches files other"
unset FILES
DEPS=$(dep spatie/laravel-data minor)
run "window on, Wednesday 10:00 merges" merge WINDOW=true "NOW=3 10"
run "window on, Saturday waits" "wait: outside the merge window" WINDOW=true "NOW=6 10"
run "window on, Friday waits" "wait: outside the merge window" WINDOW=true "NOW=5 10"
run "window on, 08:59 waits" "wait: outside the merge window" WINDOW=true "NOW=2 08"
run "window on, 17:00 waits" "wait: outside the merge window" WINDOW=true "NOW=2 17"
CHECKS='[{"name":"tests","status":"completed","conclusion":"failure"}]'; run "window on, red check on Saturday still needs a person" "needs-person: checks not green" WINDOW=true "NOW=6 10"
exit $fail
