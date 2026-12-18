<?php

declare(strict_types=1);

namespace test\php\phpunit\TiMMiT\MySQL;

use TiMMiT\MySQL\DB;
use test\php\phpunit\BaseTestCase;

/**
 * Tests for the index and TIMESTAMP default handling in DB::dbDelta().
 *
 * These cover the query building performed by DB::buildAddIndexQuery(), which decides whether a
 * pre-existing key must be dropped (in the same ALTER statement) before it is re-added,
 * DB::normalizeIndexDefinition(), which decides whether an existing index already matches the
 * CREATE TABLE definition, and the conversion of TIMESTAMP default literals to UTC. The full
 * dbDelta() flow itself cannot be unit tested here because it requires a live database connection.
 */
class DbDeltaTest extends BaseTestCase
{
    /**
     * Semantically identical index definitions must normalize to the same string.
     *
     * @dataProvider indexDefinitionMatchProvider
     *
     * @param string $existing The definition rebuilt from SHOW INDEX.
     * @param string $desired  The definition parsed from CREATE TABLE.
     * @param bool   $expected Whether the two definitions describe the same key.
     */
    public function testNormalizeIndexDefinition(string $existing, string $desired, bool $expected): void
    {
        $normalizedExisting = $this->invokeStaticPrivateMethod(
            DB::class,
            'normalizeIndexDefinition',
            [$existing]
        );
        $normalizedDesired = $this->invokeStaticPrivateMethod(
            DB::class,
            'normalizeIndexDefinition',
            [$desired]
        );

        $this->assertSame($expected, $normalizedExisting === $normalizedDesired);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function indexDefinitionMatchProvider(): array
    {
        return [
            'composite key with spaces after commas' => [
                'KEY `werknemer_dossier_id_volgnummer` (`werknemer_dossier_id`,`volgnummer`)',
                'KEY `werknemer_dossier_id_volgnummer` (`werknemer_dossier_id`, `volgnummer`)',
                true,
            ],
            'INDEX is a synonym of KEY' => [
                'KEY `idx_name` (`col_a`)',
                'INDEX `idx_name` (`col_a`)',
                true,
            ],
            'backticks are optional' => [
                'KEY `idx_name` (`col_a`,`col_b`)',
                'KEY idx_name (col_a, col_b)',
                true,
            ],
            'extra whitespace is ignored' => [
                'KEY `idx_name` (`col_a`,`col_b`)',
                'KEY  `idx_name`  ( `col_a` ,  `col_b` )',
                true,
            ],
            'USING BTREE is the default and is ignored' => [
                'KEY `idx_name` (`col_a`)',
                'KEY `idx_name` (`col_a`) USING BTREE',
                true,
            ],
            'ASC is the default and is ignored' => [
                'KEY `idx_name` (`col_a`,`col_b`)',
                'KEY `idx_name` (`col_a` ASC, `col_b` ASC)',
                true,
            ],
            'comparison is case insensitive' => [
                'KEY `idx_name` (`col_a`)',
                'key `IDX_NAME` (`COL_A`)',
                true,
            ],
            'added column is a real change' => [
                'KEY `idx_name` (`col_a`)',
                'KEY `idx_name` (`col_a`, `col_b`)',
                false,
            ],
            'UNIQUE vs KEY is a real change' => [
                'KEY `idx_name` (`col_a`)',
                'UNIQUE KEY `idx_name` (`col_a`)',
                false,
            ],
            'prefix length is a real change' => [
                'KEY `idx_name` (`col_a`(10))',
                'KEY `idx_name` (`col_a`)',
                false,
            ],
            'quoted identifier named INDEX is not rewritten to KEY' => [
                'KEY `INDEX` (`col_a`)',
                'KEY `KEY` (`col_a`)',
                false,
            ],
            'INDEX keyword still matches KEY when the quoted name is INDEX' => [
                'KEY `INDEX` (`col_a`)',
                'INDEX `INDEX` (`col_a`)',
                true,
            ],
            'quoted identifier named ASC is not stripped' => [
                'KEY `ASC` (`col_a`)',
                'KEY (`col_a`)',
                false,
            ],
            'quoted identifier named USING BTREE is not stripped' => [
                'KEY `USING BTREE` (`col_a`)',
                'KEY (`col_a`)',
                false,
            ],
            'quoted identifier with repeated spaces stays distinct' => [
                'KEY `foo  bar` (`col_a`)',
                'KEY `foo bar` (`col_a`)',
                false,
            ],
        ];
    }

    /**
     * A new index (whose name does not exist yet) must be added with a plain ADD and no DROP.
     */
    public function testBuildAddIndexQueryAddsNewIndexWithoutDrop(): void
    {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', 'KEY `idx_name` (`col_a`)', []]
        );

        $this->assertSame('ALTER TABLE `my_table` ADD KEY `idx_name` (`col_a`)', $result['query']);
        $this->assertSame('', $result['recreatedKey']);
    }

