# ventTask jogi dokumentumok — tervezetek

> TERVEZET — jogi felülvizsgálat szükséges a közzététel előtt.

Hatályos: [dátum a közzétételkor]

Ezek a fájlok **tervezetek**. Közzététel előtt ügyvédnek kell átnéznie őket. A magyar változat a mester; az angol hű fordítás, azonos pontszámozással.

## A fájlok

| Fájl | Mi ez |
|---|---|
| `aszf.hu.md`, `aszf.en.md` | Általános Szerződési Feltételek / Terms of Service — a ventTask használatának feltételei. |
| `adatkezeles.hu.md`, `adatkezeles.en.md` | Adatkezelési tájékoztató / Privacy Notice (GDPR 13–14. cikk) — ahol a Venture CO Group Kft. adatkezelő (Venture-fiók, működési adatok). |
| `dpa.hu.md`, `dpa.en.md` | Adatfeldolgozói megállapodás / Data Processing Agreement (GDPR 28. cikk (3)) — a munkaterület tartalmára, ahol az Ügyfél az adatkezelő; az ÁSZF elválaszthatatlan melléklete, azzal együtt fogadják el. |

A szövegben a nyitott kérdéseket `[ellenőrizendő]` (angolul `[to be verified]`) jelöli.

## Nyitott pontok

1. A további adatfeldolgozók (Vultr, Wasabi) adattovábbítási mechanizmusa (EU-USA adatvédelmi keret és/vagy SCC), a szerződések GDPR 28. cikk (4) szerinti tartalma, és a pontos EU-régiók; a ventMail tárhelyszolgáltatója (OVH, EU).
2. Kell-e a GDPR 37. cikke szerinti adatvédelmi tisztviselő; addig „adatvédelmi kapcsolattartó” (Vezér Tamás Dániel).
3. Fogyasztóvédelmi rendelkezések, ha magánszemélyek (nem vállalkozások) is regisztrálhatnak.
4. A hatálybalépés dátuma.
5. A fizetős csomagok feltételei (díjak, számlázás, lemondás, felelősségi felső határ, számviteli megőrzés), amikor a számlázás (ventPay) elkészül.
6. Fordítás németre, oroszra és spanyolra.
7. Kisebb pontok: az illetékes bíróság kikötése (ÁSZF 16.); konkrét határidő vállalása az incidens-értesítésre (DPA 9.).
8. AI-asszisztens (2026-11-30, H45): az Anthropic, PBC mint további adatfeldolgozó — a feldolgozás helye (EU-s feldolgozás lehetősége), az adattovábbítás mechanizmusa (SCC / DPF), az Anthropic megőrzési ideje, és a tréning-tilalom szerződéses rögzítése; az új adatfeldolgozóról a DPA 7. pontja szerinti 30 napos előzetes értesítés.
9. E-mailből feladat (2026-11-30): a tulajdonos döntése szerint a funkció **ki van kapcsolva** és az M7 backlogba került (`VENTTASK_MAIL_IN=false`; a beállításokban nem látszik, a ventMail-webhook és a cím-API 404). Az ÁSZF integrációs felsorolásában a „feladat e-mailből”, és az adatkezelési tájékoztató „Naptár-feed és e-mailből feladat” bekezdésének e-mailes része tehát **egy kikapcsolt funkciót ír le** — a szöveg szándékosan marad; a következő jogi felülvizsgálatnál dönteni kell, hogy kikerül-e, vagy „ha elérhető” megszorítást kap, amíg a funkció vissza nem tér.
10. AI: altask-bontás és feladat-összefoglaló (2026-12-02, M7.12, ADR-0025, HUMAN-QUEUE H45 folytatása): a feladat leírása és a kérő által látható utolsó 50 hozzászólás — **más felhasználók szövege is** — az Anthropichoz kerül. Jogi kérdés: jogalap és tájékoztatás a hozzászólás szerzője felé (aki nem kérte az összefoglalót), elegendő-e az Ügyfél utasítása (DPA 4.) és az adatkezelési tájékoztató; a beszúrt összefoglaló „AI által segített” jelölése; az e-mail-címek „[email]”-re cserélése. Érintett: ÁSZF 2. (AI-asszisztens), DPA 3. (AI-asszisztens), adatkezelési tájékoztató 3. (Claude); hu + en. A szöveget a tulajdonos jóváhagyta (2026-12-02); a jogi kérdésekre az ügyvédi átnézés a többi ponttal együtt.
11. Nyilvános táblalink (2026-12-02, M7.9, HUMAN-QUEUE H79): a tulajdonos kérésére írt és általa jóváhagyott (2026-12-02) új szöveg — ÁSZF 2. („A nyilvános táblalink”) és 7. pont, adatkezelési tájékoztató 3. pont („Nyilvános táblalink”), adatfeldolgozói megállapodás 2. és 3. pont. A következő teljes jogi felülvizsgálatnál: kerüljön-e a nyilvános oldalra a ventTask adatkezelési tájékoztatójának linkje.

11. Kimenő webhookok (2026-12-02, M7.7, HUMAN-QUEUE H80): a tulajdonos által előre jóváhagyott (2026-12-02) új szöveg — ÁSZF 2. („Kimenő webhookok”) és 7. pont, adatkezelési tájékoztató 3. („Kimenő webhookok”), 5. és 6. pont, adatfeldolgozói megállapodás 2. és 3. pont. A fogadó rendszer nem további adatfeldolgozó, hanem az Ügyfél választása (az oda továbbított adatoknak az Ügyfél az adatkezelője). A következő teljes jogi felülvizsgálatnál: kell-e az Ügyfélnek külön nyilatkozatot tennie (például a végpont mentésekor) arról, hogy a fogadó rendszer felé van jogalapja.

## Öt nyelv

A felület öt nyelvén (en, hu, de, ru, es) a változatok az oldalak elkészítésekor, a jóváhagyott magyar szövegből készülnek.
