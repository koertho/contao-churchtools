# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [0.1.0] - 2026-12-17

- Added: Read-only ChurchTools calendar synchronization into native Contao calendar archives and events for PHP 8.4+ and Contao 5.7 / 6.0 via CLI (`koertho:churchtools:calendar:sync`) and Contao cron.
- Added: Automatic series templates in the ChurchTools series backend module to share editorial teasers, images, and content elements across recurring appointments.
- Added: Managed Twig event templates (`event_list_churchtools` and `event_full_churchtools`) with fallback resolution for editorial content, teasers, and images, plus public ChurchTools appointment image caching with configurable `church_tools.sync.image_path`.
- Added: Conversion of ChurchTools Markdown and safe HTML descriptions into sanitized HTML during synchronization and render-time re-sanitization, with insert-tag neutralization and storage size validation.
- Added: Optional token setup command (`church-tools:setup-token`) for generating a private ChurchTools login token file.
- Security: Protected imported event source fields and destructive backend actions, fail-closed HTML allowlisting for descriptions, and safe escaping of imported source text via `churchtools_source_text`.
