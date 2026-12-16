# Konzept: „Login mit ChurchTools“ für Contao (`^5.7 || ^6.0`)

Final abgestimmtes Architektur- und Umsetzungskonzept für `koertho/contao-churchtools` auf Basis der Read-Only-Prüfungen gegen **`jzm` (Contao 5.7.17, PHP 8.4.27, `https://jzm.hhdev`)** und **`https://jzm.church.tools` (ChurchTools 3.139.0)**.

---

## 1. Ziel, Scope & Abgestimmte Entscheidungen

Personen mit einem ChurchTools-Konto (CT) melden sich per OAuth 2.0 im Contao-Frontend an und werden beim ersten Login automatisch als Contao-Mitglied (`tl_member`) angelegt. Geschützte Seiten und Mitgliedergruppen funktionieren anschließend wie gewohnt.

| Bereich | Festlegung |
|---|---|
| **Zielgruppe** | Nur **Frontend-Mitglieder** (`tl_member`, Firewall `contao_frontend`, `Contao\FrontendUser`). Kein Backend-Login. |
| **Provisionierung** | **Auto-Create** (Just-in-Time Provisioning) beim ersten Login, eindeutig verknüpft über `tl_member.ct_person_id`. Initialer `username` ist `ct_<personId>`; bei bestehenden Mitgliedern wird immer der tatsächliche `username` aus der DB verwendet. |
| **Eindeutige E-Mail-Adressen** | Keine Auto-Verknüpfung per E-Mail. E-Mail-Kollisionen gegen **alle** `tl_member` (auch andere CT-verknüpfte Mitglieder, z. B. Familien-E-Mails) werden abgelehnt, da Contao im DCA `'unique' => true` auf `tl_member.email` erzwingt. |
| **Standardgruppen** | Optionale Checkbox `ct_default_group` direkt an `tl_member_group` (0, 1 oder mehrere Standardgruppen zulässig; keine fragilen Gruppen-IDs in `config.yaml`). Wird bei Neuanlage zugewiesen. |
| **Gruppen-Sync** | **Selektiver Gruppen-Sync:** Nur Contao-Mitgliedergruppen (`tl_member_group`) mit gesetztem `ct_group_identifier` werden bei jedem Login abgeglichen (1:n zulässig: mehrere Contao-Gruppen dürfen auf dieselbe CT-Gruppe zeigen). Datenquelle ist direkt `GET /oauth/userinfo` (`groups` = Gruppennamen, `roles` = `<Gruppenname>_<Rollenname>` — **kein `CT_TOKEN` nötig**). Manuelle Contao-Gruppen bleiben unangetastet; fehlende Gruppendaten (`null`) überspringen den Sync und löschen nichts. |
| **Login-Mechanismus** | Eigener **`FrontendAuthenticator`** (`AbstractAuthenticator`), via `ExtensionPluginInterface` (dedupliziert) in `security.firewalls.contao_frontend.custom_authenticators` registriert. |
| **Passwort-Login-Sperre** | Für verknüpfte Mitglieder (`ct_person_id` gesetzt) wird der Contao-Passwort-Login (`PasswordCredentials`) per `CheckPassportEvent`-Listener gesperrt (mit generischer Login-Fehlermeldung gegen Account-Enumeration + deutlichem Hinweis am Backend-Feld `ct_person_id`). |
| **Contao-2FA** | Nach erfolgreichem ChurchTools-Login wird **keine zusätzliche Contao-2FA** verlangt — umgesetzt über eine eigene Token-Klasse **`ChurchToolsToken extends PostAuthenticationToken`**. |
| **OAuth-Protokoll** | Reines **OAuth 2.0** (Confidential Client mit `client_secret` + **PKCE `S256`**). Kein OIDC, kein Passwort-Proxy, kein Single Logout. |
| **Frontend-UI** | **Content Element** `churchtools_login` (`#[AsContentElement]`, Twig-Template unter `contao/templates/`), kein Frontend-Modul. |
| **Konfiguration** | Zentral in `config.yaml` (Opt-in `enabled: false`), intern hinter `ClientConfigResolverInterface` abstrahiert für spätere Multi-Domain-/Root-Page-Setups. |
| **Routen & ENV** | `/_churchtools/oauth/start`, `/_churchtools/oauth/callback`; `CT_OAUTH_CLIENT_ID`, `CT_OAUTH_CLIENT_SECRET`. |
| **Zielversionen & Test-Instanz** | Contao `^5.7 || ^6.0` (analog bestehender CI-Matrix `['5.7.*', '6.0.*']`); Live-Verifikation (Phase 0) auf der `jzm` DDEV-Instanz gegen `https://jzm.church.tools`. |

