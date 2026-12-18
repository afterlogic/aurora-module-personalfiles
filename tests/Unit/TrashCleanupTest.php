<?php

namespace Aurora\Modules\PersonalFiles\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PDO;
use PHPUnit\Framework\TestCase;

class TrashCleanupTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite') || !function_exists('proc_open')) {
            self::markTestSkipped('SQLite and subprocess support are required');
        }
    }

    /** @dataProvider crashModes */
    public function testCronRecoversAfterFilesAreDeletedBeforeQuotaIsRecalculated(string $crashMode): void
    {
        $dataPath = str_replace('\\', '/', sys_get_temp_dir()) . '/trash-cleanup-' . bin2hex(random_bytes(8));
        $userPath = $dataPath . '/files/private/test-user';
        $trashPath = $userPath . '/.trash';
        mkdir($trashPath . '/old-folder', 0700, true);
        try {
            touch($dataPath . '/test.sqlite');
            $this->runCron($dataPath, 'setup', 0);

            file_put_contents($userPath . '/active.txt', 'active');
            file_put_contents($trashPath . '/fresh.txt', 'fresh');
            file_put_contents($trashPath . '/old.txt', 'expired');
            file_put_contents($trashPath . '/old-folder/nested.txt', 'expired folder content');
            mkdir($trashPath . '/old.txt.hist');
            file_put_contents($trashPath . '/old.txt.hist/version.txt', 'expired history');
            $oldTime = time() - 172800;
            touch($trashPath . '/old.txt', $oldTime);
            touch($trashPath . '/old-folder', $oldTime);
            $metadataPath = $trashPath . '/.sabredav';
            $metadata = [
                'fresh.txt' => ['properties' => ['ExtendedProps' => ['TrashOriginalPath' => '/fresh.txt']]],
                'old.txt' => ['properties' => []],
                'old-folder' => ['properties' => []],
                'old.txt.hist' => ['properties' => []],
            ];
            $legacyMetadata = serialize($metadata);
            file_put_contents($metadataPath, $legacyMetadata);

            $this->runCron($dataPath, $crashMode, 75);
            clearstatcache();
            self::assertFileDoesNotExist($trashPath . '/old.txt');
            self::assertDirectoryDoesNotExist($trashPath . '/old-folder');
            self::assertDirectoryDoesNotExist($trashPath . '/old.txt.hist');
            self::assertFileExists($trashPath . '/fresh.txt');
            $remainingMetadata = json_encode(['fresh.txt' => $metadata['fresh.txt']], JSON_THROW_ON_ERROR);
            self::assertSame(
                $crashMode === 'crash-before-metadata' ? $legacyMetadata : $remainingMetadata,
                file_get_contents($metadataPath)
            );

            $database = new PDO('sqlite:' . $dataPath . '/test.sqlite');
            $stagingName = $database->query('SELECT StagingName FROM au_personal_files_trash_cleanup')->fetchColumn();
            self::assertIsString($stagingName);
            self::assertSame($crashMode === 'crash-before-metadata', is_file($trashPath . '/' . $stagingName));
            self::assertSame(99999, $this->properties($database)['PersonalFiles::UsedSpace']);

            $this->runCron($dataPath, 'resume', 0);

            self::assertSame(0, (int) $database->query('SELECT count(*) FROM au_personal_files_trash_cleanup')->fetchColumn());
            self::assertSame([
                'PersonalFiles::UsedSpace' => strlen('activefresh' . $remainingMetadata),
                'OtherModule::Value' => 'keep',
            ], $this->properties($database));
            self::assertSame($remainingMetadata, file_get_contents($metadataPath));
            self::assertFileDoesNotExist($trashPath . '/' . $stagingName);
            $database = null;
        } finally {
            (new Filesystem())->deleteDirectory($dataPath);
        }
    }

    public function crashModes(): array
    {
        return [
            'before metadata update' => ['crash-before-metadata'],
            'before quota scan' => ['crash-before-quota'],
        ];
    }

    public function testConcurrentWebDavPropPatchSurvivesCronMetadataReplacement(): void
    {
        $dataPath = str_replace('\\', '/', sys_get_temp_dir()) . '/trash-cleanup-' . bin2hex(random_bytes(8));
        $trashPath = $dataPath . '/files/private/test-user/.trash';
        mkdir($trashPath, 0700, true);
        $cron = $webDav = null;
        try {
            touch($dataPath . '/test.sqlite');
            $this->runCron($dataPath, 'setup', 0);
            file_put_contents($trashPath . '/old.txt', 'expired');
            touch($trashPath . '/old.txt', time() - 172800);
            file_put_contents($trashPath . '/fresh.txt', 'fresh');
            $metadataPath = $trashPath . '/.sabredav';
            $freshProperties = ['ExtendedProps' => ['TrashOriginalPath' => '/restorable.txt']];
            file_put_contents($metadataPath, json_encode([
                'old.txt' => ['properties' => ['Owner' => 'old@example.test']],
                'fresh.txt' => ['properties' => $freshProperties],
            ], JSON_THROW_ON_ERROR));

            [$cron, $cronLog] = $this->startProcess($dataPath, 'pause-before-metadata-replace');
            $this->waitForFile($dataPath . '/cron-ready', $cronLog);
            [$webDav, $webDavLog] = $this->startProcess($dataPath, 'webdav-proppatch');
            $this->waitForFile($dataPath . '/webdav-waiting-for-lock', $webDavLog);
            touch($dataPath . '/resume-cron');
            $this->assertExitCode($cron, $cronLog, 0);
            $this->assertExitCode($webDav, $webDavLog, 0);

            clearstatcache();
            self::assertFileDoesNotExist($trashPath . '/old.txt');
            self::assertSame([
                'fresh.txt' => ['properties' => $freshProperties + ['Owner' => 'updated@example.test']],
            ], json_decode(file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            foreach ([$cron, $webDav] as $process) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
            (new Filesystem())->deleteDirectory($dataPath);
        }
    }

    private function runCron(string $dataPath, string $mode, int $exitCode): void
    {
        [$process, $output] = $this->startProcess($dataPath, $mode);
        $this->assertExitCode($process, $output, $exitCode);
    }

    private function startProcess(string $dataPath, string $mode): array
    {
        $output = $dataPath . '/' . $mode . '.log';
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/fixtures/trash-cleanup.php', $dataPath, $mode],
            [0 => ['pipe', 'r'], 1 => ['file', $output, 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        return [$process, $output];
    }

    private function assertExitCode($process, string $output, int $exitCode): void
    {
        self::assertSame($exitCode, proc_close($process), file_get_contents($output));
    }

    private function waitForFile(string $path, string $log): void
    {
        $deadline = microtime(true) + 8;
        do {
            clearstatcache(true, $path);
            if (is_file($path)) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Timed out waiting for ' . basename($path) . '. ' . file_get_contents($log));
    }

    private function properties(PDO $database): array
    {
        return json_decode($database->query('SELECT Properties FROM au_core_users WHERE Id = 1')->fetchColumn(), true);
    }
}
