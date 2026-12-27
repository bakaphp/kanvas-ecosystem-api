# Backend review — PR #12917 (`agent/338`)

Reviewed 3 files against `origin/development...HEAD`. Fixed 6 findings, including a malformed response that could produce phantom reviews.

## Correctness

1. **FIXED — Bug:** `feedbackRows()` treated a JSON object as a list of reviews; it now warns and stops that list while retaining other feedback, covered by a regression test.

## Duplication and complexity

2. **FIXED** `threadFlags()` — removed unused author, body and path selections from both GraphQL queries; REST already supplies them.
3. **FIXED** `threadFlags()` — build the status pair once per thread instead of rebuilding it for each reply; tests exercise both ID formats.
4. **FIXED** `feedbackFor()` — removed a redundant null check; missing, null and empty merge timestamps still fall back to PR state.

Checked 5 feedback methods across `app/` and `src/`; no duplicate implementations found.

## Comments and conventions

5. **FIXED** `ReadHarnessPullRequestFeedbackTool` — reduced the historical class comment to the reason for reporting CI alongside reviews.
6. **FIXED** Mechanical (`.claude/CLAUDE.md`) — added 1 required blank line before `continue` and named 1 boolean fixture argument; 0 `.graphql` files touched.
7. **NOT FIXED** Existing OpenCode imports in the Intelligence tool violate the root dependency rule; replacing them requires a domain contract and wiring outside the three-file scope.

Rule of 4, inline class names and PHP 8.4 instantiation checked. `forAgentJob()` scopes by app and company; no job or command requires `overwriteAppService()`. Review warning and output contract preserved.

## Verification

CodeRabbit did not run: CLI not installed.

Docker, single-process PHPUnit. Earlier attempts stopped at the checkout mount guard before PHPUnit ran. After setup:

- `cd .kanvas-setup && ./setup.sh && ./test.sh tests/Intelligence/Unit/Harness/PullRequestFeedbackTest.php` — `OK (8 tests, 35 assertions)`, 0 failures.
- `cd .kanvas-setup && ./setup.sh && ./test.sh --testsuite=Baka` — `OK (393 tests, 910 assertions)`, 0 failures.
- Scoped Docker PHPStan on all three edited PHP files — `[OK] No errors`.

PHP-CS-Fixer 3.95.33 was installed separately in Docker because the project has no fixer binary. Ran `./vendor/bin/php-cs-fixer fix --dry-run --diff --config=/var/www/html/.php-cs-fixer.php --using-cache=no` on copies of the three PHP paths below: HEAD **1/3 fixable** (exit 8, missing blank line in `feedbackFor()`); edited **0/3 fixable** (exit 0). Signature config also **0/3**. Docker `php -l` clean on all 3.

## Files

- [GitHubRepositoryService.php](src/Domains/Connectors/OpenCode/Services/GitHubRepositoryService.php) — validate pages, reduce thread work
- [ReadHarnessPullRequestFeedbackTool.php](src/Domains/Intelligence/Agents/Neuron/Tools/Harness/ReadHarnessPullRequestFeedbackTool.php) — shorten class rationale
- [PullRequestFeedbackTest.php](tests/Intelligence/Unit/Harness/PullRequestFeedbackTest.php) — malformed responses and reply IDs
- [review-report-338.md](review-report-338.md) — untracked review report
