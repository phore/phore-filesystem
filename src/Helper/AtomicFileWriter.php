<?php

declare(strict_types=1);

namespace Phore\FileSystem\Helper;

use Phore\FileSystem\Exception\FileAccessException;
use Phore\FileSystem\Exception\FilesystemException;
use Phore\FileSystem\PhoreFile;

/** @internal Atomarer Schreibpfad von PhoreFile::set_contents(). */
final class AtomicFileWriter
{
    public function __construct(private readonly PhoreFile $file)
    {
    }

    /**
     * Sperrt das Zielverzeichnis bis zum Abschluss des atomaren Schreibvorgangs.
     * Prüft Ziel und Schreibrechte und überspringt bei $ifChanged identische Inhalte.
     * Der Lock bleibt gültig, wenn rename() den Ziel-Inode austauscht.
     *
     * @throws FilesystemException Wenn Lock, Zielprüfung oder Austausch fehlschlagen.
     * @see self::_write_temp_file_and_rename()
     */
    public function write(string $contents, bool $ifChanged = false): void
    {
        $path = $this->file->getFilesystemPathForOperation('atomic write');
        $directory = $this->file->withDirName()->getFilesystemPathForOperation('lock directory', false);

        // Der Verzeichnis-Lock bleibt beim Austausch des Ziel-Inodes bestehen.
        $lock = @fopen($directory, 're');
        if (!$lock) {
            throw new FileAccessException("Cannot open directory '$directory' for atomic write of '$path'.");
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileAccessException("Cannot lock '$directory' for atomic write of '$path'.");
            }
            clearstatcache(true);
            $path = $this->file->getFilesystemPathForOperation('atomic write');
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                throw new FileAccessException("Atomic write requires a regular file, got link or special file '$path'.");
            }

            $prefix = '.phore-atomic-' . substr(hash('sha256', basename($path)), 0, 24) . '-';
            $this->_remove_stale_files($directory, $prefix);
            $stat = null;
            if (file_exists($path)) {
                if ($ifChanged && $this->file->get_contents() === $contents) {
                    return;
                }
                $this->file->assertWritable();
                $stat = @stat($path);
                if ($stat === false) {
                    throw new FileAccessException("Cannot read owner and permissions of '$path'.");
                }
            }
            $this->_write_temp_file_and_rename($directory, $prefix, $contents, $stat);
        } finally {
            fclose($lock);
        }
    }

    /** Entfernt unter dem Verzeichnis-Lock nur eigene temporäre Dateien dieses Ziels. */
    private function _remove_stale_files(string $directory, string $prefix): void
    {
        foreach (new \FilesystemIterator($directory) as $entry) {
            $base = $entry->getFilename();
            if (!str_starts_with($base, $prefix)
                || !preg_match('/^[a-zA-Z0-9]{6,}$/D', substr($base, strlen($prefix)))) {
                continue;
            }

            $temp = $this->file->withFileName($base);
            $name = $temp->getFilesystemPathForOperation('atomic cleanup', false);
            $stat = @lstat($name);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000
                || $stat['nlink'] !== 1 || !$temp->isOwnedBy()) {
                throw new FileAccessException("Refusing to remove unsafe or foreign temporary file '$name'.");
            }
            $temp->unlink();
        }
    }

    /** Prüft die geöffnete Datei vor dem ersten Schreiben und erneut vor dem Austausch. */
    private function _assert_same_file(string $name, array $expected, array|false $actual): void
    {
        if (!$actual || $actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']
            || ($actual['mode'] & 0170000) !== 0100000 || $actual['nlink'] !== 1) {
            throw new FileAccessException("Temporary file '$name' was replaced, linked or removed.");
        }
    }

    /**
     * Erstellt die Datei mit restriktiven Rechten direkt im Zielverzeichnis.
     * Prüft beim erneuten Öffnen die Identität und ersetzt das Ziel erst nach
     * erfolgreichem Schreiben, Synchronisieren und Übernehmen der Metadaten.
     *
     * @param array|null $stat Metadaten des bisherigen Ziels, null bei Neuanlage.
     * @throws FilesystemException Bei einem Verzeichniswechsel oder Schreibfehler.
     */
    private function _write_temp_file_and_rename(
        string $directory,
        string $prefix,
        string $contents,
        ?array $stat
    ): void {
        $resolved = realpath($directory);
        if ($resolved === false) {
            throw new FileAccessException("Cannot resolve atomic write directory '$directory'.");
        }
        $name = @tempnam($resolved, $prefix);
        if ($name === false) {
            $cause = error_get_last()['message'] ?? 'unknown error';
            throw new FileAccessException("Cannot create temporary file in '$directory': $cause");
        }
        $created = @lstat($name);
        $stream = null;
        try {
            // tempnam() kann ins System-Temp-Verzeichnis ausweichen.
            if (realpath(dirname($name)) !== $resolved || !str_starts_with(basename($name), $prefix)) {
                throw new FileAccessException("Unexpected temporary path '$name' for directory '$directory'.");
            }
            if (!$created || ($created['mode'] & 0170077) !== 0100000
                || $created['nlink'] !== 1 || $created['size'] !== 0) {
                throw new FileAccessException("Unsafe temporary file '$name' after tempnam().");
            }
            $temp = $this->file->withFileName(basename($name));
            $stream = $temp->fopen('r+b');
            $opened = $stream->fstat();
            $this->_assert_same_file($name, $created, $opened);
            if (($opened['mode'] & 0077) !== 0 || $opened['size'] !== 0) {
                throw new FileAccessException("Temporary file '$name' has unexpected permissions or contents.");
            }
            $mode = ($stat ?? $created)['mode'] & 0777;
            $stream->fwrite($contents, $written);
            if ($written !== strlen($contents)) {
                throw new FileAccessException("Incomplete atomic write of '$name': wrote $written bytes.");
            }
            $stream->datasync();

            clearstatcache(true, $name);
            $this->_assert_same_file($name, $created, @lstat($name));

            // Eigentümer und Gruppe vor dem endgültigen Modus setzen.
            if ($stat !== null) {
                if (($created['uid'] !== $stat['uid'] && !@chown($name, $stat['uid']))
                    || ($created['gid'] !== $stat['gid'] && !@chgrp($name, $stat['gid']))) {
                    throw new FileAccessException("Cannot preserve owner or group for '$name'.");
                }
            }
            $temp->chmod($mode);
            $stream->close();

            $source = $temp->getFilesystemPathForOperation('atomic rename source', false);
            $target = $this->file->getFilesystemPathForOperation('atomic rename target');
            clearstatcache(true, $source);
            $this->_assert_same_file($name, $created, @lstat($source));
            if (!@rename($source, $target)) {
                $cause = error_get_last()['message'] ?? 'unknown error';
                throw new FileAccessException("Cannot replace '$target' with '$source': $cause");
            }
            clearstatcache(true, $target);
        } finally {
            if ($stream?->isOpen()) {
                $stream->close();
            }
            clearstatcache(true, $name);
            $remaining = @lstat($name);
            if ($created && $remaining !== false && $remaining['dev'] === $created['dev']
                && $remaining['ino'] === $created['ino']) {
                @unlink($name);
            }
        }
    }
}
