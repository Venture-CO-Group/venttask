# ventTask — Adatfeldolgozói megállapodás

> TERVEZET — jogi felülvizsgálat szükséges a közzététel előtt.

Hatályos: [dátum a közzétételkor]

Utolsó módosítás: 2026. december 2. (AI: altask-bontás és feladat-összefoglaló; nyilvános táblalink; kimenő webhookok); előtte 2026. november 30. (AI-asszisztens, nyilvános űrlapok, Google Drive, böngésző-értesítés, e-mailből feladat)

## 1. A felek és a megállapodás tárgya

Ez az adatfeldolgozói megállapodás (a továbbiakban: Megállapodás) a ventTask Általános Szerződési Feltételeinek (ÁSZF) elválaszthatatlan melléklete, és az (EU) 2016/679 rendelet (GDPR) 28. cikkének (3) bekezdése szerinti szerződés.

- Adatkezelő: az Ügyfél, vagyis az a szervezet, amely a ventTaskban munkaterületet üzemeltet, és a munkaterület tartalmának kezeléséről dönt (a továbbiakban: Ügyfél vagy te).
- Adatfeldolgozó: Venture CO Group Kft. (székhely: 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó; cégjegyzékszám: 01 09 437392; adószám: 32687062-1-41; e-mail: support@ventureco.app; a továbbiakban: ventTask vagy mi).

A Megállapodást az ÁSZF elfogadásával fogadod el; külön aláírás nem kell. A Megállapodás és az ÁSZF eltérése esetén az adatkezelés kérdéseiben a Megállapodás az irányadó.

Nem tartoznak a Megállapodás alá azok az adatok, amelyeknek a ventTask maga az adatkezelője (a felhasználók Venture-fiókjának adatai, a szolgáltatás saját működési adatai: naplók, biztonság, később a számlázás); ezekről az adatkezelési tájékoztató szól.

## 2. Az adatkezelés jellege, célja és időtartama

- Tárgy és cél: a ventTask az Ügyfél megbízásából, a feladat- és projektkezelő szolgáltatás nyújtásához kezeli a munkaterület tartalmát: projektek és feladatok kezelése, hozzászólások, fájlmellékletek, értesítések, keresés, Asana-import és export, nyilvános űrlapok, nyilvános (csak olvasható) táblalink, kimenő webhookok, feladat e-mailből, Google Drive-linkek, böngésző-értesítések, és ha az Ügyfél bekapcsolja, az AI-asszisztens.
- Jelleg: tárolás, rendszerezés, lekérdezés, keresési index készítése, megjelenítés, értesítések kiküldése, import, export, törlés; bekapcsolt AI-asszisztensnél a kérés és a minimalizált adatok továbbítása az AI-szolgáltatónak (3. pont).
- Időtartam: az ÁSZF szerinti szerződés hatálya alatt, és a megszűnése után a 10. pontban írt ideig.

## 3. Az érintettek és az adatok köre

- Érintettek: az Ügyfél munkaterületének tagjai és vendégei, a meghívott személyek, a nyilvános űrlapok beküldői, valamint azok a személyek, akikről a munkaterület tartalma szól.
- Adatok: név, e-mail-cím, a nevekből képzett monogram; a munkaterületi tagságok és szerepkörök; feladatok, hozzászólások (formázott szöveg), fájlmellékletek, címkék, egyedi mezők értékei; a tevékenységi és ellenőrzési (audit) napló; értesítési beállítások és értesítések; a meghívók e-mail-címei; Asana-importnál a feltöltött exportfájlok, illetve az Asana személyes hozzáférési token (lásd alább); a nyilvános űrlapok beküldőinek neve, e-mail-címe, válaszai és csatolt fájljai; az e-mailből készült feladatoknál a levél tárgya, szövege és mellékletei; a Google Drive-linkek adatai (név, típus, link); az AI-asszisztens kéréseinek metaadatai (lásd alább).
- Különleges adat: a szolgáltatás nem különleges adatok kezelésére készült. Ha az Ügyfél ilyet tölt fel, a jogalapért és a szükséges intézkedésekért ő felel.
- Asana-token: a tokent titkosítva, csak az import futásának idejére tároljuk, és a futás végén (sikeres és sikertelen futás esetén is) töröljük; naplóba soha nem írjuk.

