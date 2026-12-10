#!/usr/bin/env bash
# test_repro_graph.sh -- `repro build` and `repro test` do the work of
# `just build` and `just test`.
#
# repro.nim is this repository's build graph: `repro build` runs its `default`
# collection and `repro test` its `test` collection. A recipe that declares no
# actions lets both commands exit 0 having done nothing ("no external tools
# requested"), so a green `repro test` proved nothing. This test fails unless:
#   * the default collection has an action that writes
#     ext/modules/codetracer.so, the extension `just build` ships, and none
#     that runs a test file;
#   * the test collection runs exactly the tests/test_*.php files `just test`
#     runs, each in its own `php` action. The list is read from the Justfile
#     (the `test` recipe, the recipes it depends on and the `just <recipe>`
#     lines it runs), so a test file added to one runner and not the other
#     fails here;
#   * `repro build` succeeds, ran actions, and the extension it leaves loads
#     in PHP;
#   * `repro test` succeeds and every one of those test actions ran (test
#     actions are never served from a cache).
#
# The graphs are read with `repro graph --json` and the outcomes with
# `--write-report`. Every command runs as CI runs it, with
# --tool-provisioning=path (the tools come from the dev shell's PATH), and
# `repro test` with --no-certify: a certifying run also stages lock rewrites
# into the git index, which a test must not touch. No mocks: this is the
# repository's own recipe, built and run. Needs repro, just and php on PATH
# (the dev shell plus a repro CLI):
#   bash tests/test_repro_graph.sh
# The PHP programs below are single-quoted on purpose: `$argv` and `$a` are
# PHP's, not the shell's.
# shellcheck disable=SC2016
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1

pass=0 failn=0
ok() {
	pass=$((pass + 1))
	echo "  ok   $1"
}
fail() {
	failn=$((failn + 1))
	echo "  FAIL $1"
	shift
	for l in "$@"; do echo "       $l"; done
}

for tool in repro just php; do
	if ! command -v "$tool" >/dev/null 2>&1; then
		echo "FAIL: $tool is not on PATH; run this from the dev shell with a repro CLI" >&2
		exit 1
	fi
