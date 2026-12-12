<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Service;

use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;

class ConfigService {
	/** Keys an admin may change from the settings UI / API. */
	public const EDITABLE_INT_KEYS = [
		'job_max_previews',
		'job_max_execution_time',
		'batch_size',
		'jpeg_quality',
	];

	public const EDITABLE_BOOL_KEYS = [
		'job_disabled',
	];

	/** Size config keys (space separated, empty = skip). */
	public const EDITABLE_SIZE_KEYS = [
		'squareSizes',
		'fillWidthHeightSizes',
		'coverWidthHeightSizes',
		'widthSizes',
		'heightSizes',
	];

	/** Preview queue batch: rows claimed per transaction in PreGenerateService. */
	public const DEFAULT_BATCH_SIZE = 200;
	public const MAX_BATCH_SIZE = 5000;

	/**
	 * Lean defaults when no size config is set: list previews only.
	 * The Photos app opens the original file on click, so no large
	 * 1024px pre-generated preview is needed by default. Add 1024 to
	 * fillWidthHeightSizes/widthSizes/heightSizes if you want it.
	 * Sizes must be powers of 4 (see SizeHelper).
	 */
	public const DEFAULT_SQUARE_SIZES = '64 256';
	public const DEFAULT_FILL_SIZES = '256';
	public const DEFAULT_WIDTH_SIZES = '256';
	public const DEFAULT_HEIGHT_SIZES = '256';

	/** JPEG quality for pre-generated previews (1-100, default 60). */
	public const DEFAULT_JPEG_QUALITY = 60;

	/**
	 * Named presets inspired by Immich (thumbnail = list view,
	 * preview = single-photo view). Immich keeps these two apart:
	 * small WebP thumbnails (~250px) for the timeline grid, and a
	 * larger preview (~1440px JPEG) for the viewer. Nextcloud cores
	 * only store JPEG previews here and the Photos app loads the
	 * original on click, so our presets map the same idea onto the
	 * Nextcloud size lists. Quality follows the lean default (60);
	 * the 'Immich-like' preset uses Immich's defaults (80).
	 *
	 * @return array<string, array{label: string, jpeg_quality: int, sizes: array<string,string>}|null>
	 */
	public static function getPresets(): array {
		return [
			'lean' => [
				'label' => 'Lean (fast list, original on click)',
				'jpeg_quality' => 60,
				'sizes' => [
					'squareSizes' => '64 256',
					'fillWidthHeightSizes' => '256',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '256',
					'heightSizes' => '256',
				],
			],
			'immich' => [
				'label' => 'Immich-like (list 250px, viewer 1024px)',
				'jpeg_quality' => 80,
				'sizes' => [
					'squareSizes' => '64 256',
					'fillWidthHeightSizes' => '256 1024',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '256 1024',
					'heightSizes' => '256 1024',
				],
			],
			'quality' => [
				'label' => 'Quality (viewer 2048px, quality 80)',
				'jpeg_quality' => 80,
				'sizes' => [
					'squareSizes' => '64 256 512',
					'fillWidthHeightSizes' => '256 1024 2048',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '256 1024 2048',
					'heightSizes' => '256 1024 2048',
				],
			],
			'minimal' => [
				'label' => 'Minimal (list only, fastest)',
				'jpeg_quality' => 55,
				'sizes' => [
					'squareSizes' => '64 256',
					'fillWidthHeightSizes' => '',
					'coverWidthHeightSizes' => '',
					'widthSizes' => '',
					'heightSizes' => '',
				],
			],
		];
	}

	/**
	 * Apply a named preset. Returns false for an unknown preset name.
	 */
	public function applyPreset(string $preset): bool {
		$presets = self::getPresets();
		if (!isset($presets[$preset])) {
			return false;
		}
		$config = $presets[$preset];
		$this->setJpegQuality($config['jpeg_quality']);
		foreach ($config['sizes'] as $key => $value) {
			$this->setSizeConfig($key, $value);
		}
		return true;
	}

