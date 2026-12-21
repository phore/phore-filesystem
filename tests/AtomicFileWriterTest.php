<?php

declare(strict_types=1);

namespace Test;

use Phore\FileSystem\Exception\FileAccessException;
use Phore\FileSystem\Exception\FilesystemException;
use Phore\FileSystem\Exception\FilesystemPolicyViolationException;
use Phore\FileSystem\Helper\AtomicFileWriter;
use Phore\FileSystem\PhoreFile;
use Phore\FileSystem\PhoreTempDir;
use PHPUnit\Framework\TestCase;

final class AtomicFileWriterTest extends TestCase
{
    private PhoreTempDir $dir;
    private PhoreFile $file;
    private AtomicFileWriter $writer;
    private string $path;
    private string $prefix;
    private string $temp;

    protected function setUp(): void
    {
        $this->dir = new PhoreTempDir();
        $this->file = $this->dir->withFileName('app.conf');
        $this->writer = new AtomicFileWriter($this->file);
        $this->path = $this->file->getUri();
        $this->prefix = '.phore-atomic-' . substr(hash('sha256', 'app.conf'), 0, 24) . '-';
        $this->temp = $this->dir . '/' . $this->prefix . 'A1b2C3';
    }

    public function testCreatesEmptyFileAndReplacesItWithOriginalPermissions(): void
    {
        $this->writer->write('', ifChanged: true);
        self::assertSame(0600, fileperms($this->path) & 0777);
        $this->file->chmod(0640);
        $before = stat($this->path);
        $this->writer->write("new\0bytes");
        $after = stat($this->path);

        self::assertNotSame($before['ino'], $after['ino']);
        self::assertSame($before['uid'], $after['uid']);
        self::assertSame($before['gid'], $after['gid']);
        self::assertSame(0640, $after['mode'] & 0777);
        self::assertSame("new\0bytes", $this->file->get_contents());
        self::assertSame([], glob($this->dir . '/' . $this->prefix . '*'));
    }

    public function testRecoversInterruptedWriteEvenWhenContentMatches(): void
    {
        $this->file->set_contents('same');
        $inode = fileinode($this->path);
        file_put_contents($this->temp, 'interrupted');
        $second = tempnam((string) $this->dir, $this->prefix);
        $other = tempnam((string) $this->dir, '.phore-atomic-other-');
        $this->writer->write('same', ifChanged: true);
        clearstatcache();

        self::assertSame([], glob($this->dir . '/' . $this->prefix . '*'));
        self::assertFileDoesNotExist($second);
        self::assertFileExists($other);
        self::assertSame($inode, fileinode($this->path));
        $this->writer->write('same');
        self::assertNotSame($inode, fileinode($this->path));
    }

    public function testTemporaryNamesDependOnTargetAndRandomSuffixOnly(): void
    {
        $names = [];
        $file = $this->getMockBuilder(PhoreFile::class)
            ->setConstructorArgs([$this->path])
            ->onlyMethods(['withFileName'])
            ->getMock();
        $file->expects(self::exactly(2))->method('withFileName')
            ->willReturnCallback(function (string $name) use (&$names): PhoreFile {
                $names[] = $name;
                self::assertStringStartsWith($this->prefix, $name);
                $temp = $this->file->withFileName($name);
                self::assertSame(0600, fileperms($temp->getUri()) & 0777);
                self::assertSame(0, filesize($temp->getUri()));
                return $temp;
            });
        $writer = new AtomicFileWriter($file);
        $writer->write('first');
        $writer->write('second');
        self::assertNotSame($names[0], $names[1]);
        self::assertSame('second', $this->file->get_contents());
    }

    public function testRejectsTempnamFallbackAndRemovesEmptyFile(): void
    {
        $this->file->set_contents('original');
        // Nur im Kindprozess den Fallback in ein anderes Verzeichnis simulieren.
        $code = <<<'PHP'
            namespace Phore\FileSystem\Helper;
            function tempnam(string $directory, string $prefix): string {
                $path = \tempnam($directory . '/fallback', $prefix);
                echo $path;
                return $path;
            }
            require $argv[1];
            try {
                (new AtomicFileWriter(\phore_file($argv[2])))->write('private');
                exit(2);
            } catch (\Phore\FileSystem\Exception\FileAccessException $error) {
                exit(str_contains($error->getMessage(), 'Unexpected temporary path') ? 0 : 3);
            }
            PHP;
        mkdir($this->dir . '/fallback');
        $command = [PHP_BINARY, '-r', $code, dirname(__DIR__) . '/vendor/autoload.php', $this->path];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        $fallback = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        self::assertStringStartsWith($this->dir . '/fallback/', $fallback);
        self::assertFileDoesNotExist($fallback);
        self::assertSame('original', $this->file->get_contents());
    }

    public function testRejectsAReplacedTemporaryFileBeforeWriting(): void
    {
        $this->file->set_contents('original');
        $file = $this->getMockBuilder(PhoreFile::class)
            ->setConstructorArgs([$this->path])
            ->onlyMethods(['withFileName'])
            ->getMock();
        $replacement = null;
        $file->expects(self::once())->method('withFileName')
            ->willReturnCallback(function (string $name) use (&$replacement): PhoreFile {
                $replacement = $this->file->withFileName($name);
                rename($replacement->getUri(), $this->dir . '/moved');
                return $replacement->set_contents('unrelated');
            });
        $this->expectException(FileAccessException::class);
        try {
            (new AtomicFileWriter($file))->write('private');
        } finally {
            self::assertSame('unrelated', $replacement->get_contents());
            self::assertSame('original', $this->file->get_contents());
        }
    }

