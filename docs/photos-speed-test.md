<!--
  - SPDX-FileCopyrightText: 2026 Benedikt Schächner
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Photos app: load time with and without previews

This guide shows how to measure whether the Photos app loads faster
when previews are already generated.

You need:

- An administrator account on this Nextcloud.
- A web browser.

## Part 1: Measure without previews

1. Open Settings -> Administration -> Preview generation.
2. Scroll to the Danger zone section.
3. Click "Delete all previews".
4. Confirm the prompt.
5. Open the Photos app.
6. Wait until all images are visible.
7. Note how long it took.

The first view must now compute the previews. That is slow.

## Part 2: Generate previews in advance

1. Open Settings -> Administration -> Preview generation again.
2. Click "Fill queue for all users".
3. Wait until "Still need previews" reaches 0.
   The page refreshes the numbers every 5 seconds.
4. The "Getting previews now" card shows whether a worker is
   currently running. It is an estimate based on a recent heartbeat
   (the worker reports progress while it runs) and a non-empty queue.

## Part 3: Measure with previews

1. Open the Photos app again.
2. Wait until all images are visible.
3. Note how long it took.

Compare the time from Part 1 with the time from Part 3.

## What the numbers mean

- "Have previews": These files already have a preview.
  Nextcloud does not need to compute anything.
- "Still need previews": These files have no preview yet.
  They are waiting in the queue or are not queued yet.
- "Getting previews now": Estimate. While a worker recently
  reported progress and the queue is not empty, it shows the
  files per second of the current run.

## Notes

- Delete removes only the small previews. Your original photos
  always stay unchanged.
- After deletion, Part 2 helps to regenerate all previews.
- Lean previews (quality 60, list size 256 px, click loads the
  original) are smaller. They load faster and need less disk
  space. The preview image quality is a little lower than the
  original.
