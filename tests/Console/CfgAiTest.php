<?php

declare(strict_types=1);

namespace Flytachi\Winter\Kernel\Tests\Console;

use PHPUnit\Framework\TestCase;

/**
 * `call cfg ai` and a new project's setup (`call cfg init`, run by `composer create-project`),
 * against a real project in a child process with no terminal. Composer is a script of the test (`COMPOSER_BINARY`):
 * it "installs" flytachi/winter-ai the way Composer leaves it, or fails — no network.
 */
final class CfgAiTest extends TestCase
{
    private string $project = '';

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/wk_cfgai_' . getmypid() . '_' . bin2hex(random_bytes(4));
        mkdir($this->project, 0777, true);
        file_put_contents($this->project . '/composer.json', json_encode([
            'name' => 'flytachi/winter',
            'autoload' => ['psr-4' => ['Main\\' => 'main/', 'Module\\' => 'module/']],
            'scripts' => ['post-create-project-cmd' => ['@php call cfg init']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents($this->project . '/bootstrap.php', sprintf(<<<'PHP'
            <?php
            require %s;

            #[\Flytachi\Winter\Kernel\App\Attribute\EnableHttp]
            final class CfgAiApplication extends \Flytachi\Winter\Kernel\WinterApplication
            {
            }

            CfgAiApplication::run($argv);
            PHP, var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true)));
        // Composer as the test plays it: exit 0 and the package in vendor/, or a failure.
        file_put_contents($this->project . '/composer-ok', <<<'SH'
            #!/bin/sh
            mkdir -p vendor/flytachi/winter-ai vendor/composer
            echo '# index' > vendor/flytachi/winter-ai/INDEX.md
            echo '{"packages":[{"name":"flytachi/winter-ai","pretty_version":"v1.0.0"}]}' > vendor/composer/installed.json
            echo "$@" > composer-args
            SH);
        file_put_contents($this->project . '/composer-fail', <<<'SH'
            #!/bin/sh
            echo 'Your requirements could not be resolved to an installable set of packages.'
            exit 2
            SH);
        chmod($this->project . '/composer-ok', 0755);
        chmod($this->project . '/composer-fail', 0755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->project));
    }

    /** @return array{int, string} */
    private function call(array $env, string ...$arguments): array
    {
        $environment = getenv();
        unset(
            $environment['WINTER_AI'],
            $environment['WINTER_DOCKER'],
            $environment['COMPOSER_BINARY'],
            $environment['COMPOSER_NO_INTERACTION'],
        );
        $process = proc_open(
            [PHP_BINARY, $this->project . '/bootstrap.php', 'cfg', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->project,
            $env + $environment,
        );
        fclose($pipes[0]);     // no terminal: nobody to ask
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) preg_replace('/\e\[[0-9;]*m/', '', (string) $output)];
    }

    private function installed(): void
    {
        mkdir($this->project . '/vendor/flytachi/winter-ai', 0777, true);
        mkdir($this->project . '/vendor/composer', 0777, true);
        file_put_contents($this->project . '/vendor/flytachi/winter-ai/INDEX.md', "# index\n");
        file_put_contents(
            $this->project . '/vendor/composer/installed.json',
            '{"packages":[{"name":"flytachi/winter-ai","pretty_version":"v1.0.0"}]}',
        );
    }

    private static function badge(string $what, string $badge): string
    {
        return '#' . preg_quote($what, '#') . ' \.+ \[' . preg_quote($badge, '#') . '\]#';
    }

    public function test_with_the_package_it_writes_agents_md_and_claude_md(): void
    {
        $this->installed();

        [$code, $output] = $this->call([], 'ai');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('flytachi/winter-ai', 'v1.0.0'), $output);
        self::assertMatchesRegularExpression(self::badge('AGENTS.md', 'WRITTEN'), $output);
        self::assertMatchesRegularExpression(self::badge('CLAUDE.md', 'WRITTEN'), $output);
        $agents = (string) file_get_contents($this->project . '/AGENTS.md');
        self::assertStringStartsWith("# AGENTS.md\n\n@vendor/flytachi/winter-ai/INDEX.md\n\nBefore any task, read", $agents);
        self::assertStringContainsString('- Namespaces: `Main\` → `main/`, `Module\` → `module/` (`composer.json`).', $agents);
        self::assertStringContainsString('- Entry point: `bootstrap.php`', $agents);
        self::assertSame("@AGENTS.md\n", file_get_contents($this->project . '/CLAUDE.md'));

