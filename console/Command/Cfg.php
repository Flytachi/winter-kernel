<?php

declare(strict_types=1);

namespace Flytachi\Winter\Console\Command;

use Flytachi\Winter\Console\Inc\Cmd;
use Flytachi\Winter\Kernel\Kernel;

final class Cfg extends Cmd
{
    public static string $title = "manage project configuration, environment and keys";
    private string $templatePath;

    public function handle(): void
    {
        self::printTitle("Config", 34);
        $this->templatePath = dirname(__DIR__) . '/Template';

        if (count($this->args['arguments']) > 1) {
            $this->resolution();
        } else {
            self::help();
        }

        self::printTitle("Config", 34);
    }

    private function resolution(): void
    {
        if (array_key_exists(1, $this->args['arguments'])) {
            switch ($this->args['arguments'][1]) {
                case 'init':
                    $this->initArg();
                    break;
                case 'key':
                    $this->keyArg();
                    break;
                case 'env':
                    $this->envArg();
                    break;
                case 'docker':
                    $this->dockerArg();
                    break;
                case 'completion':
                    $this->completionArg();
                    break;
                case 'ai':
                    $this->aiArg();
                    break;
                default:
                    self::printWarning("Unknown argument '{$this->args['arguments'][1]}'");
                    self::printInfo("Run 'call cfg --help' to see available commands.");
                    break;
            }
        }
    }

