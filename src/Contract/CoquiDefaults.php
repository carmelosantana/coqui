<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Contract;

final class CoquiDefaults
{
    public const int HTTP_MAX_TIMEOUT_SECONDS = 300;
    public const int DIRECTORY_MODE = 0755;
    public const int JSON_DECODE_DEPTH = 512;
    public const int SQLITE_CACHE_SIZE_KB = -8000;
    public const int EDIT_HISTORY_RETENTION_DAYS = 7;
    public const int MAX_RECURSIVE_ITEMS = 10_000;
    public const int MAX_EDIT_FILE_SIZE = 10_485_760;
}
