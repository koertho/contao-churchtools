# ChurchTools OAuth 2.0 Contract (Phase 0 Verifikation)

- **Verifiziert am:** 2026-12-05
- **Ziel-Instanz:** `https://jzm.church.tools` (`ChurchTools 3.139.0`)
- **Client-Typ:** Confidential Client (`isConfidential: true`, mit `client_secret`) + PKCE `S256`
- **Redirect URI:** `https://jzm.hhdev/_churchtools/oauth/callback` (genau eine Redirect-URI pro CT-Client)

Alle unten stehenden Payloads sind vollständig anonymisiert (keine Tokens, Secrets oder personenbezogenen Daten).

---

## 1. Discovery & Endpunkte

| Endpunkt | Methode | Status / Verhalten |
|---|---|---|
| `/.well-known/openid-configuration` | `GET` | `404` — reines **OAuth 2.0** (`league/oauth2-server`), kein OIDC / kein ID-Token |
| `/oauth/authorize` | `GET` | Aktiv. Akzeptiert `response_type=code`, `client_id`, `redirect_uri`, `state`, `code_challenge`, `code_challenge_method=S256`. **Kein `scope`-Parameter erforderlich.** |
| `/oauth/access_token` | `POST` | Aktiv (`/oauth/token` liefert `404`). Form-encoded (`application/x-www-form-urlencoded`). |
| `/oauth/userinfo` | `GET` | Aktiv. Erwartet `Authorization: Bearer <access_token>`. |
| `/api/whoami` | `GET` | `403` mit OAuth-Bearer-Token (Token gilt **nur** für `/oauth/userinfo`, nicht für `/api/*`). |
| `/api/persons/{id}/groups` | `GET` | `403` mit OAuth-Bearer-Token (`200` nur mit `Authorization: Login <CT_TOKEN>` — wird aber nicht benötigt, weil `/oauth/userinfo` Gruppen bereits liefert). |

---

## 2. Token-Exchange (`POST /oauth/access_token`)

### Request (`application/x-www-form-urlencoded`)
```text
grant_type=authorization_code
client_id=<CT_OAUTH_CLIENT_ID>
client_secret=<CT_OAUTH_CLIENT_SECRET>
redirect_uri=https://jzm.hhdev/_churchtools/oauth/callback
code=<authorization_code>
code_verifier=<pkce_verifier>
```

### Response (`HTTP 200`, anonymisierte Fixture)
```json
{
  "token_type": "Bearer",
  "expires_in": 3600,
  "access_token": "<JWT/OPAQUE_ACCESS_TOKEN>",
  "refresh_token": "<OPAQUE_REFRESH_TOKEN>"
}
```

- `expires_in`: `3600` Sekunden (1 Stunde).
- `access_token` und `refresh_token` werden im Bundle **nicht** persistiert und direkt nach `/oauth/userinfo` verworfen.

---

## 3. UserInfo (`GET /oauth/userinfo`)

### Request
```text
GET /oauth/userinfo
Authorization: Bearer <access_token>
Accept: application/json
```

### Response (`HTTP 200`, anonymisierte Fixture)
ChurchTools liefert alle Felder sowohl auf **Top-Level** als auch gespiegelt unter **`data`**:

```json
{
  "data": {
    "id": 12345,
    "sub": 12345,
    "firstName": "Max",
    "lastName": "Mustermann",
    "email": "user@example.invalid",
    "imageUrl": null,
    "photoURL": null,
    "displayName": "Max Mustermann",
    "userName": "mmustermann",
    "groups": [
      "Technik",
      "Hauskreis Nord"
    ],
    "roles": [
      "Technik_Leiter",
      "Hauskreis Nord_Teilnehmer"
    ]
  },
  "id": 12345,
  "sub": 12345,
  "firstName": "Max",
  "lastName": "Mustermann",
  "email": "user@example.invalid",
  "imageUrl": null,
  "photoURL": null,
  "displayName": "Max Mustermann",
  "userName": "mmustermann",
  "groups": [
    "Technik",
    "Hauskreis Nord"
  ],
  "roles": [
    "Technik_Leiter",
    "Hauskreis Nord_Teilnehmer"
  ]
}
```

### Verifizierte Detail-Erkenntnisse
1. **Personen-ID:** `id` (und `sub`) ist eine positive Ganzzahl (`int`).
2. **Stammdaten:** `firstName`, `lastName`, `email`, `userName`, `displayName` sind Strings; `imageUrl` / `photoURL` können `null` sein.
3. **`isArchived`:** Ist in `/oauth/userinfo` **nicht enthalten** (wird im Parser defensiv optional geprüft, falls spätere CT-Versionen es ergänzen).
4. **Gruppen & Rollen direkt in `/oauth/userinfo`:**
   - `groups`: `list<string>` mit den exakten **ChurchTools-Gruppennamen** aller aktiven Gruppenmitgliedschaften der Person (leer: `[]`).
   - `roles`: `list<string>` im Format **`<Gruppenname>_<Rollenname>`** (leer: `[]`).
   - Abgleich gegen `/api/persons/{id}/groups` (via `CT_TOKEN`) bestätigt: Anzahl und Namen stimmen 1:1 mit den aktiven Gruppenmitgliedschaften der Person überein.
5. **Konsequenzen für den Parser (`OAuthClient` / `UserInfo`):**
   - Bevorzugt `$payload['data']` lesen (Fallback auf Top-Level `$payload`), um gegen zukünftige Entschlackung der doppelten Struktur abgesichert zu sein.
   - `groups`: Wenn weder `groups` noch `roles` als Array im Payload vorkommen → `null` (Gruppen-Sync überspringen). Sind sie vorhanden (auch als `[]`), werden alle String-Einträge aus `groups` und `roles` gesammelt (`list<string>`).
   - `ct_group_identifier` in `tl_member_group` matcht damit sowohl auf reine **Gruppennamen** (z. B. `Technik`) als auch auf **Gruppe+Rolle** (z. B. `Technik_Leiter`).
   - **Kein `CT_TOKEN` für den Login nötig:** Anmeldung, Profil-Sync und Gruppen-Sync funktionieren vollständig über den reinen OAuth-Flow.
   - **Hinweis für Admins:** Da ChurchTools in `groups`/`roles` die Gruppennamen (keine numerischen IDs) liefert, muss `ct_group_identifier` angepasst werden, falls eine gemappte Gruppe in ChurchTools umbenannt wird.
