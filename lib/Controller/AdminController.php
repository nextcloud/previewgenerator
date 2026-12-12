<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Controller;

use OC\Preview\PreviewService;
use OCA\PreviewGenerator\BackgroundJob\ContinueJob;
use OCA\PreviewGenerator\BackgroundJob\SeedJob;
use OCA\PreviewGenerator\Service\ConfigService;
use OCA\PreviewGenerator\Service\EncryptionService;
use OCA\PreviewGenerator\Service\JobStateService;
use OCA\PreviewGenerator\SizeHelper;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\BackgroundJob\IJobList;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IUserManager;

class AdminController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly JobStateService $jobState,
		private readonly ConfigService $configService,
		private readonly EncryptionService $encryptionService,
		private readonly SizeHelper $sizeHelper,
		private readonly IUserManager $userManager,
		private readonly IJobList $jobList,
		private readonly PreviewService $previewService,
		private readonly IRootFolder $rootFolder,
	) {
		parent::__construct($appName, $request);
	}

	public function status(): DataResponse {
		return new DataResponse($this->buildStatus());
	}

	public function pause(): DataResponse {
		$this->jobState->setPaused(true);
		return new DataResponse($this->buildStatus());
	}

	public function resume(): DataResponse {
		$this->jobState->setPaused(false);
		$this->jobList->add(ContinueJob::class);
		return new DataResponse($this->buildStatus());
	}

	/**
	 * @param bool $all Seed all users when true, otherwise only $userId
	 */
	public function seed(bool $all = true, ?string $userId = null): DataResponse {
		if (!$this->encryptionService->isCompatibleWithCurrentEncryption()) {
			return new DataResponse(['error' => 'Encryption is enabled without the master key'], Http::STATUS_BAD_REQUEST);
		}
		$target = null;
		if (!$all) {
			$target = $userId;
			if ($target !== null && $this->userManager->get($target) === null) {
				return new DataResponse(['error' => 'Unknown user'], Http::STATUS_BAD_REQUEST);
			}
		}
		$this->jobState->setPaused(false);
		$this->jobList->add(SeedJob::class, ['user_id' => $target]);
		$this->jobList->add(ContinueJob::class);
		$status = $this->buildStatus();
		$status['seed_scheduled'] = true;
		return new DataResponse($status, Http::STATUS_ACCEPTED);
	}

	public function settings(): DataResponse {
		return new DataResponse([
			'job_disabled' => $this->configService->isBackgroundJobDisabled(),
			'job_max_previews' => $this->configService->getMaxBackgroundJobPreviews(),
			'job_max_execution_time' => $this->configService->getMaxBackgroundJobExecutionTime(),
			'batch_size' => $this->configService->getBatchSize(),
			'jpeg_quality' => $this->configService->getJpegQuality(),
			'presets' => self::presetList(),
			'sizes' => [
				'squareSizes' => $this->configService->getSizeConfig('squareSizes'),
				'fillWidthHeightSizes' => $this->configService->getSizeConfig('fillWidthHeightSizes'),
				'coverWidthHeightSizes' => $this->configService->getSizeConfig('coverWidthHeightSizes'),
				'widthSizes' => $this->configService->getSizeConfig('widthSizes'),
				'heightSizes' => $this->configService->getSizeConfig('heightSizes'),
			],
		]);
	}

	public function applyPreset(?string $preset = null): DataResponse {
		if ($preset === null || !$this->configService->applyPreset($preset)) {
			return new DataResponse(['error' => 'Unknown preset'], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['ok' => true, 'preset' => $preset]);
	}

	/**
	 * @return array<int, array{id: string, label: string, jpeg_quality: int}>
	 */
	private static function presetList(): array {
		$list = [];
		foreach (ConfigService::getPresets() as $id => $preset) {
			$list[] = [
				'id' => $id,
				'label' => $preset['label'],
				'jpeg_quality' => $preset['jpeg_quality'],
			];
		}
		return $list;
	}

	public function deleteAllPreviews(): DataResponse {
		// Same steps as core `occ preview:cleanup`: delete the legacy preview
		// folder, then all rows in the new preview table. Pause first so no
		// worker recreates previews while deleting.
		$this->jobState->setPaused(true);
		try {
			$appDataFolder = $this->rootFolder->get($this->rootFolder->getAppDataDirectoryName());
			if ($appDataFolder instanceof Folder) {
				try {
					$previewFolder = $appDataFolder->get('preview');
					if ($previewFolder instanceof Folder && $previewFolder->isDeletable()) {
						$previewFolder->delete();
					}
				} catch (NotFoundException $e) {
					// No legacy preview folder - fine.
				}
			}
		} catch (NotFoundException|NotPermittedException $e) {
			// Continue with the table cleanup below; the folder may not exist
			// on a fresh setup.
		}
		try {
			$this->previewService->deleteAll();
		} catch (\Throwable $e) {
			$this->jobState->setPaused(false);
			return new DataResponse(['error' => 'Could not delete previews: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		$this->jobState->setPaused(false);
		$status = $this->buildStatus();
		$status['deleted'] = true;
		return new DataResponse($status);
	}

	/**
	 * @param array<string, mixed> $sizes
	 */
	public function saveSettings(
		?int $job_max_previews = null,
		?int $job_max_execution_time = null,
		?int $batch_size = null,
		?int $jpeg_quality = null,
		?bool $job_disabled = null,
		array $sizes = [],
	): DataResponse {
		try {
			if ($job_max_previews !== null) {
				$this->configService->setMaxBackgroundJobPreviews($job_max_previews);
			}
			if ($job_max_execution_time !== null) {
				$this->configService->setMaxBackgroundJobExecutionTime($job_max_execution_time);
			}
			if ($batch_size !== null) {
				$this->configService->setBatchSize($batch_size);
			}
			if ($jpeg_quality !== null) {
				$this->configService->setJpegQuality($jpeg_quality);
			}
			if ($job_disabled !== null) {
				$this->configService->setBackgroundJobDisabled($job_disabled);
			}
			foreach (ConfigService::EDITABLE_SIZE_KEYS as $key) {
				if (array_key_exists($key, $sizes)) {
					$value = $sizes[$key];
					$this->configService->setSizeConfig(
						$key,
						$value === null ? null : (string)$value,
					);
				}
			}
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['ok' => true]);
	}

	/**
	 * Largest edge in the current specifications, 0 when there are none.
	 *
	 * @param array<array<string, mixed>> $specs
	 */
	private function maxSpecSize(array $specs): int {
		$max = 0;
		foreach ($specs as $spec) {
			$max = max($max, (int)($spec['width'] ?? 0), (int)($spec['height'] ?? 0));
		}
		return $max;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildStatus(): array {
		$state = $this->jobState->getState();
		$queued = $this->jobState->countQueued();
		$olderThanDay = $this->jobState->countQueuedOlderThan(86400);
		$oldest = $this->jobState->oldestQueuedAt();

		$rate = 0.0;
		$duration = (int)($state['last_duration'] ?? 0);
		$processed = (int)($state['last_processed'] ?? 0);
		if ($duration > 0 && $processed > 0) {
			$rate = $processed / $duration;
		}
		$eta = null;
		if ($rate > 0 && $queued > 0) {
			$eta = (int)ceil($queued / $rate);
		}

		$specs = [];
		try {
			$specs = $this->sizeHelper->generateSpecifications();
		} catch (\Throwable $e) {
			$specs = [];
		}

		$ready = $this->jobState->countPreviewsReady();
		$needed = $this->jobState->countPreviewsNeeded();
		$generating = $this->jobState->generatingNow();
		$total = $ready + $queued + $needed;

		return [
			'paused' => $this->jobState->isPaused(),
			'job_disabled' => $this->configService->isBackgroundJobDisabled(),
			'cron_mode' => $this->configService->getBackgroundJobsMode(),
			'uses_cron_daemon' => $this->configService->usesCronDaemon(),
			'encryption_ok' => $this->encryptionService->isCompatibleWithCurrentEncryption(),
			'queued' => $queued,
			'previews_ready' => $ready,
			'previews_needed' => $needed,
			'previews_total' => $total,
			'generating_now' => $generating,
			'generating_now_count' => $generating['active'] ? max(1, (int)round($generating['rate_per_second'])) : 0,
			'queued_older_than_day' => $olderThanDay,
			'oldest_queued_at' => $oldest,
			'rate_per_second' => round($rate, 3),
			'eta_seconds' => $eta,
			'specifications_count' => count($specs),
			'jpeg_quality' => $this->configService->getJpegQuality(),
			'lean_mode' => $this->configService->getJpegQuality() < 80 || $this->maxSpecSize($specs) <= 1024,
			'batch_size' => $this->configService->getBatchSize(),
			'job_max_previews' => $this->configService->getMaxBackgroundJobPreviews(),
			'job_max_execution_time' => $this->configService->getMaxBackgroundJobExecutionTime(),
			'state' => $state,
		];
	}
}
