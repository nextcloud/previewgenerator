<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'admin#status', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'admin#pause', 'url' => '/api/pause', 'verb' => 'POST'],
		['name' => 'admin#resume', 'url' => '/api/resume', 'verb' => 'POST'],
		['name' => 'admin#seed', 'url' => '/api/seed', 'verb' => 'POST'],
		['name' => 'admin#deleteAllPreviews', 'url' => '/api/delete-all', 'verb' => 'POST'],
		['name' => 'admin#applyPreset', 'url' => '/api/preset', 'verb' => 'POST'],
		['name' => 'admin#settings', 'url' => '/api/settings', 'verb' => 'GET'],		['name' => 'admin#saveSettings', 'url' => '/api/settings', 'verb' => 'POST'],
	],
];
