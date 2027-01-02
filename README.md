# Contao ChurchTools

Integrates ChurchTools into Contao: imports ChurchTools appointments directly into native Contao calendar archives and events, and optionally signs in Contao frontend members via ChurchTools OAuth 2.0. Requires PHP 8.4+, Contao **5.7 or 6**, and MariaDB/MySQL for connection-scoped synchronization locks. The root namespace is `Koertho\ContaoChurchTools`.

For calendar synchronization, ChurchTools owns title, dates, times, location and base description. Contao owns editorial teasers, images and content elements. Every calculated occurrence is a separate native event; Contao recurrence is disabled on imported events.

## Installation and configuration

Require `koertho/contao-churchtools` through your Composer repository and use the normal Contao setup/cache procedure. The Manager plugin registers the bundle. Review the schema update before applying it: the bundle adds fields to `tl_calendar`, `tl_calendar_events`, `tl_ct_series_templates`, `tl_member`, and `tl_member_group` (plus the `churchtools_login` palette on `tl_content`).

```yaml
church_tools:
  instance_url: 'https://your-instance.church.tools'
  token: '%env(CT_TOKEN)%'
  sync:
    past_months: 1
    future_months: 6
```

Environment names are application mappings, not built into the package. An unconfigured installation can boot; requests require a valid HTTPS origin and login token. Use a technical CT account with the required calendar read permissions. The extension sends `Authorization: Login <token>` and never writes appointments to CT.

On a native Contao calendar archive, optionally select **one** ChurchTools calendar. Each source calendar can be assigned only once throughout the installation, enforced by a nullable unique database index. Stored selections remain available during API outages. Native calendars without an assignment continue to work normally.

## Editorial workflow

Imported appointments are native Contao events. Their source fields and sync identifiers are protected; copying, moving and deleting imported events are blocked, including direct backend actions. Archives containing imports are also protected against destructive copy/delete operations. Editors can change editorial fields, choose a native redirect target and use native publication controls to hide individual events. New imports initially use the event reader; later synchronizations preserve editorial redirect settings. A redirect bypasses the event reader and its individual and series content.

The **ChurchTools series** backend module contains automatically created series templates. Grant that module and the usual field/content-element permissions to editors. Templates provide a shared teaser, full native image configuration and arbitrary Contao content elements. Templates cannot be created/copied manually or deleted while any event references them, including historical or unpublished events.

- Reader content: individual event content first, then series content.
- Teaser: individual event teaser, otherwise series teaser, otherwise CT description.
- Image: a valid individual event image, otherwise the series image and its settings.
- CT descriptions are converted from Markdown and safe HTML to sanitized HTML during synchronization and sanitized again before rendering. Unsafe HTML, scripts, inline styles, remote media and Contao insert tags are never executed. Upgrading to formatted descriptions updates in-window events with non-empty descriptions once on the next sync (bumping `tstamp` and invalidating their cache tags); historical events outside the active sync window retain their existing stored value.

Use native Contao event lists/calendars. Select **`event_list_churchtools`** for lists to apply the full inherited image configuration; select **`event_full_churchtools`** for the event reader. It uses the same resolver as the list hook and remains overridable through Contao's managed Twig templates. A custom Twig event template can call `churchtools_event(_context)` to obtain resolved data and must render imported title, location and address through the `churchtools_source_text` filter; `details` and `hasDetails` are lazy closures. Custom templates that bypass this integration must opt into the resolver themselves. Individual reader images retain the native module image-size override. An inherited reader image uses the series size; a derived Twig template can explicitly override it with `churchtools_event(_context, [640, 360, 'crop'])`, because the native reader does not expose its module size in the event context.

A known occurrence retains its Contao ID and individual content while its calculated UID survives. If CT detaches a single occurrence and keeps that UID, its previous series template remains assigned. A newly imported standalone occurrence has no inferred former series. CT series splits can regenerate UIDs: old events are unpublished within the active window, new events are imported, and a warning identifies old events with individual content. There is no heuristic transfer of content to new identities.

## Synchronization and retention

