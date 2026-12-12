<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\PreviewGenerator\Settings;

use OCA\PreviewGenerator\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

class AdminSettings implements ISettings {
	#[Override]
	public function getForm(): TemplateResponse {
		return new TemplateResponse(Application::APP_ID, 'adminSettings');
	}

	#[Override]
	public function getSection(): string {
		return 'previewgenerator';
	}

	#[Override]
	public function getPriority(): int {
		return 60;
	}
}
