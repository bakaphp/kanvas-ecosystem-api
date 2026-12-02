#!/bin/bash
# Proves the vertical-signature rule against a fixture. php-cs-fixer is not a project dependency, so
# PHPUnit cannot load the fixer; the code-style workflow, which installs it, runs this instead.
# The fixtures end in .txt so no php-cs-fixer run over the tree ever rewrites them.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
FIXER=${PHP_CS_FIXER:-php-cs-fixer}
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

cp "$ROOT/scripts/code-style/tests/signatures.input.php.txt" "$WORK/Signatures.php"

"$FIXER" fix --config="$ROOT/.php-cs-fixer.signatures.php" --using-cache=no --path-mode=override --quiet "$WORK/Signatures.php"

diff -u "$ROOT/scripts/code-style/tests/signatures.expected.php.txt" "$WORK/Signatures.php"
echo "vertical-signature rule: ok"
