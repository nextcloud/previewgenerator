<!--
  - SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="pg-admin">
		<NcLoadingIcon v-if="loading && !status" :size="64" class="pg-admin__loading" />

		<NcEmptyContent v-else-if="error && !status"
			:name="t('previewgenerator', 'Could not load status')"
			:description="error">
			<template #icon>
				<span class="pg-admin__emoji" aria-hidden="true">⚠️</span>
			</template>
			<template #action>
				<NcButton variant="primary" @click="refresh">
					{{ t('previewgenerator', 'Retry') }}
				</NcButton>
			</template>
		</NcEmptyContent>

		<template v-else-if="status">
			<NcNoteCard v-if="status.encryption_ok === false" type="error">
				{{ t('previewgenerator', 'Encryption is enabled without the master key. Previews cannot be generated until this is fixed.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="status.cron_mode !== 'cron'" type="warning">
				{{ t('previewgenerator', 'Background jobs mode is "{mode}". Without a running system cron, background jobs only run while someone uses Nextcloud. For large backlogs, set up cron (see Nextcloud admin manual).', { mode: status.cron_mode }) }}
			</NcNoteCard>
			<NcNoteCard v-if="status.job_disabled" type="warning">
				{{ t('previewgenerator', 'The background job is disabled in the settings below. No previews are being pre-generated.') }}
			</NcNoteCard>
								<NcNoteCard v-if="status.paused" type="info">
						{{ t('previewgenerator', 'Processing is paused. Workers stop after the current file.') }}
					</NcNoteCard>
					<NcNoteCard v-if="status.lean_mode" type="info">
						{{ t('previewgenerator', 'Lean previews are on: smaller sizes and lower JPEG quality (currently {quality}). This uses less disk space and previews load faster. Existing previews are replaced when a file changes or when the cache is reset.', { quality: status.jpeg_quality ?? 60 }) }} ({{ t('previewgenerator', 'Auto-queue on upload is on. New photos are queued automatically.') }})
					</NcNoteCard>

			<NcSettingsSection :name="t('previewgenerator', 'Preview Generator')"
				:description="t('previewgenerator', 'Pre-generate previews for all files so they load instantly instead of being generated on demand.')">
				<div class="pg-admin__actions">
					<NcButton variant="primary" :disabled="busy || !status.paused" @click="onResume">
						<template #icon>
							<NcLoadingIcon v-if="busy" :size="20" />
						</template>
						{{ t('previewgenerator', 'Resume') }}
					</NcButton>
					<NcButton variant="tertiary" :disabled="busy || status.paused" @click="onPause">
						{{ t('previewgenerator', 'Pause') }}
					</NcButton>
					<NcButton variant="secondary" :disabled="busy || seedActive" @click="onSeedAll">
						{{ t('previewgenerator', 'Fill queue for all users') }}
					</NcButton>
				</div>
				<p class="pg-admin__hint">
					{{ t('previewgenerator', 'Filling the queue scans every user library once and queues files without previews. Generation then continues in the background in batches.') }}
				</p>
				<p class="pg-admin__statusline">
					<span class="pg-admin__pill" :class="statusPillClass">{{ statusPillText }}</span>
					<span v-if="heartbeatText" class="pg-admin__hint pg-admin__hint--inline">{{ heartbeatText }}</span>
				</p>
			</NcSettingsSection>

			<NcSettingsSection :name="t('previewgenerator', 'Overall status')" :description="statusDescription">
				<div class="pg-admin__cards">
					<div class="pg-admin__card">
						<span class="pg-admin__card-value">{{ formatNumber(status.queued) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Queued previews') }}</span>
					</div>
					<div class="pg-admin__card">
						<span class="pg-admin__card-value">{{ formatNumber(status.queued_older_than_day) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Older than 24 hours') }}</span>
					</div>
					<div class="pg-admin__card">
						<span class="pg-admin__card-value">{{ formatEta(status.eta_seconds) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Estimated remaining time') }}</span>
					</div>
					<div class="pg-admin__card">
						<span class="pg-admin__card-value">{{ formatRate(status.rate_per_second) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Previews per second (last run)') }}</span>
					</div>
					<div class="pg-admin__card">
						<span class="pg-admin__card-value">{{ formatNumber(status.specifications_count) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Preview sizes per file') }}</span>
					</div>
					<div class="pg-admin__card">
						<span class="pg-admin__card-value">{{ formatDate(status.oldest_queued_at) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Oldest queued entry') }}</span>
					</div>
				</div>

				<div class="pg-admin__queuecard">
					<strong>{{ t('previewgenerator', 'Thumbnail generation') }}</strong>
					<p class="pg-admin__hint pg-admin__hint--tight">
						{{ t('previewgenerator', 'Creates list and viewer previews in the background. Runs automatically after uploads.') }}
					</p>
					<div class="pg-admin__numbers">
						<span>{{ formatNumber(status.queued) }} {{ t('previewgenerator', 'Waiting') }}</span>
						<span>{{ isGenerating ? formatNumber(status.generating_now_count ?? 0) : 0 }} {{ t('previewgenerator', 'Active') }}</span>
						<span>{{ formatNumber(state.total_failed ?? 0) }} {{ t('previewgenerator', 'Failed') }}</span>
					</div>
				</div>

				<div v-if="seedActive" class="pg-admin__seed">
					<p>
						{{ t('previewgenerator', 'Filling queue ({scope}): {done} of {total} files checked', { scope: seedScopeLabel, done: formatNumber(state.seed_done), total: state.seed_total ? formatNumber(state.seed_total) : '…' }) }}
					</p>
					<NcProgressBar v-if="state.seed_total > 0" :value="seedPercent" />
				</div>

				<p v-if="status.previews_total > 0" class="pg-admin__coverage">
					<strong>{{ t('previewgenerator', 'Coverage') }}:</strong> {{ t('previewgenerator', '{percent}% of previewable files have previews', { percent: readyPercent }) }} — {{ formatNumber(status.previews_ready) }} / {{ formatNumber(status.previews_total) }}
				</p>
				<NcProgressBar v-if="status.previews_total > 0" :value="readyPercent" />
				<div class="pg-admin__cards pg-admin__cards--live">
					<div class="pg-admin__card pg-admin__card--ready">
						<span class="pg-admin__card-value">{{ formatNumber(status.previews_ready) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Have previews') }}</span>
					</div>
					<div class="pg-admin__card pg-admin__card--needed">
						<span class="pg-admin__card-value">{{ formatNumber(status.previews_needed) }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Still need previews') }}</span>
					</div>
					<div class="pg-admin__card pg-admin__card--generating" :class="{ 'pg-admin__card--active': isGenerating }">
						<span class="pg-admin__card-value">{{ generatingText }}</span>
						<span class="pg-admin__card-label">{{ t('previewgenerator', 'Getting previews now') }}</span>
					</div>
				</div>
				<p v-if="generatingHint" class="pg-admin__hint">{{ generatingHint }}</p>

				<dl class="pg-admin__details">
					<dt>{{ t('previewgenerator', 'Last run') }}</dt>
					<dd>{{ lastRunText }}</dd>
					<dt>{{ t('previewgenerator', 'Totals so far') }}</dt>
					<dd>
						{{ t('previewgenerator', '{processed} processed, {generated} generated, {failed} failed', { processed: formatNumber(state.total_processed), generated: formatNumber(state.total_generated), failed: formatNumber(state.total_failed) }) }}
					</dd>
					<dt>{{ t('previewgenerator', 'Background jobs mode') }}</dt>
					<dd>{{ status.cron_mode }}<span v-if="status.uses_cron_daemon"> ({{ t('previewgenerator', 'system cron active') }})</span></dd>
					<dt>{{ t('previewgenerator', 'Current preview sizes') }}</dt>
					<dd>{{ formatNumber(status.specifications_count) }} {{ t('previewgenerator', 'Preview sizes per file') }} ({{ leanText }})</dd>
					<dt>{{ t('previewgenerator', 'JPEG quality') }}</dt>
					<dd>{{ status.jpeg_quality ?? 60 }} / 100</dd>
					<dt>{{ t('previewgenerator', 'Batch size') }}</dt>
					<dd>{{ formatNumber(status.batch_size) }}</dd>
				</dl>
			</NcSettingsSection>


			<NcSettingsSection :name="t('previewgenerator', 'How this works')" :description="t('previewgenerator', 'Originals never change. Only small preview copies are made. The Photos app loads the original file only when you open a photo.')">
				<p class="pg-admin__hint">
					{{ t('previewgenerator', 'Filling the queue scans every user library once and queues files without previews. Generation then continues in the background in batches. Workers report progress every 10 files, so the live cards stay current even on very long runs.') }}
				</p>
			</NcSettingsSection>

			<NcSettingsSection :name="t('previewgenerator', 'Danger zone')">
					<p class="pg-admin__hint">
						{{ t('previewgenerator', 'Delete all previews on this server. This removes the stored small images and their database entries. Your original photos stay. After deletion, previews are made again on demand or by filling the queue.') }}
					</p>
					<NcButton variant="error" :disabled="busy || deleting" @click="onDeleteAll">
						<template #icon>
							<NcLoadingIcon v-if="deleting" :size="20" />
						</template>
						{{ t('previewgenerator', 'Delete all previews') }}
					</NcButton>
				</NcSettingsSection>

							<NcSettingsSection :name="t('previewgenerator', 'Settings')" :description="t('previewgenerator', 'Limits for background runs. Batch size is how many queued files one worker takes at a time.')">
				<form class="pg-admin__form" @submit.prevent="onSaveSettings">
					<NcTextField v-model="form.job_max_previews"
						type="number"
						:label="t('previewgenerator', 'Max previews per background run (0 = unlimited)')"
						:placeholder="t('previewgenerator', 'Unlimited')" />
					<NcTextField v-model="form.job_max_execution_time"
						type="number"
						:label="t('previewgenerator', 'Max execution time per run in seconds (0 = unlimited)')"
						:placeholder="t('previewgenerator', 'Unlimited')" />
					<NcTextField v-model="form.batch_size"
						type="number"
						min="1"
						max="5000"
						:label="t('previewgenerator', 'Batch size (1–5000)')"
						:placeholder="t('previewgenerator', '200')" />
					<NcTextField v-model="form.jpeg_quality"
						type="number"
						min="1"
						max="100"
						:label="t('previewgenerator', 'JPEG quality for previews (1–100, lower = smaller files)')"
						:placeholder="t('previewgenerator', '60')" />
					<NcCheckbox v-model="form.job_disabled">
						{{ t('previewgenerator', 'Disable background job') }}
					</NcCheckbox>

					<h3>{{ t('previewgenerator', 'Presets (like Immich)') }}</h3>
				<p class="pg-admin__hint">
					{{ t('previewgenerator', 'Inspired by Immich: small list images, larger viewer images. Pick a preset, or set sizes by hand below. Existing previews change only after the cache is reset.') }}
				</p>
				<div v-if="presets.length" class="pg-admin__presets">
					<NcButton v-for="preset in presets" :key="preset.id" variant="secondary" :disabled="applyingPreset" @click="onApplyPreset(preset.id)">
						{{ preset.label }}
					</NcButton>
				</div>

				<h3>{{ t('previewgenerator', 'Preview sizes') }}</h3>
					<p class="pg-admin__hint">
						{{ t('previewgenerator', 'Space-separated pixel sizes, for example "64 256". Empty means the built-in lean default: square 64 256, width/height and fill 256. Smaller lists make mass generation much faster and use less disk space.') }}
					</p>
					<NcTextField v-for="field in sizeFields" :key="field.key"
						v-model="form.sizes[field.key]"
						:label="field.label"
						:placeholder="field.placeholder" />

					<div class="pg-admin__actions">
						<NcButton variant="primary" type="submit" :disabled="saving">
							<template #icon>
								<NcLoadingIcon v-if="saving" :size="20" />
							</template>
							{{ t('previewgenerator', 'Save settings') }}
						</NcButton>
					</div>
				</form>
			</NcSettingsSection>
		</template>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import {
	NcButton,
	NcCheckbox,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcProgressBar,
	NcSettingsSection,
	NcTextField,
} from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { showError, showSuccess } from '@nextcloud/dialogs'
import {
	applyPreset,
	deleteAllPreviews,
	fetchSettings,
	fetchStatus,
	pauseRun,
	resumeRun,
	saveSettings,
	seedRun,
} from './services/api.js'

const status = ref(null)
const settings = ref(null)
const loading = ref(true)
const busy = ref(false)
const saving = ref(false)
const deleting = ref(false)
const presets = ref([])
const applyingPreset = ref(false)
const error = ref('')

const form = ref({
	job_max_previews: '',
	job_max_execution_time: '',
	batch_size: '',
	jpeg_quality: '',
	job_disabled: false,
	sizes: {
		squareSizes: '',
		fillWidthHeightSizes: '',
		coverWidthHeightSizes: '',
		widthSizes: '',
		heightSizes: '',
	},
})

const sizeFields = computed(() => [
	{ key: 'squareSizes', label: t('previewgenerator', 'Square sizes'), placeholder: '' },
	{ key: 'fillWidthHeightSizes', label: t('previewgenerator', 'Fill width/height sizes'), placeholder: '' },
	{ key: 'coverWidthHeightSizes', label: t('previewgenerator', 'Cover width/height sizes'), placeholder: '' },
	{ key: 'widthSizes', label: t('previewgenerator', 'Width sizes'), placeholder: '' },
	{ key: 'heightSizes', label: t('previewgenerator', 'Height sizes'), placeholder: '' },
])

const state = computed(() => status.value?.state ?? {})
const hasQueue = computed(() => (status.value?.queued ?? 0) > 0)
const seedActive = computed(() => Boolean(state.value.seed_active))
const seedScopeLabel = computed(() => state.value.seed_scope ?? t('previewgenerator', 'all users'))
const seedPercent = computed(() => {
	const total = Number(state.value.seed_total) || 0
	if (total <= 0) {
		return 0
	}
	return Math.min(100, Math.round((Number(state.value.seed_done) || 0) / total * 100))
})

const readyPercent = computed(() => {
	const total = Number(status.value?.previews_total) || 0
	const ready = Number(status.value?.previews_ready) || 0
	if (total <= 0) {
		return 0
	}
	return Math.min(100, Math.round(ready / total * 100))
})

const isGenerating = computed(() => Boolean(status.value?.generating_now?.active))
const hasPreviews = computed(() => (status.value?.previews_ready ?? 0) > 0)

const generatingText = computed(() => {
	if (!isGenerating.value) {
		return '–'
	}
	const count = status.value?.generating_now_count ?? 0
	return count > 0 ? formatNumber(count) + '/s' : formatNumber(status.value?.queued ?? 0)
})

const generatingHint = computed(() => {
	const g = status.value?.generating_now
	if (!g) {
		return ''
	}
	if (g.active) {
		return t('previewgenerator', 'A worker is reporting progress right now. The number in the card is the speed of the last finished run.')
	}
	if ((status.value?.queued ?? 0) > 0) {
		return t('previewgenerator', 'Files are waiting in the queue. No worker reported progress in the last 2 minutes.')
	}
	return ''
})

const statusDescription = computed(() => {
	if (!status.value) {
		return ''
	}
	if (status.value.paused) {
		return t('previewgenerator', 'Paused by an admin.')
	}
	if (status.value.job_disabled) {
		return t('previewgenerator', 'Disabled in the settings below.')
	}
	if (seedActive.value) {
		return t('previewgenerator', 'The queue is currently being filled.')
	}
	if (hasQueue.value) {
		return t('previewgenerator', 'Previews are being generated in the background.')
	}
	return t('previewgenerator', 'Queue is empty. All previews seem to be up to date.')
})

const lastRunText = computed(() => {
	const s = state.value
	if (!s.last_run_at) {
		return t('previewgenerator', 'No run yet.')
	}
	let text = t('previewgenerator', '{date}: {processed} processed, {generated} generated, {skipped} skipped, {failed} failed, in {duration}', {
		date: formatDate(s.last_run_at),
		processed: formatNumber(s.last_processed),
		generated: formatNumber(s.last_generated),
		skipped: formatNumber(s.last_skipped),
		failed: formatNumber(s.last_failed),
		duration: formatDuration(s.last_duration),
	})
	if (s.heartbeat_at) {
		text += t('previewgenerator', ' Live sign: {date}, {generated} previews in the current run.', {
			date: formatDate(s.heartbeat_at),
			generated: formatNumber(s.heartbeat_generated),
		})
	}
	return text
})

const statusPillText = computed(() => {
	if (status.value?.paused) return t('previewgenerator', 'Paused')
	if (status.value?.job_disabled) return t('previewgenerator', 'Background job disabled')
	if (isGenerating.value) return t('previewgenerator', 'Live now')
	if (seedActive.value) return t('previewgenerator', 'Filling queue')
	if (hasQueue.value) return t('previewgenerator', 'Queued')
	return t('previewgenerator', 'Up to date')
})
const statusPillClass = computed(() => ({
	'pg-admin__pill--live': isGenerating.value,
	'pg-admin__pill--paused': Boolean(status.value?.paused || status.value?.job_disabled),
	'pg-admin__pill--idle': !isGenerating.value && !hasQueue.value && !status.value?.paused,
}))
const heartbeatText = computed(() => {
	const at = state.value.heartbeat_at
	if (!at) return ''
	return t('previewgenerator', 'Worker reported progress {date}: {generated} previews in the current run.', { date: formatDate(at), generated: formatNumber(state.value.heartbeat_generated) })
})
const leanText = computed(() => status.value?.lean_mode ? t('previewgenerator', 'Lean previews are on: smaller sizes and lower JPEG quality (currently {quality}). This uses less disk space and previews load faster. Existing previews are replaced when a file changes or when the cache is reset.', { quality: status.value?.jpeg_quality ?? 60 }) : '')

function formatNumber(value) {
	const num = Number(value) || 0
	return new Intl.NumberFormat().format(num)
}

function formatRate(value) {
	const rate = Number(value) || 0
	if (rate <= 0) {
		return '–'
	}
	return rate < 10 ? rate.toFixed(1) : String(Math.round(rate))
}

function formatDuration(seconds) {
	const total = Math.max(0, Math.round(Number(seconds) || 0))
	if (total < 60) {
		return t('previewgenerator', '{count} seconds', { count: total })
	}
	const minutes = Math.floor(total / 60)
	const rest = total % 60
	if (minutes < 60) {
		return rest > 0
			? t('previewgenerator', '{minutes}m {seconds}s', { minutes, seconds: rest })
			: t('previewgenerator', '{minutes} minutes', { minutes })
	}
	const hours = Math.floor(minutes / 60)
	const restMinutes = minutes % 60
	return t('previewgenerator', '{hours}h {minutes}m', { hours, minutes: restMinutes })
}

function formatEta(seconds) {
	if (seconds === null || seconds === undefined || Number(seconds) <= 0) {
		return '–'
	}
	return formatDuration(seconds)
}

function formatDate(timestamp) {
	if (!timestamp) {
		return '–'
	}
	const date = new Date(Number(timestamp) * 1000)
	return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(date)
}

function errorMessage(e) {
	return e?.response?.data?.error || e?.message || String(e)
}

async function refresh() {
	try {
		const data = await fetchStatus()
		status.value = data
		error.value = ''
	} catch (e) {
		error.value = errorMessage(e)
	} finally {
		loading.value = false
	}
}

async function loadSettings() {
	try {
		const data = await fetchSettings()
		settings.value = data
		form.value.job_max_previews = data.job_max_previews ?? ''
		form.value.job_max_execution_time = data.job_max_execution_time ?? ''
		form.value.batch_size = data.batch_size ?? ''
		form.value.jpeg_quality = data.jpeg_quality ?? ''
		form.value.job_disabled = Boolean(data.job_disabled)
		presets.value = Array.isArray(data.presets) ? data.presets : []
		for (const field of sizeFields.value) {
			form.value.sizes[field.key] = data.sizes?.[field.key] ?? ''
		}
	} catch (e) {
		showError(t('previewgenerator', 'Could not load settings: {msg}', { msg: errorMessage(e) }))
	}
}

async function onApplyPreset(presetId) {
	applyingPreset.value = true
	try {
		await applyPreset(presetId)
		showSuccess(t('previewgenerator', 'Preset applied: {preset}', { preset: presetId }))
		await Promise.all([refresh(), loadSettings()])
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		applyingPreset.value = false
	}
}

async function onDeleteAll() {
	if (!window.confirm(t('previewgenerator', 'Delete ALL previews on this server? Your original photos are not deleted. New previews will be made again on demand.'))) {
		return
	}
	deleting.value = true
	busy.value = true
	try {
		status.value = await deleteAllPreviews()
		showSuccess(t('previewgenerator', 'All previews deleted'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		deleting.value = false
		busy.value = false
	}
}

async function onPause() {
	busy.value = true
	try {
		status.value = await pauseRun()
		showSuccess(t('previewgenerator', 'Processing paused'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = false
	}
}

async function onResume() {
	busy.value = true
	try {
		status.value = await resumeRun()
		showSuccess(t('previewgenerator', 'Processing resumed'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = false
	}
}

async function onSeedAll() {
	busy.value = true
	try {
		status.value = await seedRun(null)
		showSuccess(t('previewgenerator', 'Queue fill scheduled. It runs in the background.'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value = false
	}
}

async function onSaveSettings() {
	saving.value = true
	try {
		const toIntOrNull = (value) => {
			if (value === '' || value === null || value === undefined) {
				return null
			}
			const parsed = parseInt(value, 10)
			return Number.isNaN(parsed) ? null : parsed
		}
		await saveSettings({
			job_max_previews: toIntOrNull(form.value.job_max_previews),
			job_max_execution_time: toIntOrNull(form.value.job_max_execution_time),
			batch_size: toIntOrNull(form.value.batch_size),
			jpeg_quality: toIntOrNull(form.value.jpeg_quality),
			job_disabled: Boolean(form.value.job_disabled),
			sizes: { ...form.value.sizes },
		})
		showSuccess(t('previewgenerator', 'Settings saved'))
		await Promise.all([refresh(), loadSettings()])
	} catch (e) {
		showError(t('previewgenerator', 'Could not save settings: {msg}', { msg: errorMessage(e) }))
	} finally {
		saving.value = false
	}
}

let timer = null

onMounted(async () => {
	await Promise.all([refresh(), loadSettings()])
	timer = setInterval(refresh, 5000)
})

onBeforeUnmount(() => {
	if (timer) {
		clearInterval(timer)
		timer = null
	}
})
</script>

<style scoped>
.pg-admin {
	max-width: 900px;
	padding: 16px 24px 48px;
}

.pg-admin__loading {
	display: flex;
	justify-content: center;
	margin-top: 64px;
}

.pg-admin__emoji {
	font-size: 64px;
	line-height: 1;
}

.pg-admin__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin: 12px 0;
}

.pg-admin__hint {
	color: var(--color-text-maxcontrast);
	margin: 8px 0 16px;
	max-width: 640px;
}

.pg-admin__cards {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
	gap: 12px;
	margin: 12px 0 20px;
}

.pg-admin__card {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background-color: var(--color-main-background);
	padding: 14px 16px;
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.pg-admin__card-value {
	font-size: 22px;
	font-weight: 700;
	line-height: 1.2;
	overflow-wrap: anywhere;
}

.pg-admin__card-label {
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.pg-admin__statusline { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin: 4px 0 0; }
.pg-admin__pill { display: inline-block; padding: 2px 10px; border-radius: 999px; border: 1px solid var(--color-border); background-color: var(--color-background-hover); font-weight: 700; font-size: 13px; }
.pg-admin__pill--live { border-inline-start: 4px solid var(--color-primary-element); }
.pg-admin__pill--paused { border-inline-start: 4px solid var(--color-warning); }
.pg-admin__pill--idle { border-inline-start: 4px solid var(--color-success); }
.pg-admin__coverage { margin: 12px 0 6px; }
.pg-admin__hint--inline { margin: 0; }
.pg-admin__seed {
	margin: 0 0 20px;
}

.pg-admin__details {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 6px 20px;
	margin: 0;
}

.pg-admin__details dt {
	font-weight: 700;
}

.pg-admin__details dd {
	margin: 0;
	overflow-wrap: anywhere;
}

.pg-admin__form {
	display: flex;
	flex-direction: column;
	gap: 14px;
	max-width: 560px;
}

.pg-admin__form h3 {
	margin: 10px 0 0;
}

.pg-admin__cards--live .pg-admin__card--ready { border-inline-start: 4px solid var(--color-success); }
.pg-admin__cards--live .pg-admin__card--needed { border-inline-start: 4px solid var(--color-warning); }
.pg-admin__cards--live .pg-admin__card--generating { border-inline-start: 4px solid var(--color-primary-element); }
.pg-admin__queuecard {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 16px;
	background: var(--color-main-background);
	margin: 12px 0 20px;
}
.pg-admin__numbers { display: flex; flex-wrap: wrap; gap: 8px 12px; color: var(--color-text-maxcontrast); }
.pg-admin__hint--tight { margin: 6px 0 8px; }
.pg-admin__presets { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0 16px; }
.pg-admin__card--active { background-color: var(--color-primary-element-light); }
</style>
