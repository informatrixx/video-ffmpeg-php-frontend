<?php

declare(strict_types=1);

namespace App;

final class ProcessIdentity
{
    public static function read(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }
        $stat = @file_get_contents("/proc/{$pid}/stat");
        $bootId = @file_get_contents('/proc/sys/kernel/random/boot_id');
        if ($stat === false || $bootId === false) {
            return null;
        }
        // The command name in parentheses may itself contain spaces and parentheses.
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        if (!isset($fields[19])) {
            return null;
        }

        return [
            'token' => trim($bootId) . ':' . $fields[19],
            'group' => (int) $fields[2],
            'alive' => !in_array($fields[0], ['Z', 'X'], true),
        ];
    }

    public static function exists(int $pid): bool
    {
        return $pid > 0 && (@posix_kill($pid, 0) || posix_get_last_error() === 1);
    }
}
