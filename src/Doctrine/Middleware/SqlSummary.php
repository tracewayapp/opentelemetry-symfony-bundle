<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * A SQL statement's operations and tables in order, as semconv defines db.query.summary: "SELECT songs artists".
 *
 * @internal
 */
final class SqlSummary
{
    private const MAX_LENGTH = 255;
    private const MAX_CACHED = 256;
    private const MAX_CACHED_SQL_LENGTH = 8192;

    /** Every quantifier is possessive and every quote may stay open, so matching is linear and nothing after a broken quote is taken for SQL. */
    private const STRING = "'(?:[^']++|'')*+(?:'|\\z)";
    private const STRING_WITH_ESCAPES = "'(?:[^'\\\\]++|''|\\\\.?+)*+(?:'|\\z)";
    private const DOLLAR_QUOTED = '(?<tag>\$(?:[a-z_\x80-\xff][\w\x80-\xff]*+)?+\$).*?(?:(?-i:\k<tag>)|\z)';
    private const ORACLE_QUOTED = "\\bn?q'(?:\\[.*?(?:\\]'|\\z)|\\{.*?(?:\\}'|\\z)|\\(.*?(?:\\)'|\\z)|<.*?(?:>'|\\z)|(?<mark>.).*?(?:\\k<mark>'|\\z))";

    private const DOUBLE_QUOTED = '"(?:[^"]++|"")*+(?:"|\z)';
    private const DOUBLE_QUOTED_WITH_ESCAPES = '"(?:[^"\\\\]++|""|\\\\.?+)*+(?:"|\z)';
    private const BACKTICKED = '`(?:[^`]++|``)*+(?:`|\z)';
    private const BRACKETED = '\[(?:[^\]]++|\]\])*+(?:\]|\z)';

    private const COMMENT = '--[^\n]*+|\/\*.*?(?:\*\/|\z)';
    private const NESTED_COMMENT = '--[^\n]*+|(?<block>\/\*(?:[^*\/]++|\*(?!\/)|\/(?!\*)|(?&block))*+(?:\*\/|\z))';

    private const WORD = '[a-z_\x80-\xff][\w$\x80-\xff]*+';

    /** Where double quotes only ever hold names; elsewhere they may hold strings, depending on the settings. */
    private const DOUBLE_QUOTES_ARE_NAMES = ['postgresql', 'oracle.db', 'ibm.db2'];

