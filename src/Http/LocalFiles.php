<?php

namespace LaraBug\Http;

use Throwable;
use Carbon\Carbon;

/**
 * Every file the package keeps on the application's disk, and how they go.
 *
 * All of it lives under storage/larabug, the retry buffer aside when
 * LB_RETRY_BUFFER_PATH moves it:
 *
 *   retry-buffer/       events the server could not take, see RetryBuffer
 *   accepts-gzip        whether the server reads gzip, see Compression
 *   cve-settled         when the lockfiles were last found up to date, see
 *                       Cve\RequestTrigger
 *
 * Nothing is ever written anywhere else, and never a compressed payload.
 *
 * prune() is what `larabug:flush --prune` runs, daily from the scheduler and
 * once after every `composer install` or `composer update`, so files earlier
 * versions left behind go with the upgrade. It never removes a file that is
 * still in use, unless asked to remove everything, and never a file it did
 * not write: a buffer pointed at a directory of the application's own loses
 * nothing but the package's own files.
 */
class LocalFiles
{
    /** A temporary file this old belongs to a process that stopped while writing it. */
    protected static int $abandonedAfter = 3600;

    public static function directory(): string
    {
        return storage_path('larabug');
    }

    /**
     * Whether anything the package keeps is on disk at all. A stat or two,
     * so the daily prune starts no process on a server where there is none.
     */
    public static function exist(): bool
    {
        try {
            return is_dir(static::directory()) || is_dir(RetryBuffer::configuredPath());
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Write a file so that a reader in another process sees either the old
     * contents or the new, never half of either: to a temporary name beside
     * it, then renamed into place. False when the disk would not have it,
     * which callers take as "not remembered" and carry on.
     */
    public static function write(string $path, string $contents): bool
    {
        try {
            $directory = dirname($path);

            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                return false;
            }

            $temporary = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(4)));

            if (@file_put_contents($temporary, $contents) === false) {
                @unlink($temporary);

                return false;
            }

            if (! @rename($temporary, $path)) {
                @unlink($temporary);

                return false;
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Remove what the package no longer needs: events past the buffer's
     * bounds, a buffer that is switched off or no longer configured, state
     * that has run out or describes another server, temporary files nobody
     * will finish, and the directories once they are empty.
     *
     * @param  bool  $everything  Everything the package keeps, kept events included.
     * @param  bool  $dryRun  Only say what would go.
     * @return array<string, string> Path => why it goes.
     */
    public static function prune(bool $everything = false, bool $dryRun = false): array
    {
        try {
            $removed = [];

            foreach (static::retryBuffers() as [$buffer, $isAbandoned]) {
                $removed += $buffer->prune($everything, $dryRun, $isAbandoned);
            }

            $removed += Compression::forConfiguredServer()->prune($everything, $dryRun);
            $removed += static::pruneCveSettled($everything, $dryRun);

            if (! $dryRun) {
                @rmdir(static::directory());
            }

            return $removed;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Remove a file, or only say that it would go.
     *
     * @param  array<string, string>  $removed
     */
    public static function remove(string $path, string $reason, bool $dryRun, array &$removed): void
    {
        if (! $dryRun && ! @unlink($path) && file_exists($path)) {
            return;
        }

        $removed[$path] = $reason;
    }

    /**
     * Temporary files in a directory that are past $abandonedAfter, or all of
     * them, matching one of the package's own names.
     *
     * @return array<int, string>
     */
    public static function temporaryFiles(string $directory, string $pattern, bool $all): array
    {
        $files = [];

        foreach (@scandir($directory) ?: [] as $name) {
            if (! preg_match($pattern, $name)) {
                continue;
            }

            $path = "{$directory}/{$name}";

            if ($all || (int) @filemtime($path) < time() - static::$abandonedAfter) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * The configured buffer, and the default one when the configured buffer
     * lives elsewhere. A buffer that is switched off, or at a path that is no
     * longer configured, is never sent from again: it is abandoned.
     *
     * @return array<int, array{0: RetryBuffer, 1: bool}>
     */
    protected static function retryBuffers(): array
    {
        $configured = RetryBuffer::asConfigured();

        $buffers = [[$configured, RetryBuffer::fromConfig() === null]];

        if (! static::samePath($configured->path(), RetryBuffer::defaultPath())) {
            $buffers[] = [RetryBuffer::asConfigured(RetryBuffer::defaultPath()), true];
        }

        return $buffers;
    }

    /**
     * The mark is a second line of state for the CVE trigger, read after
     * every request: when the lockfiles last looked up to date, and until
     * when. Once that moment has passed, or the trigger is off, it says
     * nothing anymore.
     *
     * @return array<string, string>
     */
    protected static function pruneCveSettled(bool $everything, bool $dryRun): array
    {
        $removed = [];
        $path = static::directory().'/cve-settled';

        if (! is_file($path)) {
            return [];
        }

        $reason = match (true) {
            $everything => 'state, removed with --all',
            ! static::cveTriggerIsOn() => 'state of the CVE check, which is switched off',
            (int) @file_get_contents($path) <= Carbon::now()->getTimestamp() => 'state of the CVE check that has run out',
            default => null,
        };

        if ($reason !== null) {
            static::remove($path, $reason, $dryRun, $removed);
        }

        return $removed;
    }

    protected static function cveTriggerIsOn(): bool
    {
        if (! filter_var(config('larabug.cve.enabled', true), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return in_array(strtolower((string) config('larabug.cve.trigger', 'both')), ['request', 'both'], true);
    }

    protected static function samePath(string $one, string $other): bool
    {
        $one = realpath($one) ?: rtrim($one, '/\\');
        $other = realpath($other) ?: rtrim($other, '/\\');

        return $one === $other;
    }
}
