<?php
declare(strict_types=1);

namespace Portfolio\Tests;

use PHPUnit\Framework\TestCase;

final class CronLockTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->temporaryPaths) as $path) {
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        $this->temporaryPaths = [];
    }

    private function removeDirectory(string $path): void
    {
        foreach (glob($path . '/*') ?: [] as $child) {
            if (is_dir($child)) {
                $this->removeDirectory($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir() . '/portfolio-cron-' . bin2hex(random_bytes(6));
        mkdir($path, 0700, true);
        $this->temporaryPaths[] = $path;

        return $path;
    }

    /**
     * @param array<string,string> $environment
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runSync(array $environment): array
    {
        $environmentFile = sys_get_temp_dir() . '/portfolio-env-' . bin2hex(random_bytes(6)) . '.env';
        file_put_contents($environmentFile, implode("\n", array_map(
            static fn (string $key, string $value): string => $key . '=' . $value,
            array_keys($environment),
            array_values($environment)
        )) . "\n");
        $this->temporaryPaths[] = $environmentFile;

        $previous = getenv('APP_ENV_FILE');
        putenv('APP_ENV_FILE=' . $environmentFile);
        try {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/bin/sync-mail.php', '--quiet'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__)
            );
            $this->assertIsResource($process);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
        } finally {
            $previous === false ? putenv('APP_ENV_FILE') : putenv('APP_ENV_FILE=' . $previous);
        }

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @return array<string,string> */
    private function baseEnvironment(string $logFile): array
    {
        return [
            'APP_ENV' => 'production',
            'MAIL_SYNC_LOG' => $logFile,
            'MAIL_TIMEOUT' => '5',
        ];
    }

    public function testUnwritableLogFileExitsNonZero(): void
    {
        $blocker = sys_get_temp_dir() . '/portfolio-blocker-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'not a directory');
        $this->temporaryPaths[] = $blocker;

        $result = $this->runSync($this->baseEnvironment($blocker . '/nested/mail.log'));

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('mail synchronization log', $result['stderr']);
    }

    public function testUnopenableLockExitsNonZero(): void
    {
        $directory = $this->temporaryDirectory();
        mkdir($directory . '/mail-sync.lock');

        $result = $this->runSync($this->baseEnvironment($directory . '/mail.log'));

        $this->assertSame(1, $result['code']);
        $this->assertStringContainsString('mail synchronization lock', $result['stderr']);
    }

    public function testHeldLockExitsZeroWithoutDatabaseWork(): void
    {
        $directory = $this->temporaryDirectory();
        $lockPath = $directory . '/mail-sync.lock';
        $handle = fopen($lockPath, 'c');
        $this->assertIsResource($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        try {
            $result = $this->runSync($this->baseEnvironment($directory . '/mail.log'));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->assertSame(0, $result['code']);
        $this->assertSame('', $result['stderr']);
    }
}