---

## 2. Spike-Ergebnisse (`jzm.church.tools` / Contao 5.7.17)

### 2.1 ChurchTools 3.139.0 (Read-Only-Prüfung)

| Prüfung | Ergebnis |
|---|---|
| `GET /.well-known/openid-configuration` | 404 → **reines OAuth 2.0**, kein OIDC / kein ID-Token. |
| `GET /oauth/authorize` | Aktiv (`league/oauth2-server`, Standard-OAuth-2.0 inkl. PKCE). |
| `POST /oauth/access_token` | Aktiv (`/oauth/token` liefert 404). |
| `GET /oauth/userinfo` | Aktiv, erwartet `Authorization: Bearer <access_token>`. |
| OAuth-Clients (`/api/oauthclients`) | Unterstützt `isConfidential: true` (Standard, mit `client_secret`) oder Public Client. Jeder Client hat **genau eine `redirect_uri`**. Anlegen erfordert Admin-Recht in der CT-Oberfläche. |
| `/oauth/userinfo` (Phase 0 verifiziert) | Liefert alle Felder sowohl auf Top-Level als auch unter `data`: `id`, `sub`, `firstName`, `lastName`, `email`, `userName`, `displayName`, `imageUrl`, `photoURL`, `groups` (`list<string>`, Gruppennamen) und `roles` (`list<string>`, `<Gruppenname>_<Rollenname>`). Kein `isArchived`-Feld. OAuth-Token gilt nur für `/oauth/userinfo` (`/api/*` liefert `403`). Details siehe [oauth-contract.md](./churchtools/oauth-contract.md). |

**Architektur-Konsequenzen:**
- **Genau eine `redirect_uri` pro CT-OAuth-Client:** Dev (`https://jzm.hhdev/_churchtools/oauth/callback`) und Produktion benötigen separate CT-Clients (über `.env.local`). Für Multi-Domain-Installationen ermöglicht `ClientConfigResolverInterface` später ohne Umbau einen eigenen Client pro Website-Startpunkt.
- **Keine ID-Token-Validierung:** Die Identität stammt ausschließlich aus dem serverseitigen TLS-Aufruf von `/oauth/userinfo` mit dem frisch getauschten `access_token`.

### 2.2 Contao 5.7.17 & Kompatibilität zu Contao 6.0
- **`contao_frontend`-Firewall** bringt `contao.security.frontend_user_provider`, `contao.security.user_checker`, `login_throttling`, `remember_me` (`remember_me_parameter: autologin`) und `contao_frontend_logout` mit.
- **Eigener `FrontendAuthenticator` statt `Security::login()`:** Contaos interner `AuthenticationSuccessHandler` erwartet POST-`_target_path` bzw. ein signiertes Query-`_target_path` (wirft sonst `BadRequestHttpException`) und führt bei aktiver Contao-2FA auf einem GET-Callback in eine Schleife. Mit einem eigenen `AbstractAuthenticator` laufen der volle Symfony-Lifecycle (`CheckPassportEvent`, `ContaoUserChecker` pre/post-auth, Session-Migration, `RememberMeBadge`, `LoginSuccessEvent`/`LoginFailureEvent`) und unsere eigene Weiterleitungs-/Fehlerbehandlung sauber auf öffentlicher Symfony-API (stabil für Contao `5.7.*` & `6.0.*`).
- **2FA-Umgehung über eigene Token-Klasse:** Sowohl `Scheb\TwoFactorBundle\Security\TwoFactor\Condition\AuthenticatedTokenCondition` als auch Contaos `TwoFactorFrontendListener` prüfen die Token-Klasse exakt per `in_array($token::class, $supportedTokens, true)` (Standard: `UsernamePasswordToken`, `PostAuthenticationToken`). Ein reines Token-Attribut `FLAG_2FA_COMPLETE` würde bei aktiviertem *„2FA erzwingen“* am Website-Startpunkt nicht reichen — `TwoFactorFrontendListener` würde CT-Mitglieder auf jedem Seitenaufruf zur 2FA-Einrichtung umleiten. Eine Unterklasse `ChurchToolsToken extends PostAuthenticationToken` (analog zu Contaos `WebauthnToken`) deckt beide Stellen sauber und ohne Nebenwirkungen ab.
- **Remember-Me im GET-Callback:** `CheckRememberMeConditionsListener` aktiviert `RememberMeBadge` nur bei vorhandenem Request-Parameter `autologin`, deaktiviert aber ein bereits aktiviertes Badge nicht. Wenn `remember_me: true` konfiguriert ist, muss `FrontendAuthenticator` daher `(new RememberMeBadge())->enable()` setzen.
- **Kein `entry_point`-Konflikt:** `FrontendAuthenticator` implementiert bewusst **nicht** `AuthenticationEntryPointInterface`, sodass `contao_login` und `webauthn` unverändert weiterarbeiten.
- **HTTP-Cache:** Das Content Element darf für anonyme Besucher **keine Session starten** (`$request->hasPreviousSession() || $request->getSession()->isStarted()` prüfen, bevor Flash-Meldungen/Fehler gelesen werden). Die Session wird erst beim Klick auf `/_churchtools/oauth/start` angelegt.

