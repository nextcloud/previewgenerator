<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Support\PreviewLimiter;

use OCA\PreviewGenerator\Service\JobStateService;

/**
 * Cooperative stop: re-reads the pause flag every $checkEvery items
 * (app-config reads are cheap and cached in-process by Nextcloud).
 * Lets an admin pause a 100k-file run from the web UI without killing the process.
 */
class PausedLimiter implements PreviewLimiter {
	private int $seen = 0;

	public function __construct(
		private readonly JobStateService $jobState,
		private readonly int $checkEvery = 10,
	) {
	}

	public function next(): bool {
		$this->seen++;
		if ($this->seen % max(1, $this->checkEvery) !== 0) {
			return true;
		}
		return !$this->jobState->isPaused();
	}

	public function seen(): int {
		return $this->seen;
	}
}