    /**
     * A new project's setup — `composer create-project flytachi/winter` runs it: the project
     * named after its folder, `.env`, `WINTER_KEY`, then two questions, a no by default:
     * the Docker files, the guides for AI assistants. Without a terminal nothing is asked
     * (WINTER_DOCKER=1 / WINTER_AI=1 say yes ahead). Not listed: it is the installer's.
     *
     * Run again, or in a project made otherwise, it changes nothing that is there: the
     * name only while it is the skeleton's, the key only while there is none.
     */
    private function initArg(): void
    {
        $filePath = Kernel::$pathRoot . '/composer.json';
        $projectData = is_readable($filePath) ? json_decode((string) file_get_contents($filePath), true) : null;
        if (is_array($projectData) && ($projectData['name'] ?? null) === 'flytachi/winter') {
            $folder = basename(Kernel::$pathRoot);
            $projectData['name'] = 'project/' . $folder;
            if (isset($projectData['description'])) {
                $projectData['description'] = 'My Project ' . $folder;
            }
            unset($projectData['keywords'], $projectData['scripts']);
            if (isset($projectData['authors'])) {
                $projectData['authors'] = [];
            }
            $json = json_encode($projectData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            file_put_contents($filePath, $json . PHP_EOL);
            self::printBadge('composer.json', 'PROJECT ' . $folder, 34, 32);
        } elseif (is_array($projectData)) {
            self::printBadge('composer.json', 'KEPT', 34, 33);
        }

        $this->envCreate();
        $hasKey = is_file(Kernel::$pathEnv)
            && preg_match('/^WINTER_KEY=\S+/m', (string) file_get_contents(Kernel::$pathEnv));
        if ($hasKey) {
            self::printBadge('WINTER_KEY', 'KEPT', 34, 33);
        } else {
            $this->keyGenerate(brief: true);
        }

        $later = [];
        if (self::decide('WINTER_DOCKER', 'Generate Docker files (Dockerfile, docker-compose.yml)?', false)) {
            $this->dockerFiles(force: false);
        } else {
            $later[] = 'call cfg docker';
        }
        if (self::decide('WINTER_AI', 'Add guides for AI assistants (Claude Code, Codex, Cursor)?', false)) {
            if (!$this->connectAi(dry: false, onInit: true)) {
                $later[] = 'call cfg ai';
            }
        } else {
            $later[] = 'call cfg ai';
        }
        if ($later !== []) {
            self::printInfo('Later, if you want them: ' . implode(' · ', $later));
        }
        self::printInfo('Start it: ./call run dev');
    }

    private function keyArg(): void
    {
        if (in_array('g', $this->args['flags'])) {
            $this->keyGenerate();
        }
        if (in_array('s', $this->args['flags'])) {
            $this->keyShow();
        }
    }

    /**
     * @param bool $brief One line, no key printed — a new project's setup: it has no old key,
     *     and the new one is in .env.
     */
    private function keyGenerate(bool $brief = false): void
    {
        $envPath = Kernel::$pathEnv;
        if (!file_exists($envPath)) {
            self::printWarning('.env file not found. Run: call cfg env -i');
            return;
        }

        $newKey  = bin2hex(random_bytes(32));
        $content = file_get_contents($envPath);

        if (preg_match('/^WINTER_KEY=(.*)$/m', $content, $match)) {
            $oldKey  = $match[1];
            $content = preg_replace('/^WINTER_KEY=.*$/m', 'WINTER_KEY=' . $newKey, $content);
            if (!$brief) {
                self::printKeyValue('Old key', $oldKey ?: '(empty)', 10, 34, 90);
            }
        } else {
            $content .= PHP_EOL . 'WINTER_KEY=' . $newKey;
        }

        file_put_contents($envPath, $content);
        if ($brief) {
            self::printBadge('WINTER_KEY', 'GENERATED', 34, 32);
            return;
        }
        self::printSuccess('WINTER_KEY generated and saved to .env');
        self::printKeyValue('New key', $newKey, 10, 34, 32);
    }

    private function keyShow(): void
    {
        $key = env('WINTER_KEY', '');
        self::printLabel('WINTER_KEY', 34);
        if ($key) {
            self::printKeyValue('Key', $key, 6, 34, 36);
        } else {
            self::printWarning('WINTER_KEY is not set.');
            self::printInfo("Generate one with: call cfg key -g");
        }
        self::printLabel('WINTER_KEY', 34);
    }

    private function envArg(): void
    {
        if (in_array('i', $this->args['flags'])) {
            $this->envCreate();
        }
        if (in_array('s', $this->args['flags'])) {
            $this->envShow();
        }
    }

    private function envCreate(): void
    {
        if (!file_exists(Kernel::$pathEnv)) {
            if (copy($this->templatePath . '/Build/env', Kernel::$pathEnv)) {
                self::printBadge('.env', 'CREATED', 34, 32);
            } else {
                self::printBadge('.env', 'FAILED', 34, 31);
            }
        } else {
            self::printBadge('.env', 'EXISTS', 34, 33);
        }

        $this->phpstormMetta();
    }

    private function phpstormMetta(): void
    {
        try {
            if (is_dir(Kernel::$pathRoot . '/vendor')) {
                $metaPath = Kernel::$pathRoot . '/vendor/.phpstorm.meta';
                if (!is_dir($metaPath)) {
                    mkdir($metaPath, 0777, true);
                }
                $metaPath = $metaPath . '/.phpstorm.meta.php';
                if (!file_exists($metaPath)) {
                    copy(
                        $this->templatePath . '/Build/phpstormMeta',
                        $metaPath
                    );
                }
            }
        } catch (\Throwable) {
        }
    }

    private function envShow(): void
    {
        if (in_array('file', $this->args['options'])) {
            if (is_file(Kernel::$pathEnv)) {
                self::printLabel(Kernel::$pathEnv, 34);
                self::printSplit(file_get_contents(Kernel::$pathEnv), 34);
                self::printLabel(Kernel::$pathEnv, 34);
            } else {
                self::printWarning("File '" . Kernel::$pathEnv . "' does not exist.");
                self::printInfo("Create it with: call cfg env -i");
            }
        } else {
            self::printLabel('ENVIRONMENT', 34);
            foreach ($_ENV as $key => $value) {
                self::printKeyValue($key, $value, 28, 34, 36);
            }
            self::printLabel('ENVIRONMENT', 34);
        }
    }

    // --- AI assistants ---

    private const string AI_PACKAGE = 'flytachi/winter-ai';
    private const string AI_INDEX = 'vendor/flytachi/winter-ai/INDEX.md';

    /** `call cfg ai [--dry]` — connects the project to the guides of flytachi/winter-ai. */
    private function aiArg(): void
    {
        if (!$this->connectAi(isset($this->args['options']['dry']), onInit: false)) {
            self::printTitle("Config", 34);
            exit(1);
        }
    }

    /**
     * Makes Claude Code, Codex and Cursor read the guides of flytachi/winter-ai: the package
     * (installed after a yes), AGENTS.md — which makes them read its INDEX.md — and
     * CLAUDE.md, importing AGENTS.md. A file of the developer's own is never overwritten:
     * the lines to add are shown instead.
     *
     * @param bool $onInit A new project's setup ({@see initArg()}): its question was asked
     *     already, and a yes brought it here — the package is installed without another.
     * @return bool false: the guides are not connected, and the reason was said.
     */
    private function connectAi(bool $dry, bool $onInit): bool
    {
        $root = Kernel::$pathRoot;
        if (!$onInit) {
            self::printLabel('AI assistants', 34);
        }
        if (is_file($root . '/' . self::AI_INDEX)) {
            if (!$onInit) {
                self::printBadge(self::AI_PACKAGE, self::installedVersion(self::AI_PACKAGE) ?? 'installed', 34, 32);
            }
        } else {
            // On a new project's setup the question was asked already: a yes brought us here.
            if (!$onInit) {
                self::printWarning(self::AI_PACKAGE . ' is not installed: the guides AGENTS.md points at would be '
                    . 'missing.');
                $choice = self::decide('WINTER_AI', 'Install it now — composer require --dev ' . self::AI_PACKAGE
                    . '?', true);
                if ($choice !== true) {
                    self::printInfo('composer require --dev ' . self::AI_PACKAGE . ' — then call cfg ai again.');
                    self::printBadge('AGENTS.md', 'NOT WRITTEN', 34, 31);
                    return false;
                }
            }
            $label = 'composer require --dev ' . self::AI_PACKAGE;
            if ($dry) {
                self::printBadge($label, 'DRY — would install', 34, 33);
            } else {
                // The line first, its badge once Composer is done: seconds pass in between.
                echo "\033[34m" . str_pad(" |\t {$label} ", 65, '.') . " \033[0m";
                $failure = self::composerRequireDev(self::AI_PACKAGE);
                if ($failure !== null) {
                    echo "\033[31m[FAILED]\033[0m\n";
                    self::printSplit($failure, 31);
                    return false;
                }
                echo "\033[32m[INSTALLED " . (self::installedVersion(self::AI_PACKAGE) ?? '') . "]\033[0m\n";
            }
        }

        $wrote = false;
        $agents = $root . '/AGENTS.md';
        if (!is_file($agents)) {
            if ($dry) {
                self::printBadge('AGENTS.md', 'DRY — would write', 34, 33);
            } else {
                file_put_contents($agents, self::agentsFile($root));
                self::printBadge('AGENTS.md', 'WRITTEN', 34, 32);
                $wrote = true;
            }
        } elseif (str_contains((string) file_get_contents($agents), 'winter-ai/INDEX.md')) {
            self::printBadge('AGENTS.md', 'CONNECTED', 34, 32);
        } else {
            self::printBadge('AGENTS.md', 'KEPT — your own', 34, 33);
            self::printInfo('Add these lines at its top, so it reads the guides:');
            self::printSplit("  @" . self::AI_INDEX . "\n  Before any task, read `" . self::AI_INDEX
                . '` and every guide it marks as required.', 36);
        }

        $claude = $root . '/CLAUDE.md';
        if (!file_exists($claude) && !is_link($claude)) {
            if ($dry) {
                self::printBadge('CLAUDE.md', 'DRY — would write', 34, 33);
            } else {
                file_put_contents($claude, "@AGENTS.md\n");
                self::printBadge('CLAUDE.md', 'WRITTEN', 34, 32);
                $wrote = true;
            }
        } elseif (self::claudeReadsAgents($claude)) {
            self::printBadge('CLAUDE.md', 'CONNECTED', 34, 32);
        } else {
            self::printBadge('CLAUDE.md', 'KEPT — your own', 34, 33);
            self::printInfo('Add this line at its top, so Claude Code reads AGENTS.md: @AGENTS.md');
        }

        if ($wrote && !$onInit) {
            self::printInfo('Claude Code, Codex and Cursor now read ' . self::AI_INDEX . ' before any task.');
            self::printInfo('Add what is particular to this project under "This project" in AGENTS.md.');
        }
        return true;
    }

    /** The project's AGENTS.md: the guides' index first, then what is the project's own. */
    private static function agentsFile(string $root): string
    {
        $composer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
        $psr4 = is_array($composer) ? (array) ($composer['autoload']['psr-4'] ?? []) : [];
        $namespaces = [];
        foreach ($psr4 as $ns => $dir) {
            $namespaces[] = '`' . $ns . '` → `' . rtrim((string) (is_array($dir) ? $dir[0] : $dir), '/') . '/`';
        }
        $project = [];
        if ($namespaces !== []) {
            $project[] = '- ' . (count($namespaces) === 1 ? 'Namespace' : 'Namespaces') . ': '
                . implode(', ', $namespaces) . ' (`composer.json`).';
        }
        if (is_file($root . '/bootstrap.php')) {
            $project[] = '- Entry point: `bootstrap.php` — only extend it, never rewrite it.';
        }
        $project[] = '- Console: `./call` (`./call help` — the list of commands).';

        return "# AGENTS.md\n\n@" . self::AI_INDEX . "\n\n" . wordwrap(self::readIndexLine(), 90) . "\n\n"
            . "## This project\n\n" . implode("\n", $project) . "\n";
    }

    private static function readIndexLine(): string
    {
        return 'Before any task, read `' . self::AI_INDEX . '` and every guide it marks as required. '
            . 'It says how this framework is used here and which rules always hold.';
    }

    /** CLAUDE.md that leads Claude Code to AGENTS.md: a link to it, or an import of it. */
    private static function claudeReadsAgents(string $claude): bool
    {
        if (is_link($claude) && basename((string) readlink($claude)) === 'AGENTS.md') {
            return true;
        }
        $text = (string) @file_get_contents($claude);
        return str_contains($text, '@AGENTS.md') || str_contains($text, 'winter-ai/INDEX.md');
    }

    /** A person at a terminal, and Composer not told to stay quiet. */
    private static function interactive(): bool
    {
        $quiet = getenv('COMPOSER_NO_INTERACTION');
        return defined('STDIN') && stream_isatty(STDIN) && !in_array($quiet, ['1', 'true', 'yes'], true);
    }

    /**
     * A yes or a no: an environment variable says it ahead (`1` / `0`), a terminal is asked,
     * nobody to ask — null.
     */
    private static function decide(string $env, string $question, bool $default): ?bool
    {
        $said = match (strtolower((string) getenv($env))) {
            '1', 'yes', 'true' => true,
            '0', 'no', 'false' => false,
            default => null,
        };
        if ($said !== null) {
            return $said;
        }
        return self::interactive() ? self::ask($question, $default) : null;
    }

    /** `[Y/n]` or `[y/N]` — the capital is what an empty answer (Enter) means. */
    private static function ask(string $question, bool $default): bool
    {
        echo "\033[36m" . "  {$question} " . ($default ? '[Y/n]' : '[y/N]') . " \033[0m";
        $answer = strtolower(trim((string) fgets(STDIN)));
        return $answer === '' ? $default : in_array($answer, ['y', 'yes'], true);
    }

    /**
     * `composer require --dev <package>` in the project — the Composer that runs this
     * script when there is one (`create-project`), otherwise the project's composer.phar or
     * the one on the PATH.
     *
     * @return string|null What Composer said when it failed; null on success.
     */
    private static function composerRequireDev(string $package): ?string
    {
        $root = Kernel::$pathRoot;
        $phar = $root . '/composer.phar';
        $binary = getenv('COMPOSER_BINARY') ?: (is_file($phar) ? $phar : 'composer');
        $command = str_ends_with($binary, '.phar') ? [PHP_BINARY, $binary] : [$binary];
        array_push($command, 'require', '--dev', $package, '--no-interaction', '--no-progress');
        $command[] = '--working-dir=' . $root;
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return "Composer could not be started ({$binary}).";
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) === 0) {
            return null;
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
        return implode("\n", array_slice($lines, -6)) ?: "Composer ended with an error ({$binary}).";
    }

