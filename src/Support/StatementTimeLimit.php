<?php

namespace Mmedia\LeChat\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;

/**
 * Stops queries that run too long on MySQL and MariaDB, so one expensive request can't hold the database.
 */
final class StatementTimeLimit
{
    /**
     * MariaDB's ER_STATEMENT_TIMEOUT and MySQL's ER_QUERY_TIMEOUT. A FULLTEXT search MariaDB stops fails with
     * HA_ERR_ABORTED_BY_USER (188, "Operation was interrupted") instead.
     */
    private const EXCEEDED_ERROR_CODES = [1969, 3024, 188];

    /**
     * Run $callback with each of its queries on $connection stopped after $seconds, then restore the previous limit.
     * A stopped query throws a QueryException that exceeded() recognises. Other databases run without a limit.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(ConnectionInterface $connection, float $seconds, Closure $callback): mixed
    {
        if (! $connection instanceof MySqlConnection) {
            return $callback();
        }

        // MariaDB counts seconds, MySQL milliseconds (and only for SELECT, which is what this is for). MariaDB refuses
        // the value as a bound string, so it goes in as a number.
        $maria = $connection->isMaria();
        $variable = $maria ? 'max_statement_time' : 'max_execution_time';
        $toValue = fn (float $limit): string => $maria ? sprintf('%F', $limit) : (string) (int) $limit;
        $previous = (float) $connection->selectOne("SELECT @@SESSION.{$variable} AS value")->value;
        $connection->statement("SET SESSION {$variable} = ".$toValue($maria ? $seconds : ceil($seconds * 1000)));

        try {
            return $callback();
        } finally {
            $connection->statement("SET SESSION {$variable} = ".$toValue($previous));
        }
    }

    /** Whether the query was stopped by run()'s limit. */
    public static function exceeded(QueryException $exception): bool
    {
        return in_array($exception->errorInfo[1] ?? null, self::EXCEEDED_ERROR_CODES, true);
    }
}