### Nyilvános űrlapok

- A beküldő nevét és e-mail-címét a beküldés adatai között, a beküldés után 12 hónapig őrizzük, utána töröljük (a feladat megmarad); a feladat végleges törlésével korábban is törlődnek.
- A csatolt fájlokat kártevőszűrésen futtatjuk, mielőtt bárki megnyithatná őket.
- A beküldő IP-címét nem tároljuk; a visszaélések ellen legfeljebb egy órán át az IP-cím egyirányú lenyomatával (hash) számolunk.
- A beküldő a munkaterülethez nem kap hozzáférést. Ha az Ügyfél bekapcsolja, a beküldő visszaigazoló e-mailt kap a ventMail útján.

### Nyilvános táblalink

- Csak akkor működik, ha az Ügyfél (a projekt adminisztrátora, vagy a munkaterület tulajdonosa vagy adminisztrátora) a projekthez bekapcsolta; a bekapcsolás és a megosztás az Ügyfél utasítása (4. pont). A link megosztásáért az Ügyfél felel.
- Ami a linkkel bárki számára láthatóvá válik: a munkaterület és a projekt neve, a szekciók neve, a feladatok címe és készültsége, és csak ha az Ügyfél bekapcsolja: a felelősök monogramja, a határidők és a címkék. Feladat leírása, hozzászólás, fájl, egyedi mező, név, e-mail-cím, altfeladat és privát feladat soha.
- Privát projekthez link nem kapcsolható be; a priváttá tett projekt linkje azonnal megszűnik. Az Ügyfél a linket bármikor újragenerálhatja vagy kikapcsolhatja, és a munkaterületen az összes nyilvános linket letilthatja.
- A link titkos részét csak lenyomatként (hash) és titkosított másolatban tároljuk, naplóba nem kerül. A megnyitóról nem tárolunk adatot (süti és IP-cím nincs; a túlterhelés elleni számláló legfeljebb egy percig él); az oldal nem indexelhető, és nem küld hivatkozó címet.

### Kimenő webhookok

- Csak akkor működik, ha az Ügyfél (a munkaterület tulajdonosa vagy adminisztrátora) végpontot állít be; a végpont címe, az események köre és a projektszűrő az Ügyfél utasítása (4. pont). A végpont mögötti rendszer az Ügyfél választása, nem további adatfeldolgozó (7. pont): az oda továbbított adatoknak az Ügyfél az adatkezelője, és ő felel a továbbítás jogalapjáért.
- Ami kimegy: az esemény típusa és ideje, a munkaterület azonosítója és az esemény adata a `/v1` API formájában (feladat, hozzászólás, projekt, új tag — nevek és azonosítók, a tartalommal), de csak az, amit a végpontot beállító személy láthat; privát projekt és privát feladat, amelyet nem lát, nem megy ki. E-mail-cím nem megy ki; importálás közben semmi nem megy ki.
- Biztonság: aláírt kérések (HMAC-SHA256, a kulcs titkosítva tárolva, cseréjekor 24 órás átfedéssel), HTTPS, csak nyilvános internetcímre (443 / 8443), a cím minden kézbesítés előtti újraellenőrzésével, átirányítás nélkül.
- Megőrzés: a kiküldött adat 7 napig (újraküldéshez), a kézbesítési napló (tartalom nélkül) 30 napig; a fogadó válaszának tartalmát nem tároljuk. Legfeljebb 8 újrapróba nagyjából egy napon át; 3 napnyi folyamatos hiba után, illetve ha a beállító már nem adminisztrátor, a végpont kikapcsol.

### AI-asszisztens

