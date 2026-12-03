<?php

declare(strict_types=1);

namespace Flytachi\Winter\Kernel\Tests\Integration\Cli;

use Flytachi\Winter\Kernel\Tests\Integration\Fixtures\IntegrationTestCase;
use Flytachi\Winter\Ppa\Schema\SchemaSnapshot;

/**
 * `call db snapshot reinit` and what `db status` / `db migrate` make of it, as a person runs
 * them: a project of its own in a temporary folder — an entity changed between the commands,
 * its versions in `ppa/<Config>/` — every command in a process of its own (a refusal exits;
 * the entity's class is read again), its output and exit code checked.
 *
 * Needs winter-ppa 2.0.3 (the reinit); with an older one only the refusal that says so runs.
 */
abstract class DbReinitTestCase extends IntegrationTestCase
{
    private const string TABLE = 'rx_items';

    private string $root = '';

    /** The config of the driver: its class name names the folder of the versions. */
    abstract protected static function configClass(): string;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/winter-reinit-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/main', 0775, true);
        file_put_contents($this->root . '/composer.json', json_encode(
            ['autoload' => ['psr-4' => [$this->namespace() . '\\' => 'main/']]],
            JSON_UNESCAPED_SLASHES,
        ));
        $config = static::configClass();
        $ns = $this->namespace();
        $table = self::TABLE;
        file_put_contents($this->root . '/main/ItemRepo.php', <<<PHP
            <?php
            namespace {$ns};
            final class ItemRepo extends \\Flytachi\\Winter\\Ppa\\Stereotype\\RepositoryView
            {
                protected string \$dbConfigClassName = \\{$config}::class;
                protected string \$entityClassName = Item::class;
                public static string \$table = '{$table}';
            }
            PHP);
        $this->entity([]);
        $pdo = self::pdoOnTestSchema();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::TABLE);
        $pdo->exec('DROP TABLE IF EXISTS winter_ppa_schema_history');
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function test_a_history_becomes_one_version_and_a_database_takes_it_as_a_checkpoint(): void
    {
        if (!method_exists(SchemaSnapshot::class, 'reinit')) {
            self::markTestSkipped('winter-ppa before 2.0.3: no reinit.');
        }
        $folder = $this->root . '/ppa/' . $this->configName();

        [$exit, $out] = $this->call('snapshot');
        self::assertSame(0, $exit, $out);
        self::assertFileExists("{$folder}/V001_init.json");

        // One version: nothing to make one of.
        [$exit, $out] = $this->call('snapshot', 'reinit', ['yes' => true]);
        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('V001_init is the only version: nothing to reinit.', $out);
        self::assertStringContainsString('NOT WRITTEN', $out);

        [$exit, $out] = $this->call('migrate');
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('[CREATED]', $out);

        // The entities moved on: recorded first.
        $this->entity(['qty']);
        [$exit, $out] = $this->call('snapshot', 'reinit', ['yes' => true]);
        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('The entities differ from the last version', $out);

        [$exit, $out] = $this->call('snapshot');
        self::assertSame(0, $exit, $out);
        [$exit, $out] = $this->call('migrate');
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('[APPLIED', $out);
        self::pdoOnTestSchema()->exec("INSERT INTO " . self::TABLE . " (name, qty) VALUES ('kept', 7)");

        // Without a terminal to ask: --yes, or nothing.
        [$exit, $out] = $this->call('snapshot', 'reinit');
        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('confirm with --yes', $out);
        [$exit, $out] = $this->call('snapshot', 'reinit', ['dry' => true]);
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('become V003_reinit', $out);
        self::assertStringContainsString('DRY — nothing written', $out);
        self::assertSame(['V001_init.json', 'V002_add_qty.json'], $this->files($folder));

        [$exit, $out] = $this->call('snapshot', 'reinit', ['yes' => true]);
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('V003_reinit.json', $out);
        self::assertStringContainsString('REMOVED 2 version(s)', $out);
        self::assertSame(['V003_reinit.json'], $this->files($folder));

        [$exit, $out] = $this->call('status');
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('V003 replaces the versions this database applied', $out);

        [$exit, $out] = $this->call('migrate', null, ['dry' => true]);
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('[CHECKPOINT]', $out);
        self::assertStringNotContainsString('CREATE TABLE', $out, 'nothing of it runs');

        [$exit, $out] = $this->call('migrate');
        self::assertSame(0, $exit, $out);
        self::assertMatchesRegularExpression('/V003 \.+ \[CHECKPOINT/', $out);
        self::assertSame(['kept'], self::pdoOnTestSchema()->query('SELECT name FROM ' . self::TABLE)->fetchAll(\PDO::FETCH_COLUMN));
        [, $out] = $this->call('status');
        self::assertMatchesRegularExpression('/✔ V003_reinit\s+checkpoint/', $out);
        [$exit, $out] = $this->call('migrate');
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('UP TO DATE', $out);

        // A version this database does not apply, then a reinit of it: the database is behind.
        $this->entity(['qty', 'note']);
        $this->call('snapshot');
        [$exit, $out] = $this->call('snapshot', 'reinit', ['yes' => true]);
        self::assertSame(0, $exit, $out);
        [$exit, $out] = $this->call('migrate', null, ['dry' => true]);
        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('WOULD FAIL', $out);
        self::assertStringContainsString('Bring it to V004 with a release before the reinit first', $out);
        [$exit, $out] = $this->call('migrate');
        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('FAILED', $out);

        // A fresh database: created from the reinit.
        $pdo = self::pdoOnTestSchema();
        $pdo->exec('DROP TABLE ' . self::TABLE);
        $pdo->exec('DROP TABLE winter_ppa_schema_history');
        [$exit, $out] = $this->call('migrate');
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('V005 ........', $out);
        self::assertStringContainsString('[CREATED]', $out);
    }

    public function test_an_older_ppa_says_what_the_reinit_needs(): void
    {
        if (method_exists(SchemaSnapshot::class, 'reinit')) {
            self::markTestSkipped('winter-ppa 2.0.3+: the reinit is there.');
        }
        [$exit, $out] = $this->call('snapshot', 'reinit', ['yes' => true]);
        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('db snapshot reinit needs winter-ppa 2.0.3', $out);
    }

    /** @return array{int, string} The exit code and what was printed, colours stripped. */
    private function call(string $command, ?string $sub = null, array $options = []): array
    {
        $arguments = array_values(array_filter(['db', $command, $sub], fn($a) => $a !== null));
        $code = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' \\Flytachi\\Winter\\Kernel\\Tests\\Integration\\Fixtures\\IntegrationTestCase::$schemaName = '
            . var_export(self::$schemaName, true) . ';'
            . ' \\Flytachi\\Winter\\Kernel\\Kernel::$pathRoot = ' . var_export($this->root, true) . ';'
            . ' (new \\Flytachi\\Winter\\Console\\Command\\Db(['
            . "'arguments' => " . var_export($arguments, true) . ','
            . " 'flags' => [], 'options' => " . var_export($options, true) . ']))->handle();';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1 </dev/null', $out, $exit);
        return [$exit, (string) preg_replace('/\e\[[0-9;]*m/', '', implode("\n", $out))];
    }

    /** The entity, its columns beside `id` and `name`. */
    private function entity(array $columns): void
    {
        $props = '';
        foreach ($columns as $c) {
            $attr = $c === 'qty' ? '#[\\Flytachi\\Winter\\Ppa\\Mapping\\Attributes\\Primal\\Integer]' : '#[\\Flytachi\\Winter\\Ppa\\Mapping\\Attributes\\Primal\\Varchar(40)]';
            $type = $c === 'qty' ? '?int' : '?string';
            $props .= "    {$attr}\n    public {$type} \${$c} = null;\n";
        }
        file_put_contents($this->root . '/main/Item.php', <<<PHP
            <?php
            namespace {$this->namespace()};
            #[\\Flytachi\\Winter\\Ppa\\Mapping\\Attributes\\Entity\\Table]
            final class Item
            {
                #[\\Flytachi\\Winter\\Ppa\\Mapping\\Attributes\\Hybrid\\Id]
                public ?int \$id = null;
                #[\\Flytachi\\Winter\\Ppa\\Mapping\\Attributes\\Primal\\Varchar(80)]
                public string \$name = '';
            {$props}}
            PHP);
    }

    private function namespace(): string
    {
        return 'ReinitFixture\\' . ucfirst(static::driverFlavour());
    }

    private function configName(): string
    {
        return substr(static::configClass(), (int) strrpos(static::configClass(), '\\') + 1);
    }

    /** @return list<string> */
    private function files(string $folder): array
    {
        return array_map('basename', glob($folder . '/*.json') ?: []);
    }
}