---

## 3. End-to-End Ablauf

```mermaid
sequenceDiagram
    actor User as Besucher (Browser)
    participant Page as Contao-Seite (CE churchtools_login)
    participant Start as OAuthController (/_churchtools/oauth/start)
    participant Auth as FrontendAuthenticator (/_churchtools/oauth/callback)
    participant CT as ChurchTools OAuth2 Server
    participant DB as Contao DB (tl_member, tl_member_group)

    User->>Page: GET /login (HTTP-cachebar, keine Session gestartet)
    User->>Start: Klickt „Mit ChurchTools anmelden“ (?ce=<id>&target=...)
    Start->>Start: Bereits eingeloggten FrontendUser direkt weiterleiten
    Start->>Start: ClientConfig via ClientConfigResolverInterface auflösen
    Start->>Start: CE prüfen (Typ, veröffentlicht), Target validieren
    Start->>Start: state (32 B) + PKCE-Verifier (S256) in Session speichern (TTL 10 Min.)
    Start-->>User: 302 Redirect -> https://<ct>/oauth/authorize?...&state=...&code_challenge=...
    User->>CT: Anmeldung bei ChurchTools (inkl. CT-2FA/SSO) & Consent
    CT-->>User: 302 Redirect -> https://<site>/_churchtools/oauth/callback?code=...&state=... (oder ?error=...&state=...)
    User->>Auth: GET Callback (_scope: frontend, Rate-Limit, no-store)
    Auth->>Auth: state prüfen & sofort löschen (consume-once, TTL, hash_equals)
    Auth->>Auth: Bei CT-Fehler (?error=...) -> AuthenticationException -> onAuthenticationFailure()
    Auth->>CT: POST /oauth/access_token (untraced HTTP-Client, client_secret + code_verifier)
    CT-->>Auth: {access_token, ...}
    Auth->>CT: GET /oauth/userinfo (Authorization: Bearer <access_token>)
    CT-->>Auth: UserInfo JSON
    Auth->>Auth: access_token verwerfen, UserInfo strikt validieren (id, email, isArchived)
    Auth->>DB: MemberProvisioner (transaktional): Lookup ct_person_id -> Find/Create/Profil- & Gruppen-Sync
    DB-->>Auth: realer tl_member.username aus DB
    Auth->>Auth: SelfValidatingPassport(UserBadge[, enabled RememberMeBadge]) -> CheckPassportEvent, ContaoUserChecker
    Auth->>Auth: createToken() -> ChurchToolsToken (umgeht scheb 2FA & TwoFactorFrontendListener)
    Auth->>Auth: Session-Migration, LoginSuccessEvent -> onAuthenticationSuccess(): lastLogin/currentLogin, ContaoContext::ACCESS, Ziel-URL
    Auth-->>User: 302 Redirect -> validierte Ziel-URL
```

---

## 4. Konfiguration & Erweiterbarkeit

### 4.1 Bundle-Konfiguration (`config/config.yaml`)

Rückwärtskompatible Erweiterung in `ChurchToolsBundle::configure()` (Default `enabled: false`):