    /**
     * A changed composite key that already exists must be dropped and re-added in one statement.
     */
    public function testBuildAddIndexQueryDropsAndReaddsExistingCompositeKey(): void
    {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', 'KEY `idx_name` (`col_a`,`col_b`)', ['idx_name' => true]]
        );

        $this->assertSame(
            'ALTER TABLE `my_table` DROP INDEX `idx_name`, ADD KEY `idx_name` (`col_a`,`col_b`)',
            $result['query']
        );
        $this->assertSame('idx_name', $result['recreatedKey']);
    }

    /**
     * An existing UNIQUE key must also be dropped first and reported as recreated.
     */
    public function testBuildAddIndexQueryDropsExistingUniqueKey(): void
    {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', 'UNIQUE KEY `uniq_name` (`col_a`)', ['uniq_name' => true]]
        );

        $this->assertSame(
            'ALTER TABLE `my_table` DROP INDEX `uniq_name`, ADD UNIQUE KEY `uniq_name` (`col_a`)',
            $result['query']
        );
        $this->assertSame('uniq_name', $result['recreatedKey']);
    }

    /**
     * The INDEX keyword is a synonym for KEY and must be handled the same way.
     */
    public function testBuildAddIndexQueryDropsExistingIndexKeyword(): void
    {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', 'INDEX `idx_name` (`col_a`,`col_b`)', ['idx_name' => true]]
        );

        $this->assertSame(
            'ALTER TABLE `my_table` DROP INDEX `idx_name`, ADD INDEX `idx_name` (`col_a`,`col_b`)',
            $result['query']
        );
        $this->assertSame('idx_name', $result['recreatedKey']);
    }

    /**
     * A UNIQUE INDEX definition must also be recognised and dropped before re-adding.
     */
    public function testBuildAddIndexQueryDropsExistingUniqueIndexKeyword(): void
    {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', 'UNIQUE INDEX `uniq_name` (`col_a`)', ['uniq_name' => true]]
        );

        $this->assertSame(
            'ALTER TABLE `my_table` DROP INDEX `uniq_name`, ADD UNIQUE INDEX `uniq_name` (`col_a`)',
            $result['query']
        );
        $this->assertSame('uniq_name', $result['recreatedKey']);
    }

    /**
     * A PRIMARY KEY has no backtick name and must never trigger a DROP, even when a key named
     * "PRIMARY" is registered as existing.
     */
    public function testBuildAddIndexQueryNeverDropsPrimaryKey(): void
    {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', 'PRIMARY KEY (`col_a`)', ['PRIMARY' => true]]
        );

        $this->assertSame('ALTER TABLE `my_table` ADD PRIMARY KEY (`col_a`)', $result['query']);
        $this->assertSame('', $result['recreatedKey']);
    }

    /**
     * Quoted and unquoted KEY / UNIQUE KEY / INDEX names recreate when they already exist.
     * PRIMARY KEY forms, including PRIMARY KEY USING BTREE, never drop.
     *
     * @dataProvider buildAddIndexQueryDefinitionProvider
     *
     * @param string              $index                The index definition from CREATE TABLE.
     * @param array<string, bool> $existingIndexNames   Map of existing index names to presence.
     * @param string              $expectedQuery        The expected ALTER TABLE statement.
     * @param string              $expectedRecreatedKey The recreated key name, or empty.
     */
    public function testBuildAddIndexQueryParsesQuotedAndUnquotedNames(
        string $index,
        array $existingIndexNames,
        string $expectedQuery,
        string $expectedRecreatedKey
    ): void {
        $result = $this->invokeStaticPrivateMethod(
            DB::class,
            'buildAddIndexQuery',
            ['my_table', $index, $existingIndexNames]
        );

        $this->assertSame($expectedQuery, $result['query']);
        $this->assertSame($expectedRecreatedKey, $result['recreatedKey']);
    }

    /**
     * @return array<string, array{string, array<string, bool>, string, string}>
     */
    public static function buildAddIndexQueryDefinitionProvider(): array
    {
        $existing = [
            'idx_name' => true,
            'uniq_name' => true,
            'col_a' => true,
            'USING' => true,
            'PRIMARY' => true,
        ];

        return [
            'quoted KEY' => [
                'KEY `idx_name` (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `idx_name`, ADD KEY `idx_name` (`col_a`)',
                'idx_name',
            ],
            'unquoted KEY' => [
                'KEY idx_name (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `idx_name`, ADD KEY idx_name (`col_a`)',
                'idx_name',
            ],
            'quoted UNIQUE KEY' => [
                'UNIQUE KEY `uniq_name` (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `uniq_name`, ADD UNIQUE KEY `uniq_name` (`col_a`)',
                'uniq_name',
            ],
            'unquoted UNIQUE KEY' => [
                'UNIQUE KEY uniq_name (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `uniq_name`, ADD UNIQUE KEY uniq_name (`col_a`)',
                'uniq_name',
            ],
            'quoted INDEX' => [
                'INDEX `idx_name` (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `idx_name`, ADD INDEX `idx_name` (`col_a`)',
                'idx_name',
            ],
            'unquoted INDEX' => [
                'INDEX idx_name (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `idx_name`, ADD INDEX idx_name (`col_a`)',
                'idx_name',
            ],
            'quoted UNIQUE INDEX' => [
                'UNIQUE INDEX `uniq_name` (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `uniq_name`, ADD UNIQUE INDEX `uniq_name` (`col_a`)',
                'uniq_name',
            ],
            'unquoted UNIQUE INDEX' => [
                'UNIQUE INDEX uniq_name (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` DROP INDEX `uniq_name`, ADD UNIQUE INDEX uniq_name (`col_a`)',
                'uniq_name',
            ],
            'new unquoted KEY is added without DROP' => [
                'KEY idx_new (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` ADD KEY idx_new (`col_a`)',
                '',
            ],
            'PRIMARY KEY quoted column is not dropped' => [
                'PRIMARY KEY (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` ADD PRIMARY KEY (`col_a`)',
                '',
            ],
            'PRIMARY KEY unquoted column is not dropped' => [
                'PRIMARY KEY (col_a)',
                $existing,
                'ALTER TABLE `my_table` ADD PRIMARY KEY (col_a)',
                '',
            ],
            'PRIMARY KEY USING BTREE quoted is not dropped' => [
                'PRIMARY KEY USING BTREE (`col_a`)',
                $existing,
                'ALTER TABLE `my_table` ADD PRIMARY KEY USING BTREE (`col_a`)',
                '',
            ],
            'PRIMARY KEY USING BTREE unquoted is not dropped' => [
                'PRIMARY KEY USING BTREE (col_a)',
                $existing,
                'ALTER TABLE `my_table` ADD PRIMARY KEY USING BTREE (col_a)',
                '',
            ],
        ];
    }

    /**
     * A TIMESTAMP literal is converted from the PHP time zone to UTC with the offset of its own date.
     *
     * @dataProvider timestampLiteralProvider
     *
     * @param string $timeZone The PHP time zone during the conversion.
     * @param string $literal  The literal from the schema file.
     * @param string $expected The expected UTC literal.
     */
    public function testConvertTimestampLiteralToUtc(string $timeZone, string $literal, string $expected): void
    {
        $previousTimeZone = date_default_timezone_get();
        date_default_timezone_set($timeZone);
        try {
            $result = $this->invokeStaticPrivateMethod(DB::class, 'convertTimestampLiteralToUtc', [$literal]);
        } finally {
            date_default_timezone_set($previousTimeZone);
        }

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function timestampLiteralProvider(): array
    {
        return [
            'sentinel in 1970 uses UTC+1' => ['Europe/Amsterdam', '1970-11-22 22:11:00', '1970-11-22 21:11:00'],
            'summer date uses UTC+2' => ['Europe/Amsterdam', '2026-07-01 12:00:00', '2026-07-01 10:00:00'],
            'winter date uses UTC+1' => ['Europe/Amsterdam', '2026-01-15 12:00:00', '2026-01-15 11:00:00'],
            'UTC is unchanged' => ['UTC', '1970-11-22 22:11:00', '1970-11-22 22:11:00'],
            'zero date is unchanged' => ['Europe/Amsterdam', '0000-00-00 00:00:00', '0000-00-00 00:00:00'],
            'time in the daylight saving gap is unchanged' => ['Europe/Amsterdam', '2026-03-29 02:30:00', '2026-03-29 02:30:00'],
            'invalid value is unchanged' => ['Europe/Amsterdam', 'not a date', 'not a date'],
            'fractional seconds are kept' => ['Europe/Amsterdam', '2026-07-01 12:00:00.123456', '2026-07-01 10:00:00.123456'],
            'fractional zero date is unchanged' => ['Europe/Amsterdam', '0000-00-00 00:00:00.000', '0000-00-00 00:00:00.000'],
            'more than six fractional digits is unchanged' => ['Europe/Amsterdam', '2026-07-01 12:00:00.1234567', '2026-07-01 12:00:00.1234567'],
        ];
    }

    /**
     * Only the DEFAULT literal of a TIMESTAMP field line is converted.
     *
     * @dataProvider timestampFieldLineProvider
     *
     * @param string $line     One line of a CREATE TABLE statement.
     * @param string $expected The expected line.
     */
    public function testConvertTimestampDefaultInFieldLine(string $line, string $expected): void
    {
        $previousTimeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');
        try {
            $result = $this->invokeStaticPrivateMethod(DB::class, 'convertTimestampDefaultInFieldLine', [$line]);
        } finally {
            date_default_timezone_set($previousTimeZone);
        }

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function timestampFieldLineProvider(): array
    {
        return [
            'quoted timestamp field' => [
                "    `date_activated` timestamp NOT NULL DEFAULT '1970-11-22 22:11:00',",
                "    `date_activated` timestamp NOT NULL DEFAULT '1970-11-22 21:11:00',",
            ],
            'unquoted timestamp field' => [
                "    date_assigned timestamp NOT NULL DEFAULT '1970-11-22 22:11:00',",
                "    date_assigned timestamp NOT NULL DEFAULT '1970-11-22 21:11:00',",
            ],
            'timestamp with zero date' => [
                "    `date_activated` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',",
                "    `date_activated` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',",
            ],
            'datetime field is unchanged' => [
                "    `date_retired` datetime NOT NULL DEFAULT '9999-12-31 00:00:00',",
                "    `date_retired` datetime NOT NULL DEFAULT '9999-12-31 00:00:00',",
            ],
            'current_timestamp default is unchanged' => [
                '    `imported` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,',
                '    `imported` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,',
            ],
            'field named like a type is unchanged' => [
                "    `timestamp` varchar(20) NOT NULL DEFAULT '1970-11-22 22:11:00',",
                "    `timestamp` varchar(20) NOT NULL DEFAULT '1970-11-22 22:11:00',",
            ],
            'fractional timestamp field' => [
                "    `measured` timestamp(6) NOT NULL DEFAULT '2026-07-01 12:00:00.123456',",
                "    `measured` timestamp(6) NOT NULL DEFAULT '2026-07-01 10:00:00.123456',",
            ],
            'DEFAULT inside a block comment is skipped' => [
                "    `ts` timestamp /* DEFAULT '2026-01-15 12:00:00' */ DEFAULT '1970-11-22 22:11:00',",
                "    `ts` timestamp /* DEFAULT '2026-01-15 12:00:00' */ DEFAULT '1970-11-22 21:11:00',",
            ],
            'DEFAULT inside a line comment is unchanged' => [
                "    `ts` timestamp NULL, -- DEFAULT '1970-11-22 22:11:00'",
                "    `ts` timestamp NULL, -- DEFAULT '1970-11-22 22:11:00'",
            ],
            'DEFAULT inside a hash comment is unchanged' => [
                "    `ts` timestamp NULL, # DEFAULT '1970-11-22 22:11:00'",
                "    `ts` timestamp NULL, # DEFAULT '1970-11-22 22:11:00'",
            ],
            'line comment after the default keeps its text' => [
                "    `ts` timestamp NOT NULL DEFAULT '1970-11-22 22:11:00', -- was DEFAULT '2026-01-15 12:00:00'",
                "    `ts` timestamp NOT NULL DEFAULT '1970-11-22 21:11:00', -- was DEFAULT '2026-01-15 12:00:00'",
            ],
        ];
    }

    /**
     * The DEFAULT literal is found outside SQL comments and other quoted strings.
     *
     * @dataProvider defaultLiteralProvider
     *
     * @param string $definition A field definition.
     * @param string $expected   The expected literal, or an empty string when there is none.
     */
    public function testFindDefaultLiteralBounds(string $definition, string $expected): void
    {
        $bounds = $this->invokeStaticPrivateMethod(DB::class, 'findDefaultLiteralBounds', [$definition]);

        $literal = [] === $bounds ? '' : substr($definition, $bounds[0], $bounds[1]);
        $this->assertSame($expected, $literal);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function defaultLiteralProvider(): array
    {
        return [
            'plain default' => ["status int(11) NOT NULL DEFAULT '0'", '0'],
            'empty default' => ["name varchar(20) NOT NULL DEFAULT ''", ''],
            'default after a block comment' => ["ts timestamp /* DEFAULT 'x' */ DEFAULT '1970-11-22 22:11:00'", '1970-11-22 22:11:00'],
            'default only in a line comment' => ["ts timestamp NULL -- DEFAULT 'x'", ''],
            'default only in a hash comment' => ["ts timestamp NULL # DEFAULT 'x'", ''],
            'default inside another string' => ["note varchar(20) NOT NULL COMMENT 'no DEFAULT ''x'' here'", ''],
            'escaped quote inside the default' => ["note varchar(20) NOT NULL DEFAULT 'it''s'", "it''s"],
            'double dash without space is not a comment' => ["ts timestamp NULL DEFAULT '1970--11'", '1970--11'],
            'expression default' => ['ts timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP', ''],
        ];
    }

    /**
     * A CREATE TABLE statement gets UTC literals for its TIMESTAMP columns only.
     */
    public function testConvertTimestampDefaultsInCreateTable(): void
    {
        $query = "CREATE TABLE `sim` (\n"
            . "    `sim_id` varchar(33) NOT NULL,\n"
            . "    `imported` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "    `date_activated` timestamp NOT NULL DEFAULT '1970-11-22 22:11:00',\n"
            . "    `date_retired` datetime NOT NULL DEFAULT '9999-12-31 00:00:00',\n"
            . "    PRIMARY KEY (`sim_id`)\n"
            . ')';
        $expected = str_replace("DEFAULT '1970-11-22 22:11:00'", "DEFAULT '1970-11-22 21:11:00'", $query);

        $previousTimeZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Amsterdam');
        try {
            $result = $this->invokeStaticPrivateMethod(DB::class, 'convertTimestampDefaultsInCreateTable', [$query]);
        } finally {
            date_default_timezone_set($previousTimeZone);
        }

        $this->assertSame($expected, $result);
    }
}
