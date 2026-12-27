#!/usr/bin/env bash
# The workflow text this suite matches carries literal `${{ ... }}` and `${VAR}`
# expressions, which must NOT expand here.
# shellcheck disable=SC2016
# test_downstream_lane.sh -- this recorder has a downstream lane that checks a
# change against CodeTracer's PHP consumers, and that lane pins codetracer.
#
# CodeTracer consumes this recorder's output directly (its db-backend's
# php_flow_dap_test and its Request Panel ViewModel suite read what the
# extension records), so a change here must be run against them before it
# lands on the mainline. Without .github/workflows/cross-repo-tests.yml no
# workflow of this repository clones codetracer at all. This test fails on a
# tree that has no such lane, and on a lane that:
#   * does not run on push and pull_request to dev (the mainline);
#   * takes codetracer from anywhere but ci/downstream/repro.lock or a 40-hex
#     workflow_dispatch input -- in particular from a branch tip;
#   * does not call codetracer's reusable php-recorder-downstream.yml with
#     that revision and the inherited secrets;
#   * whose lock does not pin codetracer at a 40-hex revision.
#
# The revision resolver (scripts/codetracer-downstream-revision.sh) is RUN,
# against the committed lock and against fixture locks written here, so its
# refusals are observed rather than read off the source. No mocks: the inputs
# are this repository's own files and temporary copies of them.
#
# Run: bash tests/test_downstream_lane.sh   (stock bash, grep, sed; no network)
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WF="$ROOT/.github/workflows/cross-repo-tests.yml"
CI="$ROOT/.github/workflows/ci.yml"
NIM="$ROOT/ci/downstream/repro.nim"
RESOLVER="$ROOT/scripts/codetracer-downstream-revision.sh"
REUSABLE="metacraft-labs/codetracer/.github/workflows/php-recorder-downstream.yml@"

