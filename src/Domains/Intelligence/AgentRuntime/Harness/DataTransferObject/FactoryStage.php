<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryBillingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryChangeKindEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryEnvironmentEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryProjectSettingEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryUploadPlatformEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\TaskDirectives;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Plan\Enums\PlanStatusEnum;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Models\Plan;
use Kanvas\NervousSystem\Plan\Models\Task;
use Kanvas\NervousSystem\Project\Models\Project;

/**
 * A stage of the mobile factory as the plan and the ordered tasks that run it on the Mac.
 *
 * The task text is written here, not by the orchestrator: a model asked to type `Repo:` / `Branch:`
 * lines and script names leaves them out, and a task with no `Repo:` runs in the agent's default
 * checkout.
 */
final readonly class FactoryStage
{
    /**
     * Every finished ticket lands here, so no stage stops for a person to merge; the person reviews the
     * whole stage once, in the release pull request into `develop`.
     */
    public const string INTEGRATION_BRANCH = 'factory/integration';

    public const string RELEASE_TITLE = 'Release: ';

    /** A ticket's plan is titled "Ticket <n>: <short name> (<repository>)". */
    public const string TICKET_TITLE = 'Ticket ';

    private const string LANDING_PUSH = 'git push origin HEAD:' . self::INTEGRATION_BRANCH;

    private const string ON_INTEGRATION = 'Branch: ' . self::INTEGRATION_BRANCH;

    private const string UPLOAD_TITLE = 'Upload: ';

    private const string PULL_REQUEST_TITLE = 'Pull request: ';

    /**
     * The designer's line in a step it shares with the builder: given a whole ticket, a designer also wrote its
     * queries, its config and the agent ids it calls, which is the builder's step after it.
     */
    private const string LOOK_ONLY = 'You own the look and nothing else: never services, hooks that load or save '
        . 'data, queries or mutations, interfaces, config, ids, analytics or their tests. Where a screen needs data '
        . 'or an action, take it as a prop or a placeholder the builder wires, and list each one in your reply.';

    /** A run starts with no memory of the app: its rules and workflows are in these files, never in the task. */
    private const string READ_FIRST = 'First read `CLAUDE.md`, `specs/README.md` and every spec that covers what '
        . 'this work touches (feature, components, services, navigation, design system): they are the app\'s rules '
        . 'and workflows, and they win over your habits.';

    private const string INTEGRATION_UP_TO_DATE = 'The checkout is on `' . self::INTEGRATION_BRANCH . '`, which holds '
        . 'what was built and not released yet: run `git fetch origin` and, if `origin/' . self::INTEGRATION_BRANCH
        . '` exists, `git merge --ff-only origin/' . self::INTEGRATION_BRANCH . '`. Never push.';

    /**
     * Any step that looks at a signed-in screen on a device needs it; left out, the agent asks a person.
     * Keyed by the task's `Environment:` line, not by the stage that wrote it: a fix sent again on another
     * environment rewrites only that line, and each environment's login is its own.
     */
    private const string ARGENT_LOGIN = 'signed in through Argent with the test login of this task\'s environment, '
        . 'held as secrets and never printed or committed: on `Environment: prod` `{{secret:KANVAS_PROD_TEST_EMAIL}}` '
        . 'and `{{secret:KANVAS_PROD_TEST_PASSWORD}}`, on `Environment: local` '
        . '`{{secret:KANVAS_LOCAL_TEST_EMAIL}}` and `{{secret:KANVAS_LOCAL_TEST_PASSWORD}}`, otherwise '
        . '`{{secret:KANVAS_TEST_EMAIL}}` and `{{secret:KANVAS_TEST_PASSWORD}}`; never another environment\'s login. '
        . 'When that pair is not set, or the login is rejected once, stop signing in and reply BLOCKED naming the '
        . 'two keys and the app\'s `.argent/secrets.env` they go in: a wrong password tried again locks the account';

    /**
     * The app's own `CLAUDE.md` makes this mandatory after every change, but a builder follows the specs
     * its task names, so the task names it.
     */
    private const string APP_QA = 'Before the work leaves this branch, get the app running your change from Metro on BOTH the '
        . 'iOS simulator and the Android emulator, with `.kanvas/device app` and the environment on this task\'s '
        . '`Environment:` line (`--env dev`, `--env prod` or `--env local`); never `yarn ios`, `yarn android` or '
        . '`yarn start`, which load whatever env files the checkout holds and can point the app at another Kanvas. A '
        . 'Metro, simulator, emulator or adb problem is yours to fix, not to report: repair devices with the '
        . 'factory\'s `.kanvas/device`, and remember Android reaches Metro only through `adb reverse` on the port your '
        . 'Metro uses. Then run the post-change QA the app\'s `CLAUDE.md` and `specs/` require, scoped to what you '
        . 'changed, on both platforms, asserting real outcomes and not only that a screen rendered (in apps from the '
        . 'mobile template that is the Argent sweep, `specs/qa/app-test.runbook.md`). Save the report where the specs '
        . 'say (`specs/qa/reports/` in the template) and name it in your reply. The QA runs through Argent itself, '
        . self::ARGENT_LOGIN . ', never by hand with simulator tools and '
        . 'never through a temporary login bypass in the code; this overrides any manual fallback in the app\'s own '
        . 'docs. If Argent or the test login is not available, that is not a reason to test another way: reply '
        . 'BLOCKED saying exactly what is missing. Argent is also the gate: start with its environment check, and '
        . 'treat anything it finds as yours to fix before the work goes anywhere: a red screen, a "Failed to '
        . 'compile" or bundling error (a Metro left over from another run serving the device counts: stop it and '
        . 'start your own with `.kanvas/device`), a crash, an error in the LogBox or in the JS and network logs '
        . '(read them through '
        . 'Argent\'s log tools), or a check that did not pass. Its severity does not matter: a finding called '
        . 'minor, polish or pre-existing is fixed too. Fix it, run Argent again, and repeat until it '
        . 'reports nothing; never land the work, open a pull request or mark one ready while Argent reports an '
        . 'issue. A gap the backend has to close (an API not deployed yet) is the one thing that may stay, shown '
        . 'by the app as its unavailable state and listed under "Waiting on backend". If either platform '
        . 'still cannot run your change after you tried to fix it, reply BLOCKED with what you tried and what stops '
        . 'it: work is never finished with a platform untested, and a check that did not run is never marked passed.';

    /**
     * @param list<FactoryStep> $steps run in this order
     * @param ?string $sameStageLike a SQL LIKE pattern for an open plan that is this same stage under
     *                               another title; null means the exact title
     */
    public function __construct(
        public Project $project,
        public string $title,
        public string $description,
        public array $steps,
        public ?string $sameStageLike = null,
    ) {
    }

    /**
     * Create the app from the template, then give it its identity, then, given the approved brief, design
     * the whole app from it. Safe to start again after a stopped run: step 1 skips a repository that
     * already exists.
     *
     * A ticket designed only from its own text has no whole-app design to follow, and the app keeps the
     * template's look. The design is drawn from the approved technical plan, not from the brief alone, so
     * the mockups and the tickets describe the same screens with the same data.
     *
     * The Monetization Plan is written for every app, applied or kept for later, and lives in the app beside
     * its other specs, so a later ticket that sells or locks something reads it there.
     *
     * @param list<string> $designFiles the person's own design files, which win over the designer's choices
     */
    public static function kickoff(
        Project $project,
        string $repository,
        string $displayName,
        string $bundleId,
        ?string $notes = null,
        ?string $briefUrl = null,
        ?string $planUrl = null,
        array $designFiles = [],
        ?string $monetizationUrl = null
    ): self {
        $repository = self::folder($repository);
        $displayName = self::required($displayName, 'display name');
        $bundleId = self::bundleId($bundleId);
        $builder = self::builder($project);
        $template = FactoryProjectSettingEnum::templateFor($project);
        $notes = Str::trimToNull($notes);
        $briefUrl = Str::trimToNull($briefUrl);
        $planUrl = Str::trimToNull($planUrl);
        $designFiles = array_map(fn (string $file): string => self::url($file, 'design file'), $designFiles);
        $billing = FactoryProjectSettingEnum::billingFor($project);
        $monetizationUrl = Str::trimToNull($monetizationUrl);
        $monetizationUrl = $monetizationUrl !== null ? self::url($monetizationUrl, 'Monetization Plan') : null;

        if (($briefUrl === null) !== ($planUrl === null) || ($briefUrl === null && $designFiles !== [])) {
            throw new ValidationException(
                'The design needs both the approved brief (brief_url) and the approved technical plan (plan_url): '
                . 'it draws exactly the screens the plan\'s tickets build. Pass both, or neither to skip the design.'
            );
        }

        $briefUrl = $briefUrl !== null ? self::url($briefUrl, 'brief') : null;
        $planUrl = $planUrl !== null ? self::url($planUrl, 'technical plan') : null;

        $create = implode("\n", [
            'Repo: ' . $template,
            'New app: ' . $repository,
            '',
            'Kickoff 1: create the app ' . $repository . ' from the template.',
            '',
            'Steps:',
            '1. Run `.kanvas/new-app check`.',
            '2. If the repository ' . $repository . ' and its clone on this machine already exist, an earlier run created them: '
                . 'do not create them again. Otherwise run `.kanvas/new-app create ' . $repository . '`.',
            '3. If `' . $repository . '` is not in `apps.txt` yet, add it and open a draft pull request for that line into '
                . 'the template\'s `develop`.',
            '4. Reply with what the tool printed and the pull request link.',
        ]);

        $configure = implode("\n", array_filter([
            'Repo: ' . $repository,
            'Branch: kickoff/setup',
            FactoryEnvironmentEnum::DEV->taskLine(),
            '',
            'Kickoff 2: configure ' . $displayName . '.',
            '- Display name: ' . $displayName,
            '- Bundle id: ' . $bundleId,
            $billing !== null ? '- Billing: ' . $billing->builderBrief() : null,
            $notes !== null ? "- From the approved plan:\n" . TaskDirectives::neutralize($notes) : null,
            '',
            'Steps:',
            self::numbered([
                'Read `CLAUDE.md` and all of `specs/`. ' . self::startFromIntegration(),
                'Run `.kanvas/new-app identity --name "' . $displayName . '" --bundle ' . $bundleId . '`.',
                $monetizationUrl !== null
                    ? 'Save the approved Monetization Plan as the app\'s `specs/monetization.md`, exactly as written: '
                        . '`curl -fsSL ' . $monetizationUrl . ' -o specs/monetization.md`. Link it from '
                        . '`specs/README.md`. It says how the app charges and what is free or paid; change nothing '
                        . 'in the app for it now, the tickets do that.'
                    : null,
                'Follow `specs/workflows/new-project-kickoff.spec.md` from "Re-theme" on.',
                self::APP_QA,
                self::landOnIntegration(),
            ]),
        ], fn (?string $line): bool => $line !== null));

        $steps = [
            new FactoryStep('Kickoff 1: create ' . $repository, $create, $builder),
            new FactoryStep('Kickoff 2: configure ' . $displayName, $configure, $builder),
        ];

        if ($briefUrl !== null && $planUrl !== null) {
            $steps[] = new FactoryStep(
                'Kickoff 3: design ' . $displayName . ' from its plan',
                self::design(
                    $repository,
                    $displayName,
                    $briefUrl,
                    $planUrl,
                    $designFiles
                ),
                FactoryProjectSettingEnum::designerFor($project) ?? $builder,
            );
        }

        return new self(
            $project,
            'Kickoff: ' . $displayName . ' (' . $repository . ')',
            'Create ' . $repository . ' from ' . $template . ' and give it its identity (' . $bundleId . ')'
                . ($planUrl !== null ? ', then design every ticket of its approved plan.' : '.'),
            $steps,
            'Kickoff: %(' . Str::escapeLike($repository) . ')',
        );
    }

    /**
     * The whole app designed once, the way a product designer works from a product definition: brand and
     * theme from the brief, and a mockup of every screen the plan's tickets build, filed by ticket. A
     * mockup only shows data its ticket's Kanvas query returns, so the build can always match it. Mockups
     * are HTML rendered by headless Chrome, so they need no design tool on the Mac.
     *
     * @param list<string> $designFiles
     */
    private static function design(
        string $repository,
        string $displayName,
        string $briefUrl,
        string $planUrl,
        array $designFiles
    ): string {
        return implode("\n", array_filter([
            'Repo: ' . $repository,
            'Branch: kickoff/design',
            FactoryEnvironmentEnum::DEV->taskLine(),
            '',
            'Kickoff 3: design ' . $displayName . ' ticket by ticket from its approved technical plan: the one design '
                . 'every ticket is built and checked against.',
            '- The approved technical plan, the contract: ' . $planUrl,
            '- The approved brief, for the product, its users and its positioning: ' . $briefUrl,
            $designFiles !== []
                ? "- Design files the person gave. They win over your own choices: match them, and design only what they do not cover:\n"
                    . implode("\n", array_map(fn (string $file): string => '  - ' . $file, $designFiles))
                : null,
            '',
            'Steps:',
            '1. Read `CLAUDE.md`, `specs/README.md`, `specs/design-system.spec.md` and `specs/workflows/foldable.spec.md`. '
                . self::startFromIntegration(),
            '2. Download and read the whole plan, the brief and every design file with `curl -fsSL`. Design exactly the '
                . 'screens the plan\'s tickets build, and nothing else: every screen a ticket names, every state it lists '
                . '(loading, empty, error, and whatever its acceptance criteria put on screen: consent, disclaimers, '
                . 'warnings, a confirmation before a step runs, export and delete). A screen shows only the data its '
                . 'ticket\'s Kanvas query or mutation returns, under the same field names: never a value the ticket '
                . 'cannot load. When the brief has something on screen that no ticket builds, or a ticket\'s screen would '
                . 'need data its query does not return, do not design around it: list it under "Plan gaps" in the README '
                . 'and in your reply.',
            '3. The brand, from the brief\'s product, users and positioning: the palette for light and dark, typography, '
                . 'the app icon and the splash. Set them in the app the way the design-system spec says (role tokens, raw '
                . 'colours only in the colours file), and write them down in `specs/design/brand.md` with the palette in '
                . '`specs/design/theme-colors.json`.',
            '4. The screens: one mockup per screen and state for iOS and one for Android (they are different designs), '
                . 'plus the wide and foldable layouts the foldable spec asks for, built only from components the template '
                . 'has or a ticket creates. Write each as a standalone HTML page in `specs/design/src/` using the brand\'s '
                . 'tokens and fonts, with realistic content of the shape its ticket\'s data has, never lorem ipsum, and the '
                . 'screen\'s English copy. Render each at phone size with headless Chrome: '
                . '`"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --headless --hide-scrollbars '
                . '--window-size=<width>,<height> --screenshot=<file>.png <file>.html`, into '
                . '`specs/design/{ios,android,foldables}/T<ticket>-<NN>-<screen>.png`. Open every PNG, look at it, and fix '
                . 'what is wrong before you go on.',
            '5. Write `specs/design/README.md` with one section per ticket that has screens, headed exactly '
                . '`## Ticket <number>: <short name>` in the plan\'s numbering. For each screen: its PNGs, its states, '
                . 'every piece of data it shows with the operation and field it comes from, and its copy in en and es. '
                . 'That section is what the ticket is built and checked against. End with "Plan gaps" (or "None"). Point '
                . '`specs/README.md` to it.',
            '6. ' . self::APP_QA,
            '7. ' . self::landOnIntegration(),
        ], fn (?string $line): bool => $line !== null));
    }

    /**
     * One ticket on one shared branch: the designer commits the design, the builder adds the logic on top
     * and ships the pull request. A ticket with nothing on screen skips the design step, which would
     * otherwise spend its run on simulator screenshots of nothing.
     */
    public static function ticket(
        Project $project,
        string $repository,
        int $number,
        string $shortName,
        string $ticket,
        bool $needsDesign = true,
        FactoryEnvironmentEnum $environment = FactoryEnvironmentEnum::DEV
    ): self {
        $repository = self::folder($repository);
        $shortName = self::required($shortName, 'ticket short name');
        $ticket = TaskDirectives::neutralize(self::required($ticket, 'ticket text'));

        if ($number <= 0) {
            throw new ValidationException('The ticket number must be the plan\'s ticket number, 1 or higher.');
        }

        self::assertNumberIsFree($project, $repository, $number, $shortName);

        $builder = self::builder($project);
        $designer = FactoryProjectSettingEnum::designerFor($project) ?? $builder;
        $slug = TaskDirectives::branchSlug($shortName);
        $branch = 'ticket/' . $number . ($slug !== '' ? '-' . $slug : '');
        $lines = 'Repo: ' . $repository . "\nBranch: " . $branch . "\n" . $environment->taskLine();
        $quoted = "\n\nTicket " . $number . ":\n" . $ticket;

        $mockups = self::mockupSection($number);

        $design = $lines . "\n\n"
            . self::READ_FIRST . ' ' . self::startFromIntegration() . ' Then design ticket ' . $number
            . ' in code: screens, components, theme tokens, the loading/empty/error states, en/es copy and '
            . 'accessibility. ' . self::LOOK_ONLY . ' When the app has ' . $mockups . ', that section is the design of '
            . 'this ticket: build its screens and states to match their mockups (layout, colours, type, spacing, '
            . 'copy), add nothing it does not show, and lay out every piece of data where the section says it comes '
            . 'from. Put your iOS and Android screenshots next to the mockups and fix every difference; reach a screen '
            . 'behind sign-in ' . self::ARGENT_LOGIN . ', and never ask a person for a login. If the ticket '
            . 'and its section disagree, the ticket text wins: build it and name the difference in your reply. '
            . self::handDesignOver($branch) . $quoted;

        $build = self::READ_FIRST . ' ' . self::startFromIntegration() . ' '
            . ($needsDesign
                ? self::takeDesignOver($branch) . ' Build the logic of ticket ' . $number . ' on top of that design: '
                    . 'interfaces, services, hooks, data wiring, and tests for hooks and utils. Do not redo the design. '
                    . 'When the app has ' . $mockups . ', wire each piece of data to the operation and field that '
                    . 'section names for it. Then '
                : 'Build ticket ' . $number . ': interfaces, services, hooks, data wiring, and tests for hooks and utils. '
                    . 'It has nothing on screen. Then ');

        $designCheck = $needsDesign
            ? ' When the app has ' . $mockups . ', the QA also compares each screen and state of this ticket, on both '
                . 'platforms, with its mockups there, filled with the real data: a difference is a finding like any '
                . 'other and is fixed before the work lands, unless only the backend can close it, which goes under '
                . '"Waiting on backend".'
            : '';

        $ship = $lines . "\n\n" . $build
            . self::APP_QA . $designCheck . ' Save ' . ($needsDesign ? 'iOS and Android screenshots' : 'the test output')
            . ' with the QA report: the release pull request shows them. ' . self::landOnIntegration()
            . ' ' . self::kanvasData('ticket', $project) . $quoted;

        $shipStep = new FactoryStep('Ticket ' . $number . ' logic and landing: ' . $shortName, $ship, $builder);

        return new self(
            $project,
            self::TICKET_TITLE . $number . ': ' . $shortName . ' (' . $repository . ')',
            ($needsDesign ? 'Design, then logic' : 'Logic') . ' on ' . $branch . ', landed on `' . self::INTEGRATION_BRANCH . '`.',
            $needsDesign
                ? [new FactoryStep('Ticket ' . $number . ' design: ' . $shortName, $design, $designer), $shipStep]
                : [$shipStep],
            self::TICKET_TITLE . $number . ': %(' . Str::escapeLike($repository) . ')',
        );
    }

    /**
     * A ticket's number names its section of the app's design README, so a number another ticket of the app
     * already has points the designer at that ticket's mockups: an improvement numbered 1 was sent to the
     * timeline screens of the app's first ticket. The same ticket started again keeps its number.
     */
    private static function assertNumberIsFree(
        Project $project,
        string $repository,
        int $number,
        string $shortName
    ): void {
        $tickets = Plan::query()
            ->fromApp($project->app)
            ->fromCompany($project->company)
            ->notDeleted()
            ->where('status', '!=', PlanStatusEnum::CANCELLED->value)
            ->where('title', 'like', self::TICKET_TITLE . '%: % (' . Str::escapeLike($repository) . ')')
            ->pluck('title');
        $numbered = static fn (string $title): ?int => preg_match('/^Ticket (\d+): /', $title, $m) === 1
            ? (int) $m[1]
            : null;
        $taken = $tickets->first(
            fn (string $title): bool => $numbered($title) === $number
                && TaskDirectives::branchSlug(Str::between($title, ': ', ' (' . $repository . ')'))
                    !== TaskDirectives::branchSlug($shortName)
        );

        if ($taken === null) {
            return;
        }

        throw new ValidationException(sprintf(
            'Ticket %d of %s is already "%s". A new ticket of this app takes the next free number: %d. Nothing was '
                . 'started: call again with that number.',
            $number,
            $repository,
            $taken,
            (int) $tickets->map($numbered)->filter()->max() + 1
        ));
    }

    /** Kickoff's design step writes this heading per ticket, in the plan's numbering. */
    private static function mockupSection(int $number): string
    {
        return 'the section `## Ticket ' . $number . ':` in `specs/design/README.md`';
    }

    /**
     * The stage's one pull request, from the integration branch itself into `develop`, opened only after the
     * unified app was tested as a whole: each ticket was tested alone, and what breaks when they meet (a
     * conflict resolved the wrong way, one feature overwriting another) only shows on the unified branch.
     */
    public static function release(
        Project $project,
        string $repository,
        ?string $notes = null,
        FactoryEnvironmentEnum $environment = FactoryEnvironmentEnum::DEV,
        ?string $costs = null
    ): self {
        $repository = self::folder($repository);
        $builder = self::builder($project);
        self::assertBoardIsDone($project);
        $date = now()->toDateString();
        $notes = Str::trimToNull($notes);
        $costs = Str::trimToNull($costs);
        $integration = self::INTEGRATION_BRANCH;

        $text = implode("\n", array_filter([
            'Repo: ' . $repository,
            'Branch: ' . $integration,
            $environment->taskLine(),
            '',
            'Release: test the unified app on `' . $integration . '` and open the one pull request of this stage, from '
                . '`' . $integration . '` into `develop`.',
            $notes !== null ? "The tickets of this stage, from the orchestrator:\n" . TaskDirectives::neutralize($notes) : null,
            $costs !== null
                ? "What this stage cost on the factory Mac, each ticket estimated and actual, counted by Kanvas:\n"
                    . TaskDirectives::neutralize($costs)
                : null,
            '',
            'Steps:',
            '1. Read `CLAUDE.md` and the specs on commits, pull requests and the changelog. Run `git fetch origin` and '
                . '`git merge origin/' . $integration . '` so the checkout has every landed ticket, then merge '
                . '`origin/develop` into it so the pull request has no conflict. If the branch has nothing `develop` '
                . 'lacks, reply that there is nothing to release and stop.',
            '2. Make sure no ticket\'s work was lost or overwritten when they were unified: every ticket branch of this '
                . 'stage (the ones listed above; without a list, the `origin/ticket/*` branches whose commits are in this '
                . 'history) is an ancestor of HEAD (`git merge-base --is-ancestor`); nothing is left of a conflict '
                . '(`git grep -nE "^(<<<<<<<|>>>>>>>)"`); and for each ticket, the files it changed still carry its work '
                . '(`git diff origin/<its branch> HEAD -- <its files>` shows only later, intended changes). Never merge '
                . 'a ticket branch that was not landed. Fix anything lost on this branch and commit it.',
            '3. ' . self::APP_QA . ' Here "your change" is the whole unified app: run the full app sweep '
                . '(`specs/qa/app-test.runbook.md`) and every ticket\'s own runbook together, checking that the '
                . 'features do not overlap or break each other (navigation, shared components, the data one feature '
                . 'writes and another reads). Fix what you find on this branch, commit, and test again.',
            '4. Add a changelog entry dated ' . $date . ' where the specs say (otherwise `CHANGELOG.md`, newest first): '
                . 'one line per ticket.',
            '5. A release is a finished app: every ticket\'s feature works end to end against the Kanvas the app points '
                . 'at, shown by Argent with real data (a record saved is then read back and listed). If any feature still '
                . 'waits on the backend (an API not deployed, a message type to create), the stage is not done: do not '
                . 'open a pull request or mark one ready, push `' . $integration . '`, and reply BLOCKED listing each gap '
                . 'and exactly what a person has to do; this step is sent back once they did it.',
            '6. Only when that Argent QA passed on both platforms, signed in, with every feature working: push `'
                . $integration . '` and open the pull request from it into `develop` following the app\'s specs: '
                . 'Conventional Commits from `CLAUDE.md`, `specs/workflows/pull-request.spec.md` and the PR Description '
                . 'Format of `specs/workflows/multi-app-pipeline.spec.md`. List every ticket with its QA report and '
                . 'screenshots and the unified QA report'
                . ($costs !== null ? ', and the cost table above as it is, under "Cost"' : '')
                . '. Wait for CI, fix what you broke, and mark it ready only when '
                . 'every check is green. A person merges it.',
            '7. Reply with the pull request link, its CI state, whether it is draft or ready, and the unified QA result.',
        ], fn (?string $line): bool => $line !== null));

        return new self(
            $project,
            self::RELEASE_TITLE . $repository . ' into develop (' . $date . ')',
            'The unified app on `' . $integration . '` tested as a whole, then one pull request from it into `develop`.',
            [new FactoryStep('Release ' . $date . ': test the unified app, pull request into develop', $text, $builder)],
            self::RELEASE_TITLE . Str::escapeLike($repository) . ' into develop (%',
        );
    }

    /**
     * A pull request the person asked for: they ask once the work is tested, so the app is never run here,
     * which the release does with Argent at the cost of a whole test run. The changelog is written from the
     * commits the pull request carries. Its push names the branch, never `HEAD:` the way a ticket lands,
     * because a landing tells the orchestrator to start the next ticket or the release.
     */
    public static function pullRequest(Project $project, string $repository, ?string $notes = null): self
    {
        $repository = self::folder($repository);
        $notes = Str::trimToNull($notes);
        $integration = self::INTEGRATION_BRANCH;
        $date = now()->toDateString();

        $text = implode("\n", array_filter([
            'Repo: ' . $repository,
            'Branch: ' . $integration,
            '',
            'Pull request: open one from `' . $integration . '` into `develop`, now, with its changelog. The person '
                . 'asks for it once the work is tested: do not run, build or test the app (no Argent, no simulator, '
                . 'no device).',
            $notes !== null ? "What the person said about it:\n" . TaskDirectives::neutralize($notes) : null,
            '',
            'Steps:',
            '1. Read `CLAUDE.md` and the specs on commits, pull requests and the changelog. Run `git fetch origin` and '
                . 'bring the checkout to `origin/' . $integration . '` (`git merge --ff-only origin/' . $integration
                . '`). If it has nothing `origin/develop` lacks, reply that there is nothing to open and stop.',
            '2. Write the changelog entry dated ' . $date . ' where the specs say (otherwise `CHANGELOG.md`, newest '
                . 'first) from the commits the pull request carries, `git log --no-merges origin/develop..HEAD`: '
                . 'grouped by their Conventional Commit type (features, fixes, the rest), one line each in words a '
                . 'person reads, and nothing those commits do not do. Leave out a commit that only touched the '
                . 'changelog. Commit the entry alone (`docs(changelog): ...`) and `git push origin ' . $integration
                . '`; change nothing else.',
            '3. If a pull request from `' . $integration . '` into `develop` is already open, open no other: its '
                . 'description gets the new entry, and you reply with its link.',
            '4. Otherwise open it with `gh pr create --base develop --head ' . $integration . '`, titled and described '
                . 'as the app\'s specs say (`specs/workflows/pull-request.spec.md`), with the changelog entry as its '
                . 'summary. If GitHub reports a conflict with `develop`, say so; do not resolve it.',
            '5. Reply with the pull request link, the changelog entry, and its CI state as GitHub shows it now, '
                . 'without waiting for CI. Never merge it: a person does.',
        ], fn (?string $line): bool => $line !== null));

        return new self(
            $project,
            self::PULL_REQUEST_TITLE . $repository . ' into develop (' . $date . ')',
            'A pull request from `' . $integration . '` into `develop`, with a changelog written from its commits.',
            [new FactoryStep(
                'Pull request ' . $date . ': ' . $integration . ' into develop',
                $text,
                self::builder($project)
            )],
            self::PULL_REQUEST_TITLE . Str::escapeLike($repository) . ' into develop (%',
        );
    }

    /**
     * A change to an app that no ticket of its plan covers: a bug the person found, something small to add, a
     * new look for a screen, code to reorganize. It is made on a branch of its own in the app's checkout, with
     * the QA a ticket runs, and lands, so "code it" never needs a ticket the plan does not have. A design change
     * is the designer's from start to finish; when it also needs logic (an endpoint, a service, a new sign-in
     * method), the builder adds only that logic on top of the designer's pushed branch. The builder never designs.
     */
    public static function change(
        Project $project,
        string $repository,
        string $shortName,
        string $request,
        FactoryEnvironmentEnum $environment = FactoryEnvironmentEnum::DEV,
        FactoryChangeKindEnum $kind = FactoryChangeKindEnum::FIX,
        bool $withLogic = false
    ): self {
        $repository = self::folder($repository);
        $shortName = self::required($shortName, $kind->noun() . ' short name');
        $request = TaskDirectives::neutralize(self::required($request, 'request'));
        $slug = TaskDirectives::branchSlug($shortName);

        if ($slug === '') {
            throw new ValidationException(
                'The ' . $kind->noun() . ' short name must name it in a few words, e.g. "reader agent id".'
            );
        }

        $branch = $kind->branchPrefix() . $slug;
        $title = $kind->title() . $shortName;
        $head = implode("\n", [
            'Repo: ' . $repository,
            'Branch: ' . $branch,
            $environment->taskLine(),
            '',
            'The person asked, in their words:',
            $request,
            '',
        ]);

        $designed = $kind->needsDesigner();
        $build = $head . "\n" . self::READ_FIRST . ' ' . self::startFromIntegration() . ' '
            . ($designed
                ? self::takeDesignOver($branch) . ' Then build the logic of the design change'
                : 'Then make the ' . $kind->noun())
            . ' they asked for, and only that: find where it lives in the code, change it, and add or update the '
            . 'tests that cover it. ' . $kind->builderBrief() . ' If what they asked is not possible as stated, say '
            . 'why and what you did instead. ' . self::APP_QA . ' Save the test output, and screenshots of every '
            . 'screen the change touches on both platforms, with the QA report. ' . self::landOnIntegration() . ' '
            . self::kanvasData('change', $project);
        $builderStep = new FactoryStep($title . ($designed ? ': logic' : ''), $build, self::builder($project));
        $designStep = new FactoryStep(
            $title . ($withLogic ? ': design' : ''),
            $head . "\n" . self::changeDesign($shortName, $branch, lands: ! $withLogic),
            FactoryProjectSettingEnum::designerFor($project) ?? self::builder($project),
        );

        return new self(
            $project,
            $title . ' (' . $repository . ')',
            'A ' . $kind->noun() . ' outside the plan\'s tickets, ' . match (true) {
                ! $designed => 'made and tested',
                ! $withLogic => 'designed, built and tested by the designer',
                default => 'designed by the designer, its logic built by the builder',
            } . ' on ' . $branch . ' and landed on `' . self::INTEGRATION_BRANCH . '`.',
            match (true) {
                ! $designed => [$builderStep],
                ! $withLogic => [$designStep],
                default => [$designStep, $builderStep],
            },
            $kind->title() . Str::escapeLike($shortName) . ' (' . Str::escapeLike($repository) . ')',
        );
    }

    /** The designer decides the direction itself: a question it asked would wait on a person mid-run. */
    private static function changeDesign(string $shortName, string $branch, bool $lands): string
    {
        return self::READ_FIRST . ' Also read `specs/design-system.spec.md`, `specs/workflows/foldable.spec.md` and '
            . 'everything in `specs/design/`. ' . self::startFromIntegration() . ' Then design what the person asked '
            . 'for and build it:' . "\n"
            . '1. Look at the screens the change touches as they are now, on iOS and Android, ' . self::ARGENT_LOGIN
            . '.' . "\n"
            . '2. Choose the direction yourself from the app\'s brand, its brief and what the person said, and stay '
            . 'within the design system unless they asked for a new look. Design files or a direction they gave win '
            . 'over your own choices. Decide, do not ask: say in your reply what you chose and why.' . "\n"
            . '3. One mockup per screen and state for iOS and one for Android (they are different designs), plus the '
            . 'wide and foldable layout the foldable spec asks for, as standalone HTML in `specs/design/src/` with the '
            . 'app\'s tokens, fonts and real-shaped content. Render each at phone size with headless Chrome: '
            . '`"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --headless --hide-scrollbars '
            . '--window-size=<width>,<height> --screenshot=<file>.png <file>.html` into '
            . '`specs/design/{ios,android,foldables}/`. Open every PNG and fix what is wrong.' . "\n"
            . '4. Add a section `## Change: ' . $shortName . '` to `specs/design/README.md`: per screen its PNGs, its '
            . 'states, the data it shows and where it comes from (only data the app already loads, unless the request '
            . 'adds some), and its copy in en and es, reusing the app\'s i18n keys where they fit.' . "\n"
            . '5. Build the design in code: screens, components, theme tokens, states, copy and accessibility, to '
            . 'match your mockups, without changing what the screens do. Put iOS and Android screenshots next to '
            . 'the mockups and fix every difference.'
            . ($lands ? '' : ' The logic the request needs (an endpoint, a service, data the app does not load yet, '
                . 'a new sign-in method) is the builder\'s, not yours: leave it, and list in your reply exactly what '
                . 'logic your design needs. ' . self::LOOK_ONLY) . "\n"
            . '6. ' . ($lands
                ? self::APP_QA . ' The QA also compares every screen and state the change touches, on both platforms, '
                    . 'with your mockups: a difference is a finding. Save iOS and Android screenshots with the QA '
                    . 'report. '
                    . self::landOnIntegration()
                : self::handDesignOver($branch) . ' The builder adds the logic, tests it and lands it.');
    }

    /** Each agent works in a folder of its own on the Mac, so a design reaches the builder only through origin. */
    private static function handDesignOver(string $branch): string
    {
        return 'Commit, then push this branch only, with `git push origin HEAD:' . $branch . '`: the builder works in '
            . 'another folder and gets your design from there. Never push to `' . self::INTEGRATION_BRANCH . '` or '
            . '`develop`, and open no pull request.';
    }

    private static function takeDesignOver(string $branch): string
    {
        return 'The designer pushed the design from another folder: run `git fetch origin` and `git merge origin/'
            . $branch . '` before anything else. If `origin/' . $branch . '` does not exist, reply BLOCKED saying the '
            . 'design was not handed over: you never design it yourself.';
    }

    /** The stage that finishes the app: every ticket landed, the whole app tested, one pull request. */
    public static function isRelease(string $planTitle): bool
    {
        return str_starts_with($planTitle, self::RELEASE_TITLE);
    }

    /**
     * A one-off job on an app's checkout outside the plan's tickets: run it, show it, check something on a
     * device, take screenshots. Nothing in Kanvas can reach the Mac, so "run the app" is a builder step like
     * any other. It changes nothing, so it runs on the integration branch, where the app's newest work is,
     * without landing anything, and its reply is the answer.
     */
    public static function task(
        Project $project,
        string $repository,
        string $request,
        FactoryEnvironmentEnum $environment,
        ?string $branch = null
    ): self {
        $repository = self::folder($repository);
        $request = TaskDirectives::neutralize(self::required($request, 'request'));
        $branch = Str::trimToNull((string) $branch);
        $onBase = $branch === null || self::isBaseBranch($branch);

        $text = implode("\n", [
            'Repo: ' . $repository,
            $onBase ? self::ON_INTEGRATION : 'Branch: ' . $branch,
            $environment->taskLine(),
            '',
            'The person asked, in their words:',
            $request,
            '',
            'Steps:',
            '1. ' . ($branch === null
                ? self::INTEGRATION_UP_TO_DATE
                : self::namedBranchStep($branch, backTo: self::INTEGRATION_BRANCH)),
            '2. ' . self::READ_FIRST . ' Then do what the person asked. To run the app use '
                . $environment->deviceCommand() . ' (iOS and Android, or `android` / `ios` in place of `app` for the '
                . 'platform they named) and leave it open; reach a '
                . 'screen behind sign-in ' . self::ARGENT_LOGIN . '. A '
                . 'Metro, simulator, emulator or adb problem is yours to fix with `.kanvas/device`, not to report.',
            '3. Change no code, commit nothing, push nothing and open no pull request. A command they asked for on '
                . 'the checkout is yours to run: reinstall dependencies from the lockfile as it is (`yarn install '
                . '--frozen-lockfile`, `pod install` in `ios/`, never `pod update`), clear Metro, Watchman or build '
                . 'caches, rebuild, run a script of the app. When one rewrites a tracked file (a lockfile), put it '
                . 'back with `git checkout -- <file>` and say so. If what they asked needs a change, say what and '
                . 'where, and stop there: changes go through a ticket or a fix.',
            '4. Reply with what you did and what you saw, a screenshot of each screen you were asked about on each '
                . 'platform, and every error, warning or crash, word for word.',
        ]);

        $summary = Str::limit((string) Str::of($request)->before("\n")->squish(), 60);

        return new self(
            $project,
            'Factory task (' . $repository . '): ' . $summary,
            'A one-off job on ' . $repository . ' on the factory machine. It changes nothing; its reply is the answer.',
            [new FactoryStep('On the factory Mac: ' . $summary, $text, self::builder($project))],
        );
    }

    /** A branch a person merges into or deploys from: a step that changes nothing only looks at it. */
    public static function isBaseBranch(string $branch): bool
    {
        return in_array(strtolower($branch), TaskDirectives::PROTECTED_BRANCHES, true);
    }

    /**
     * How a step that changes nothing gets onto the branch the person named. A base branch is only looked
     * at detached, then the checkout goes back to `$backTo`, or to the branch it was on when that is null.
     */
    public static function namedBranchStep(string $branch, ?string $backTo = null): string
    {
        if (! self::isBaseBranch($branch)) {
            return 'Work on `' . $branch . '` as it is on GitHub: run `git fetch origin` and bring this branch '
                . 'to `origin/' . $branch . '`. Never push.';
        }

        return 'Look at `' . $branch . '` as it is on GitHub: run `git fetch origin` and '
            . '`git switch --detach origin/' . $branch . '`. When you are done, '
            . ($backTo !== null
                ? '`git switch ' . $backTo . '` so the checkout is back where the app\'s work is.'
                : '`git switch -` so the checkout is back on the branch it was on.')
            . ' Never push.';
    }

    /**
     * What `factory/integration` holds, through the app's own `eas:ship:<env>:<platform>` script from its
     * package.json: built on EAS and sent to the stores. It changes no code: whatever stops it (a setting, a
     * credential) comes back as BLOCKED for a fix or a person. `.kanvas/ship app` checks every platform before
     * starting any, keeps the credentials out of the agent's hands and never waits on a prompt.
     */
    public static function upload(
        Project $project,
        string $repository,
        FactoryEnvironmentEnum $environment,
        FactoryUploadPlatformEnum $platform
    ): self {
        $repository = self::folder($repository);

        if ($environment === FactoryEnvironmentEnum::LOCAL) {
            throw new ValidationException('An upload goes to dev or prod, never local.');
        }

        $scripts = implode(' and ', array_map(
            fn (string $os): string => '`eas:ship:' . $environment->value . ':' . $os . '`',
            $platform === FactoryUploadPlatformEnum::BOTH ? ['ios', 'android'] : [$platform->value]
        ));
        $what = $environment->value . ' ' . $platform->label();

        $text = implode("\n", [
            'Repo: ' . $repository,
            self::ON_INTEGRATION,
            '',
            'Upload the app: its own ' . $scripts . ' script from package.json, which builds it on EAS and sends it '
                . 'to ' . $platform->stores() . '. The person chose ' . $what . '.',
            '',
            'Steps:',
            '1. ' . self::INTEGRATION_UP_TO_DATE,
            '2. ' . self::READ_FIRST . ' Where they cover EAS (what each script does, the checks before a build, '
                . 'the steps only a person can do), follow them, with one exception: here `eas` runs only through '
                . '`.kanvas/ship`. The person\'s answers above are their go-ahead for this run: ask for nothing more.',
            '3. Run the checks the app asks for before a build that need no Expo or store account (a type check, '
                . 'lint, a committed lockfile). One that fails stops here: reply BLOCKED with its output.',
            '4. Run `.kanvas/ship app ' . $environment->value . ' --platform ' . $platform->value . '`. It checks '
                . 'that the app can upload, then runs those scripts without a prompt. If it says NOT ready or a '
                . 'script did not start, stop: change no code and reply BLOCKED with its lines word for word. A '
                . 'setting in the app (a missing script, eas.json) is a fix for the orchestrator to start; a '
                . 'credential, a store account or the app\'s first build by hand is the person\'s: give them the '
                . 'exact command to run in their own terminal, or the page to open, as the app\'s specs name it.',
            '5. Never run `eas` or `yarn eas:*` yourself, and never print, copy or commit a credential. Change no '
                . 'code, commit nothing, push nothing.',
            '6. Wait for each build it started with `.kanvas/ship wait <build-id>`; each call waits up to 9 minutes, '
                . 'so run it again until the build is finished, errored or canceled.',
            '7. Reply with each build\'s link and how it ended, and that EAS sends a finished build to '
                . $platform->stores() . ', which is not a public release. A build that errored is BLOCKED: give '
                . 'EAS\'s error word for word.',
        ]);

        return new self(
            $project,
            self::UPLOAD_TITLE . $what . ' (' . $repository . ')',
            'The app\'s own ' . $scripts . ' script on `' . self::INTEGRATION_BRANCH . '`, through the factory\'s '
                . '`.kanvas/ship app`.',
            [new FactoryStep(self::UPLOAD_TITLE . $what, $text, self::builder($project))],
        );
    }

    /**
     * A release pull request says the stage is finished, so it never starts while the board says
     * otherwise. The release's own plan is left out: it is the one being started or sent back. So is a
     * cancelled plan: cancelling closes it, and its tasks keep whatever status they had when it was.
     */
    private static function assertBoardIsDone(Project $project): void
    {
        $open = Task::query()
            ->whereHas('plan', fn ($plan) => $plan
                ->where('project_id', $project->getId())
                ->notDeleted()
                ->where('status', '!=', PlanStatusEnum::CANCELLED->value)
                ->where('title', 'not like', self::RELEASE_TITLE . '%'))
            ->notDeleted()
            ->whereNotIn('status', TaskStatusEnum::completedStatusValues())
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'status', 'title']);

        if ($open->isEmpty()) {
            return;
        }

        throw new ValidationException(
            'The release cannot start: these tasks are not done, and a release pull request means every ticket is '
            . "done and the board is clean.\n"
            . $open->map(fn (Task $task): string => '- #' . $task->getId() . ' ' . $task->status . ': ' . $task->title)->implode("\n")
            . "\nFinish or close them first. A ticket waiting on the backend is finished once the backend landed and it "
            . 'was verified.'
        );
    }

    private static function startFromIntegration(): string
    {
        return 'Start from the integration branch: run `git fetch origin`; if `origin/' . self::INTEGRATION_BRANCH
            . '` exists, merge it into this branch, otherwise create it from `origin/develop` with `git push origin '
            . 'origin/develop:refs/heads/' . self::INTEGRATION_BRANCH . '`.';
    }

    /** The task's own steps move the integration branch, so the next stage can start when it finishes. */
    public static function landsOnIntegration(string $taskText): bool
    {
        return str_contains($taskText, self::LANDING_PUSH);
    }

    /** A fast-forward push of the ticket branch: no checkout, no pull request, no person in the loop. */
    private static function landOnIntegration(): string
    {
        return 'Land the work on the integration branch, not in a pull request: commit following the app\'s '
            . 'Conventional Commits, run `git fetch origin` and merge `origin/' . self::INTEGRATION_BRANCH . '` into '
            . 'this branch again (another ticket may have landed), fix any conflict, re-run the app\'s type check, lint '
            . 'and unit tests, then push this branch and move the integration branch to it with `'
            . self::LANDING_PUSH . '`. If that push is rejected, fetch, merge and push again. Never push '
            . 'to `develop` and never open a pull request: the stage ends with one release pull request into '
            . '`develop`. Reply with the commit now at the tip of `' . self::INTEGRATION_BRANCH . '`, the checks you '
            . 'ran and the QA report.';
    }

    /**
     * What the app keeps lives in Kanvas, and what Kanvas lacks is a person's to add, never the builder's. How the
     * app sells is said on every logic step: once chosen, so a purchase is never wired through the other library;
     * before, so work that needs one waits for the person's choice instead of the builder making it for good.
     */
    private static function kanvasData(string $work, Project $project): string
    {
        $billing = FactoryProjectSettingEnum::billingFor($project);

        return ($billing?->builderBrief() ?? FactoryBillingEnum::notChosenBrief()) . ' '
            . 'The data comes from Kanvas, never hard-coded or dummy data: a new kind of thing the app keeps is a '
            . 'Kanvas message with its own message type (createMessage, the messages query, attachFileToMessage, '
            . 'tags), a single value is a custom field. Never change kanvas-ecosystem-api yourself. When the Kanvas '
            . 'the app points at lacks something the ' . $work . ' needs (an API change not deployed yet, a message '
            . 'type an admin has to create), that is a backend gap: build everything else, keep the screen in its '
            . 'unavailable state and land the work so nothing is lost, but the ' . $work . ' is NOT done. Start your '
            . 'reply with "BLOCKED — waiting on backend", then name each gap and exactly what a person has to do '
            . 'about it: the ' . $work . ' stays blocked on the board until the backend landed and the feature was '
            . 'verified, and no release starts before then.';
    }

    private static function builder(Project $project): Agent
    {
        return FactoryProjectSettingEnum::builderFor($project) ?? throw new ValidationException(
            'This project has no factory builder: set `' . FactoryProjectSettingEnum::BUILDER_AGENT->value
            . '` to an agent that works on the factory machine, on the company (every app\'s project uses it) '
            . 'or on this project.'
        );
    }

    /** A checkout folder on the Mac, which is also the GitHub repository name. */
    private static function folder(string $repository): string
    {
        $repository = (string) Str::trimToNull($repository);

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $repository) !== 1) {
            throw new ValidationException('"' . $repository . '" is not a repository name: use letters, digits, ".", "_" and "-".');
        }

        return $repository;
    }

    private static function bundleId(string $bundleId): string
    {
        $bundleId = (string) Str::trimToNull($bundleId);

        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', $bundleId) !== 1) {
            throw new ValidationException('"' . $bundleId . '" is not a bundle id: use reverse-DNS, for example com.company.app.');
        }

        return $bundleId;
    }

    /** Fetched by the agent on the Mac, never by this server, so this only keeps the task text honest. */
    private static function url(string $url, string $label): string
    {
        $url = (string) Str::trimToNull($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array($scheme, ['http', 'https'], true)) {
            throw new ValidationException('"' . $url . '" is not a link to the ' . $label . ': give its http(s) URL, as list_task_files shows it.');
        }

        return $url;
    }

    /**
     * @param list<?string> $steps a null step is left out and the rest keep counting
     */
    private static function numbered(array $steps): string
    {
        $steps = array_values(array_filter($steps, fn (?string $step): bool => $step !== null));

        return implode("\n", array_map(
            fn (int $index, string $step): string => ($index + 1) . '. ' . $step,
            array_keys($steps),
            $steps
        ));
    }

    private static function required(string $value, string $label): string
    {
        return Str::trimToNull($value) ?? throw new ValidationException('The ' . $label . ' is required.');
    }
}