- Csak akkor működik, ha az Ügyfél (tulajdonos vagy adminisztrátor) a munkaterületen bekapcsolta; alapból ki van kapcsolva. A bekapcsolás az Ügyfél utasítása (4. pont).
- Ami az Anthropichoz kerül: a felhasználó kérése (prompt); a felhasználó által látható projektek, szekciók és sablonok neve és azonosítója; a munkaterület tagjainak neve és azonosítója; a mai dátum, a felhasználó időzónája és nyelve; a promptban név szerint említett projektek felhasználó által látható, nyitott feladatainak címe és mezői (szekció, felelős, kezdő- és határidő, prioritás).
- Altask-bontásnál (egy megnyitott feladat alfeladatokra bontása) ezen felül: a feladat címe és leírása (sima szövegként), meglévő alfeladatainak címe, és a feladat projektje tagjainak neve és azonosítója.
- Feladat-összefoglalónál ezen felül: a feladat címe és leírása, valamint a feladat utolsó 50, a kérő felhasználó által látható hozzászólása (a szerző megjelenített neve, az időpont és a hozzászólás sima szövege) — más felhasználók hozzászólásai is, de csak azok, amelyeket a kérő a feladatnál maga is lát. Importált hozzászólásnál a szerző neve a külső szerző eredeti neve. A leírásba vagy hozzászólásba írt, felismerhető e-mail-címek a küldés előtt „[email]” jelölésre cserélődnek.
- Ami soha nem kerül oda: a tagok e-mail-címe, fájl, más munkaterület adata, olyan feladat vagy hozzászólás, amelyet a felhasználó nem lát, és — a fenti két funkción kívül — feladat leírása és hozzászólás.
- A modell csak tervet ad. Semmi nem mentődik, amíg a felhasználó kifejezetten az „Alkalmaz” gombra nem kattint; ekkor a változás a felhasználó jogosultságai szerint, a szokásos ellenőrzésekkel és naplózással történik, és rövid ideig visszavonható.
- Amit tárolunk: a kérés, a terv és az összefoglaló tartalmát nem. Kérésenként egy sort őrzünk: azonosítók, időpont, a kérés célja (terv, altask-bontás vagy összefoglaló), modell, tokenszám, a használt eszközök neve, a változások száma, az állapot és a terv vagy az összefoglaló lenyomata (hash). Az összefoglaló csak akkor tárolódik, ha a felhasználó hozzászólásként beszúrja; onnantól a feladat többi hozzászólásával azonos módon kezeljük. A sorokat 13 hónap után töröljük; a felhasználó Venture-fiókjának törlésekor a fiókazonosító lekerül róluk.

## 4. Az Ügyfél utasításai és felelőssége

- A ventTask az adatokat kizárólag az Ügyfél dokumentált utasításai alapján kezeli. Utasításnak minősül az ÁSZF, ez a Megállapodás, és az Ügyfél (és felhasználói) által a ventTask felületén végzett beállítás és művelet (például egy tag meghívása, egy import indítása, egy export vagy törlés).
- Ha egy utasítás véleményünk szerint sérti a GDPR-t vagy más adatvédelmi jogszabályt, erről haladéktalanul tájékoztatunk.
- Ha uniós vagy tagállami jog a ventTaskot az utasítástól eltérő adatkezelésre kötelezi, erről az adatkezelés előtt tájékoztatunk, kivéve, ha a jog ezt fontos közérdekből tiltja.
- Az adatokat saját célra nem használjuk: hirdetésre nem használjuk, nem adjuk el, és mesterséges intelligencia tanítására sem használjuk; ezt az AI-szolgáltatótól is megköveteljük. Mesterséges intelligenciával csak az AI-asszisztens dolgozza fel őket, és csak ha az Ügyfél bekapcsolta (3. pont).
- Az Ügyfél felel azért, hogy az adatkezelésnek legyen jogalapja, és hogy az érintetteket (például a meghívottakat) tájékoztassa.

## 5. Titoktartás

A ventTask csak azoknak a munkatársainak ad hozzáférést az adatokhoz, akiknek a feladatukhoz szükséges, és akik titoktartási kötelezettséget vállaltak vagy jogszabályi titoktartási kötelezettség alatt állnak.

## 6. Technikai és szervezési intézkedések (GDPR 32. cikk)