done

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# The tests/test_*.php files a recipe runs, one per line: its body's command
# lines (not its comments), then the recipes it depends on and the ones its
# `just <recipe>` lines run. `just --show` prints the recipe's doc comment
# first, so everything before the header line is skipped.
recipe_tests() { # $1 = recipe name
	local text header line dep
	text="$(just --show "$1" | awk 'seen { print; next } /^[^#]/ { seen = 1; print }')"
	header="$(printf '%s\n' "$text" | head -n1)"
	printf '%s\n' "$text" | sed '1d' | grep -v '^[[:space:]]*#' |
		grep -o 'tests/test_[A-Za-z0-9_]*\.php'
	for dep in ${header#*:}; do
		recipe_tests "$dep"
	done
	while IFS= read -r line; do
		[ -n "$line" ] && recipe_tests "$line"
	done < <(printf '%s\n' "$text" | sed '1d' |
		sed -n 's/^[[:space:]]*just[[:space:]][[:space:]]*\([A-Za-z0-9_-][A-Za-z0-9_-]*\).*/\1/p')
}

# One line per action of a `repro graph --json` document:
#   <id> TAB <outputs, space-separated, or - for none> TAB <argv, US-separated>
# No field is empty: `read` with a tab IFS would merge an empty field with
# the next one (tab is whitespace to IFS), and test actions write no outputs.
graph_actions() { # $1 = graph document
	php -r '
		$g = json_decode((string) file_get_contents($argv[1]), true);
		if (!is_array($g) || !isset($g["actions"]) || !is_array($g["actions"])) {
			fwrite(STDERR, "not a repro graph document: " . $argv[1] . "\n");
			exit(1);
		}
		foreach ($g["actions"] as $a) {
			$outputs = implode(" ", $a["outputs"]);
			echo $a["id"], "\t", $outputs === "" ? "-" : $outputs, "\t",
				implode("\x1f", $a["argv"]), "\n";
		}' "$1"
}

# The test files an action runs: argv words that are, or end in,
# tests/test_*.php.
argv_tests() { # $1 = US-separated argv
	printf '%s\n' "$1" | tr '\037' '\n' | grep -o 'tests/test_[A-Za-z0-9_]*\.php$'
}

# <id> TAB <status> TAB <launched> for each action of a build report.
report_actions() { # $1 = report written by --write-report
	php -r '
		$r = json_decode((string) file_get_contents($argv[1]), true);
		if (!is_array($r) || !isset($r["actions"]) || !is_array($r["actions"])) {
			fwrite(STDERR, "not a repro build report: " . $argv[1] . "\n");
			exit(1);
		}
		foreach ($r["actions"] as $a) {
			echo $a["id"], "\t", $a["status"], "\t", $a["launched"] ? "true" : "false", "\n";
		}' "$1"
}

echo "== the test files \`just test\` runs"
recipe_tests test | sort -u >"$tmp/just-tests"
if [ -s "$tmp/just-tests" ]; then
	ok "\`just test\` runs $(wc -l <"$tmp/just-tests") test files: $(tr '\n' ' ' <"$tmp/just-tests")"
else
	fail "found no tests/test_*.php in \`just test\` (the Justfile changed shape?)"
fi

echo "== the default collection (repro build)"
if repro graph --tool-provisioning=path --json >"$tmp/default-graph.json" 2>"$tmp/default-graph.err" &&
	graph_actions "$tmp/default-graph.json" >"$tmp/default-actions"; then
	ok "repro graph --json lists the default collection"
else
	fail "repro graph --json failed" "$(tail -n 20 "$tmp/default-graph.err")"
	: >"$tmp/default-actions"
fi
if awk -F'\t' '{ n = split($2, o, " "); for (i = 1; i <= n; i++) if (o[i] ~ /(^|\/)ext\/modules\/codetracer\.so$/) found = 1 } END { exit !found }' \
	"$tmp/default-actions"; then
	ok "an action of the default collection writes ext/modules/codetracer.so"
else
	fail "no action of the default collection writes ext/modules/codetracer.so" \
		"actions: $(cut -f1 "$tmp/default-actions" | tr '\n' ' ')"
fi
default_runs_tests=""
while IFS=$'\t' read -r id _ argv; do
	if [ -n "$(argv_tests "$argv")" ]; then default_runs_tests+="$id "; fi
done <"$tmp/default-actions"
if [ -z "$default_runs_tests" ]; then
	ok "no action of the default collection runs a test file"
else
	fail "the default collection runs test files: $default_runs_tests"
fi

echo "== the test collection (repro test)"
if repro graph test --tool-provisioning=path --json >"$tmp/test-graph.json" 2>"$tmp/test-graph.err" &&
	graph_actions "$tmp/test-graph.json" >"$tmp/test-actions"; then
	ok "repro graph test --json lists the test collection"
else
	fail "repro graph test --json failed" "$(tail -n 20 "$tmp/test-graph.err")"
	: >"$tmp/test-actions"
fi
: >"$tmp/test-action-ids"
: >"$tmp/repro-tests"
while IFS=$'\t' read -r id _ argv; do
	files="$(argv_tests "$argv")"
	[ -n "$files" ] || continue
	exe="$(printf '%s\n' "$argv" | tr '\037' '\n' | head -n1)"
	if [ "$(basename "$exe")" != php ]; then
		fail "test action $id runs $exe, not php"
	fi
	if [ "$(printf '%s\n' "$files" | wc -l)" -ne 1 ]; then
		fail "test action $id runs more than one test file: $(printf '%s\n' "$files" | tr '\n' ' ')"
	fi
	printf '%s\n' "$files" >>"$tmp/repro-tests"
	echo "$id" >>"$tmp/test-action-ids"
done <"$tmp/test-actions"
sort "$tmp/repro-tests" >"$tmp/repro-tests.sorted"
if [ -s "$tmp/just-tests" ] && cmp -s "$tmp/just-tests" "$tmp/repro-tests.sorted"; then
	ok "the test collection runs exactly the test files of \`just test\`, one action each"
else
	fail "the test collection does not run the test files of \`just test\`, one action each" \
		"just test:  $(tr '\n' ' ' <"$tmp/just-tests")" \
		"repro test: $(tr '\n' ' ' <"$tmp/repro-tests.sorted")"
fi

echo "== repro build"
# The extension loaded below must be the one this build writes, not one an
# earlier build left behind.
rm -f "$ROOT/ext/modules/codetracer.so"
repro build --tool-provisioning=path --write-report="$tmp/build-report.json" >"$tmp/build.out" 2>&1
status=$?
if [ "$status" -eq 0 ]; then
	ok "repro build exits 0"
else
	fail "repro build exits $status" "$(tail -n 30 "$tmp/build.out")"
fi
if grep -q "no external tools requested" "$tmp/build.out"; then
	fail "repro build did nothing: $(grep -m1 "no external tools requested" "$tmp/build.out")"
fi
if [ -s "$tmp/build-report.json" ] && report_actions "$tmp/build-report.json" >"$tmp/build-results" &&
	[ -s "$tmp/build-results" ]; then
	bad="$(awk -F'\t' '$2 != "asSucceeded" && $2 != "asCacheHit" && $2 != "asUpToDate" { print $1 "=" $2 }' "$tmp/build-results")"
	if [ -z "$bad" ]; then
		ok "repro build ran $(wc -l <"$tmp/build-results") actions, all succeeded or current"
	else
		fail "repro build actions did not succeed: $bad"
	fi
else
	fail "repro build reported no actions"
fi
if LD_LIBRARY_PATH="${TRACE_FORMAT_NIM_DIR:-$ROOT/../codetracer-trace-format-nim}:${LD_LIBRARY_PATH:-}" \
	php -d extension="$ROOT/ext/modules/codetracer.so" \
	-r 'exit(extension_loaded("codetracer") ? 0 : 1);' >"$tmp/load.out" 2>&1; then
	ok "the extension repro build leaves loads in php"
else
	fail "ext/modules/codetracer.so does not load in php after repro build" "$(tail -n 5 "$tmp/load.out")"
fi

echo "== repro test"
repro test --no-certify --tool-provisioning=path --write-report="$tmp/test-report.json" >"$tmp/test.out" 2>&1
status=$?
if [ "$status" -eq 0 ]; then
	ok "repro test exits 0"
else
	fail "repro test exits $status" "$(tail -n 30 "$tmp/test.out")"
fi
if grep -q "no external tools requested" "$tmp/test.out"; then
	fail "repro test did nothing: $(grep -m1 "no external tools requested" "$tmp/test.out")"
fi
if [ -s "$tmp/test-report.json" ] && report_actions "$tmp/test-report.json" >"$tmp/test-results"; then
	: # read below
else
	: >"$tmp/test-results"
fi
if [ -s "$tmp/test-action-ids" ]; then
	notrun=""
	while IFS= read -r id; do
		if ! awk -F'\t' -v id="$id" '$1 == id && $2 == "asSucceeded" && $3 == "true" { found = 1 } END { exit !found }' \
			"$tmp/test-results"; then
			notrun+="$id($(awk -F'\t' -v id="$id" '$1 == id { print $2 }' "$tmp/test-results")) "
		fi
	done <"$tmp/test-action-ids"
	if [ -z "$notrun" ]; then
		ok "repro test ran and passed all $(wc -l <"$tmp/test-action-ids") test actions"
	else
		fail "test actions that did not run and pass: $notrun"
	fi
else
	fail "repro test has no test actions to run"
fi

echo
echo "test_repro_graph: $pass passed, $failn failed"
[ "$failn" -eq 0 ]
