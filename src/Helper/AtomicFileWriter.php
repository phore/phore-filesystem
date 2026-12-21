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

            $temp = $this->_prepare_temp_file($path);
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
            $this->_write_temp_file_and_rename($temp, $contents, $stat);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Reserviert unter dem Verzeichnis-Lock einen festen temporären Pfad je Ziel.
     * Nach einem Abbruch dürfen nur eigene, einfach verlinkte reguläre Dateien
     * an diesem reservierten Pfad entfernt werden, auch vor einem ifChanged-Treffer.
     *
     * @throws FileAccessException Bei einem unsicheren oder fremden Eintrag.
     */
    private function _prepare_temp_file(string $path): PhoreFile
    {
        $temp = $this->file->withFileName('.phore-atomic-' . hash('sha256', basename($path)), 'tmp');
        $name = $temp->getFilesystemPathForOperation('atomic cleanup');
        $stat = @lstat($name);
        if ($stat !== false) {
            if (($stat['mode'] & 0170000) !== 0100000
                || $stat['nlink'] !== 1
                || !$temp->isOwnedBy()) {
                throw new FileAccessException("Refusing to remove unsafe or foreign temporary file '$name'.");
            }
            $temp->unlink();
        }
        return $temp;
    }

    /**
     * Schreibt und synchronisiert die temporäre Datei unter dem Verzeichnis-Lock.
     * Übernimmt Eigentümer, Gruppe und rwx-Rechte eines vorhandenen Ziels vor
     * dem atomaren Austausch. Bei Fehlern wird die temporäre Datei aufgeräumt.
     *
     * @param array|null $stat Metadaten des bisherigen Ziels, null bei Neuanlage.
     * @throws FilesystemException Wenn Schreiben, Rechteübernahme oder rename() scheitern.
     */
    private function _write_temp_file_and_rename(PhoreFile $temp, string $contents, ?array $stat): void
    {
        $name = $temp->getFilesystemPathForOperation('atomic temporary file');
        $stream = $temp->fopen('xb');
        $created = $stream->fstat();
        try {
            $mode = ($stat ?? $created)['mode'] & 0777;
            $temp->chmod(0600);
            $stream->fwrite($contents, $written);
            if ($written !== strlen($contents)) {
                throw new FileAccessException("Incomplete atomic write of '$name': wrote $written bytes.");
            }
            $stream->datasync();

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
            if (!@rename($source, $target)) {
                $cause = error_get_last()['message'] ?? 'unknown error';
                throw new FileAccessException("Cannot replace '$target' with '$source': $cause");
            }
            clearstatcache(true, $target);
        } finally {
            if ($stream->isOpen()) {
                $stream->close();
            }
            clearstatcache(true, $name);
            $remaining = @lstat($name);
            if ($remaining !== false && $remaining['dev'] === $created['dev']
                && $remaining['ino'] === $created['ino']) {
                $temp->unlink();
            }
        }
    }
}