    public function testRejectsSymlinkTargetWithoutReplacingTheLink(): void
    {
        $real = $this->dir->withFileName('real')->set_contents('old');
        symlink($real->getUri(), $this->path);
        $this->expectException(FileAccessException::class);
        try {
            $this->writer->write('new');
        } finally {
            self::assertTrue(is_link($this->path));
            self::assertSame('old', $real->get_contents());
            unlink($this->path);
        }
    }

    public function testNeverRemovesLinkedTemporaryEntries(): void
    {
        $this->file->set_contents('original');
        foreach (['symlink', 'link'] as $link) {
            $link($this->path, $this->temp);
            try {
                $this->writer->write('new');
                self::fail("Accepted $link as temporary file");
            } catch (FilesystemException $error) {
                self::assertFileExists($this->temp);
                self::assertSame('original', $this->file->get_contents());
            } finally {
                unlink($this->temp);
            }
        }
    }

    public function testRejectsForeignTemporaryOwnerWithoutRequiringRoot(): void
    {
        // Nur den UID-Vergleich simulieren, alle Pfad- und Dateizugriffe bleiben real.
        file_put_contents($this->temp, 'foreign');
        $temp = $this->getMockBuilder(PhoreFile::class)
            ->setConstructorArgs([$this->temp])
            ->onlyMethods(['isOwnedBy'])
            ->getMock();
        $temp->expects(self::once())->method('isOwnedBy')->willReturn(false);
        $file = $this->getMockBuilder(PhoreFile::class)
            ->setConstructorArgs([$this->path])
            ->onlyMethods(['withFileName'])
            ->getMock();
        $file->expects(self::once())->method('withFileName')->willReturn($temp);

        $this->expectException(FileAccessException::class);
        try {
            (new AtomicFileWriter($file))->write('new');
        } finally {
            self::assertSame('foreign', file_get_contents($this->temp));
            self::assertFileDoesNotExist($this->path);
        }
    }

    public function testTemporarySiblingInheritsRootAndLinkRestrictions(): void
    {
        $root = phore_dir((string) $this->dir, [
            'rootDir' => (string) $this->dir,
            'followSymlinks' => false,
        ]);
        $file = $root->withFileName('app.conf');
        self::assertSame($file, $file->set_contents('old', atomic: true));
        symlink($this->path, $this->temp);
        $this->expectException(FilesystemPolicyViolationException::class);
        try {
            (new AtomicFileWriter($file))->write('new');
        } finally {
            self::assertTrue(is_link($this->temp));
            self::assertSame('old', $file->get_contents());
            unlink($this->temp);
        }
    }

    public function testShortWritePreservesOriginalAndCleansUp(): void
    {
        if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal')) {
            self::markTestSkipped('Requires POSIX file size limits and pcntl.');
        }
        $this->file->set_contents('original');
        // Nur den Kindprozess begrenzen, damit der Test das Dateisystem nicht füllt.
        $process = $this->startWriter(<<<'PHP'
            pcntl_signal(SIGXFSZ, SIG_IGN);
            if (!posix_setrlimit(POSIX_RLIMIT_FSIZE, 1024, 1024)) {
                exit(2);
            }
            try {
                $writer->write(str_repeat('x', 8192));
                exit(3);
            } catch (\Phore\FileSystem\Exception\FileAccessException $error) {
                exit(str_contains($error->getMessage(), 'write') ? 0 : 4);
            }
            PHP);
        self::assertSame(0, proc_close($process));
        self::assertSame('original', $this->file->get_contents());
        self::assertSame([], glob($this->dir . '/' . $this->prefix . '*'));
    }

    public function testConcurrentWritersWaitForDirectoryLock(): void
    {
        $lock = fopen((string) $this->dir, 're');
        self::assertTrue(flock($lock, LOCK_EX));
        $children = [];
        try {
            foreach (['a', 'b'] as $value) {
                $children[] = $this->startWriter(
                    'echo "ready\n"; $writer->write(str_repeat("' . $value . '", 65536));',
                    $ready
                );
                stream_set_timeout($ready, 5);
                self::assertSame("ready\n", fgets($ready));
                fclose($ready);
                $ready = null;
            }
            self::assertFileDoesNotExist($this->path);
        } finally {
            fclose($lock);
            foreach ($children as $child) {
                self::assertSame(0, proc_close($child));
            }
        }
        self::assertContains($this->file->get_contents(), [str_repeat('a', 65536), str_repeat('b', 65536)]);
        self::assertSame([], glob($this->dir . '/' . $this->prefix . '*'));
    }

    private function startWriter(string $code, &$ready = null)
    {
        $bootstrap = <<<'PHP'
            require $argv[1];
            $writer = new \Phore\FileSystem\Helper\AtomicFileWriter(phore_file($argv[2]));
            PHP;
        $command = [PHP_BINARY, '-r', $bootstrap . "\n" . $code, dirname(__DIR__) . '/vendor/autoload.php', $this->path];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        self::assertIsResource($process);
        $ready = $pipes[1];
        return $process;
    }
}