- Titkosított kapcsolat (HTTPS, TLS) mindenhol.
- A munkaterületek adatai adatbázis-szinten, sorszintű biztonsági szabályokkal (row-level security) el vannak választva egymástól; más munkaterület adatára a rendszer „nem található” választ ad.
- A privát projekteket és a privát feladatokat a munkaterületen belül is csak a jogosultak látják.
- Szerepkörök szerinti hozzáférés a munkaterületen belül (tulajdonos, adminisztrátor, tag, vendég).
- Belépés a Venture-fiókkal (ventSSO); jelszó a ventTasknál nincs.
- A titkos kulcsok csak a környezeti konfigurációban vannak, a forráskódban nem.
- A feltöltött fájlokat kártevőszűrésen futtatjuk (ventSec, a Venture CO Group Kft. saját szolgáltatása); a letöltés mindig fájlként (mellékletként) történik; a képek előnézetét újrakódoljuk.
- A formázott szöveget szűrt szerkezetként tároljuk, nyers HTML-ként soha.
- Minden adatmódosító művelet ellenőrzési naplóba kerül; a napló azonosítókat tárol, személyes adatot szövegként nem.
- Kérésszám-korlátozás (rate limiting) a visszaélések ellen.
- Az adatok az Európai Unióban vannak (7. és 8. pont).
- Napi titkosított mentés, módosítás és törlés ellen védett (object lock) tárolóban, 30 napos megőrzéssel; hetente helyreállítási próba.

Az intézkedéseket a technika állásához igazítjuk; a védelmi szintet a Megállapodás hatálya alatt nem csökkentjük.

## 7. További adatfeldolgozók

Az Ügyfél általános felhatalmazást ad arra, hogy a ventTask az alábbi további adatfeldolgozókat vegye igénybe. Mindegyikükkel a GDPR 28. cikk (4) bekezdésének megfelelő, legalább e Megállapodással azonos szintű adatvédelmi kötelezettségeket tartalmazó szerződésünk van [ellenőrizendő], és teljes mértékben felelünk az ő teljesítésükért.

- The Constant Company, LLC (Vultr; Egyesült Államok): szerverek és adatbázis, az Európai Unióban. [ellenőrizendő: pontos régió.] Adattovábbítás: EU-USA adatvédelmi keret és/vagy általános szerződési feltételek (SCC). [ellenőrizendő]
- Wasabi Technologies LLC (Egyesült Államok): fájlok és mentések tárolása az Európai Unióban. [ellenőrizendő: pontos régió.] Adattovábbítás: EU-USA adatvédelmi keret és/vagy általános szerződési feltételek (SCC). [ellenőrizendő]

- Anthropic, PBC (Egyesült Államok): az AI-asszisztens kéréseinek feldolgozása (Claude modell), kizárólag azokon a munkaterületeken, ahol az Ügyfél az asszisztenst bekapcsolta. Az adatokat a vele kötött feltételek szerint nem használhatja modelljei tanítására. Feldolgozás helye: Egyesült Államok. [ellenőrizendő: a feldolgozás pontos helye, EU-s feldolgozás lehetősége, az Anthropic megőrzési ideje, a tréning-tilalom szerződéses rögzítése.] Adattovábbítás: általános szerződési feltételek (SCC) és/vagy EU-USA adatvédelmi keret. [ellenőrizendő]

A keresőmotort (Meilisearch) és a valós idejű kiszolgálót (Laravel Reverb) a ventTask a saját szerverein üzemelteti; ezek nem további adatfeldolgozók.

Nem további adatfeldolgozók: a Google, amelyhez a felhasználó a saját döntése alapján a saját Google-fiókját kapcsolja (csak „drive.file” engedéllyel; a fájlok tartalmát nem töltjük le, munkaterület-tartalmat nem küldünk neki), és a böngészők értesítési szolgáltatói (például Google, Mozilla, Apple, Microsoft), amelyeken csak tartalom nélküli jelzés megy át. A beérkező e-maileket a ventMail fogadja.

A Venture CO Group Kft. saját szolgáltatásai (ventSSO – belépés, ventMail – e-mail-küldés, ventSec – kártevőszűrés, ventCookie – süti-hozzájárulás) nem további adatfeldolgozók: ugyanaz a jogi személy üzemelteti őket. A ventMail tárhelyszolgáltatója az OVH, az Európai Unióban. [ellenőrizendő]