	public function __construct(
		private readonly IConfig $config,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getPreviewMaxX(): int {
		return (int)$this->config->getSystemValue('preview_max_x', 4096);
	}

	public function getPreviewMaxY(): int {
		return (int)$this->config->getSystemValue('preview_max_y', 4096);
	}

	public function isBackgroundJobDisabled(): bool {
		// Read fresh on every call so a running cron.php process picks up
		// a change made after the process started (#676).
		return $this->appConfig->getAppValueBool('job_disabled');
	}

	public function getMaxBackgroundJobExecutionTime(): int {
		return $this->appConfig->getAppValueInt('job_max_execution_time', 5 * 60);
	}

	public function getMaxBackgroundJobPreviews(): int {
		return $this->appConfig->getAppValueInt('job_max_previews');
	}

	public function usesCronDaemon(): bool {
		return $this->config->getAppValue('core', 'backgroundjobs_mode') === 'cron';
	}

	public function getBackgroundJobsMode(): string {
		$mode = $this->config->getAppValue('core', 'backgroundjobs_mode');
		return $mode === '' ? 'ajax' : $mode;
	}

	public function getBatchSize(): int {
		$size = $this->appConfig->getAppValueInt('batch_size', self::DEFAULT_BATCH_SIZE);
		if ($size <= 0) {
			return self::DEFAULT_BATCH_SIZE;
		}
		return min($size, self::MAX_BATCH_SIZE);
	}

	public function setMaxBackgroundJobPreviews(int $value): void {
		$this->appConfig->setAppValueInt('job_max_previews', max(0, $value));
	}

	public function setMaxBackgroundJobExecutionTime(int $value): void {
		$this->appConfig->setAppValueInt('job_max_execution_time', max(0, $value));
	}

	public function setBatchSize(int $value): void {
		$clamped = $value <= 0 ? self::DEFAULT_BATCH_SIZE : min($value, self::MAX_BATCH_SIZE);
		$this->appConfig->setAppValueInt('batch_size', $clamped);
	}

	public function setBackgroundJobDisabled(bool $disabled): void {
		$this->appConfig->setAppValueBool('job_disabled', $disabled);
	}

	/**
	 * JPEG quality (1-100) used when pre-generating previews.
	 * App-level override; falls back to the system jpeg_quality config.
	 */
	public function getJpegQuality(): int {
		$own = $this->appConfig->getAppValueInt('jpeg_quality');
		if ($own > 0) {
			return max(1, min(100, $own));
		}
		$system = (int)$this->config->getSystemValue('jpeg_quality', 0);
		if ($system > 0) {
			return max(1, min(100, $system));
		}
		return self::DEFAULT_JPEG_QUALITY;
	}

	public function setJpegQuality(int $value): void {
		$this->appConfig->setAppValueInt('jpeg_quality', max(1, min(100, $value)));
	}

	/**
	 * Raw size config value or null when unset (built-in default applies).
	 */
	public function getSizeConfig(string $key): ?string {
		if (!in_array($key, self::EDITABLE_SIZE_KEYS, true)) {
			return null;
		}
		$raw = $this->config->getAppValue('previewgenerator', $key, null);
		return $raw === null ? null : (string)$raw;
	}

	/**
	 * @throws \InvalidArgumentException on unknown key or invalid size list
	 */
	public function setSizeConfig(string $key, ?string $value): void {
		if (!in_array($key, self::EDITABLE_SIZE_KEYS, true)) {
			throw new \InvalidArgumentException('Unknown size config: ' . $key);
		}
		if ($value === null) {
			$this->appConfig->deleteAppValue($key);
			return;
		}
		$parts = preg_split('/\s+/', trim($value)) ?: [];
		$clean = [];
		foreach ($parts as $part) {
			if ($part === '') {
				continue;
			}
			if (!ctype_digit($part)) {
				throw new \InvalidArgumentException('Invalid size value: ' . $part);
			}
			$clean[] = (string)(int)$part;
		}
		$this->appConfig->setAppValueString($key, implode(' ', $clean));
	}
}
