# ADR-ek

| # | Döntés | Státusz |
|---|---|---|
| [0001](0001-kanonikus-stack-es-products-box.md) | Kanonikus stack és Products box | elfogadva |
| [0002](0002-tobb-workspace-es-rls.md) | Több workspace és RLS | javasolt — Tamás jóváhagyása kell |
| [0003](0003-projekt-lathatosag-masodik-retegkent.md) | Projekt-láthatóság második rétegként | javasolt |
| [0004](0004-task-projekt-kapcsolotabla-tort-index-pozicio.md) | Task ↔ projekt kapcsolótábla, tört indexű pozíció | javasolt |
| [0005](0005-visszavonas-mint-elsorangu-m-velet.md) | Visszavonás mint elsőrangú művelet | javasolt — Tamás jóváhagyása kell |
| [0006](0006-filestorage-interfesz-wasabi-eu.md) | FileStorage interfész, Wasabi EU | elfogadva (Tamás, 2026-11-25) |
| [0007](0007-egyedi-mezok-tipusos-ertektablaban.md) | Egyedi mezők típusos értéktáblában | javasolt |
| [0008](0008-tobbnyelv-seg-ot-nyelv-a-v1-ben.md) | Többnyelvűség: öt nyelv a v1-ben | elfogadva (Tamás, 2026-11-25) — a technika javasolt |
| [0009](0009-importer-interfesz-es-idempotens-ujraimport.md) | Importer-interfész és idempotens újraimport | javasolt |
| [0010](0010-az-asana-token-kezelese.md) | Az Asana-token kezelése | javasolt |
| [0011](0011-nincs-ai-a-v1-ben.md) | Nincs AI a v1-ben | elfogadva — az M6.9 kivételével (ADR-0016) |
| [0012](0012-valos-ido-es-utkozeskezeles.md) | Valós idő és ütközéskezelés | javasolt |
| [0013](0013-entitlement-fails-open-soha-nem-torol.md) | Entitlement: fails open, soha nem töröl | javasolt |
| [0014](0014-kereses-jogosultsag-szurese.md) | Keresés: jogosultság a tokenben és a szerveren | javasolt |
| [0015](0015-ventsec-itelet-ed25519-ideiglenes-kivetel.md) | A ventSec-ítélet Ed25519-ellenőrzése: ideiglenes kivétel | felváltva (2026-11-29) |
| [0016](0016-ai-asszisztens-csak-tervet-ad-ember-hagyja-jova.md) | AI-asszisztens: csak tervet ad, ember hagyja jóvá | elfogadva (Tamás, 2026-11-29); eltérés 2026-11-30: közvetlen, cserélhető driver |
| [0017](0017-titkok-tarolasa-app-key-vagy-kek.md) | Titkok tárolása: APP_KEY vagy KEK | elfogadva (M6 záró review, 2026-11-30) |
| [0018](0018-opcionalis-if-match-cimke-es-mezoirasnal.md) | Opcionális If-Match a címke- és mezőírásnál (/v1) | elfogadva (M6 záró review, 2026-11-30) |
| [0019](0019-kek-rotacio.md) | KEK-rotáció: kid az envelope-ban, kulcsgyűrű, újracsomagolás | elfogadva (2026-12-02) |
| [0020](0020-api-kulcs.md) | Személyes API-kulcs a /v1-hez | javasolt (M7.0); az irány a tulajdonosé (2026-12-01) |
| [0021](0021-webhook-alairas-es-kezbesites.md) | Kimenő webhookok: aláírás és kézbesítés | javasolt (M7.0) |
| [0022](0022-automatizacio-modell-es-hurokvedelem.md) | Automatizáció-modell és hurokvédelem | javasolt (M7.0); depth ≤ 3 a tulajdonosé (2026-12-01) |
| [0023](0023-nyilvanos-board-link-token-modellje.md) | Nyilvános, csak olvasható board-link: token-modell | javasolt (M7.0); privát projekt kizárva (tulajdonos, 2026-12-01) |
| [0024](0024-crdt-kozos-leiras-szerkesztes.md) | CRDT: Yjs a Reverb fölött, REST-append + jelzés + pull | javasolt (M7.0); a függőségek jóváhagyva (2026-12-01); módosítja az ADR-0012-t |
| [0025](0025-ai-bovites-az-adr-0016-kereteben.md) | AI-bővítés az ADR-0016 keretében: bontás és összefoglaló | javasolt (M7.0); a kontextus a tulajdonosé (2026-12-01) |
| [0026](0026-workspace-kozi-masolas.md) | Task másolása workspace-ek között | elfogadva (2026-12-02), megvalósítva (M7.13) |
| [0027](0027-tobb-felelos-egy-taskon.md) | Több felelős egy taskon | javasolt (M7.0); a tulajdonos kérése (2026-12-02) |
| [0028](0028-monday-import.md) | monday.com-import: fájl és API, xlsx-olvasó, azonosítók | elfogadva a terv szerint (2026-12-11); részletek javaslat szerint (H88) |