Új további adatfeldolgozó igénybevételéről vagy cseréjéről legalább 30 nappal előre, e-mailben és a felületen tájékoztatunk. Ezen idő alatt észszerű indokkal tiltakozhatsz; ha a tiltakozást nem tudjuk orvosolni, a szerződést a változás hatálybalépése előtt díjmentesen megszüntetheted, és az adataidat exportálhatod.

## 8. Adattovábbítás az EU-n kívülre

Az adatokat az Európai Unióban tároljuk. Harmadik országba adat csak a 7. pontban megjelölt esetekben és mechanizmusokkal kerülhet: az Európai Bizottság megfelelőségi határozata (EU-USA adatvédelmi keret, GDPR 45. cikk) vagy az Európai Bizottság által elfogadott általános szerződési feltételek (GDPR 46. cikk (2) c) pont), szükség szerint kiegészítő intézkedésekkel. [ellenőrizendő]

## 9. Közreműködés

- Érintetti jogok: a ventTask felületén a munkaterület adatait megtekintheted, exportálhatod, helyesbítheted és törölheted, így az érintetti kérelmeket (GDPR 15–22. cikk) teljesítheted. Ha egy érintett közvetlenül hozzánk fordul a munkaterület adataival kapcsolatban, a kérelmet haladéktalanul továbbítjuk neked, és magunk nem válaszolunk rá érdemben.
- Biztonság, incidens, hatásvizsgálat: a rendelkezésünkre álló információk alapján segítünk a GDPR 32–36. cikkében foglalt kötelezettségeid teljesítésében (adatbiztonság, incidensek bejelentése, adatvédelmi hatásvizsgálat, előzetes konzultáció).
- Adatvédelmi incidens: ha a munkaterület adatait érintő incidensről tudomást szerzünk, indokolatlan késedelem nélkül értesítünk e-mailben, és megadjuk a GDPR 33. cikk (3) bekezdése szerinti információkat, amint rendelkezésre állnak. [ellenőrizendő: konkrét határidő (például 48 óra) vállalása.]
- Adatvédelmi kapcsolattartó: Vezér Tamás Dániel, support@ventureco.app.

## 10. Az adatok törlése és visszaadása

- A munkaterület adatait a szerződés ideje alatt bármikor exportálhatod.
- A nyilvános űrlapok beküldőinek nevét és e-mail-címét a beküldés után 12 hónappal, az AI-asszisztens kérésnaplóját 13 hónap után töröljük (3. pont).
- A munkaterület törlése (a szerződés megszűnése) után 30 napig még exportálhatod az adatokat. Ezt követően az adatokat véglegesen töröljük, a tárolt fájlokkal együtt, kivéve, ha uniós vagy tagállami jog a további tárolásukat írja elő.
- A napi mentésekből az adatok a mentések 30 napos megőrzési idejének lejártával törlődnek; addig a mentéseket csak helyreállításra használjuk.
- Kérésre írásban megerősítjük a törlést.

## 11. Ellenőrzés

Rendelkezésedre bocsátunk minden olyan információt, amely a Megállapodás betartásának igazolásához szükséges. Elsősorban írásbeli tájékoztatással (kérdőív, a technikai és szervezési intézkedések leírása) igazoljuk a megfelelést. Ha ez nem elegendő, legalább 30 nappal előre egyeztetett időpontban, munkaidőben, a többi ügyfél adatainak és a titoktartásnak a sérelme nélkül, általad vagy titoktartásra kötelezett független auditor által helyszíni ellenőrzést is lehetővé teszünk, évente legfeljebb egyszer, kivéve, ha adatvédelmi incidens vagy hatósági eljárás indokolja. Az ellenőrzés költségét te viseled, kivéve, ha az ellenőrzés a Megállapodás lényeges megsértését tárja fel.

## 12. Felelősség, hatály, módosítás

A felek a GDPR 82. cikke szerint felelnek. A Megállapodás az ÁSZF-fel együtt lép hatályba és szűnik meg; a 10. pont a megszűnés után is hatályos. A Megállapodást az ÁSZF módosítására vonatkozó szabályok szerint (legalább 30 napos előzetes közlés, e-mailben és a felületen) módosíthatjuk. A Megállapodásra a magyar jog az irányadó; a jogvitákra az ÁSZF 16. pontja vonatkozik.