```yaml
church_tools:
  instance_url: 'https://jzm.church.tools'
  token: '%env(CT_TOKEN)%' # optional, nur für Kalender-Sync (für Login inkl. Gruppen-Sync nicht nötig)

  login:
    enabled: false
    client_id: '%env(CT_OAUTH_CLIENT_ID)%'
    client_secret: '%env(CT_OAUTH_CLIENT_SECRET)%' # empfohlen (Confidential Client); leer erlaubt für Public Clients
    sync_profile: true       # Vorname, Nachname, E-Mail bei jedem Login aus CT aktualisieren
    sync_groups: true        # konfigurierte tl_member_group Mappings (ct_group_identifier) abgleichen
    remember_me: false       # optional (new RememberMeBadge())->enable() setzen
```

Für ein Minimal-Setup genügen `enabled: true`, `client_id` und `client_secret`; alle übrigen Optionen haben sichere Defaults. Standardgruppen werden nicht über IDs in YAML, sondern über `tl_member_group.ct_default_group` im Contao-Backend gepflegt.

### 4.2 Abstraktion für Multi-Site (`ClientConfigResolverInterface`)
- **`OAuthClientConfig`** (Readonly Value Object, `#[\SensitiveParameter]` auf `clientSecret`): bündelt `enabled`, `instanceUrl`, `clientId`, `clientSecret`, `syncProfile`, `syncGroups`, `rememberMe`.
- **`ClientConfigResolverInterface::resolve(Request $request): OAuthClientConfig`**
- **Standard-Implementierung (`StaticClientConfigResolver`):** liest die zentrale Bundle-Konfiguration.
- **Spätere Erweiterung ohne Umbau:** Ein `RootPageClientConfigResolver` (z. B. über `tl_page`-Felder am Website-Startpunkt) kann das Interface ersetzen/dekorieren, ohne `OAuthClient`, `FrontendAuthenticator` oder `MemberProvisioner` anzufassen.
- Die `redirect_uri` wird per `UrlGeneratorInterface::ABSOLUTE_URL` aus der Callback-Route (`/_churchtools/oauth/callback`) erzeugt und im **Backend-Preview des Content Elements** angezeigt, damit Admins sie direkt in ChurchTools kopieren können.

---

## 5. Datenmodell (DCA mit Doctrine Schema) & Provisionierung

### 5.1 Datenbankfelder

1. **`tl_member`** (`contao/dca/tl_member.php`):
   - `ct_person_id`: `['type' => 'integer', 'unsigned' => true, 'notnull' => false, 'default' => null]` + nullable `UNIQUE` Index (`eval: ['rgxp' => 'natural', 'unique' => true, 'doNotCopy' => true, 'nospace' => true, 'tl_class' => 'w50']`). Im Backend durch Admins pflegbar, um bestehende Mitglieder bei Bedarf manuell zu verknüpfen. Contaos `Widget::getEmptyValueByFieldType()` speichert ein geleertes Feld bei `notnull: false` als `NULL` (wird im Backend-Akzeptanztest verifiziert). **Hilfetext direkt am Feld:** weist darauf hin, dass das Setzen der ID den Contao-Passwort-Login für dieses Mitglied sofort sperrt.
   - `ct_last_sync`: `['type' => 'integer', 'unsigned' => true, 'notnull' => false, 'default' => null]` (`eval: ['rgxp' => 'datim', 'readonly' => true, 'doNotCopy' => true, 'tl_class' => 'w50']`).
2. **`tl_member_group`** (`contao/dca/tl_member_group.php`):
   - `ct_default_group`: `['type' => 'boolean', 'default' => false]` (`inputType: 'checkbox'`, `filter: true`, `eval: ['tl_class' => 'w50 m12']`). Markiert die Gruppe als Standardgruppe für neu angelegte ChurchTools-Mitglieder (0, 1 oder mehrere zulässig).
   - `ct_group_identifier`: `['type' => 'string', 'length' => 255, 'notnull' => false, 'default' => null]` (`filter: true`, **kein** `UNIQUE`-Index, `eval: ['maxlength' => 255, 'doNotCopy' => true, 'tl_class' => 'w50']`). Ordnet eine Contao-Mitgliedergruppe einer ChurchTools-Gruppe (exakter Gruppenname aus `groups`, z. B. `Technik`) oder einer Gruppen-Rolle (aus `roles`, z. B. `Technik_Leiter`) zu; mehrere Contao-Gruppen dürfen auf denselben Identifier zeigen. **Hilfetext am Feld:** Hinweis, dass bei Umbenennung einer CT-Gruppe der Identifier angepasst werden muss.
   - **Zusammenspiel beider Felder:** Hat eine Gruppe *nur* `ct_default_group`, wird sie bei Neuanlage vergeben und beim späteren Sync wie eine manuelle Gruppe unangetastet gelassen. Hat eine Gruppe zusätzlich ein `ct_group_identifier`, steuert ab dem Gruppen-Sync das CT-Mapping die Zugehörigkeit (Hinweis im Hilfetext).