```sh
php vendor/bin/contao-console koertho:churchtools:calendar:sync
php vendor/bin/contao-console koertho:churchtools:calendar:sync --archive=1
# The former church-tools:sync name remains available as an alias.
```

CLI and the Contao cron jobs (`*/30 6-21 * * *` during the day and `0 22,0,2,4 * * *` at night) use the same synchronizer. Configure the normal Contao cron invocation on the server. Output/logs contain local IDs, fixed diagnostics and counts, never tokens or raw responses. Invalid archive input returns exit 2; failed/missing/locked archives return exit 1. All HTTP requests send the fixed `User-Agent: Contao-ChurchTools/1.0` header. When upgrading from 0.1.0, Contao registers the two new cron job entries and automatically purges the former single `SyncListener` record.

Image import failures are logged once per ChurchTools image and run at `notice` level, with fixed failure categories. Existing local images remain in use and the next run retries the import. The default Symfony console handler shows notices only with `-v`; other log handlers or custom console verbosity settings may behave differently.

Each archive has a non-waiting fetch lock and a separate write lock; editors can save during the remote fetch. Writes wait up to five seconds for an active editor or synchronization. A validated full/chunk snapshot is mapped before transactional writes; changed selections are rechecked under lock. One archive's failure does not undo another archive's success. An invalid, failed, partial or ambiguous response never authorizes absence cleanup. Completely empty calendar windows are conservatively rejected because access loss cannot reliably be distinguished from deletion of the final appointment.

Unchanged occurrences update only their sync timestamp, without changing event `tstamp` or invalidating content cache. New/changed/unpublished/reactivated events and changed series titles invalidate native cache tags after commit. A post-commit cache failure is reported separately; committed data remains committed. Restarting/retrying alone does not guarantee delivery of a previously failed invalidation: perform the normal Contao cache purge when resolving that condition.

Manual publication choices survive synchronization. A reappearing event is automatically published only if the sync had unpublished it. A manual publication action clears that marker.

The configurable import window defaults to one calendar month back and six months ahead, with month-end clamping and explicit local overlap filtering. Outside the active window, already imported events remain stored and keep their publication state; they are no longer reconciled with CT. Removing/replacing the source selection unpublishes the old source events within the active window while preserving their content and historical records. Old events and series templates are never automatically deleted.

The mapper uses calculated occurrence dates, the initialized Contao timezone, inclusive all-day end dates and native second-resolution fields. Unrepresentable dates (including nonzero fractions and equal timed endpoints) fail the archive instead of silently changing meaning. Under Contao 6, titles or location/address fields containing `{{` fail safely because native lists interpret insert tags. Oversized/empty titles and oversized descriptions likewise fail without partial imports. Unsupported occurrences report the calendar and appointment IDs and a hashed UID; their titles and descriptions are not logged.

## Frontend login with ChurchTools (OAuth 2.0)

Frontend member authentication targets Contao frontend members only (`tl_member`, `contao_frontend` firewall, `Contao\FrontendUser`); Contao backend login is not supported. Authentication uses pure OAuth 2.0 with PKCE (`S256`) rather than OIDC or Single Logout. Neither login nor group synchronization requires `CT_TOKEN`: member attributes and group memberships are fetched directly from `/oauth/userinfo` using the short-lived OAuth `access_token`, which is discarded immediately after provisioning and never persisted in the session or database.

### ChurchTools OAuth client setup

Create an OAuth client in your ChurchTools administration (confidential client with `client_secret` recommended; an empty `client_secret` is allowed for public clients). Each ChurchTools OAuth client accepts a single `redirect_uri`:

```text
https://<your-site>/_churchtools/oauth/callback
```

The backend preview of the `churchtools_login` content element also displays the generated callback URL for easy copying. Configure separate ChurchTools OAuth clients and environment variables for development, staging and production sites.

### Bundle configuration and environment variables

Frontend login is opt-in (`enabled: false` by default). If you only use OAuth login and not calendar synchronization, `church_tools.token` is optional:

```yaml
church_tools:
  instance_url: 'https://your-instance.church.tools'
  login:
    enabled: true
    client_id: '%env(CT_OAUTH_CLIENT_ID)%'
    client_secret: '%env(CT_OAUTH_CLIENT_SECRET)%' # optional for public clients
    sync_profile: true   # default: true
    sync_groups: true    # default: true
    remember_me: false   # default: false
```

### Provisioning, unique email requirement and password lock

- **Matching and creation:** Members are matched exclusively by `tl_member.ct_person_id`. New members are provisioned on first sign-in with an initial username of `ct_<personId>`; existing linked members keep their database username.
- **Unique email addresses required:** Because Contao enforces unique `tl_member.email` values, automatic account linking by email is refused. Every ChurchTools account signing into Contao must use an email address that is not already assigned to another `tl_member`. Existing Contao members can be linked manually by setting `ct_person_id` in the backend.
- **Password login lock:** Once `ct_person_id` is set on a member, Contao password login (`PasswordCredentials`) is blocked with the generic invalid-login message so disabled or archived ChurchTools accounts cannot fall back to a local password. Unlinked Contao members continue to log in with their password normally.
- **Contao 2FA:** Successful ChurchTools logins issue `ChurchToolsToken`, bypassing additional Contao two-factor prompts and root-page `enforceTwoFactor` requirements (2FA is handled in ChurchTools).

### Default groups and selective group sync (`tl_member_group`)

- **Default groups (`ct_default_group`):** Mark zero, one, or multiple Contao member groups to assign when a new member is created via ChurchTools. Pure default groups without `ct_group_identifier` remain untouched on subsequent logins.
- **Selective group sync (`ct_group_identifier`):** Map a Contao member group to an exact ChurchTools group name from `groups` (for example `Technik`) or group-role identifier from `roles` (for example `Technik_Leiter`) returned by `/oauth/userinfo`. Multiple Contao groups may share the same identifier. Manual Contao groups without `ct_group_identifier` are never removed, and missing group payloads (`null`) skip synchronization without changing memberships. If a group is renamed in ChurchTools, update `ct_group_identifier` accordingly.

### Content element `churchtools_login` and redirects

Add the **ChurchTools login** content element (`churchtools_login`, category `User`) to any page. The element supports Contao's standard `jumpTo` and `redirectBack` settings:

- **Post-login redirect priority:** `redirectBack` (signed `redirect` or validated same-origin target, if enabled) → active member group `jumpTo` → content element `jumpTo` → site root.
- **HTTP-cache safety and UI states:** Anonymous views do not start a PHP session unless a previous session already sent error flash messages. Backend preview shows configuration readiness and the generated `redirect_uri`; signed-in frontend members see their display name and a native Contao logout form.
- **Customizing markup:** Override `@Contao/content_element/churchtools_login.html.twig` (blocks `editor_view`, `logout`, `login`, `icon`) to adjust templates or styling.

### Custom firewall or non-Manager setups

`ContaoManager\Plugin` automatically appends `Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator` (deduplicated) to `security.firewalls.contao_frontend.custom_authenticators` and loads `/_churchtools/oauth/start` and `/_churchtools/oauth/callback`. In setups without `contao/manager-bundle` or with a differently named frontend firewall, add `Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator` to your firewall's `custom_authenticators` and import routes from `src/Controller/OAuthController.php` manually.

### Known limitations and extensibility

- Archival or deactivation in ChurchTools takes effect on the next sign-in; existing Contao sessions remain active until logout or expiry.
- While `sync_profile: true`, edits made via Contao's personal data form (`feEditable`) to `firstname`, `lastname`, or `email` are overwritten by ChurchTools data on the next login.
- Client configuration lookup is abstracted behind `Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface` (`StaticClientConfigResolver` by default) to allow future multi-site or root-page-based configuration resolvers.

## Optional token setup

Normal requests use only the configured token. The existing explicit setup command remains available for a new installation with optional `church_tools.setup.username/password` configuration:

```sh
php vendor/bin/contao-console church-tools:setup-token --output=/private/secrets/churchtools-token
```

