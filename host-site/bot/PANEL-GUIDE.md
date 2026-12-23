# Unified music-publication dashboard

## Entry point

Deploy the files in this directory together with the existing `bot/`, `postsaz/`, `archive/`, and `full-archive/` code. Open `/bot/` (redirects to `/bot/dashboard.php`) or `/bot/dashboard.php`; both use the existing HTTP Basic Auth credentials.

## What is integrated

The dashboard is a launchpad, not a replacement publishing engine. PostSaz, the artist archives, the scheduled worker, source checks, repair tools, and maintenance utilities remain separate modules. The dashboard does not execute the scheduled worker: `auto.php` is still intended to be called by the existing server cron, one item per run.

## Settings storage and safety

`config.php` remains the source of defaults. The optional include at its end loads only the fixed, validated keys listed in `dashboard-settings.php`. Saved overrides are JSON in `panel-data/settings.json`; they are applied on the next request and never evaluated as PHP. The settings file is ignored by Git, has restrictive permissions, and the directory includes Apache access-denial rules. Authentication hashes are not editable or stored by the dashboard.

If no overrides have been saved, the current `config.php` behavior is unchanged. Removing `panel-data/settings.json` returns the panel-controlled settings to the values in `config.php`.

For cover restoration, the existing safety checks remain in force: preview first, recheck eligibility before upload, explicit confirmation, no overwrite of an existing featured image, and batches up to 20 for both preview and restoration.

## Pre-panel archive

A sanitized, pre-panel snapshot of the project is available as `backups/music-publication-scripts-pre-panel-2026-10-18.zip` in the repository. The archive omits Git internals and blanks the HTTP Basic Auth user/hash values from both config files. See `BACKUP-INFO.txt` inside the ZIP for the captured worktree status and SHA-256 sidecar.