3. **`tl_content`** (`contao/dca/tl_content.php`):
   - Palette `churchtools_login` nutzt ausschließlich bestehende Contao-Felder (`headline`, `jumpTo`, `redirectBack`, `customTpl`, `cssID`, `invisible`, `start`, `stop`) — **keine neuen Spalten in `tl_content`**.

### 5.2 `MemberProvisioner` (DBAL, transaktional)

Schlüssel ist ausschließlich `tl_member.ct_person_id`:

1. **Strikte Validierung von `UserInfo`:**
   - `id` muss eine positive Ganzzahl sein.
   - `email` muss vorhanden und syntaktisch gültig sein (`tl_member.email` ist Pflichtfeld).
   - `isArchived === true` → Login ablehnen (neutrale Meldung).
   - Vorname/Nachname auf Feldlängen prüfen/begrenzen.
   - `UserInfo::$groups` ist `list<string>|null`: `null` bedeutet *„keine Gruppendaten geliefert“*, `[]` bedeutet *„explizit keine Gruppen“*.
2. **Fall A – Mitglied mit `ct_person_id` existiert:**
   - Ist das Mitglied im Contao-Backend gesperrt (`disable = 1` oder `login = 0`), werden Profil- und Gruppen-Sync übersprungen und direkt der reale `username` zurückgegeben, sodass `ContaoUserChecker` den Login regulär ablehnt.
   - Sonst (aktives Mitglied):
     - Wenn `sync_profile: true`: `firstname` und `lastname` bei Änderung aktualisieren. `email` nur aktualisieren, wenn kein anderes `tl_member` diese Adresse bereits verwendet — bei Kollision bleibt die bisherige `email` stehen und es wird eine Warning (ohne PII) geloggt.
     - `ct_last_sync = time()`.
3. **Fall B – Kein Mitglied mit `ct_person_id`, aber E-Mail gehört bereits einem anderen `tl_member` (egal ob nicht verknüpft oder bereits mit einer anderen CT-Person verknüpft):**
   - **Ablehnen** mit neutraler Meldung (*„Anmeldung nicht möglich. Bitte wende dich an die Administration.“*).
   - Verhindert doppelte Konten, fehlerhafte Passwort-Resets, uneditierbare Backend-Datensätze (`'unique' => true` im DCA) und Kontoübernahmen. In der Doku wird klar festgehalten, dass jedes CT-Konto für den Contao-Login eine eindeutige E-Mail-Adresse benötigt.
4. **Fall C – Neues Mitglied anlegen (`auto_create`):**
   - Ziel-`username = 'ct_' . $userInfo->id`. Falls dieser `username` wider Erwarten bereits vergeben ist → ablehnen und loggen (niemals ein fremdes Konto übernehmen).
   - Setzt `ct_person_id = $userInfo->id`, `username`, `ct_last_sync = time()`, `firstname`, `lastname`, `email`, `login = true`, `disable = false`, `password = ''`, `dateAdded = time()`, `tstamp = time()`.
   - Initiale `groups` = alle `tl_member_group` mit `ct_default_group = 1` ∪ ggf. gemappte CT-Gruppen.
   - Transaktional inkl. Absicherung gegen Race-Conditions bei Doppelklick über den `UNIQUE`-Index auf `ct_person_id`.
5. **Selektiver Gruppen-Sync (wenn `sync_groups: true` UND `$userInfo->groups !== null`):**
   - Ist `$userInfo->groups === null` (keine Gruppendaten geliefert), wird der Abgleich **komplett übersprungen**, sodass bestehende Gruppenzuordnungen niemals versehentlich gelöscht werden.
   - Sonst:
     - Lade alle `tl_member_group` mit gesetztem `ct_group_identifier` (= *konfigurierte CT-Gruppen*).
     - Behalte alle aktuellen Mitgliedergruppen des Users, die **kein** `ct_group_identifier` besitzen (*manuelle Contao-Gruppen und reine Standardgruppen bleiben vollständig erhalten*).
     - Füge alle konfigurierten `tl_member_group`-IDs hinzu, deren `ct_group_identifier` in `$userInfo->groups` enthalten ist, und entferne konfigurierte IDs, die nicht mehr vorkommen.
     - Speichere `tl_member.groups` im Contao-Format (`serialize(array_map('strval', $groupIds))`).
