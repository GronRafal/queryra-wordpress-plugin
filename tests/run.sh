#!/usr/bin/env bash
# Runs every test file in its own PHP process and sums the results.
#
# Plain PHP, no PHPUnit and no WordPress test suite: these exercise one class
# at a time against the stubs in bootstrap.php, so they run anywhere PHP does.
# Anything needing a real WordPress is verified on the test environment and
# tracked in the release plan instead.
set -uo pipefail
cd "$(dirname "$0")"

pass=0 fail=0 files=0

for test in test-*.php; do
    [ -e "$test" ] || continue
    files=$((files + 1))
    out=$(php "$test" 2>&1)
    status=$?
    p=$(printf '%s' "$out" | grep -c '^PASS' || true)
    f=$(printf '%s' "$out" | grep -c '^FAIL' || true)
    pass=$((pass + p)); fail=$((fail + f))

    if [ "$status" -ne 0 ] || [ "$f" -ne 0 ]; then
        printf '\n=== %s ===\n%s\n' "$test" "$out"
        [ "$f" -eq 0 ] && fail=$((fail + 1))   # non-zero exit with no FAIL line
    else
        printf '  %-44s %3d passed\n' "$test" "$p"
    fi
done

printf '\n%d files, %d passed, %d failed\n' "$files" "$pass" "$fail"
[ "$fail" -eq 0 ] || exit 1
