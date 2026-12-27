#!/usr/bin/env bash
# codetracer-downstream-revision.sh -- the codetracer commit the downstream
# lane (.github/workflows/cross-repo-tests.yml) tests this recorder against.
#
# Usage: scripts/codetracer-downstream-revision.sh [DISPATCH_REVISION]
#
# Prints `rev=<40-hex>` (a GITHUB_OUTPUT line) and exits 0, taking:
#   1. DISPATCH_REVISION, when it is non-empty -- the workflow_dispatch
#      `codetracer_revision` input. It must be exactly 40 lowercase hex
#      digits: a branch, a tag or a short sha is refused, not resolved;
#   2. otherwise the revision ci/downstream/repro.lock pins for `codetracer`.
# Anything else -- no lock, no codetracer entry, a revision that is not
# 40-hex -- is an error (exit 1). A branch tip is never a fallback.
#
# REPRO_DOWNSTREAM_LOCK names another lock file (the test uses it).
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
lock="${REPRO_DOWNSTREAM_LOCK:-$root/ci/downstream/repro.lock}"
input="${1:-}"

err() {
	echo "::error::$*" >&2
	exit 1
}

if [ -n "$input" ]; then
	[[ "$input" =~ ^[0-9a-f]{40}$ ]] ||
		err "codetracer_revision must be a 40-hex codetracer commit (got '$input'); the downstream lane never tests a branch or a tag"
	echo "codetracer revision: $input (from the workflow_dispatch input)" >&2
	echo "rev=$input"
	exit 0
fi

[ -f "$lock" ] || err "$lock does not exist; it is what pins the codetracer revision this lane tests against (see ci/downstream/repro.nim)"
rev=""
# The `deps` array is either one line (`deps = [{ ... }, { ... }]`) or, as
# `repro lock update` writes it, `deps = [` followed by one entry per line and
# a closing `]` line. Read the first `deps` array of the `[lock]` table to its
# closing `]` in both layouts, without carriage returns and without `#` comment
# lines, and refuse one that is never closed.
deps="$(awk '
	{ sub(/\r$/, "") }
	!open && /^\[[^]]*\][[:space:]]*$/ { table = $0; next }
	!open && table == "[lock]" && /^deps[[:space:]]*=[[:space:]]*\[/ {
		open = 1
		if ($0 ~ /\][[:space:]]*(#.*)?$/) { print; closed = 1; exit }
		next
	}
	open && /^[[:space:]]*#/ { next }
	open && /^[[:space:]]*\][[:space:]]*(#.*)?$/ { closed = 1; exit }
	open { print }
	END { exit closed ? 0 : 1 }
' "$lock")" || err "$lock has no closed deps array; refresh it with 'repro lock refresh .' in ci/downstream"
# One entry per `{ ... }`; take the one named exactly "codetracer".
found=0
while IFS= read -r entry; do
	if [[ "$entry" =~ name\ =\ \"codetracer\" ]]; then
		found=$((found + 1))
		[[ "$entry" =~ revision\ =\ \"([^\"]*)\" ]] && rev="${BASH_REMATCH[1]}"
	fi
done < <(printf '%s\n' "$deps" | tr '{' '\n')
[ "$found" -le 1 ] || err "$lock pins codetracer $found times; it must pin it once"
[ -n "$rev" ] || err "$lock pins no codetracer revision; refresh it with 'repro lock refresh .' in ci/downstream"
[[ "$rev" =~ ^[0-9a-f]{40}$ ]] || err "$lock pins codetracer at '$rev', which is not a 40-hex revision"
echo "codetracer revision: $rev (from $lock)" >&2
echo "rev=$rev"
