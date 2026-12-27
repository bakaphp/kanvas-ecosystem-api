Read `.claude/skills/kanvas-backend-review/SKILL.md` and follow it on your change. On this machine:

- Skip CodeRabbit and php-cs-fixer: both run on the pull request. Match the code style by hand, as `.claude/CLAUDE.md`
  describes.
- PHP exists only in the container. Run it as `docker exec <compose project>-php-1 <command>` (the project is in
  `.kanvas-setup/NOTES.md`), for example
  `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --no-progress --memory-limit=1500M <changed files>`.
  Never run PHPStan on the whole project, or beside the tests: the container has 3 GB.
- Run the tests your change touches with `.kanvas-setup/test.sh`.
- If the change has no PHP or GraphQL, check only that the diff holds what the task asked for and nothing else.