        // Again: nothing to do.
        [$code, $output] = $this->call([], 'ai');
        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('AGENTS.md', 'CONNECTED'), $output);
        self::assertMatchesRegularExpression(self::badge('CLAUDE.md', 'CONNECTED'), $output);
        self::assertSame($agents, file_get_contents($this->project . '/AGENTS.md'));
    }

    public function test_files_of_the_developers_own_are_kept_and_the_lines_to_add_shown(): void
    {
        $this->installed();
        file_put_contents($this->project . '/AGENTS.md', "# My rules\n");
        file_put_contents($this->project . '/CLAUDE.md', "# Claude\n");

        [$code, $output] = $this->call([], 'ai');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('AGENTS.md', 'KEPT — your own'), $output);
        self::assertStringContainsString('@vendor/flytachi/winter-ai/INDEX.md', $output);
        self::assertMatchesRegularExpression(self::badge('CLAUDE.md', 'KEPT — your own'), $output);
        self::assertStringContainsString('so Claude Code reads AGENTS.md: @AGENTS.md', $output);
        self::assertSame("# My rules\n", file_get_contents($this->project . '/AGENTS.md'));
        self::assertSame("# Claude\n", file_get_contents($this->project . '/CLAUDE.md'));
    }

    public function test_a_claude_md_linked_to_agents_md_reads_it(): void
    {
        $this->installed();
        $this->call([], 'ai');
        unlink($this->project . '/CLAUDE.md');
        symlink('AGENTS.md', $this->project . '/CLAUDE.md');

        [, $output] = $this->call([], 'ai');

        self::assertMatchesRegularExpression(self::badge('CLAUDE.md', 'CONNECTED'), $output);
    }

    public function test_without_the_package_and_a_terminal_it_says_what_to_run_and_ends_with_one(): void
    {
        [$code, $output] = $this->call([], 'ai');

        self::assertSame(1, $code, $output);
        self::assertStringContainsString('flytachi/winter-ai is not installed', $output);
        self::assertStringContainsString('composer require --dev flytachi/winter-ai — then call cfg ai again.', $output);
        self::assertMatchesRegularExpression(self::badge('AGENTS.md', 'NOT WRITTEN'), $output);
        self::assertFileDoesNotExist($this->project . '/AGENTS.md');
    }

    public function test_winter_ai_1_installs_it_through_composer(): void
    {
        [$code, $output] = $this->call(['WINTER_AI' => '1', 'COMPOSER_BINARY' => $this->project . '/composer-ok'], 'ai');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('composer require --dev flytachi/winter-ai', 'INSTALLED v1.0.0'), $output);
        self::assertStringStartsWith('require --dev flytachi/winter-ai --no-interaction', (string) file_get_contents($this->project . '/composer-args'));
        self::assertFileExists($this->project . '/AGENTS.md');
    }

    public function test_a_composer_that_fails_is_said_and_nothing_is_written(): void
    {
        [$code, $output] = $this->call(['WINTER_AI' => '1', 'COMPOSER_BINARY' => $this->project . '/composer-fail'], 'ai');

        self::assertSame(1, $code, $output);
        self::assertMatchesRegularExpression(self::badge('composer require --dev flytachi/winter-ai', 'FAILED'), $output);
        self::assertStringContainsString('could not be resolved', $output);
        self::assertFileDoesNotExist($this->project . '/AGENTS.md');
    }

    public function test_dry_writes_and_installs_nothing(): void
    {
        [$code, $output] = $this->call(['WINTER_AI' => '1', 'COMPOSER_BINARY' => $this->project . '/composer-ok'], 'ai', '--dry');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('composer require --dev flytachi/winter-ai', 'DRY — would install'), $output);
        self::assertMatchesRegularExpression(self::badge('AGENTS.md', 'DRY — would write'), $output);
        self::assertMatchesRegularExpression(self::badge('CLAUDE.md', 'DRY — would write'), $output);
        self::assertFileDoesNotExist($this->project . '/composer-args');
        self::assertFileDoesNotExist($this->project . '/AGENTS.md');
    }

    public function test_a_new_project_without_a_terminal_asks_nothing_and_says_what_is_left(): void
    {
        [$code, $output] = $this->call([], 'init');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('composer.json', 'PROJECT ' . basename($this->project)), $output);
        self::assertMatchesRegularExpression(self::badge('.env', 'CREATED'), $output);
        self::assertMatchesRegularExpression(self::badge('WINTER_KEY', 'GENERATED'), $output);
        self::assertStringContainsString('Later, if you want them: call cfg docker · call cfg ai', $output);
        self::assertStringContainsString('Start it: ./call run dev', $output);
        self::assertFileDoesNotExist($this->project . '/Dockerfile');
        $composer = json_decode((string) file_get_contents($this->project . '/composer.json'), true);
        self::assertSame('project/' . basename($this->project), $composer['name']);
        self::assertArrayNotHasKey('scripts', $composer);
        self::assertStringNotContainsString('Old key', $output, 'a new project has no old key');
        self::assertFileDoesNotExist($this->project . '/AGENTS.md');
        // The key is in .env, not on the screen.
        preg_match('/^WINTER_KEY=(\w+)$/m', (string) file_get_contents($this->project . '/.env'), $key);
        self::assertStringNotContainsString($key[1], $output);
    }

    public function test_a_new_project_with_winter_docker_1_and_winter_ai_1_gets_both(): void
    {
        [$code, $output] = $this->call(
            ['WINTER_DOCKER' => '1', 'WINTER_AI' => '1', 'COMPOSER_BINARY' => $this->project . '/composer-ok'],
            'init',
        );

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('Dockerfile', 'CREATED'), $output);
        self::assertFileExists($this->project . '/docker-compose.yml');
        self::assertStringNotContainsString('Later, if you want them', $output);
        self::assertMatchesRegularExpression(self::badge('composer require --dev flytachi/winter-ai', 'INSTALLED v1.0.0'), $output);
        self::assertMatchesRegularExpression(self::badge('AGENTS.md', 'WRITTEN'), $output);
        self::assertFileExists($this->project . '/CLAUDE.md');
    }

    public function test_a_new_project_whose_composer_fails_is_still_created(): void
    {
        [$code, $output] = $this->call(['WINTER_AI' => '1', 'COMPOSER_BINARY' => $this->project . '/composer-fail'], 'init');

        self::assertSame(0, $code, 'the AI step is optional — the project is there: ' . $output);
        self::assertMatchesRegularExpression(self::badge('composer require --dev flytachi/winter-ai', 'FAILED'), $output);
        self::assertStringContainsString('Later, if you want them: call cfg docker · call cfg ai', $output);
        self::assertFileExists($this->project . '/.env');
    }

    public function test_run_in_a_project_of_its_own_it_keeps_the_name_and_the_key(): void
    {
        $composer = json_decode((string) file_get_contents($this->project . '/composer.json'), true);
        $composer['name'] = 'acme/shop';
        file_put_contents($this->project . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $before = (string) file_get_contents($this->project . '/composer.json');
        file_put_contents($this->project . '/.env', "DEBUG=true\nWINTER_KEY=abc123\n");

        [$code, $output] = $this->call([], 'init');

        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression(self::badge('composer.json', 'KEPT'), $output);
        self::assertMatchesRegularExpression(self::badge('WINTER_KEY', 'KEPT'), $output);
        self::assertSame($before, file_get_contents($this->project . '/composer.json'));
        self::assertSame("DEBUG=true\nWINTER_KEY=abc123\n", file_get_contents($this->project . '/.env'));
    }
}
