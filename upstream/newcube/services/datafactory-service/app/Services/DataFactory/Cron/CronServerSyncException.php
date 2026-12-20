<?php

namespace App\Services\DataFactory\Cron;

use RuntimeException;

/**
 * Remote timingtask upsert failed; local schedule save/delete must not commit.
 */
final class CronServerSyncException extends RuntimeException
{
}
