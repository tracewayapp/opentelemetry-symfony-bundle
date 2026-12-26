<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Doctrine\Middleware;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\SqlSummary;

final class SqlSummaryTest extends TestCase
{
    public function testSummaryCacheDoesNotKeepQueryTextAcrossRequests(): void
    {
        $sql = "SELECT * FROM users WHERE email = 'private@example.org' /* private comment */";
        $summary = SqlSummary::of($sql, 'mysql');
        self::assertSame($summary, SqlSummary::of($sql, 'mysql'));
        self::assertNotSame($summary, SqlSummary::of($sql, 'postgresql'));
        $cache = (new \ReflectionClass(SqlSummary::class))->getStaticPropertyValue('cache');
        self::assertStringNotContainsString('private@example.org', serialize($cache));
        self::assertStringNotContainsString('private comment', serialize($cache));

        $large = $sql.str_repeat(' ', 8192);
        self::assertNotSame(SqlSummary::of($large, 'mysql'), SqlSummary::of($large, 'mysql'));
    }

    #[DataProvider('extractProvider')]
    public function testExtract(string $sql, string $expected): void
    {
        self::assertSame($expected, SqlSummary::of($sql, 'mysql')->operation ?? 'UNKNOWN');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function extractProvider(): iterable
    {
        yield 'select' => ['SELECT * FROM users', 'SELECT'];
        yield 'insert' => ['INSERT INTO users (name) VALUES (?)', 'INSERT'];
        yield 'update' => ['UPDATE users SET name = ?', 'UPDATE'];
        yield 'delete' => ['DELETE FROM users WHERE id = ?', 'DELETE'];
        yield 'create table' => ['CREATE TABLE test (id INT)', 'CREATE'];
        yield 'drop table' => ['DROP TABLE IF EXISTS test', 'DROP'];
        yield 'begin' => ['BEGIN', 'BEGIN'];
        yield 'commit' => ['COMMIT', 'COMMIT'];
        yield 'rollback' => ['ROLLBACK', 'ROLLBACK'];
        yield 'lowercase' => ['select 1', 'SELECT'];
        yield 'leading whitespace' => ['  SELECT 1', 'SELECT'];
        yield 'leading tab' => ["\tINSERT INTO t VALUES (1)", 'INSERT'];
        yield 'empty string' => ['', 'UNKNOWN'];
        yield 'whitespace only' => ['   ', 'UNKNOWN'];
        yield 'leading block comment' => ['/* hint */ SELECT 1', 'SELECT'];
        yield 'leading line comment' => ["-- comment\nSELECT 1", 'SELECT'];
        yield 'leading hash comment' => ["# comment\nUPDATE t SET a = 1", 'UPDATE'];
        yield 'multiple comments' => ["/* a */ -- b\n  /* c */ DELETE FROM t", 'DELETE'];
        yield 'parenthesized union' => ['(SELECT 1) UNION (SELECT 2)', 'SELECT'];
        yield 'cte select' => ['WITH x AS (SELECT 1) SELECT * FROM x', 'SELECT'];
        yield 'cte insert' => ['WITH x AS (SELECT id FROM t) INSERT INTO u SELECT * FROM x', 'INSERT'];
        yield 'cte multiple' => ['WITH a AS (SELECT 1), b AS (DELETE FROM t RETURNING id) UPDATE u SET v = 1', 'UPDATE'];
        yield 'cte only no body' => ['WITH x AS (SELECT 1)', 'WITH'];
        yield 'comment only' => ['/* nothing */', 'UNKNOWN'];
    }

    #[DataProvider('extractTargetProvider')]
    public function testExtractTarget(string $sql, ?string $expected, string $dbSystem = 'sqlite'): void
    {
        self::assertSame($expected, SqlSummary::of($sql, $dbSystem)->collection);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string, 2?: string}>
     */
    public static function extractTargetProvider(): iterable
    {
        // Keywords hidden in comments and strings, and malformed SQL
        yield 'block comment hides FROM' => ['SELECT a /* FROM fake */ FROM items', 'items'];
        yield 'unterminated block comment' => ['SELECT a /* unterminated FROM items', null];
        yield 'line comment hides FROM' => ["SELECT a -- FROM fake\nFROM items", 'items'];
        yield 'line comment without newline' => ['SELECT a -- trailing comment', null];
        yield 'hash comment hides FROM' => ["SELECT a # FROM fake\nFROM items", 'items', 'mysql'];
        yield 'doubled quote inside string' => ["SELECT 'it''s FROM fake' AS s FROM items", 'items'];
        yield 'unterminated quote' => ['SELECT "unterminated FROM items', null];
        yield 'quoted FROM in WHERE' => ["SELECT a FROM items AS i WHERE x = 'FROM fake'", 'items'];

        // Derived tables
        yield 'derived table without inner FROM' => ['SELECT a FROM (SELECT 1) AS t', null];
        yield 'derived table reports inner table' => ['SELECT a FROM (SELECT b FROM inner_items) AS t', 'inner_items'];
        yield 'derived table with JOIN' => ['SELECT a FROM (SELECT b FROM x JOIN y ON x.id = y.id) AS t', null];

        // INSERT
        yield 'insert simple' => ['INSERT INTO items (name) VALUES (?)', 'items'];
        yield 'insert lowercase' => ['insert into items values (?)', 'items'];
        yield 'insert qualified' => ['INSERT INTO public.items (name) VALUES (?)', 'public.items'];
        yield 'insert backticked' => ['INSERT INTO `items` VALUES (?)', 'items'];
        yield 'insert double-quoted' => ['INSERT INTO "items" VALUES (?)', 'items'];
        yield 'insert sqlite OR REPLACE' => ['INSERT OR REPLACE INTO items VALUES (?)', 'items'];

        // UPDATE
        yield 'update simple' => ['UPDATE items SET price = ?', 'items'];
        yield 'update lowercase' => ['update items set price = ?', 'items'];
        yield 'update qualified' => ['UPDATE public.items SET price = ?', 'public.items'];
        yield 'update backticked' => ['UPDATE `items` SET price = ?', 'items'];
        yield 'update sqlite OR FAIL' => ['UPDATE OR FAIL items SET price = ?', 'items'];
        yield 'update with alias' => ['UPDATE items i SET price = ?', 'items'];

        // DELETE
        yield 'delete simple' => ['DELETE FROM items WHERE id = ?', 'items'];
        yield 'delete lowercase' => ['delete from items', 'items'];
        yield 'delete qualified' => ['DELETE FROM public.items', 'public.items'];
        yield 'delete bracketed' => ['DELETE FROM [items] WHERE id = 1', 'items'];

        // SELECT
        yield 'select star' => ['SELECT * FROM items', 'items'];
        yield 'select with where' => ['SELECT id FROM items WHERE name = ?', 'items'];
        // Multi-collection operations must not claim a single collection, per semconv.
        yield 'select with join yields no collection' => ['SELECT * FROM items JOIN orders ON items.id = orders.item_id', null];
        yield 'select with left join yields no collection' => ['SELECT * FROM items LEFT JOIN orders ON items.id = orders.item_id', null];
        yield 'join inside subquery keeps outer table' => ['SELECT * FROM items WHERE id IN (SELECT item_id FROM orders JOIN refs ON refs.id = orders.ref_id)', 'items'];
        yield 'derived table with join yields no collection' => ['SELECT * FROM (SELECT * FROM b JOIN c ON b.id = c.id) t', null];
        yield 'select with alias' => ['SELECT u.name FROM users u WHERE u.id = ?', 'users'];
        yield 'select count' => ['SELECT COUNT(*) FROM items', 'items'];
        yield 'select multiline' => ["SELECT *\n  FROM items\n  WHERE id = ?", 'items'];
        yield 'select qualified' => ['SELECT * FROM public.items', 'public.items'];
        yield 'select quoted schema' => ['SELECT * FROM "public"."users"', 'public.users'];
        yield 'select half-quoted schema' => ['SELECT * FROM public."user"', 'public.user'];
        yield 'select bracketed schema' => ['SELECT * FROM [dbo].[Users]', 'dbo.Users'];
        yield 'select only' => ['SELECT * FROM ONLY items', 'items'];
        yield 'json path operator is no comment' => ["SELECT data #>> '{a}' FROM docs", 'docs', 'postgresql'];
        yield 'sql server temporary table' => ['SELECT * FROM #basket', '#basket', 'microsoft.sql_server'];
        yield 'nested comment' => ['SELECT a /* x /* y */ FROM fake */ FROM items', 'items', 'postgresql'];
        yield 'array literal' => ["SELECT * FROM items WHERE tag = ANY(ARRAY['a', 'b'])", 'items', 'postgresql'];
        yield 'comma join yields no collection' => ['SELECT * FROM a, b', null];
        yield 'union yields no collection' => ['SELECT * FROM a UNION SELECT * FROM b', null];
        yield 'insert select keeps the written table' => ['INSERT INTO a SELECT * FROM b', 'a'];

        // REPLACE (MySQL/SQLite)
        yield 'replace into' => ['REPLACE INTO items VALUES (?)', 'items'];

        // No target / unsupported
        yield 'begin' => ['BEGIN', null];
        yield 'commit' => ['COMMIT', null];
        yield 'rollback' => ['ROLLBACK', null];
        yield 'create table' => ['CREATE TABLE items (id INT)', null];
        // The only table there is, although inside a subquery.
        yield 'select subquery captures inner table' => ['SELECT * FROM (SELECT id FROM users) sub', 'users'];
        yield 'empty' => ['', null];
        yield 'unknown' => ['EXPLAIN ANALYZE SELECT 1', null];
    }

    #[DataProvider('nameProvider')]
    public function testName(string $sql, string $expected): void
    {
        self::assertSame($expected, SqlSummary::of($sql, 'mysql')->name('app', 'mysql'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nameProvider(): iterable
    {
        // The examples of semconv's "Generating a summary of the query".
        yield 'spec: single operation' => ['SELECT * FROM wuser_table WHERE username = ?', 'SELECT wuser_table'];
        yield 'spec: multiple operations' => ['INSERT INTO shipping_details (order_id, address) SELECT order_id, address FROM orders WHERE order_id = ?', 'INSERT shipping_details SELECT orders'];
        yield 'spec: multiple collections' => ['SELECT * FROM songs, artists WHERE songs.artist_id == artists.id', 'SELECT songs artists'];
        yield 'spec: anonymous table' => ['SELECT order_date FROM (SELECT * FROM orders o JOIN customers c ON o.customer_id = c.customer_id)', 'SELECT SELECT orders customers'];

        yield 'orm join' => ['SELECT t0.id AS id_1, t0.name AS name_2 FROM product t0 LEFT JOIN category t1 ON t0.category_id = t1.id WHERE t0.slug = ? LIMIT 1', 'SELECT product category'];
        yield 'subquery in a condition' => ['SELECT * FROM items WHERE id IN (SELECT item_id FROM orders)', 'SELECT items SELECT orders'];
        yield 'cte names are not tables' => ['WITH x AS (SELECT id FROM t), y AS (SELECT 1) INSERT INTO u SELECT * FROM x, y', 'SELECT t SELECT INSERT u SELECT'];
        yield 'extract is not a FROM clause' => ['SELECT EXTRACT(year FROM created) FROM events', 'SELECT events'];
        yield 'is distinct from' => ['SELECT a FROM t WHERE x IS DISTINCT FROM y', 'SELECT t'];
        yield 'table function' => ['SELECT * FROM generate_series(1, 10) g', 'SELECT app'];
        yield 'locking clause' => ['SELECT * FROM a FOR UPDATE', 'SELECT a'];
        yield 'mysql upsert' => ['INSERT INTO t (a) VALUES (?) ON DUPLICATE KEY UPDATE a = 1', 'INSERT t'];
        yield 'postgres upsert' => ['INSERT INTO t (a) VALUES (?) ON CONFLICT (id) DO UPDATE SET a = excluded.a', 'INSERT t'];
        yield 'replace function' => ["UPDATE t SET a = REPLACE(a, 'x', 'y')", 'UPDATE t'];
        yield 'merge' => ['MERGE INTO target t USING src s ON t.id = s.id WHEN MATCHED THEN UPDATE SET a = 1', 'MERGE target src'];
        yield 'procedure' => ['CALL refresh_stats(1)', 'CALL refresh_stats'];
        yield 'no table' => ['BEGIN', 'BEGIN app'];
        yield 'nothing recognised' => ['', 'app'];
        yield 'dates and values stay out' => ["DELETE FROM sessions WHERE token = 'secret' AND age > 42", 'DELETE sessions'];
    }

    public function testNameWithoutANamespace(): void
    {
        self::assertSame('BEGIN', SqlSummary::of('BEGIN', 'mysql')->name(null, 'mysql'));
        self::assertSame('postgresql', SqlSummary::of('', 'postgresql')->name(null, 'postgresql'));
        self::assertSame('db', SqlSummary::of('', '')->name(null, ''));
    }

    public function testStoredProcedure(): void
    {
        self::assertSame('dbo.usp_run', SqlSummary::of('EXEC [dbo].[usp_run] 1', 'microsoft.sql_server')->storedProcedure);
        self::assertNull(SqlSummary::of('SELECT 1', 'mysql')->storedProcedure);
    }

    public function testLongSummaryIsCutBetweenNames(): void
    {
        $tables = array_map(static fn (int $i): string => 'some_rather_long_table_name_'.$i, range(1, 20));
        $name = SqlSummary::of('SELECT * FROM '.implode(', ', $tables), 'mysql')->name(null, 'mysql');

        self::assertLessThanOrEqual(255, \strlen($name));
        self::assertMatchesRegularExpression('/^SELECT( some_rather_long_table_name_\d+)+$/', $name);
    }

    public function testVeryLargeStatement(): void
    {
        $sql = "INSERT INTO blobs (a) VALUES ('".str_repeat("a''b\\\\", 300_000)."')";

        self::assertSame('INSERT blobs', SqlSummary::of($sql, 'mysql')->name(null, 'mysql'));
    }

    public function testMaskLiterals(): void
    {
        $sql = "SELECT col1 FROM \"T\" WHERE a = 'bob''s' AND b = 12.5 AND c = ? AND d = :id2 AND e = \$1 /* alice@example.com */";

        self::assertSame('SELECT col1 FROM "T" WHERE a = ? AND b = ? AND c = ? AND d = :id2 AND e = $1 ', SqlSummary::maskLiterals($sql, 'postgresql'));
        self::assertStringContainsString('FROM ? WHERE', SqlSummary::maskLiterals($sql, 'mysql'), 'double quotes hold strings in MySQL');
        self::assertSame('SELECT ?', SqlSummary::maskLiterals('SELECT $tag$secret$tag$', 'postgresql'));
    }

    #[DataProvider('literalProvider')]
    public function testNoLiteralGetsOut(string $dbSystem, string $sql): void
    {
        self::assertStringNotContainsString('S3cr3t', SqlSummary::maskLiterals($sql, $dbSystem));
        self::assertStringNotContainsString('S3cr3t', SqlSummary::of($sql, $dbSystem)->name('app', $dbSystem));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function literalProvider(): iterable
    {
        foreach (['postgresql', 'sqlite', 'microsoft.sql_server', 'oracle.db', 'other_sql'] as $dbSystem) {
            yield 'backslash is no escape on '.$dbSystem => [$dbSystem, "INSERT INTO log (dir, note) VALUES ('C:\\', 'x JOIN S3cr3t y')"];
        }
        yield 'mysql escapes' => ['mysql', "SELECT 'a''S3cr3t', 'it\\'s FROM S3cr3t', _utf8'S3cr3t' FROM t"];
        yield 'mysql double quotes' => ['mysql', 'SELECT * FROM t WHERE a = "x\" JOIN S3cr3t ON"'];
        yield 'mariadb json' => ['mariadb', 'INSERT INTO t (doc) VALUES ("{\"password\":\"S3cr3t\"}")'];
        yield 'mysql hash comment' => ['mysql', "SELECT 1 #- S3cr3t\n"];
        yield 'mysql dangling escape' => ['mysql', "SELECT 'S3cr3t\\"];
        yield 'postgres escape string' => ['postgresql', "SELECT E'a\\' FROM S3cr3t', U&'S3cr3t'"];
        yield 'postgres dollar quotes' => ['postgresql', 'SELECT $$ FROM S3cr3t $$, $x$ $X$ FROM S3cr3t $x$ FROM t'];
        yield 'postgres array' => ['postgresql', "SELECT * FROM t WHERE a = ANY(ARRAY['S3cr3t','b'])"];
        yield 'postgres subscript' => ['postgresql', "SELECT doc['S3cr3t'] FROM t"];
        yield 'postgres nested comment' => ['postgresql', 'SELECT /* a /* b */ FROM S3cr3t */ 1'];
        yield 'oracle quotes' => ['oracle.db', "SELECT q'[it's FROM S3cr3t]', nq'!it's FROM S3cr3t!' FROM dual"];
        yield 'sqlite double quotes' => ['sqlite', 'SELECT * FROM t WHERE token = "S3cr3t"'];
        yield 'sql server double quotes' => ['microsoft.sql_server', 'SELECT * FROM t WHERE token = "S3cr3t"'];
        yield 'unterminated' => ['postgresql', "SELECT a FROM t WHERE x = ' FROM S3cr3t"];
        yield 'comment in a list' => ['sqlite', "SELECT a FROM t WHERE x IN (1, -- it's\n 'x JOIN S3cr3t y')"];
    }

    #[DataProvider('hostileProvider')]
    public function testHostileStatementsTakeLinearTime(string $dbSystem, string $piece): void
    {
        $sql = 'SELECT '.str_repeat($piece, intdiv(300_000, \strlen($piece)));
        $start = hrtime(true);
        SqlSummary::maskLiterals($sql, $dbSystem);
        SqlSummary::of($sql, $dbSystem);

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostileProvider(): iterable
    {
        yield 'dollar tags' => ['postgresql', '$a$ $b$ '];
        yield 'nested comments' => ['postgresql', '/* '];
        yield 'oracle quotes' => ['oracle.db', "q'[ "];
        yield 'brackets' => ['microsoft.sql_server', '[ '];
        yield 'parentheses' => ['mysql', '(1, '];
        yield 'escapes' => ['mysql', "'\\"];
        yield 'names' => ['sqlite', 'a . '];
    }

    #[DataProvider('dialectNameProvider')]
    public function testNamesOfOtherDialects(string $dbSystem, string $sql, string $expected): void
    {
        self::assertSame($expected, SqlSummary::of($sql, $dbSystem)->name('app', $dbSystem));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function dialectNameProvider(): iterable
    {
        yield 'distinct star' => ['mysql', 'SELECT DISTINCT * FROM users', 'SELECT users'];
        yield 'distinct placeholder' => ['postgresql', 'SELECT DISTINCT ? FROM users', 'SELECT users'];
        yield 'is not distinct from' => ['postgresql', 'SELECT * FROM t WHERE a IS NOT DISTINCT FROM b', 'SELECT t'];
        yield 'insert with a cte' => ['postgresql', 'INSERT INTO t WITH q AS (SELECT id FROM s) SELECT id FROM q', 'INSERT t SELECT s SELECT'];
        yield 'merge without into' => ['microsoft.sql_server', 'MERGE Target USING Source ON 1 = 1', 'MERGE Target Source'];
        yield 'merge top' => ['microsoft.sql_server', 'MERGE TOP (10) INTO Target USING Source ON 1 = 1', 'MERGE Target Source'];
        yield 'table hint' => ['microsoft.sql_server', 'INSERT INTO t WITH (TABLOCK) SELECT a FROM s', 'INSERT t SELECT s'];
        yield 'exec with a return value' => ['microsoft.sql_server', 'EXEC @rc = dbo.usp_run 1', 'EXEC dbo.usp_run'];
        yield 'default schema' => ['microsoft.sql_server', 'SELECT * FROM db..Users', 'SELECT db..Users'];
    }
}
