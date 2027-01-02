# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [0.1.2] - 2027-01-02

- Added: Opt-in ChurchTools OAuth 2.0 (PKCE S256) frontend member login (`church_tools.login`) with automatic `contao_frontend` firewall/route registration, transactional member provisioning (`tl_member.ct_person_id`, `ct_last_sync`), default groups and selective group/role synchronization (`tl_member_group.ct_default_group`, `ct_group_identifier`), and the `churchtools_login` managed Twig content element.
- Security: Blocked local Contao password logins and disabled the backend password widget for ChurchTools-linked members, enforced single-use bounded multi-tab session state with PKCE, same-origin redirect validation, failed-callback rate limiting, fixed `Contao-ChurchTools/1.0` `User-Agent` headers, and non-persistent OAuth access tokens.

## [0.1.1] - 2026-12-28

- Changed: Sent a fixed `Contao-ChurchTools/1.0` `User-Agent` header on all ChurchTools API and image requests.
- Changed: Reduced requested ChurchTools image quality from 90 to 85 while keeping the 1920 × 1920 maximum dimensions.
- Changed: Adjusted the automatic synchronization schedule to every 30 minutes from 06:00 to 21:30 and every 2 hours at night (22:00 to 04:00).
- Fixed: Cached downloaded ChurchTools images locally across synchronization runs and deduplicated image downloads per unique image URL within a run, including across dynamic image paths and calendar archives. When upgrading from 0.1.0, active images are downloaded once under the new source-hash filenames and earlier content-hash files remain on disk.

## [0.1.0] - 2026-12-17

- Added: Read-only ChurchTools calendar synchronization into native Contao calendar archives and events for PHP 8.4+ and Contao 5.7 / 6.0 via CLI (`koertho:churchtools:calendar:sync`) and Contao cron.
- Added: Automatic series templates in the ChurchTools series backend module to share editorial teasers, images, and content elements across recurring appointments.
- Added: Managed Twig event templates (`event_list_churchtools` and `event_full_churchtools`) with fallback resolution for editorial content, teasers, and images, plus public ChurchTools appointment image caching with configurable `church_tools.sync.image_path`.
- Added: Conversion of ChurchTools Markdown and safe HTML descriptions into sanitized HTML during synchronization and render-time re-sanitization, with insert-tag neutralization and storage size validation.
- Added: Optional token setup command (`church-tools:setup-token`) for generating a private ChurchTools login token file.
- Security: Protected imported event source fields and destructive backend actions, fail-closed HTML allowlisting for descriptions, and safe escaping of imported source text via `churchtools_source_text`.
