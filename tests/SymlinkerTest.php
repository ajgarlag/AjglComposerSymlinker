<?php

/*
 * AJGL Composer Symlinker
 *
 * Copyright (C) Antonio J. García Lagar <aj@garcialagar.es>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ajgl\Composer\Tests;

use Ajgl\Composer\Symlinker;
use Composer\Composer;
use Composer\Installer\InstallationManager;
use Composer\IO\BufferIO;
use Composer\Package\Package;
use Composer\Package\RootPackage;
use Composer\Repository\InstalledArrayRepository;
use Composer\Repository\RepositoryManager;
use Composer\Script\Event;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;

final class SymlinkerTest extends TestCase
{
    /** @var string */
    private $previousDirectory;

    /** @var string */
    private $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ajgl-symlinker-' . uniqid();
        $this->write('vendor/acme/assets/dist/css/app.css', 'app');
        $this->write('vendor/acme/assets/dist/js/app.js', 'app');

        $this->previousDirectory = getcwd();
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->previousDirectory);
        (new Filesystem())->removeDirectory($this->directory);
    }

    public function testLinksDirectory(): void
    {
        $this->symlink(['acme/assets' => ['dist/css' => 'web/css/']]);
        self::assertStringEqualsFile('web/css/app.css', 'app');

        $this->write('vendor/acme/assets/dist/css/new.css', 'new');
        self::assertStringEqualsFile('web/css/new.css', 'new');
    }

    public function testLinksFile(): void
    {
        $output = $this->symlink(['acme/assets' => ['dist/css/app.css' => 'web/app.css']]);

        self::assertStringEqualsFile('web/app.css', 'app');
        // Only directories can be linked on Windows
        self::assertSame(!Platform::isWindows(), is_link('web/app.css'));
        self::assertSame(Platform::isWindows(), false !== strpos($output, 'copied, because it cannot be linked'));
    }

    public function testCopiesFilesAndDirectoriesIfTheyCannotBeLinked(): void
    {
        $this->write('vendor/acme/assets/dist/css/theme/dark.css', 'dark');
        $definitions = ['acme/assets' => ['dist' => 'web/dist', 'dist/css/app.css' => 'web/app.css']];
        $output = $this->symlink($definitions, $this->createFilesystemWithoutLinks());

        self::assertSame(2, substr_count($output, 'copied, because it cannot be linked'));
        self::assertStringEqualsFile('web/dist/css/theme/dark.css', 'dark');
        self::assertStringEqualsFile('web/app.css', 'app');

        $this->write('vendor/acme/assets/dist/css/app.css', 'changed');
        self::assertStringEqualsFile('web/dist/css/app.css', 'app');
        self::assertStringEqualsFile('web/app.css', 'app');
    }

    public function testRefreshesCopies(): void
    {
        $definitions = ['acme/assets' => ['dist' => 'web/dist', 'dist/css/app.css' => 'web/app.css']];
        $this->symlink($definitions, $this->createFilesystemWithoutLinks());
        $this->write('vendor/acme/assets/dist/css/app.css', 'changed');
        unlink('vendor/acme/assets/dist/js/app.js');
        $this->symlink($definitions, $this->createFilesystemWithoutLinks());

        self::assertStringEqualsFile('web/dist/css/app.css', 'changed');
        self::assertStringEqualsFile('web/app.css', 'changed');
        self::assertFalse(file_exists('web/dist/js/app.js'));
    }

    public function testReplacesBrokenLinkWithCopy(): void
    {
        $this->symlink(['acme/assets' => ['dist/css' => 'web/app']]);
        (new Filesystem())->removeDirectory('vendor/acme/assets/dist/css');
        $this->symlink(['acme/assets' => ['dist/js/app.js' => 'web/app']], $this->createFilesystemWithoutLinks());

        self::assertStringEqualsFile('web/app', 'app');
        self::assertFalse(file_exists('vendor/acme/assets/dist/css'));
    }

    public function testFailsIfCopyFails(): void
    {
        $filesystem = $this->createPartialMock(Filesystem::class, ['junction', 'relativeSymlink', 'copy']);
        $filesystem->method('junction')->willThrowException(new IOException('No junction'));
        $filesystem->method('relativeSymlink')->willReturn(false);
        $filesystem->method('copy')->willReturn(false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Symlink from');
        $this->symlink(['acme/assets' => ['dist/css' => 'web/css']], $filesystem);
    }

    public function testReplacesExistingLink(): void
    {
        $this->symlink(['acme/assets' => ['dist/css' => 'web/assets']]);
        $this->symlink(['acme/assets' => ['dist/js' => 'web/assets']]);

        self::assertFileExists('web/assets/app.js');
        self::assertFalse(file_exists('web/assets/app.css'));
        self::assertFileExists('vendor/acme/assets/dist/css/app.css');
    }

    public function testReplacesBrokenLink(): void
    {
        $this->symlink(['acme/assets' => ['dist/css' => 'web/assets']]);
        (new Filesystem())->removeDirectory('vendor/acme/assets/dist/css');
        $this->symlink(['acme/assets' => ['dist/js' => 'web/assets']]);

        self::assertFileExists('web/assets/app.js');
        self::assertFalse(file_exists('vendor/acme/assets/dist/css'));
    }

    public function testSkipsPackageThatIsNotInstalled(): void
    {
        $output = $this->symlink(['acme/other' => ['dist' => 'web/other']]);

        self::assertStringContainsString('Package "acme/other" not installed', $output);
        self::assertFalse(file_exists('web/other'));
    }

    public function testFailsIfSourceDoesNotExist(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not exist');
        $this->symlink(['acme/assets' => ['dist/img' => 'web/img']]);
    }

    public function testFailsIfDestinationIsAbsolute(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->symlink(['acme/assets' => ['dist/css' => $this->directory . '/web/css']]);
    }

    private function write(string $path, string $content): void
    {
        $path = $this->directory . '/' . $path;
        (new Filesystem())->ensureDirectoryExists(dirname($path));
        file_put_contents($path, $content);
    }

    private function createFilesystemWithoutLinks(): Filesystem
    {
        $filesystem = $this->createPartialMock(Filesystem::class, ['junction', 'relativeSymlink']);
        $filesystem->method('junction')->willThrowException(new IOException('No junction'));
        $filesystem->method('relativeSymlink')->willReturn(false);

        return $filesystem;
    }

    private function symlink(array $definitions, ?Filesystem $filesystem = null): string
    {
        $package = new RootPackage('acme/project', '1.0.0.0', '1.0.0');
        $package->setExtra([Symlinker::EXTRA_PARAMETER => $definitions]);

        $repositoryManager = $this->createStub(RepositoryManager::class);
        $repositoryManager->method('getLocalRepository')->willReturn(new InstalledArrayRepository([
            new Package('acme/assets', '1.0.0.0', '1.0.0'),
        ]));

        $installationManager = $this->createStub(InstallationManager::class);
        $installationManager->method('getInstallPath')->willReturn($this->directory . '/vendor/acme/assets');

        $composer = new Composer();
        $composer->setPackage($package);
        $composer->setRepositoryManager($repositoryManager);
        $composer->setInstallationManager($installationManager);

        $io = new BufferIO();
        (new Symlinker($filesystem))->symlinkOnEvent(new Event('post-install-cmd', $composer, $io));

        return $io->getOutput();
    }
}