    /** The version Composer installed — from vendor/composer/installed.json, read now. */
    private static function installedVersion(string $package): ?string
    {
        $file = Kernel::$pathRoot . '/vendor/composer/installed.json';
        $installed = json_decode((string) @file_get_contents($file), true);
        foreach ((array) ($installed['packages'] ?? $installed ?? []) as $p) {
            if (is_array($p) && ($p['name'] ?? null) === $package) {
                return (string) ($p['pretty_version'] ?? $p['version'] ?? '');
            }
        }
        return null;
    }

    /**
     * Copies the Docker template into the project: Dockerfile, docker-compose.yml and
     * .dockerignore. The Dockerfile builds on flytachi/winter, which brings Swoole, the
     * extensions, the user and the entrypoint — the project adds its vendor/ and code.
     *
     * A file that is already there is left alone — it is likely edited, and running the
     * command again must not wipe that out. `-f` overwrites. Every file says which it was.
     */
    private function dockerArg(): void
    {
        $skipped = $this->dockerFiles(in_array('f', $this->args['flags']));
        if ($skipped > 0) {
            self::printInfo("{$skipped} file(s) already there were kept. `call cfg docker -f` overwrites them.");
        }
        self::printInfo("Run:  docker compose up  (prod)  |  DEV=true docker compose up  (dev, hot-reload)");
        self::printInfo("Built on flytachi/winter — an extension it lacks: see the commented lines in the Dockerfile");
    }

