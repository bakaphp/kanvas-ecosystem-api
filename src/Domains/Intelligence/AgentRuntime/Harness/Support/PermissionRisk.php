<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessPermissionRequest;

/**
 * Which permission requests only a person may allow: removing, installing, the network, other containers, and
 * writing outside the job's own folder. Read off the command, so no model decides that a command is harmless.
 * Anything else the job's agent may judge first.
 */
final class PermissionRisk
{
    private const array SHELL_ACTIONS = ['shell', 'bash'];

    /** Where a command name can begin: also after a path, a quote or a backtick (`sh -c "rm …"`, `/bin/rm`). */
    private const string STARTS = '/(?:^|[\s;&|(\/"\'`])';

    private const array ONLY_A_PERSON = [
        self::STARTS . '(sudo|su|rm|rmdir|unlink|shred|dd|mkfs\S*|kill|pkill|killall|launchctl|systemctl|osascript|crontab'
            . '|defaults|diskutil|security|curl|wget|ssh|scp|rsync|nc|brew|apt|apt-get|yum|apk|pip3?|gem)(\s|$)/i',
        '/\s-delete\b/',
        '/\b(npm|pnpm|yarn)\b.*\s(-g|--global|global)\b/',
        '/\bcomposer\s+global\b/',
        '/\bgit\b.*\s(push|remote)\b/',
        '/\bgit\b.*\sconfig\b.*--(global|system)\b/',
        // Anything but looking, options before the subcommand included: they can name another Docker.
        '/\bdocker\s+(?!compose\b|exec\b|ps\b|logs\b|info\b|version\b|inspect\b|port\b|top\b|stats\b'
            . '|context\s+(show|ls)\b|--version\b)\S/',
        self::STARTS . 'docker[\s-]compose\s+(?!version\b|(-p|--project-name)[\s=]+kanvas-agent-)/',
        '/\bdocker\s+exec\b(?!(\s+-{1,2}[\w=-]+)*\s+kanvas-agent-)/',
        '/\b(drop\s+(table|database|schema|user)|truncate\s|delete\s+from|alter\s+(table|user)|grant\s)/i',
    ];

    /** `cd` too: what follows it writes relative to there. */
    private const string WRITES = self::STARTS . '(cd|ln|mv|cp|tee|install|chmod|chown|mkdir|touch|sed\s+-i\S*)\s/';
    private const string OUTSIDE = '/(~(\/|\s|$)|\$\{?HOME\b|\.\.(\/|\s|$)|[\s"\'=]\/(?!tmp\b|dev\/null))/';
    private const string REDIRECTS_OUTSIDE = '/>\s*["\']?(~|\$\{?HOME\b|\S*\.\.\/|\/(?!tmp\b|dev\/null))/';

    public static function needsAPerson(HarnessPermissionRequest $permission, ?string $workspace = null): bool
    {
        if (! in_array($permission->action, self::SHELL_ACTIONS, true) || $permission->resources === []) {
            return true;
        }

        return array_any(
            $permission->resources,
            static fn (string $command): bool => self::isRisky($command, $workspace)
        );
    }

    private static function isRisky(string $command, ?string $workspace): bool
    {
        // Asking whether a program is installed names it without running it.
        if (preg_match('/^\s*command\s+-v(\s+[\w.-]+)+\s*$/', $command) === 1) {
            return false;
        }

        if (array_any(self::ONLY_A_PERSON, static fn (string $pattern): bool => preg_match($pattern, $command) === 1)) {
            return true;
        }

        $relative = $workspace !== null && $workspace !== ''
            ? str_replace([rtrim($workspace, '/') . '/', rtrim($workspace, '/')], ['', '.'], $command)
            : $command;

        return preg_match(self::REDIRECTS_OUTSIDE, $relative) === 1
            || (preg_match(self::WRITES, $relative) === 1 && preg_match(self::OUTSIDE, $relative) === 1);
    }
}
