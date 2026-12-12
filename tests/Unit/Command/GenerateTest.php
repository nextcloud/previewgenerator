<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Tests\Unit\Command;

use OCA\PreviewGenerator\Command\Generate;
use OCA\PreviewGenerator\Service\EncryptionService;
use OCA\PreviewGenerator\SizeHelper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\IConfig;
use OCP\IPreview;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Output\OutputInterface;

class GenerateTest extends TestCase {
	private function createCommand(OutputInterface $output): Generate {
		$command = new Generate(
			$this->createMock(IRootFolder::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IPreview::class),
			$this->createMock(IConfig::class),
			$this->createMock(EncryptionService::class),
			$this->createMock(ContainerInterface::class),
			$this->createMock(SizeHelper::class),
		);

		$outputProperty = new \ReflectionProperty(Generate::class, 'output');
		$outputProperty->setAccessible(true);
		$outputProperty->setValue($command, $output);

		return $command;
	}

	private function parseFolder(Generate $command, Folder $folder): void {
		$method = new \ReflectionMethod(Generate::class, 'parseFolder');
		$method->setAccessible(true);
		$method->invoke($command, $folder);
	}

	public function testParseFolderSkipsMountsWithDisabledPreviews(): void {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getOption')
			->with('previews', true)
			->willReturn(false);

		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')
			->willReturn('/alice/files/External');
		$folder->method('getMountPoint')
			->willReturn($mount);
		$folder->expects(self::never())
			->method('nodeExists');
		$folder->expects(self::never())
			->method('getDirectoryListing');

		$output = $this->createMock(OutputInterface::class);
		$output->expects(self::once())
			->method('writeln')
			->with('Skipping folder /alice/files/External');

		$this->parseFolder($this->createCommand($output), $folder);
	}

	public function testParseFolderScansMountsWithEnabledPreviews(): void {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getOption')
			->with('previews', true)
			->willReturn(true);

		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')
			->willReturn('/alice/files/External');
		$folder->method('getMountPoint')
			->willReturn($mount);
		$folder->method('nodeExists')
			->with('.nomedia')
			->willReturn(false);
		$folder->expects(self::once())
			->method('getDirectoryListing')
			->willReturn([]);

		$output = $this->createMock(OutputInterface::class);
		$output->expects(self::once())
			->method('writeln')
			->with('Scanning folder /alice/files/External');

		$this->parseFolder($this->createCommand($output), $folder);
	}
}
