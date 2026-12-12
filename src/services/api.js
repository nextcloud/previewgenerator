/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const base = () => generateUrl('/apps/previewgenerator/api')

export async function fetchStatus() {
	const { data } = await axios.get(`${base()}/status`)
	return data
}

export async function fetchSettings() {
	const { data } = await axios.get(`${base()}/settings`)
	return data
}

export async function saveSettings(payload) {
	const { data } = await axios.post(`${base()}/settings`, payload)
	return data
}

export async function pauseRun() {
	const { data } = await axios.post(`${base()}/pause`)
	return data
}

export async function resumeRun() {
	const { data } = await axios.post(`${base()}/resume`)
	return data
}

export async function seedRun(userId) {
	const payload = userId ? { all: false, userId } : { all: true }
	const { data } = await axios.post(`${base()}/seed`, payload)
	return data
}

export async function deleteAllPreviews() {
	const { data } = await axios.post(`${base()}/delete-all`)
	return data
}

export async function applyPreset(preset) {
	const { data } = await axios.post(`${base()}/preset`, { preset })
	return data
}