6. **Rückgabe & Contao-Statusprüfung:**
   - Rückgabe des **tatsächlichen `tl_member.username` aus der Datenbank** an `UserBadge` (unterstützt manuell verknüpfte Bestandsmitglieder und `feEditable`-Änderungen).
   - `ContaoUserChecker` prüft anschließend automatisch `disable`, `login`, `start`, `stop`.

---

## 6. Sicherheit, Routen & Firewall-Integration

1. **CSRF, Replay, PKCE & CT-Fehlerantworten:**
   - 32-Byte-`state`, Session-gebunden, TTL 10 Minuten, **consume-once** vor dem Token-Exchange, Vergleich per `hash_equals()`.
   - **PKCE `S256`** verpflichtend (zusätzlich zum Confidential Client `client_secret`).
   - `FrontendAuthenticator::supports()` reagiert auf `/_churchtools/oauth/callback` bei aktivem Login **auch dann**, wenn CT ohne `code` mit `?error=access_denied&state=…` zurückleitet. `authenticate()` prüft und konsumiert zuerst den `state`, erkennt den CT-Fehler und wirft eine `AuthenticationException`, sodass `onAuthenticationFailure()` eine neutrale Flash-Meldung setzt und zurückleitet.
2. **Rolle von `OAuthController` (Start- & Callback-Route):**
   - `/_churchtools/oauth/start` (`_scope: frontend`, `Cache-Control: no-store, private`): Leitet bereits eingeloggte `FrontendUser` direkt auf die validierte Ziel-URL weiter; für anonyme Besucher prüft er das Content Element (Typ, veröffentlicht), legt `state` + PKCE-Verifier in der Session ab und leitet zu ChurchTools weiter.
   - `/_churchtools/oauth/callback` (`_scope: frontend`, `Cache-Control: no-store, private`): Registriert die Route mit `_scope: frontend`, damit die `contao_frontend`-Firewall und `FrontendAuthenticator` greifen. Bei aktivem Login übernimmt vollständig der Authenticator; die Controller-Action dient nur als Fallback, wenn `supports()` `false` liefert (z. B. `login.enabled === false` → `404 Not Found`).
3. **Open-Redirect-Schutz:**
   - Ziel-URL (`target` / `redirectBack`) nur über Contaos `UriSigner` oder strikten Same-Origin-Check (relativer Pfad ohne `//` bzw. identisches Schema, Host und Port).
   - Ziel-Auflösung in `FrontendAuthenticator::onAuthenticationSuccess()`: `redirectBack` → Mitgliedergruppen-`jumpTo` (`PageModel::findFirstActiveByMemberGroups()`) → CE-`jumpTo` → Startseite.
4. **Passwort-Login-Sperre (`PasswordLoginGuardListener`):**
   - `#[AsEventListener]` auf `CheckPassportEvent` (Firewall `contao_frontend`).
   - Lehnt Passports mit `PasswordCredentials` ab, sobald das Mitglied eine gesetzte `ct_person_id` hat — mit der **generischen Contao-Fehlermeldung** (vermeidet Account-Enumeration).
   - Verhindert, dass sich CT-Mitglieder über „Passwort vergessen“ ein lokales Contao-Passwort setzen und nach einer Archivierung in ChurchTools weiterhin einloggen können. Nicht verknüpfte Mitglieder melden sich weiterhin normal mit Passwort an.
5. **Keine doppelte Contao-2FA (`ChurchToolsToken`):**
   - `FrontendAuthenticator::createToken()` gibt `new ChurchToolsToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles())` zurück (`ChurchToolsToken extends PostAuthenticationToken`).
   - Da `scheb/2fa-bundle` (`AuthenticatedTokenCondition`) und Contaos `TwoFactorFrontendListener` die Token-Klasse strikt per `in_array($token::class, $supportedTokens, true)` prüfen, greifen weder die Login-2FA-Abfrage noch die Root-Page-Erzwingung (`enforceTwoFactor`).