It verifies the account and token, creates a new private file, refuses existing files/symlinks and never prints a secret. Do not run this to replace an already configured token. A token file can be mapped with `%env(file:CHURCH_TOOLS_TOKEN_FILE)%`.

## Security note for existing imported data

The bundled event templates escape CT fields before Contao processes insert tags, and new syncs reject titles and location/address fields containing `{{` on Contao 6. Existing Contao 6 imports created before this validation may still expose insert tags in location/address when rendered by native or custom templates. Audit existing imported `title`, `location` and `address` fields before enabling public output; remove or correct unsafe source data, and purge the HTTP cache. Custom templates must use the documented `churchtools_source_text` filter. No generic `parseTemplate` hook is installed.

## Upgrade from the previous prototype

V2 is a fresh architecture without automatic data migration. The former CT archive/entry tables, linking actions and custom CT frontend elements are no longer registered. Their database records are not automatically removed. Before updating an existing site, replace its old CT elements, configure native calendar archives and readers, and review both schema additions and any proposed removal of legacy tables. Keep a backup if retaining old editorial associations is needed.

Public ChurchTools appointment images are downloaded without credentials and stored in the public Contao upload directory under `churchtools-import`. The import requests the ChurchTools image at up to 1920 × 1920 pixels without upscaling at quality 85, instead of its default 150 × 150 thumbnail. Downloads are deduplicated per unique ChurchTools image URL within a synchronization run and reused across runs from the local cache unless the image reference changes or the local file is missing. Upgrading from 0.1.0 changes cached filenames from content hashes to source-reference hashes, so active images are downloaded once after upgrading while earlier files remain on disk until cleaned up manually. The event image takes precedence, followed by the series image and then the imported ChurchTools image. A failed download leaves the previous imported image in place and is retried on the next synchronization; removing the image in ChurchTools removes the fallback reference. Cached image files are not automatically deleted, since they may be shared or used elsewhere. Only publicly accessible images on the configured HTTPS ChurchTools origin are imported. The web process needs write access to the Contao upload directory.

Configure the directory relative to the Contao upload directory, for example:

```yaml
church_tools:
  sync:
    image_path: 'churchtools-import/{year}/{month}/{day}/{alias}'
```

`{year}`, `{month}` and `{day}` use the event's local start date (`YYYY`, `MM`, `DD`); `{alias}` uses its Contao alias, with unsafe path characters replaced. The default is `churchtools-import`. The first path segment may be an existing public Contao directory; existing private directories are never made public automatically. Changing the configuration, date or alias stores subsequent imports at the new path; old files remain in place and can be cleaned up manually after checking for references.

## Development and verification

Local PHP/Composer commands run through DDEV project `/home/dev/Kunden/privat/jzm-contao`. Tests use independent Composer projects and dedicated `churchtools_v2_*` databases, never the host schema or live source mutations.

```sh
ddev exec php /home/dev/Kunden/github/contao-churchtools/tools/create-matrix-project.php '5.7.*' /tmp/churchtools-v2-example
# In the isolated project: composer update; php matrix-boot.php
# Set CHURCHTOOLS_TEST_DATABASE_URL to a dedicated churchtools_v2_* database.
# Preview: php tools/calendar-test.php <isolated-project>
# After review: php tools/calendar-test.php <isolated-project> --apply
# Authenticated backend: php tools/backend-http-test.php <isolated-project>
# Active OAuth frontend HTTP: php tools/login-http-test.php <isolated-project>
# PHPUnit: <isolated-project>/vendor/bin/phpunit --bootstrap <isolated-project>/vendor/autoload.php --configuration phpunit.xml.dist
```

Repeat against `6.0.*`. The schema runner creates missing tables only in the explicitly selected test database and refuses arbitrary alterations/drops. See [V2 validation](.docs/church_tools/v2-validation.md) for actual evidence and remaining limits, and the [implementation contract](docs/superpowers/plans/2026-11-17-calendar-v2.md). Earlier step documents describe the superseded prototype and retain the original API evidence.