    /** Statements that can also start inside another one. */
    private const OPERATIONS = ['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'MERGE' => true, 'REPLACE' => true];

    private const TABLE_MODIFIERS = ['ONLY' => true, 'LATERAL' => true, 'IGNORE' => true, 'LOW_PRIORITY' => true];

    private const END_OF_TABLES = [
        'WHERE' => true, 'SET' => true, 'GROUP' => true, 'ORDER' => true, 'HAVING' => true, 'LIMIT' => true, 'OFFSET' => true, 'FETCH' => true,
        'UNION' => true, 'EXCEPT' => true, 'INTERSECT' => true, 'VALUES' => true, 'RETURNING' => true, 'WINDOW' => true, 'FOR' => true,
    ];

    /** @var array<string, array<string, self>> by database system */
    private static array $cache = [];

    /** @var array<string, array{non-empty-string, non-empty-string}> */
    private static array $patterns = [];

    private function __construct(
        /** @var non-empty-string|null */
        public readonly ?string $operation = null,
        /** @var non-empty-string|null Only when the statement works on this one table */
        public readonly ?string $collection = null,
        /** @var non-empty-string|null */
        public readonly ?string $storedProcedure = null,
        /** @var non-empty-string|null Null when the statement names no table or procedure */
        private readonly ?string $summary = null,
    ) {
    }

    public static function of(string $sql, string $dbSystem): self
    {
        if (\strlen($sql) > self::MAX_CACHED_SQL_LENGTH) {
            return self::parse($sql, $dbSystem);
        }

        // A long-lived worker must not keep SQL literals or comments as cache keys.
        $key = hash('xxh128', $sql, true);
        if (isset(self::$cache[$dbSystem][$key])) {
            return self::$cache[$dbSystem][$key];
        }

        $summary = self::parse($sql, $dbSystem);
        if (\count(self::$cache[$dbSystem] ?? []) >= self::MAX_CACHED) {
            self::$cache[$dbSystem] = [];
        }
        self::$cache[$dbSystem][$key] = $summary;

        return $summary;
    }

    /**
     * The span name and db.query.summary, falling back to the namespace, then the system.
     *
     * @return non-empty-string
     */
    public function name(?string $dbName, string $dbSystem): string
    {
        if (null !== $this->summary) {
            return $this->summary;
        }

        $name = trim($this->operation.' '.$dbName);

        return '' !== $name ? $name : ('' !== $dbSystem ? $dbSystem : 'db');
    }

    /** Replaces string and number literals with "?", leaving identifiers and placeholders alone. */
    public static function maskLiterals(string $sql, string $dbSystem): string
    {
        // Comments are free text and may hold anything. Drop them entirely.
        return preg_replace_callback(self::patterns($dbSystem)[1], static fn (array $match): string => isset($match['comment']) ? '' : '?', $sql) ?? '';
    }

    /**
     * @return array{non-empty-string, non-empty-string} for the tokens of the summary, and for masking
     */
    private static function patterns(string $dbSystem): array
    {
        if (isset(self::$patterns[$dbSystem])) {
            return self::$patterns[$dbSystem];
        }

        [$strings, $quotedNames, $comment, $word] = match ($dbSystem) {
            'mysql', 'mariadb' => [self::STRING_WITH_ESCAPES, [self::DOUBLE_QUOTED_WITH_ESCAPES, self::BACKTICKED], '\#[^\n]*+|'.self::COMMENT, self::WORD],
            'postgresql' => ['\bE'.self::STRING_WITH_ESCAPES.'|'.self::STRING.'|'.self::DOLLAR_QUOTED, [self::DOUBLE_QUOTED], self::NESTED_COMMENT, self::WORD],
            // #temporary and ##global temporary tables.
            'microsoft.sql_server' => [self::STRING, [self::DOUBLE_QUOTED, self::BRACKETED], self::NESTED_COMMENT, '\#{0,2}+'.self::WORD],
            'sqlite' => [self::STRING, [self::DOUBLE_QUOTED, self::BACKTICKED, self::BRACKETED], self::COMMENT, self::WORD],
            'oracle.db' => [self::ORACLE_QUOTED.'|'.self::STRING, [self::DOUBLE_QUOTED], self::COMMENT, self::WORD],
            default => [self::STRING, [self::DOUBLE_QUOTED, self::BACKTICKED, '\[[^\]\[\'"]*+\]'], self::COMMENT, self::WORD],
        };

        $name = '(?:'.implode('|', $quotedNames).'|'.$word.')';
        $simpleString = 'mysql' === $dbSystem || 'mariadb' === $dbSystem ? self::STRING_WITH_ESCAPES : self::STRING;

        // Skips literals, comments and aliases, and keeps a qualified name or a parenthesised list of plain values as one token.
        $assignment = 'microsoft.sql_server' === $dbSystem ? '|@\w++\s*+=' : '';
        $tokens = '/(?:'.$strings.'|'.$comment.$assignment.'|\bAS\s++(?!(?:SELECT|WITH|NOT|MATERIALIZED)\b)'.$name.')(*SKIP)(*FAIL)'
            .'|\((?:[\s?,\d.+]++|-(?!-)|:\w++|[$@]\w++|'.$simpleString.')*+\)'
            .'|'.$name.'(?:(?:\s*+\.)++\s*+'.$name.')*+'
            .'|[(),;]'
            .'/is';

        $literals = '(?<literal>'.$strings.'|(?<![\w$])\d[\w.]*+';
        if (!\in_array($dbSystem, self::DOUBLE_QUOTES_ARE_NAMES, true)) {
            $literals .= '|'.array_shift($quotedNames);
        }
        // Leave names and placeholders in place without calling PHP for every word of a prepared statement.
        $masking = '/'.$literals.')|(?<comment>'.$comment.')|(?:'.implode('|', [...$quotedNames, $word]).'|:\w++|[$@][a-z_]\w*+|\?\d*+'
            .('postgresql' === $dbSystem ? '|\$\d++' : '').')(*SKIP)(*FAIL)/is';

        return self::$patterns[$dbSystem] = [$tokens, $masking];
    }

    private static function parse(string $sql, string $dbSystem): self
    {
        if (!preg_match_all(self::patterns($dbSystem)[0], $sql, $matches)) {
            return new self();
        }

        // An identifier in another encoding must not end up in the span name.
        $tokens = mb_check_encoding($sql, 'UTF-8') ? $matches[0] : array_map(Utf8::scrub(...), $matches[0]);
        $count = \count($tokens);

        /** @var list<non-empty-string> $parts */
        $parts = [];
        /** @var array<string, true> $cteNames */
        $cteNames = [];
        $operation = $procedure = null;
        $mainDepth = $depth = 0;
        /** @var array<int, string> $operations by parenthesis depth, as are the table and CTE lists being read */
        $operations = [];
        /** @var array<int, bool> $tableLists */
        $tableLists = [];
        /** @var array<int, bool> $cteLists */
        $cteLists = [];
        /** @var array<string, true> $allTargets */
        $allTargets = [];
        /** @var array<string, true> $mainTargets */
        $mainTargets = [];
        $mainSubqueries = 0;
        $expectTable = $expectCte = $mainEnded = false;

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            $first = $token[0];

            if ('(' === $first) {
                if ('(' === $token) {
                    if ($expectTable && $depth === $mainDepth && null !== $operation) {
                        ++$mainSubqueries;
                    }
                    $operations[$depth + 1] = $expectTable ? $operations[$depth] ?? '' : '';
                    $tableLists[++$depth] = $expectTable;
                    $cteLists[$depth] = false;
                }
                continue;
            }
            if (')' === $first) {
                $depth > 0 && --$depth;
                $expectTable = false;
                continue;
            }
            if (',' === $first) {
                $expectTable = $tableLists[$depth] ?? false;
                $expectCte = $cteLists[$depth] ?? false;
                continue;
            }
            if (';' === $first) {
                $operations = $tableLists = $cteLists = [];
                $depth = 0;
                $expectTable = $expectCte = false;
                continue;
            }

            $isQuoted = '"' === $first || '`' === $first || '[' === $first;
            $word = $isQuoted ? '' : strtoupper($token);
            $next = $tokens[$i + 1] ?? '';
            $previous = $i > 0 ? $tokens[$i - 1] : '';

            if ($expectCte && 'RECURSIVE' !== $word) {
                $cteNames[strtolower($token)] = true;
                $expectCte = false;
                continue;
            }

            if (isset(self::OPERATIONS[$word]) && ('SELECT' === $word || self::startsStatement($previous, $next))) {
                if (null === $operation || ('WITH' === $operation && 0 === $depth)) {
                    $operation = $word;
                    $mainDepth = $depth;
                } elseif ($depth === $mainDepth) {
                    // INSERT ... SELECT still writes to one table; a UNION reads from several.
                    $mainEnded = true;
                    $mainSubqueries += 'SELECT' === $operation ? 1 : 0;
                }
                $parts[] = $word;
                $operations[$depth] = $word;
                $cteLists[$depth] = false;
                $tableLists[$depth] = 'UPDATE' === $word;
                // SQL Server's MERGE can do without INTO.
                $expectTable = 'UPDATE' === $word || 'MERGE' === $word;
                continue;
            }

            if (null === $operation) {
                if ('' === $word) {
                    return new self();
                }
                $operation = $word;
                if ('WITH' === $word) {
                    $cteLists[$depth] = $expectCte = true;
                    continue;
                }
                $parts[] = $word;
                $operations[$depth] = $word;
                if ('CALL' === $word || 'EXEC' === $word) {
                    $procedure = self::unquote($next);
                    if (null !== $procedure) {
                        $parts[] = $procedure;
                        ++$i;
                    }
                }
                continue;
            }

            // INSERT INTO t WITH x AS (...) SELECT, but not INSERT INTO t WITH (TABLOCK).
            if ('WITH' === $word && ('(' === $previous || ('INSERT' === ($operations[$depth] ?? '') && !str_starts_with($next, '(')))) {
                $cteLists[$depth] = $expectCte = true;
                continue;
            }

            if (self::introducesTable($word, $operations[$depth] ?? '', $previous, $tokens[$i - 2] ?? '')) {
                $expectTable = true;
                $tableLists[$depth] = 'INTO' !== $word;
                continue;
            }

            if (isset(self::END_OF_TABLES[$word])) {
                $tableLists[$depth] = $expectTable = false;
                continue;
            }

            if (!$expectTable) {
                continue;
            }

            if (isset(self::TABLE_MODIFIERS[$word]) || ('TOP' === $word && str_starts_with($next, '('))) {
                continue;
            }
            // SQLite's UPDATE OR FAIL.
            if ('OR' === $word) {
                ++$i;
                continue;
            }

            $expectTable = false;
            $table = self::unquote($token);
            // A name followed by a parenthesis is a function, unless it is the table of an INSERT with its columns.
            $isFunction = str_starts_with($next, '(') && ($tableLists[$depth] ?? false);
            if (null === $table || $isFunction || isset($cteNames[strtolower($token)])) {
                continue;
            }

            $parts[] = $table;
            $allTargets[$table] = true;
            if ($depth === $mainDepth && !$mainEnded && 'WITH' !== $operation) {
                $mainTargets[$table] = true;
            }
        }

        $collection = null;
        if (1 === \count($mainTargets) && 0 === $mainSubqueries) {
            $collection = array_key_first($mainTargets);
        } elseif ([] === $mainTargets && 1 === \count($allTargets)) {
            $collection = array_key_first($allTargets);
        }
        $collection = null === $collection ? null : (string) $collection;

        return new self(
            $operation,
            '' === $collection ? null : $collection,
            $procedure,
            [] !== $allTargets || null !== $procedure ? self::join($parts) : null,
        );
    }

