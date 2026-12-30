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
use PHPUnit\Framework\TestCase;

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

    public function testReplacesExistingLink(): void
    {
        $this->symlink(['acme/assets' => ['dist/css' => 'web/assets']]);
        $this->symlink(['acme/assets' => ['dist/js' => 'web/assets']]);

        self::assertFileExists('web/assets/app.js');
        self::assertFileDoesNotExist('web/assets/app.css');
        self::assertFileExists('vendor/acme/assets/dist/css/app.css');
    }

    public function testReplacesBrokenLink(): void
    {
        $this->symlink(['acme/assets' => ['dist/css' => 'web/assets']]);
        (new Filesystem())->removeDirectory('vendor/acme/assets/dist/css');
        $this->symlink(['acme/assets' => ['dist/js' => 'web/assets']]);

        self::assertFileExists('web/assets/app.js');
        self::assertFileDoesNotExist('vendor/acme/assets/dist/css');
    }

    public function testSkipsPackageThatIsNotInstalled(): void
    {
        $output = $this->symlink(['acme/other' => ['dist' => 'web/other']]);

        self::assertStringContainsString('Package "acme/other" not installed', $output);
        self::assertFileDoesNotExist('web/other');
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

    private function symlink(array $definitions): string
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
        (new Symlinker())->symlinkOnEvent(new Event('post-install-cmd', $composer, $io));

        return $io->getOutput();
    }
}
