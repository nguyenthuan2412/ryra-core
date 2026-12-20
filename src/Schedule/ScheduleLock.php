<?php

namespace Ryra\Core\Schedule;

/**
 * Keeps a "withoutOverlapping" schedule from running twice on the same machine, whatever the process.
 *
 * The lock belongs to the open file: the system releases it when the process ends, even after a crash,
 * so there is never a stale lock to delete by hand.
 */
class ScheduleLock
{
    /**
     * @param string|\Closure(): string $folder
     */
    public function __construct(private readonly string|\Closure $folder) {}

    /**
     * Run the task if nobody else is running it.
     *
     * @return bool False when the task was skipped.
     */
    public function run(ScheduleEntry $entry, callable $task): bool
    {
        $file = $this->open($entry->key);

        try {
            if (!\flock($file, LOCK_EX | LOCK_NB)) {
                return false;
            }

            try {
                $task();
            } finally {
                // A program started by the task may have inherited the file: closing it is not enough.
                \flock($file, LOCK_UN);
            }

            return true;
        } finally {
            \fclose($file);
        }
    }

    /**
     * @return resource
     */
    private function open(string $key)
    {
        $folder = $this->folder instanceof \Closure ? ($this->folder)() : $this->folder;
        $path = \join_paths($folder, \sha1($key) . '.lock');

        try {
            if (!\is_dir($folder)) {
                @\mkdir($folder, 0775, true);
            }
        } catch (\ErrorException) {
            // Created by another process at the same time; any other problem shows up below.
        }

        $file = null;
        try {
            $file = @\fopen($path, 'c');
        } catch (\ErrorException) {
            // The framework's error handler converts @ errors to exceptions.
        }

        return $file ?: throw new \RuntimeException("Cannot open the schedule lock file \"{$path}\".");
    }
}