    /** Tells the statement UPDATE from FOR UPDATE and ON DUPLICATE KEY UPDATE, and REPLACE INTO from REPLACE(). */
    private static function startsStatement(string $previous, string $next): bool
    {
        return \in_array($previous, ['', '(', ')', ';'], true) && !str_starts_with($next, '(');
    }

    private static function introducesTable(string $word, string $operation, string $previous, string $beforePrevious): bool
    {
        return match ($word) {
            // Not EXTRACT(year FROM x), whose parenthesis holds no statement, nor IS [NOT] DISTINCT FROM.
            'FROM' => isset(self::OPERATIONS[$operation])
                && !('DISTINCT' === strtoupper($previous) && \in_array(strtoupper($beforePrevious), ['IS', 'NOT'], true)),
            'JOIN' => true,
            'INTO' => \in_array($operation, ['INSERT', 'REPLACE', 'MERGE'], true),
            'USING' => 'MERGE' === $operation,
            default => false,
        };
    }

    /**
     * Drops the quotes of each part of a possibly schema-qualified name.
     *
     * @return non-empty-string|null null when the token is no name
     */
    private static function unquote(string $token): ?string
    {
        if ('' === $token || \in_array($token[0], ['(', ')', ',', ';'], true)) {
            return null;
        }

        $name = strpbrk($token, '"`[ ') ? preg_replace(['/["`\[\]]/', '/\s*\.\s*/'], ['', '.'], $token) : $token;

        return null === $name || '' === $name ? null : $name;
    }

    /**
     * @param list<non-empty-string> $parts
     *
     * @return non-empty-string|null
     */
    private static function join(array $parts): ?string
    {
        $summary = '';
        foreach ($parts as $part) {
            $longer = '' === $summary ? $part : $summary.' '.$part;
            if (\strlen($longer) > self::MAX_LENGTH) {
                break;
            }
            $summary = $longer;
        }

        return '' === $summary ? null : $summary;
    }
}
