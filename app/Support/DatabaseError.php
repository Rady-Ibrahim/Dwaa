<?php

namespace App\Support;

use PDOException;
use Throwable;

final class DatabaseError
{
    /**
     * MySQL/PDO codes that usually represent a transient connection failure
     * rather than a bug in the query itself.
     */
    public const TRANSIENT_CODES = [2002, 2003, 1040, 1203];

    public static function transientCode(Throwable $e): ?int
    {
        $errorInfo = $e instanceof PDOException ? $e->errorInfo : null;
        $code = (int) ($errorInfo[1] ?? 0);

        if (in_array($code, self::TRANSIENT_CODES, true)) {
            return $code;
        }

        $code = (int) $e->getCode();

        if (in_array($code, self::TRANSIENT_CODES, true)) {
            return $code;
        }

        if (preg_match('/\[(\d{4})\]/', $e->getMessage(), $matches)) {
            $code = (int) $matches[1];

            if (in_array($code, self::TRANSIENT_CODES, true)) {
                return $code;
            }
        }

        return null;
    }
}
