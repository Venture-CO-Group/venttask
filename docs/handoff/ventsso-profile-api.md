# ventSSO issue-tervezet — profil-író API a Venture-appoknak (ventTask M6.1)

> Tervezet a `ventsso` repóba (nem nyitottunk PR-t / issue-t). HUMAN-QUEUE **H42**. Dátum: 2026-11-29.

## Háttér

A ventTask M6.1 beállítás-modáljában (Figma `135:15751`) a felhasználó a saját profilját szerkeszti.
A 3. szabály szerint (egy képesség — egy gazda) a profil a ventSSO-é: a ventTask csak tükröt tart
(`user_profiles`), és az `IdentityDirectory::updateProfile(string $sub, array $fields, string $idempotencyKey)`
kontraktuson át ír.

## Mit tud ma a ventSSO (v1.11, `routes/admin-api.php`, `AdminApi\UsersController::update`)

| Mező | Admin API `PATCH /api/admin/v1/users/{id}` | Megjegyzés |
|---|---|---|
| teljes név (`name`) | ✅ | `admin:users:write` scope kell — a ventTask kulcsán ma csak `admin:orgs:read/write` van |
| nyelv (`locale`) | ✅ | ugyanígy |
| megjelenített név (`display_name`) | ❌ | a `users.display_name` oszlop létezik (v1.2), de az Admin API nem írja, a `UserResource` sem adja vissza |
| fotó | ❌ | nincs avatar-tárolás és -feltöltés |
| időzóna | ❌ | nincs oszlop, nincs `zoneinfo` claim |
| beosztás (`job_title`) | ❌ | nincs (a `user_attributes` kulcs-érték tábla lehetne a helye) |
| részleg (`department`) | ❌ | nincs (ugyanígy) |

Az Admin API `PATCH` nem fogad `If-Match`-et és `Idempotency-Key`-t (a `POST`-ok igen); a `reason` kötelező.

## Kérés

1. **Önkiszolgáló profil-írás appoknak** — a felhasználó a saját profilját írja egy app nevében. Javaslat:
   `PATCH /api/admin/v1/users/{id}` bővítése (`/v1`: bővíteni szabad) a `display_name`, `timezone`,
   `job_title`, `department` mezőkkel; vagy külön, felhasználói tokennel hívható `PATCH /api/account/v1/me/profile`
   (szűkebb jog: csak a saját profil, `account:profile:write` scope).
2. **`If-Match` / `ETag`** a felhasználó profil-verzióján (két app egyszerre ne írja felül egymást);
   409 a jelenlegi állapottal.
3. **`Idempotency-Key`** a `PATCH`-en is (a hálózati ismétlés ne írjon kétszer).
4. **Fotó-feltöltés:** presigned feltöltés (ventVault vagy a ventSSO saját tárolója), méret- és MIME-ellenőrzés,
   kör alakú kivágás; az OIDC `picture` claim és a `UserResource` `photo_url` mezője.
5. **Claimek és webhook:** `zoneinfo`, `picture`, `nickname` (megjelenített név) a userinfo-ban; a meglévő
   `user.updated` webhook a mezőnevekkel — a ventTask ebből frissíti a tükröt.
6. **Visszatérő URL** a fiókoldalakon: a `/account/profile` és `/account/security` fogadja a `return_to`-t
   (a `ReturnTo` helper ma csak a jogi oldalakon él) — a ventTask már így linkel.

## A ventTask oldala addig (kész, M6.1)

- `IdentityDirectory::updateProfile` + `writableProfileFields()`; Fake (teszt, helyi dev), Null (semmit nem ír),
  élő driver a `VENTSSO_PROFILE_API_LIVE=true` mögött (alapból `false`): `name` + `locale` a mai Admin API-n.
- Amit a ventSSO nem tud írni: a mező **csak olvasható**, lakattal és „Szerkesztés a ventSSO-ban” linkkel
  (`/account/profile?return_to=…`). A fotó mindig a ventSSO-ba linkel.
- Az időzóna és a nyelv a ventTaskban a meglévő helyi beállítás marad (regresszió nélkül); amint a ventSSO
  írja, a ventTask oda is küldi (a `locale` már most, ha az élő flag be van kapcsolva).
- A „Rólam” (bio) a tulajdonos döntése szerint helyi ventTask-mező.