6. **Rate-Limiting auf dem Callback:**
   - Contaos `login_throttling` greift beim eigenen `FrontendAuthenticator` ab dem `UserBadge` teilweise, deckt aber Pre-Passport-Fehler (ungültiger `state`, fehlgeschlagener Token-Exchange) nicht ab. Daher wird zusätzlich ein eigener `symfony/rate-limiter` auf dem Callback eingesetzt.
7. **Token-, Cache- & Log-Hygiene:**
   - Dedizierter, untraced `church_tools.http_client` aus `ChurchToolsBundle`.
   - `#[\SensitiveParameter]` auf `clientSecret`, `code`, `accessToken`.
   - `access_token` wird direkt nach dem Datenabruf verworfen (keine Persistenz in Session oder DB).
   - Keine Tokens, Codes oder PII in Logs; nur feste Fehlerkategorien und neutrale, lokalisierte Flash-Meldungen im Frontend (`onAuthenticationFailure()`).
8. **Firewall-Registrierung (`Plugin.php`):**
   - `ExtensionPluginInterface::getExtensionConfig('security', $configs)` hängt `FrontendAuthenticator::class` **einmalig (dedupliziert)** an `firewalls.contao_frontend.custom_authenticators` an — das greift sowohl mit dem Contao-Manager-Skeleton als auch mit einer projektspezifischen `config/security.yaml` (beide Varianten werden in Phase 3 getestet).
   - `RoutingPluginInterface` lädt die Attribut-Routen von `OAuthController`.
   - Kurzer README-Hinweis für Sonder-Setups ohne `contao/manager-bundle` oder mit abweichendem Firewall-Namen.
9. **Bekannte Grenzen (Doku):**
   - **Archivierung in CT:** Greift erst bei der nächsten Anmeldung; bestehende Contao-Sessions laufen weiter (optionaler Prüf-Cronjob als spätere Ausbaustufe).
   - **„Persönliche Daten“ (`feEditable`):** Änderungen an `firstname`, `lastname` oder `email` im Contao-Frontend werden bei `sync_profile: true` beim nächsten Login durch die CT-Daten überschrieben.

---

## 7. Frontend-UI: Content Element `churchtools_login`

- **Controller:** `Koertho\ContaoChurchTools\Controller\ContentElement\ChurchToolsLoginController` mit `#[AsContentElement(type: 'churchtools_login', category: 'user', template: 'content_element/churchtools_login')]`.
- **Template:** `contao/templates/content_element/churchtools_login.html.twig` im `@Contao`-Namespace (nutzt `public/icons/churchtools-mark.svg`).
- **Zustände:**
  - `login.enabled === false`: im Frontend `204 No Content`; im Backend-Preview klarer Hinweis *„ChurchTools-Login nicht aktiviert“* inkl. der generierten `redirect_uri`.
  - Backend-Preview bei aktivem Login: zeigt Konfigurationsstatus inkl. kopierbarer `redirect_uri`.
  - Eingeloggter Backend-User (`$user && !$user instanceof FrontendUser`): `204 No Content`.
  - Eingeloggter `FrontendUser`: Statusanzeige (*„Angemeldet als …“*) + nativer Contao-Logout (`LogoutUrlGenerator`, `contao_frontend_logout`).
  - Anonymer Besucher: Button *„Mit ChurchTools anmelden“* (Link auf `/_churchtools/oauth/start?ce=<id>` + optional signiertem `redirect` via `UriSigner` für `redirectBack`). Eventuelle Flash-Fehlermeldungen werden **nur** ausgelesen, wenn bereits eine Session besteht (HTTP-Cache bleibt intakt).

---

## 8. Geplante Dateistruktur

