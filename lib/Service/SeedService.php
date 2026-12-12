<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Service;

use OCA\Files_External\Service\GlobalStoragesService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\StorageInvalidException;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IPreview;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Fills the preview_generation queue with every previewable file of one user
 * (or all users) that is not queued yet.
 *
 * This replaces a full `preview:generate-all` traversal when the goal is to
 * pre-warm hundreds of thousands of images: generating previews is then done
 * by the regular, limited, pausable background workers instead of one long
 * foreground run. Already-queued file ids are loaded once per user to avoid
 * duplicate rows without relying on transaction-heavy conflict handling.
 */
class SeedService {
	private ?GlobalStoragesService $globalService = null;
	private ?LoggerInterface $logger = null;

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $userManager,
		private readonly IPreview $previewGenerator,
		private readonly IDBConnection $connection,
		private readonly JobStateService $jobState,
		private readonly ITimeFactory $time,
		ContainerInterface $container,
	) {
		try {
			$this->globalService = $container->get(GlobalStoragesService::class);
		} catch (ContainerExceptionInterface $e) {
			$this->globalService = null;
		}
	}

	public function setLogger(LoggerInterface $logger): void {
		$this->logger = $logger;
	}

	/**
	 * Seed the queue. Returns the number of newly queued files.
	 * If $userId is null every seen user is seeded.
	 */
	public function seed(?string $userId): int {
		$this->jobState->beginSeed($userId ?? 'all');
		$total = 0;
		try {
			if ($userId !== null && $userId !== '') {
				$user = $this->userManager->get($userId);
				if ($user !== null) {
					$total = $this->seedUser($user);
				}
			} else {
				$this->userManager->callForSeenUsers(function (IUser $user) use (&$total): void {
					$total += $this->seedUser($user);
					$this->jobState->seedProgress($total);
				});
			}
		} finally {
			$this->jobState->finishSeed();
		}
		return $total;
	}

	private function seedUser(IUser $user): int {
		if ($this->jobState->isPaused()) {
			return 0;
		}
		\OC_Util::tearDownFS();
		\OC_Util::setupFS($user->getUID());
		try {
			$userFolder = $this->rootFolder->getUserFolder($user->getUID());
		} catch (NotFoundException $e) {
			return 0;
		}
		$queued = $this->loadQueuedFileIds($user->getUID());
		$noPreviewMountPaths = $this->getNoPreviewMountPaths($user);
		$counter = new SeedCounter();
		$this->walk($userFolder, $user->getUID(), $queued, $noPreviewMountPaths, $counter);
		return $counter->inserted;
	}

	/**
	 * @return array<int, true> set of already queued file ids
	 */
	private function loadQueuedFileIds(string $uid): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('file_id')
			->from('preview_generation')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$result = $qb->executeQuery();
		$ids = [];
		while (($row = $result->fetch()) !== false) {
			$ids[(int)$row['file_id']] = true;
		}
		$result->closeCursor();
		return $ids;
	}

	/**
	 * @return string[]
	 */
	private function getNoPreviewMountPaths(IUser $user): array {
		if ($this->globalService === null) {
			return [];
		}
		$mountPaths = [];
		$userId = $user->getUID();
		try {
			$mounts = $this->globalService->getStorageForAllUsers();
		} catch (\Throwable $e) {
			return [];
		}
		foreach ($mounts as $mount) {
			$applicable = $mount->getApplicableUsers();
			$options = $mount->getMountOptions();
			if (in_array($userId, $applicable, true) && ($options['previews'] ?? true) === false) {
				$userFolder = $this->rootFolder->getUserFolder($userId)->getPath();
				$mountPaths[] = $userFolder . $mount->getMountPoint();
			}
		}
		return $mountPaths;
	}

	/**
	 * @param array<int, true> $queued already queued file ids (by reference, updated while walking)
	 * @param string[] $noPreviewMountPaths
	 */
	private function walk(Folder $folder, string $uid, array &$queued, array $noPreviewMountPaths, SeedCounter $counter): void {
		if ($this->jobState->isPaused()) {
			return;
		}
		try {
			if ($folder->nodeExists('.nomedia') || in_array($folder->getPath(), $noPreviewMountPaths, true)) {
				return;
			}
			// Also skip mounts/groups/everyone with previews disabled, resolved
			// from the effective mount (#702 spirit, same as Generate).
			$mount = $folder->getMountPoint();
			if ($mount !== null && !$mount->getOption('previews', true)) {
				return;
			}
			$nodes = $folder->getDirectoryListing();
		} catch (StorageNotAvailableException|StorageInvalidException|NotFoundException $e) {
			$this->logger?->warning('Seed: skipping unavailable folder ' . $folder->getPath() . ': ' . $e->getMessage());
			return;
		}

		foreach ($nodes as $node) {
			if ($this->jobState->isPaused()) {
				return;
			}
			if ($node instanceof Folder) {
				$this->walk($node, $uid, $queued, $noPreviewMountPaths, $counter);
			} elseif ($node instanceof File) {
				$this->queueFile($node, $uid, $queued, $counter);
			}
		}
	}

	/**
	 * @param array<int, true> $queued
	 */
	private function queueFile(File $file, string $uid, array &$queued, SeedCounter $counter): void {
		$fileId = $file->getId();
		if (isset($queued[$fileId])) {
			return;
		}
		// Skip OS metadata files and hidden dotfiles (#667)
		$name = $file->getName();
		if (str_starts_with($name, '._') || str_starts_with($name, '.')
			|| $name === 'Thumbs.db' || $name === 'desktop.ini') {
			return;
		}
		if (!$this->previewGenerator->isMimeSupported($file->getMimeType())) {
			return;
		}
		try {
			$qb = $this->connection->getQueryBuilder();
			$qb->insert('preview_generation')
				->setValue('uid', $qb->createNamedParameter($uid))
				->setValue('file_id', $qb->createNamedParameter($fileId))
				->setValue('queued_at', $qb->createNamedParameter($this->time->getTime()));
			$qb->executeStatement();
		} catch (\Throwable $e) {
			// Unique index (uid, file_id) can race with PostWriteListener inserts.
			$this->logger?->debug('Seed: could not queue file ' . $fileId . ': ' . $e->getMessage());
			$queued[$fileId] = true;
			return;
		}
		$queued[$fileId] = true;
		$counter->inserted++;
		$counter->seen++;
		if ($counter->seen % 500 === 0) {
			$this->jobState->seedProgress($counter->inserted);
		}
	}
}

final class SeedCounter {
	public int $inserted = 0;
	public int $seen = 0;
}
