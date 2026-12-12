<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Tests\Unit;

use OCA\PreviewGenerator\Service\ConfigService;
use OCA\PreviewGenerator\SizeHelper;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SizeHelperTest extends TestCase {
	private const QUALITY = 60;

	private SizeHelper $sizeHelper;

	private IConfig|MockObject $config;
	private ConfigService&MockObject $configService;

	public function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->configService = $this->createMock(ConfigService::class);

		$this->sizeHelper = new SizeHelper($this->config, $this->configService);
	}

	private function mockMaxDimensions(int $maxW = 4096, int $maxH = 4096): void {
		$this->configService->method('getPreviewMaxX')
			->willReturn($maxW);
		$this->configService->method('getPreviewMaxY')
			->willReturn($maxH);
		$this->configService->method('getJpegQuality')
			->willReturn(self::QUALITY);
	}

	public static function provideGenerateSpecificationsData(): array {
		return [
			// Fallback and precedence for squareUncroppedSizes
			[
				[
					'squareSizes' => '',
					'squareUncroppedSizes' => '256',
					'fillWidthHeightSizes' => null,
					'coverWidthHeightSizes' => '',
					'widthSizes' => '',
					'heightSizes' => '',
				],
				[['width' => 256, 'height' => 256, 'crop' => false, 'mode' => 'fill', 'quality' => self::QUALITY]],
			],
			[
				[
					'squareSizes' => '',
					'squareUncroppedSizes' => '256',
					'fillWidthHeightSizes' => '',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '',
					'heightSizes' => '',
				],
				[],
			],
			[
				[
					'squareSizes' => '',
					'squareUncroppedSizes' => '',
					'fillWidthHeightSizes' => '256',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '',
					'heightSizes' => '',
				],
				[['width' => 256, 'height' => 256, 'crop' => false, 'mode' => 'fill', 'quality' => self::QUALITY]],
			],
			[
				[
					'squareSizes' => '',
					'squareUncroppedSizes' => null,
					'fillWidthHeightSizes' => '256',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '',
					'heightSizes' => '',
				],
				[['width' => 256, 'height' => 256, 'crop' => false, 'mode' => 'fill', 'quality' => self::QUALITY]],
			],
			// No default value for coverWidthHeightSizes
			[
				[
					'squareSizes' => '',
					'squareUncroppedSizes' => '',
					'fillWidthHeightSizes' => '',
					'coverWidthHeightSizes' => null,
					'widthSizes' => '',
					'heightSizes' => '',
				],
				[],
			],
			// Lean defaults when nothing is configured (getAppValue returns the default argument)
			[
				[
					'squareSizes' => '__DEFAULT__',
					'squareUncroppedSizes' => '__DEFAULT__',
					'fillWidthHeightSizes' => '__DEFAULT__',
					'coverWidthHeightSizes' => '__DEFAULT__',
					'widthSizes' => '__DEFAULT__',
					'heightSizes' => '__DEFAULT__',
				],
				[
					['width' => 64, 'height' => 64, 'crop' => true, 'quality' => self::QUALITY],
					['width' => 256, 'height' => 256, 'crop' => true, 'quality' => self::QUALITY],
					['width' => 256, 'height' => 256, 'crop' => false, 'mode' => 'fill', 'quality' => self::QUALITY],
					['width' => 256, 'height' => -1, 'crop' => false, 'quality' => self::QUALITY],
					['width' => -1, 'height' => 256, 'crop' => false, 'quality' => self::QUALITY],
				],
			],
		];
	}

	/** @dataProvider provideGenerateSpecificationsData */
	public function testGenerateSpecifications(array $config, array $expectedSpecs): void {
		$this->mockMaxDimensions();

		$this->config->method('getAppValue')
			->willReturnCallback(function (string $appName, string $key, $default = '') use ($config) {
				$this->assertEquals($appName, 'previewgenerator');
				$this->assertNull($default);
				$value = $config[$key] ?? $default;
				return $value === '__DEFAULT__' ? $default : $value;
			});

		$actualSpecs = $this->sizeHelper->generateSpecifications();
		$this->assertEqualsCanonicalizing($expectedSpecs, $actualSpecs);
	}
}
