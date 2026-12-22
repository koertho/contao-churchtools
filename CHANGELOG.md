# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

- Added: Opt-in ChurchTools OAuth 2.0 (PKCE S256) frontend member login (`church_tools.login`) with automatic `contao_frontend` firewall/route registration, transactional member provisioning (`tl_member.ct_person_id`, `ct_last_sync`), default groups and selective group/role synchronization (`tl_member_group.ct_default_group`, `ct_group_identifier`), and the `churchtools_login` managed Twig content element.
- Security: Blocked local Contao password logins and disabled the backend password widget for ChurchTools-linked members, enforced single-use bounded multi-tab session state with PKCE, same-origin redirect validation, failed-callback rate limiting, and non-persistent OAuth access tokens.

## [0.1.0] - 2026-12-17

- Added: Read-only ChurchTools calendar synchronization into native Contao calendar archives and events for PHP 8.4+ and Contao 5.7 / 6.0 via CLI (`koertho:churchtools:calendar:sync`) and Contao cron.
- Added: Automatic series templates in the ChurchTools series backend module to share editorial teasers, images, and content elements across recurring appointments.
- Added: Managed Twig event templates (`event_list_churchtools` and `event_full_churchtools`) with fallback resolution for editorial content, teasers, and images, plus public ChurchTools appointment image caching with configurable `church_tools.sync.image_path`.
- Added: Conversion of ChurchTools Markdown and safe HTML descriptions into sanitized HTML during synchronization and render-time re-sanitization, with insert-tag neutralization and storage size validation.
- Added: Optional token setup command (`church-tools:setup-token`) for generating a private ChurchTools login token file.
- Security: Protected imported event source fields and destructive backend actions, fail-closed HTML allowlisting for descriptions, and safe escaping of imported source text via `churchtools_source_text`.