```text
src/
├── Controller/
│   ├── ContentElement/
│   │   └── ChurchToolsLoginController.php        # #[AsContentElement]
│   └── OAuthController.php                       # /_churchtools/oauth/start & /callback (_scope: frontend)
├── EventListener/
│   └── Security/
│       └── PasswordLoginGuardListener.php        # #[AsEventListener] CheckPassportEvent
└── Login/
    ├── Config/
    │   ├── ClientConfigResolverInterface.php     # Erweiterungspunkt (z. B. später pro Root-Page)
    │   ├── OAuthClientConfig.php                 # Readonly Value Object
    │   └── StaticClientConfigResolver.php        # Liest zentrale Bundle-Konfiguration
    ├── OAuth/
    │   ├── OAuthClient.php                       # Authorize-URL, PKCE S256, Token-Exchange, /oauth/userinfo
    │   ├── OAuthException.php
    │   ├── StateStorage.php                      # Session-State (CSRF, PKCE-Verifier, TTL, target, ce_id)
    │   └── UserInfo.php                          # Typisiertes Readonly-DTO (groups: list<string>|null)
    ├── Provisioning/
    │   └── MemberProvisioner.php                 # Lookup ct_person_id, auto_create, Profil- & Gruppen-Sync
    └── Security/
        ├── ChurchToolsToken.php                  # extends PostAuthenticationToken (umgeht Contao-/scheb-2FA)
        └── FrontendAuthenticator.php             # AbstractAuthenticator für contao_frontend

contao/
├── dca/
│   ├── tl_content.php                            # Palette churchtools_login (ohne neue Spalten)
│   ├── tl_member.php                             # ct_person_id (UNIQUE, inkl. Hinweis), ct_last_sync
│   └── tl_member_group.php                       # ct_default_group, ct_group_identifier
└── templates/
    └── content_element/
        └── churchtools_login.html.twig

translations/
├── church_tools_login.{de,en}.php
├── contao_tl_content.{de,en}.php
├── contao_tl_member.{de,en}.php
└── contao_tl_member_group.{de,en}.php
```

---

## 9. Phase 0 (Live-Spike) & Umsetzungsplan

### Phase 0 – Contract-Verifikation auf `jzm` ✅ abgeschlossen
Verifiziert gegen `https://jzm.church.tools` (`ChurchTools 3.139.0`) und dokumentiert in [oauth-contract.md](./churchtools/oauth-contract.md):
- Confidential Client + PKCE `S256` ohne `scope` erfolgreich getestet (`expires_in: 3600`).
- `/oauth/userinfo` liefert `id`, `sub`, `firstName`, `lastName`, `email`, `userName`, `displayName`, `groups` (Gruppennamen) und `roles` (`<Gruppenname>_<Rollenname>`) direkt mit — **kein `CT_TOKEN` für Login/Gruppen-Sync nötig**.
- OAuth-Access-Token liefert auf `/api/*` (`whoami`, `persons/{id}/groups`) erwartungsgemäß `403`.
- `isArchived` ist nicht Teil von `/oauth/userinfo` (wird im Parser defensiv optional behandelt).

### Umsetzungsphasen (nach Phase 0)
1. **Konfiguration & OAuth-Kern:** `ChurchToolsBundle`, `ClientConfigResolverInterface`, `OAuthClient`, `StateStorage`, `UserInfo` (`groups: list<string>|null`) + Unit-Tests (gemockter HTTP-Client: State, PKCE, CT-Fehlerantworten, Validierung).
2. **DCA & Provisionierung:** `tl_member`, `tl_member_group` (`ct_default_group`, `ct_group_identifier`), `MemberProvisioner` + Tests (Neuanlage, Standardgruppen, selektiver Gruppen-Sync inkl. `groups === null`, Profil-Update inkl. E-Mail-Kollision, Fall-B-E-Mail-Kollision gegen alle Mitglieder, `username`-Kollision, `isArchived`, gesperrte Mitglieder, Backend-Test dass geleertes `ct_person_id` als `NULL` gespeichert wird).
3. **Security & Controller:** `ChurchToolsToken`, `FrontendAuthenticator` (inkl. `(new RememberMeBadge())->enable()`, CT-Fehlerhandling, Ziel-Auflösung), `OAuthController` (Start inkl. Redirect für eingeloggte User, Callback-Fallback), `PasswordLoginGuardListener`, Rate-Limiter, deduplizierte Firewall-Registrierung in `Plugin.php` (Tests mit Skeleton **und** eigener `security.yaml`).
4. **Content Element & Übersetzungen:** `ChurchToolsLoginController`, Twig-Template, Symfony-PHP-Übersetzungen (`de`/`en`).
5. **Dokumentation & Matrix-Test:** README-Abschnitt (CT-Client anlegen, Redirect-URI, ENV, Eindeutige E-Mail-Pflicht, Hinweis zu `feEditable` & Sonder-`security.yaml`), End-to-End-Test in `jzm` (Contao 5.7) und Kompatibilitätstest gegen die CI-Matrix (`Contao 5.7.*` & `6.0.*`).