pass=0 failn=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
fail() {
	failn=$((failn + 1))
	echo "  FAIL $1"
	shift
	for l in "$@"; do echo "       $l"; done
}
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# The top-level `on:` block's `<event>:` section, as text.
on_event() { # $1 = event name, $2 = workflow file (default: the lane)
	awk -v ev="$1" '
		/^on:/ { inon = 1; next }
		inon && /^[^ #]/ { inon = 0 }
		inon && $0 ~ "^  " ev ":" { inev = 1; next }
		inon && inev && /^  [^ ]/ { inev = 0 }
		inon && inev { print }' "${2:-$WF}"
}
# The `branches:` list of an `on:` event, one name per line.
event_branches() { # $1 = event, $2 = workflow file (default: the lane)
	on_event "$1" "${2:-$WF}" | sed -n 's/^ *branches: *\[\(.*\)\].*/\1/p' | tr ',' '\n' | tr -d ' '
}
# The top-level `concurrency:` block.
concurrency_of() {
	awk '/^concurrency:/ { c = 1; print; next } c && /^[^ ]/ { c = 0 } c { print }' "$1"
}

echo "== the downstream workflow exists"
if [ ! -f "$WF" ]; then
	fail "$WF exists" "this recorder has no workflow that runs CodeTracer's PHP consumers against a change"
	echo
	echo "test_downstream_lane: $failn of $((pass + failn)) assertions FAILED"
	exit 1
fi
ok "$WF exists"

echo "== it runs on push and pull_request to the mainline, as ci.yml does"
for ev in push pull_request; do
	if grep -qx dev <<<"$(event_branches "$ev")"; then
		ok "on.$ev includes dev"
	else
		fail "on.$ev includes dev" "got branches: $(event_branches "$ev" | paste -sd, -)"
	fi
	if [ "$(event_branches "$ev" | sort | paste -sd, -)" = "$(event_branches "$ev" "$CI" | sort | paste -sd, -)" ]; then
		ok "on.$ev branches match ci.yml's"
	else
		fail "on.$ev branches match ci.yml's"
	fi
done
if grep -q '^      codetracer_revision:' <<<"$(on_event workflow_dispatch)"; then
	ok "workflow_dispatch takes an optional codetracer_revision input"
else
	fail "workflow_dispatch takes a codetracer_revision input" "$(on_event workflow_dispatch)"
fi
if [ "$(concurrency_of "$WF")" = "$(concurrency_of "$CI")" ] && [ -n "$(concurrency_of "$CI")" ]; then
	ok "the concurrency block is ci.yml's"
else
	fail "the concurrency block is ci.yml's"
fi

echo "== it calls codetracer's reusable lane with the resolved revision"
if grep -qF "uses: $REUSABLE" "$WF"; then
	ok "a job calls $REUSABLE..."
else
	fail "a job calls $REUSABLE..." "no such 'uses:' in $WF"
fi
passed_rev="$(sed -n 's/^ *codetracer-revision: *//p' "$WF")"
if [ "$passed_rev" = '${{ needs.resolve.outputs.rev }}' ]; then
	ok "codetracer-revision is the resolve job's output, and nothing else"
else
	fail "codetracer-revision is the resolve job's output" "got '$passed_rev'"
fi
if grep -qE '^ *secrets: *inherit *$' "$WF"; then ok "secrets are inherited"; else fail "secrets: inherit"; fi
if grep -q 'run: bash scripts/codetracer-downstream-revision.sh "${INPUT_REV}" >>"${GITHUB_OUTPUT}"' "$WF" &&
	grep -qF 'INPUT_REV: ${{ github.event.inputs.codetracer_revision }}' "$WF"; then
	ok "the resolve job takes the revision from scripts/codetracer-downstream-revision.sh, fed only the dispatch input"
else
	fail "the resolve job runs scripts/codetracer-downstream-revision.sh on the dispatch input"
fi
# No codetracer ref of the workflow's own: the only `@` ref allowed on the
# reusable workflow is its file revision; no step may name a branch for
# codetracer (`ref: dev`, `codetracer@dev`, `refs/heads/...`).
if grep -nE '(^ *ref: *(main|dev|stable|agents)\b|codetracer(-ref)?[:=@] *(main|dev|stable|agents)\b|refs/heads/)' "$WF" | grep -vF "$REUSABLE" >"$tmp/branches"; then
	fail "the workflow names no codetracer branch" "$(cat "$tmp/branches")"
else
	ok "the workflow names no codetracer branch"
fi

echo "== ci/downstream pins codetracer"
if [ -f "$NIM" ] && grep -qE '^ *"codetracer"$' "$NIM"; then
	ok "ci/downstream/repro.nim uses \"codetracer\""
else
	fail "ci/downstream/repro.nim uses \"codetracer\""
fi
if out="$(bash "$RESOLVER" "" 2>"$tmp/err")" && [[ "$out" =~ ^rev=[0-9a-f]{40}$ ]]; then
	ok "ci/downstream/repro.lock pins codetracer at a 40-hex revision (${out#rev=})"
else
	fail "ci/downstream/repro.lock pins codetracer at a 40-hex revision" "$out" "$(cat "$tmp/err")"
fi

echo "== the resolver accepts only the lock or a 40-hex dispatch input"
sha=0123456789abcdef0123456789abcdef01234567
out="$(bash "$RESOLVER" "$sha" 2>/dev/null)"
if [ "$out" = "rev=$sha" ]; then ok "a 40-hex dispatch input wins over the lock"; else fail "a 40-hex dispatch input wins" "$out"; fi
for bad in dev main agents v1.0.0 0123456 "${sha^^}" "$sha "; do
	if bash "$RESOLVER" "$bad" >/dev/null 2>&1; then
		fail "dispatch input '$bad' is refused"
	else
		ok "dispatch input '$bad' is refused"
	fi
done
entry() { printf '{ name = "%s", coord_kind = "vcs", url = "https://github.com/metacraft-labs/%s", revision = "%s", integrity = "", version = "", visibility = "public", participation = "", depends = "", tags = "" }' "$1" "$1" "$2"; }
mklock() { printf 'schema = "reprobuild.solved-graph-lock.v3"\n\n[lock]\ndeps = [%s]\n' "$1" >"$tmp/lock"; }
resolve_fixture() { REPRO_DOWNSTREAM_LOCK="$tmp/lock" bash "$RESOLVER" "" 2>/dev/null; }
mklock "$(entry codetracer-trace-format "$sha"), $(entry codetracer "$sha")"
if [ "$(resolve_fixture)" = "rev=$sha" ]; then ok "POSITIVE CONTROL: a fixture lock pinning codetracer resolves"; else fail "a fixture lock pinning codetracer resolves"; fi
# The layout `repro lock update` writes: `deps = [`, one entry per line, `]`.
mklock_lines() { printf 'schema = "reprobuild.solved-graph-lock.v3"\n\n[lock]\ndeps = [\n  %s\n  %s\n]\n%s' "$1" "$2" "${3:-}" >"$tmp/lock"; }
mklock_lines "$(entry codetracer-trace-format "$sha")" "$(entry codetracer "$sha")"
if [ "$(resolve_fixture)" = "rev=$sha" ]; then ok "a lock with one deps entry per line resolves"; else fail "a lock with one deps entry per line resolves"; fi
mklock_lines "$(entry codetracer-trace-format "$sha")" "$(entry nim-stew "$sha")" "other = [$(entry codetracer "$sha")]"
if resolve_fixture >/dev/null; then fail "an entry after the deps array's closing ] is not read"; else ok "an entry after the deps array's closing ] is not read"; fi
mklock_lines "# $(entry codetracer 0000000000000000000000000000000000000000)" "$(entry codetracer "$sha")"
if [ "$(resolve_fixture)" = "rev=$sha" ]; then ok "a commented-out entry in the deps array is not read"; else fail "a commented-out entry in the deps array is not read"; fi
mklock_lines "$(entry codetracer "$sha")," "$(entry codetracer 0000000000000000000000000000000000000000),"
if resolve_fixture >/dev/null; then fail "a lock that pins codetracer twice is refused"; else ok "a lock that pins codetracer twice is refused"; fi
printf 'schema = "reprobuild.solved-graph-lock.v3"\n\n[lock]\ndeps = [\n  %s,\n' "$(entry codetracer "$sha")" >"$tmp/lock"
if resolve_fixture >/dev/null; then fail "a deps array that is never closed is refused"; else ok "a deps array that is never closed is refused"; fi
mklock "$(entry codetracer dev)"
if resolve_fixture >/dev/null; then fail "a lock pinning codetracer at a branch is refused"; else ok "a lock pinning codetracer at a branch is refused"; fi
mklock "$(entry codetracer-trace-format "$sha")"
if resolve_fixture >/dev/null; then fail "a lock that pins no codetracer is refused (no branch fallback)"; else ok "a lock that pins no codetracer is refused (no branch fallback)"; fi
rm -f "$tmp/lock"
if resolve_fixture >/dev/null; then fail "a missing lock is refused"; else ok "a missing lock is refused"; fi

echo
if [ "$failn" -eq 0 ]; then
	echo "test_downstream_lane: $pass assertions passed"
else
	echo "test_downstream_lane: $failn of $((pass + failn)) assertions FAILED"
	exit 1
fi
