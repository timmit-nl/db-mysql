<?php

declare(strict_types=1);

namespace test\php\phpunit\TiMMiT\MySQL;

use TiMMiT\MySQL\DB;
use test\php\phpunit\BaseTestCase;

/**
 * Verifies that dbDelta() stores TIMESTAMP default literals from the PHP time zone as UTC.
 */
class DbDeltaTimestampIntegrationTest extends BaseTestCase
{
    private string $table = 'db_delta_timestamp_test';

    private string $previousTimeZone = 'UTC';

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousTimeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');
    }

    protected function tearDown(): void
    {
        if (DB::ping()) {
            DB::updateQuery('DROP TABLE IF EXISTS `' . $this->table . '`;');
        }
        DB::disconnect(true);
        DB::$fallbackActive = false;
        DB::$writeActive = false;
        date_default_timezone_set($this->previousTimeZone);

        parent::tearDown();
    }

    /**
     * A new table gets the sentinel as 21:11 UTC, and a second run reports no default change.
     */
    public function testCreateTableStoresTimestampLiteralAsUtc(): void
    {
        $this->connectWithEmptyTable();

        DB::dbDelta($this->schema());

        $this->assertSame('1970-11-22 21:11:00', $this->utcDefaultOf('sentinel'));
        $this->assertSame('9999-12-31 00:00:00', $this->utcDefaultOf('retired'));

        $changes = DB::dbDelta($this->schema());

        $this->assertArrayNotHasKey($this->table . '.sentinel', $changes);
        $this->assertArrayNotHasKey($this->table . '.retired', $changes);
        $this->assertSame('', DB::getConfigValue('timeZoneOverride'));
    }

    /**
     * A reconnect while dbDelta() runs keeps the session in UTC, so retried DDL uses the converted literals.
     */
    public function testReconnectKeepsTimeZoneOverride(): void
    {
        $this->connectWithEmptyTable();

        DB::setConfigValue('timeZoneOverride', '+00:00');
        try {
            DB::reconnect();
            $timeZoneDuringOverride = $this->invokeStaticPrivateMethod(DB::class, 'getSessionTimeZone');
        } finally {
            DB::setConfigValue('timeZoneOverride', '');
        }
        DB::reconnect();

        $this->assertSame('+00:00', $timeZoneDuringOverride);
        $this->assertNotSame('+00:00', $this->invokeStaticPrivateMethod(DB::class, 'getSessionTimeZone'));
    }

    /**
     * A DEFAULT inside a column comment does not make dbDelta() change the default on every run.
     */
    public function testCommentedDefaultIsIgnored(): void
    {
        $this->connectWithEmptyTable();
        $schema = str_replace(
            "`sentinel` timestamp NOT NULL DEFAULT",
            "`sentinel` timestamp NOT NULL /* DEFAULT '2026-01-15 12:00:00' */ DEFAULT",
            $this->schema()
        );
        DB::dbDelta($schema);

        $this->assertSame('1970-11-22 21:11:00', $this->utcDefaultOf('sentinel'));
        $this->assertArrayNotHasKey($this->table . '.sentinel', DB::dbDelta($schema));
    }

    /**
     * A default that an earlier version stored as 22:11 UTC is corrected once.
     */
    public function testWrongUtcDefaultIsCorrectedOnce(): void
    {
        $this->connectWithEmptyTable();
        DB::dbDelta($this->schema());
        $this->invokeStaticPrivateMethod(DB::class, 'setSessionTimeZoneOnAllConnections', ['+00:00']);
        DB::updateQuery('ALTER TABLE `' . $this->table . "` ALTER COLUMN `sentinel` SET DEFAULT '1970-11-22 22:11:00';");

        $changes = DB::dbDelta($this->schema());

        $this->assertArrayHasKey($this->table . '.sentinel', $changes);
        $this->assertSame('1970-11-22 21:11:00', $this->utcDefaultOf('sentinel'));
        $this->assertArrayNotHasKey($this->table . '.sentinel', DB::dbDelta($this->schema()));
    }

    /**
     * Connect to the integration database and drop the test table.
     *
     * @return void
     */
    private function connectWithEmptyTable(): void
    {
        DB::loadConfig($this->databaseConfig());
        DB::connect();
        DB::updateQuery('DROP TABLE IF EXISTS `' . $this->table . '`;');
    }

    /**
     * Return the CREATE TABLE statement with a TIMESTAMP and a DATETIME default.
     *
     * @return string
     */
    private function schema(): string
    {
        return "CREATE TABLE `" . $this->table . "` (\n"
            . "    `id` int(11) NOT NULL,\n"
            . "    `sentinel` timestamp NOT NULL DEFAULT '1970-11-22 22:11:00',\n"
            . "    `retired` datetime NOT NULL DEFAULT '9999-12-31 00:00:00',\n"
            . "    PRIMARY KEY (`id`)\n"
            . ')';
    }

    /**
     * Return the default of a column of the test table, read in a UTC session.
     *
     * @param string $column
     *
     * @return string
     */
    private function utcDefaultOf(string $column): string
    {
        $this->invokeStaticPrivateMethod(DB::class, 'setSessionTimeZoneOnAllConnections', ['+00:00']);
        foreach (DB::getColumnsOfTable($this->table) as $field) {
            if ($column === $field['Field']) {
                return trim((string)$field['Default'], "'");
            }
        }

        return '';
    }

    /**
     * Return CI database settings or skip when no integration database is configured.
     *
     * @return array<string, string|int>
     */
    private function databaseConfig(): array
    {
        $host = getenv('DB_TEST_HOST');
        if (false === $host || '' === $host) {
            $this->markTestSkipped('DB_TEST_HOST is not configured.');
        }

        return [
            'host' => $host,
            'username' => $this->environmentValueOrDefault('DB_TEST_USER', 'db_test'),
            'password' => $this->environmentValueOrDefault('DB_TEST_PASSWORD', 'db_test'),
            'database' => $this->environmentValueOrDefault('DB_TEST_DATABASE', 'db_test'),
            'port' => (int)$this->environmentValueOrDefault('DB_TEST_PORT', '3306'),
        ];
    }

    /**
     * Return an environment value unless it is absent or empty.
     *
     * @param string $name
     * @param string $default
     *
     * @return string
     */
    private function environmentValueOrDefault(string $name, string $default): string
    {
        $value = getenv($name);
        if (false === $value || '' === $value) {
            return $default;
        }

        return $value;
    }
}