    /**
     * Copies the Docker template: a file already there is kept unless `$force`.
     *
     * @return int How many files already there were kept.
     */
    private function dockerFiles(bool $force): int
    {
        $source = $this->templatePath . '/Docker';
        $skipped = 0;

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
        );
        $paths = [];
        foreach ($files as $file) {
            $paths[] = substr($file->getPathname(), strlen($source) + 1);
        }
        sort($paths);

        foreach ($paths as $relative) {
            $target = Kernel::$pathRoot . '/' . $relative;
            $exists = is_file($target);
            if ($exists && !$force) {
                self::printBadge($relative, 'EXISTS', 34, 33);
                $skipped++;
                continue;
            }
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            $copied = @copy($source . '/' . $relative, $target);
            if ($copied && str_ends_with($relative, '.sh')) {
                @chmod($target, 0755);
            }
            self::printBadge(
                $relative,
                !$copied ? 'FAILED' : ($exists ? 'OVERWRITTEN' : 'CREATED'),
                34,
                !$copied ? 31 : 32,
            );
        }

        return $skipped;
    }

    private function completionArg(): void
    {
        $home  = $_SERVER['HOME'] ?? getenv('HOME') ?: '';
        $shell = $_SERVER['SHELL'] ?? getenv('SHELL') ?: '';
        $force = in_array('f', $this->args['flags']);

        if (in_array('i', $this->args['flags'])) {
            if (!$home) {
                self::printWarning('Cannot detect HOME directory.');
                self::printInfo('Add the script below manually to your shell config:');
                echo file_get_contents($this->templatePath . '/Build/completion');
                return;
            }

            if (str_contains($shell, 'zsh')) {
                $this->installCompletionZsh($home, $force);
            } else {
                $this->installCompletionBash($home, $force);
            }
        } else {
            echo file_get_contents($this->templatePath . '/Build/completion');
        }
    }

    private function installCompletionZsh(string $home, bool $force): void
    {
        $completionDir  = $home . '/.zsh/completions';
        $completionFile = $completionDir . '/_call';
        $rcFile         = $home . '/.zshrc';
        $fpathMarker    = '# winter-fpath';
        $fpathLine      = 'fpath=(' . $completionDir . ' $fpath)';

        if (!is_dir($completionDir)) {
            mkdir($completionDir, 0755, true);
        }

        // Write _call completion file
        if (!file_exists($completionFile) || $force) {
            file_put_contents($completionFile, file_get_contents($this->templatePath . '/Build/completion_zsh'));
            self::printBadge('_call', $force ? 'UPDATED' : 'INSTALLED', 34, 32);
        } else {
            self::printBadge('_call', 'EXISTS', 34, 33);
            self::printInfo("To update: call cfg completion -if");
        }
        self::printKeyValue('file', $completionFile, 6, 34, 90);

        // Prepend fpath to ~/.zshrc so it's set before compinit (oh-my-zsh, etc.)
        $rcContent = file_exists($rcFile) ? file_get_contents($rcFile) : '';
        if (!str_contains($rcContent, $fpathMarker)) {
            file_put_contents($rcFile, $fpathMarker . PHP_EOL . $fpathLine . PHP_EOL . PHP_EOL . $rcContent);
            self::printBadge('fpath', 'ADDED', 34, 32);
            self::printKeyValue('rc', $rcFile, 4, 34, 90);
        }

        self::printSuccess("Run: exec zsh");
    }

    private function installCompletionBash(string $home, bool $force): void
    {
        $completionDir  = $home . '/.bash_completion.d';
        $completionFile = $completionDir . '/call';
        $rcFile         = $home . '/.bashrc';
        $marker         = '# winter-bash-completion';
        $sourceLine     = '[[ -d ~/.bash_completion.d ]] && for f in ~/.bash_completion.d/*; do source "$f"; done';

        if (!is_dir($completionDir)) {
            mkdir($completionDir, 0755, true);
        }

        if (!file_exists($completionFile) || $force) {
            file_put_contents($completionFile, file_get_contents($this->templatePath . '/Build/completion_bash'));
            self::printBadge('call', $force ? 'UPDATED' : 'INSTALLED', 34, 32);
        } else {
            self::printBadge('call', 'EXISTS', 34, 33);
            self::printInfo("To update: call cfg completion -if");
        }
        self::printKeyValue('file', $completionFile, 6, 34, 90);

        $rcContent = file_exists($rcFile) ? file_get_contents($rcFile) : '';
        if (!str_contains($rcContent, $marker)) {
            file_put_contents($rcFile, PHP_EOL . $marker . PHP_EOL . $sourceLine . PHP_EOL, FILE_APPEND);
            self::printBadge('source', 'ADDED', 34, 32);
            self::printKeyValue('rc', $rcFile, 4, 34, 90);
        }

        self::printSuccess("Run: source $rcFile");
    }

    public static function help(): void
    {
        $cl = 34;
        self::printTitle("Config Help", $cl);

        // usage
        self::printLabel("Usage", $cl);
        self::print("call cfg <command> -[flags] --[options]", $cl);
        self::printLabel("Usage", $cl);

        // commands overview
        self::printLabel("Commands", $cl);
        self::printBadge('key', 'manage WINTER_KEY (project security key)', $cl, 36);
        self::printBadge('env', 'manage .env environment file', $cl, 36);
        self::printBadge('docker', 'scaffold Docker configuration files (Swoole)', $cl, 36);
        self::printBadge('completion', 'install shell tab completion (bash/zsh)', $cl, 36);
        self::printBadge('ai', 'connect AI assistants to the guides of flytachi/winter-ai', $cl, 36);
        self::printLabel("Commands", $cl);

        // key
        self::printDivider($cl);
        self::printLabel("key — WINTER_KEY management", $cl);
        self::print("-g   generate (or regenerate) WINTER_KEY and save to .env", $cl);
        self::print("-s   show current WINTER_KEY value", $cl);
        self::printLabel("key — WINTER_KEY management", $cl);

        // env
        self::printLabel("env — environment file", $cl);
        self::print("-i           create .env from template (if not exists)", $cl);
        self::print("-s           show loaded environment variables", $cl);
        self::print("-s --file    show raw .env file contents", $cl);
        self::printLabel("env — environment file", $cl);

        // docker
        self::printLabel("docker — scaffold Docker files", $cl);
        self::print("Dockerfile on flytachi/winter + docker-compose.yml + .dockerignore.", $cl);
        self::print("dev vs prod = DEV in docker-compose.yml:", $cl);
        self::print("  docker compose up            prod (opcache on, no watcher)", $cl);
        self::print("  DEV=true docker compose up   dev (hot-reload, opcache off)", $cl);
        self::print("The image has pgsql, mysql, redis, bcmath; another extension:", $cl);
        self::print("  the commented USER root / RUN … / USER winter lines in the Dockerfile", $cl);
        self::print("Files already there are kept; -f overwrites them.", $cl);
        self::printLabel("docker — scaffold Docker files", $cl);

        // ai
        self::printLabel("ai — AI assistants (Claude Code, Codex, Cursor)", $cl);
        self::print("Installs flytachi/winter-ai (after a yes) and writes AGENTS.md, which makes", $cl);
        self::print("them read its INDEX.md, and CLAUDE.md, importing AGENTS.md.", $cl);
        self::print("Files of your own are kept: the lines to add are shown.", $cl);
        self::print("--dry   show what it would do", $cl);
        self::printLabel("ai — AI assistants (Claude Code, Codex, Cursor)", $cl);

        // examples
        self::printDivider($cl);
        self::printLabel("Examples", $cl);
        self::printInfo("call cfg key -g");
        self::printInfo("call cfg key -s");
        self::printInfo("call cfg env -i");
        self::printInfo("call cfg env -s");
        self::printInfo("call cfg env -s --file");
        self::printInfo("call cfg docker           (scaffold Docker files)");
        self::printInfo("call cfg completion        (print scripts to stdout)");
        self::printInfo("call cfg completion -i     (install: ~/.zsh/completions/_call or ~/.bash_completion.d/call)");
        self::printInfo("call cfg completion -if    (force update installed file)");
        self::printInfo("call cfg ai                (connect AI assistants)");
        self::printLabel("Examples", $cl);

        self::printDivider($cl);
        self::printInfo("Docs: https://winterframe.net/docs/cmd-cfg");

        self::printTitle("Config Help", $cl);
    }
}
