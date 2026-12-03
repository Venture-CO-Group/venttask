# ventTask — Adatkezelési tájékoztató

> TERVEZET — jogi felülvizsgálat szükséges a közzététel előtt.

Hatályos: [dátum a közzétételkor]

Utolsó módosítás: 2026. december 2. (AI: altask-bontás és feladat-összefoglaló; nyilvános táblalink; kimenő webhookok); előtte 2026. november 30. (AI-asszisztens, nyilvános űrlapok, Google Drive, böngésző-értesítés, e-mailből feladat)

Ez a tájékoztató elmondja, milyen személyes adatot kezelünk, amikor a ventTaskot (task.ventureco.app) használod, miért, meddig, kinek adjuk át, és mit tehetsz, ha kérdésed vagy kérésed van. Az (EU) 2016/679 rendelet (GDPR) 13. és 14. cikke szerinti tájékoztatás.

Röviden: a belépést a Venture-fiók intézi, jelszót nem tárolunk. Az adatok az Európai Unióban vannak. Mesterséges intelligenciát csak akkor használunk, ha egy munkaterület tulajdonosa vagy adminisztrátora bekapcsolja az AI-asszisztenst (alapból ki van kapcsolva). Nincs hirdetés, nincs követő süti, és adatot nem adunk el.

## 1. Ki kezeli az adataidat?

- Adatkezelő: Venture CO Group Kft. (székhely: 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó; cégjegyzékszám: 01 09 437392; adószám: 32687062-1-41; e-mail: support@ventureco.app). A tájékoztatóban „ventTask” vagy „mi”.
- Adatvédelmi kapcsolattartó: Vezér Tamás Dániel, support@ventureco.app. [ellenőrizendő: szükséges-e a GDPR 37. cikke szerinti adatvédelmi tisztviselő kijelölése.]

## 2. Két szerepben kezelünk adatot

- Adatkezelőként: a Venture-fiókod ventTaskban használt adatai, és a szolgáltatás saját működési adatai (naplók, biztonság, visszaélések megelőzése, később a számlázás). Erről szól ez a tájékoztató.
- Adatfeldolgozóként: a munkaterület tartalma (feladatok, hozzászólások, fájlok, a munkaterületen belüli tagadatok). Ezeknek az adatoknak az a szervezet (az Ügyfél) az adatkezelője, amelyik a munkaterületet üzemelteti; mi az ő megbízásából, a vele kötött adatfeldolgozói megállapodás szerint kezeljük őket. Ilyen kérésekkel (például egy hozzászólás törlése) fordulj a munkaterület tulajdonosához vagy adminisztrátorához; ha nekünk írsz, továbbítjuk neki.

## 3. Milyen adatot kezelünk, és honnan kapjuk?

- Fiók és belépés: a belépést a Venture-fiók (ventSSO) intézi, jelszót a ventTask nem kap és nem tárol. Belépéskor a ventSSO-tól kapjuk meg a fiókod azonosítóját, a nevedet és az e-mail-címedet. A ventSSO üzemeltetője szintén a Venture CO Group Kft.
- Profil: a profil nyelve és az időzónád; a nevedből képzett monogram (avatar).
- Tagságok: mely munkaterületeknek vagy a tagja, és milyen szerepkörben (tulajdonos, adminisztrátor, tag, vendég).
- Meghívók: a meghívott személy e-mail-címe. Ezt nem tőled, hanem a meghívótól kapjuk.
- Munkaterület tartalma (az Ügyfél megbízásából): feladatok, hozzászólások (formázott szöveg), fájlmellékletek, címkék, egyedi mezők értékei, a tevékenységi és ellenőrzési (audit) napló.
- Értesítési beállítások és kiküldött értesítések.
- Böngésző-értesítés (ha bekapcsolod): az eszközöd böngészője által adott feliratkozás (végpont és kulcsok), titkosítva. Az értesítés tartalom nélkül megy ki: a böngésző-szolgáltatón csak egy jelzés megy át, a szöveget az eszközöd közvetlenül tőlünk kéri le.
- Google Drive (ha összekapcsolod): a Google-fiókod e-mail-címe és domainje, és egy titkosított hozzáférési token. Csak a „drive.file” engedélyt kérjük: a ventTask csak azokat a fájlokat látja, amelyeket te választasz ki. A fájlok tartalmát nem töltjük le; a feladathoz csak a fájl nevét, típusát és linkjét mentjük.
- Naptár-feed és e-mailből feladat (ha bekapcsolod): a személyes feed-link és a személyes beérkező cím titkos tokenje. A beérkező címre küldött levél tárgyából, szövegéből és mellékleteiből feladat lesz; csak a Venture-fiókod ellenőrzött e-mail-címéről küldött levelet fogadjuk el.
- Asana-import: a feltöltött Asana-exportfájlok, vagy egy Asana személyes hozzáférési token. A tokent titkosítva, csak az import futásának idejére tároljuk, és a futás végén (sikeres és sikertelen futás esetén is) töröljük; naplóba soha nem írjuk.
- Technikai adatok: a biztonsághoz és a visszaélések megelőzéséhez szükséges kérésnaplók. A naplókban személyes adatot nem írunk ki szövegként, csak azonosítót.

Automatizált döntéshozatalt és profilalkotást nem végzünk.

### Az AI-asszisztens (Claude)

- A munkaterület tulajdonosa vagy adminisztrátora a munkaterületen bekapcsolhatja a Claude AI-asszisztenst. Alapból ki van kapcsolva; amíg ki van kapcsolva, semmilyen adat nem megy az AI-szolgáltatóhoz.
- Ha használod, a kérésed (prompt) és a munkaterület minimalizált adatai feldolgozásra az Anthropichoz kerülnek: a számodra látható projektek, szekciók és sablonok neve és azonosítója; a munkaterület tagjainak neve és azonosítója; a mai dátum, az időzónád és a nyelved; a promptban név szerint említett projektek számodra látható, nyitott feladatainak címe és mezői (szekció, felelős, kezdő- és határidő, prioritás).
- Ha egy feladatot alfeladatokra bontatsz, ezen felül elmegy a feladat címe és leírása, meglévő alfeladatainak címe, és a feladat projektje tagjainak neve és azonosítója.
- Ha egy feladatot összefoglaltatsz, ezen felül elmegy a feladat címe és leírása, valamint a feladat utolsó 50, számodra látható hozzászólása (a szerző megjelenített neve, az időpont és a szöveg) — mások hozzászólásai is, de csak azok, amelyeket te is látsz. Ha valaki hozzászólt a feladathoz, az ő szövege is az Anthropichoz kerül (importált hozzászólásnál a külső szerző eredeti neve is); a leírásba vagy hozzászólásba írt, felismerhető e-mail-címek a küldés előtt „[email]” jelölésre cserélődnek.
- Soha nem megy el: a tagok e-mail-címe, fájl, más munkaterület adata, olyan feladat vagy hozzászólás, amelyet nem látsz, és — a két fenti funkción kívül — feladat leírása és hozzászólás.
- Az asszisztens csak javaslatot (tervet) ad. Semmi nem mentődik, amíg kifejezetten az „Alkalmaz” gombra nem kattintasz; a változás ekkor a te nevedben, a saját jogosultságaiddal történik, és rövid ideig visszavonható. Automatizált döntés nincs: minden változásról ember dönt.
- A kérés, a terv és az összefoglaló tartalmát nem tároljuk. Kérésenként csak egy sort őrzünk: azonosítók (ki, melyik munkaterületen), időpont, a kérés célja, modell, tokenszám, a használt eszközök neve, a változások száma, az állapot és a terv vagy az összefoglaló lenyomata (hash). Az összefoglaló csak akkor marad meg, ha te magad hozzászólásként beszúrod („AI által segített” jelöléssel). A sorokat 13 hónap után töröljük; ha a Venture-fiókodat törlöd, a fiókazonosítód lekerül róluk. A naplókba tartalom nem kerül.
- Ezeknek az adatoknak is az Ügyfél (a munkaterület üzemeltetője) az adatkezelője; mi adatfeldolgozóként, az Anthropic további adatfeldolgozóként jár el (6. és 7. pont, adatfeldolgozói megállapodás).

### Nyilvános űrlapok beküldői

Egy munkaterület nyilvános űrlapot tehet közzé, például kérések fogadására. Ha ilyen űrlapot töltesz ki, ez a rész szól neked, akkor is, ha nem vagy ventTask-felhasználó.

- Adatkezelő: az a szervezet (az Ügyfél), amelyik az űrlapot közzétette. A ventTask az ő megbízásából, adatfeldolgozóként kezeli az adataidat. Kéréseddel (például hozzáférés vagy törlés) elsősorban hozzá fordulj; ha nekünk írsz, továbbítjuk neki.
- Milyen adatot: a nevedet (ha az űrlap kéri), az e-mail-címedet, a válaszaidat, és a csatolt fájlokat, ha az űrlap engedi és csatolsz.
- Cél: a kérésed rögzítése és intézése. A beküldésből feladat lesz az Ügyfél munkaterületén, ahol a munkaterület jogosult tagjai látják. A munkaterülethez hozzáférést nem kapsz.
- Jogalap: az Ügyfél (az adatkezelő) határozza meg.
- Megőrzés: a nevedet és az e-mail-címedet a beküldés után 12 hónappal töröljük; a feladat megmarad. Ha a feladatot véglegesen törlik, ezek az adatok is vele együtt törlődnek. A válaszaidat és a fájlokat a feladat részeként az Ügyfél őrzi, amíg törli őket, vagy amíg a munkaterület megszűnik (5. pont).
- Fájlok: a csatolt fájlokat kártevőszűrésen futtatjuk, mielőtt bárki megnyithatná őket.
- IP-cím: nem tároljuk. A tömeges beküldés ellen az IP-cím egyirányú lenyomatával (hash) számolunk, legfeljebb egy órán át.
- Visszaigazoló e-mail: ha az Ügyfél bekapcsolja, a megadott e-mail-címre visszaigazolást küldünk a kérés címével és hivatkozási számával, a ventMail útján (a Venture CO Group Kft. saját szolgáltatása).
- Sütik: az űrlap oldalán is a 9. pont érvényes.

### Nyilvános táblalink

Egy munkaterület egy projekt tábláját csak olvasható, nyilvános linken megmutathatja. Ez a rész arról szól, mi látszik ilyenkor, és mit kezelünk annak az adatából, aki a linket megnyitja.

- Adatkezelő: a táblán megjelenő adatoké az Ügyfél, amelyik a linket bekapcsolta (a projekt adminisztrátora útján); mi adatfeldolgozóként járunk el.
- Ami látszik: a munkaterület és a projekt neve, a szekciók neve, a feladatok címe és készültsége, és csak ha az adminisztrátor bekapcsolja: a felelősök monogramja, a határidők és a címkék. Név, e-mail-cím, leírás, hozzászólás, fájl és privát feladat soha. Kis csapatban a monogram is azonosíthat valakit — ha a munkaterületen dolgozol, és a monogramod megjelenik egy nyilvános táblán, a projekt adminisztrátoránál kérheted, hogy kapcsolja ki.
- Aki a linket megnyitja: nem kell bejelentkeznie, sütit nem állítunk be, és az IP-címét nem tároljuk; a túlterhelés ellen az IP-címhez kötött számlálót legfeljebb egy percig tartjuk. Az oldalt keresők nem indexelik, és továbblépéskor nem küld hivatkozó címet (referrert).
- A link bármikor megszűnhet: az adminisztrátor kikapcsolhatja vagy újragenerálhatja, a munkaterület tulajdonosa vagy adminisztrátora az összes nyilvános linket letilthatja, és ha a projektet priváttá teszik, a linkje azonnal megszűnik.

### Kimenő webhookok

A munkaterület tulajdonosa vagy adminisztrátora beállíthatja, hogy a ventTask bizonyos eseményekről egy általa választott külső rendszernek (webhook-végpontnak) értesítést küldjön.

- Adatkezelő: a kiküldött adatoké a munkaterületet használó Ügyfél; mi adatfeldolgozóként küldjük ki, a fogadó rendszer pedig az Ügyfél választása, nem a mi adatfeldolgozónk. Hogy ott mi történik az adatokkal, azt az Ügyfél (és a fogadó rendszer üzemeltetője) határozza meg — ha erről kérdésed van, a munkaterület adminisztrátoránál érdeklődj.
- Ami kimehet rólad: a nevedet és azonosítódat (ha te írtad a hozzászólást, te vagy a felelős, vagy te csatlakoztál a munkaterülethez), a hozzászólásod szövegét, és a feladatokban, projektekben szereplő adatokat — de csak azt, amit a végpontot beállító személy a munkaterületen láthat. Az e-mail-címed nem megy ki. Importáláskor nem küldünk semmit.
- Meddig őrizzük: a kiküldött adatot 7 napig (hogy a sikertelen kézbesítés újraküldhető legyen), a kézbesítési naplót (az esemény típusa, időpont, válaszkód — tartalom nélkül) 30 napig. A fogadó rendszer válaszának tartalmát nem tároljuk.
- Biztonság: minden kérés aláírt (HMAC-SHA256) és titkosított kapcsolaton (HTTPS) megy, csak nyilvános internetcímre; a végpont titkos kulcsát titkosítva tároljuk.

## 4. Miért és milyen jogalapon?

- A Venture-fiókkal való belépés, a profil, a tagságok, a meghívók és az értesítések kezelése, a szolgáltatás nyújtása: szerződés teljesítése (GDPR 6. cikk (1) b)).
- Biztonsági naplók, visszaélések megelőzése, a szolgáltatás védelme: jogos érdek (GDPR 6. cikk (1) f)). A mi és a felhasználók érdeke, hogy a szolgáltatás biztonságos legyen; a naplók csak azonosítót tartalmaznak, és korlátozott ideig őrizzük őket.
- Számlázás és a számviteli bizonylatok megőrzése (amikor fizetős csomagok lesznek): jogi kötelezettség (GDPR 6. cikk (1) c)). [ellenőrizendő a fizetős csomagok bevezetésekor.]
- A munkaterület tartalma: a jogalapot az Ügyfél (az adatkezelő) határozza meg.

## 5. Meddig őrizzük?

- Venture-fiókhoz kötött ventTask-adatok: amíg a fiókodat nem törlöd. Törléskor a feladatokon és a hozzászólásokon a neved helyére „Törölt felhasználó” kerül; a tartalom a munkaterületnél marad.
- Tagság egy munkaterületen: ha eltávolítanak, a munkaterülethez kötött személyes adataid (például a „Napom” lista, a mentett nézetek, a követések) törlődnek.
- Lomtár: 30 napig (később a magasabb csomagokban 90 napig), utána véglegesen törlődik.
- Tevékenységi és ellenőrzési (audit) napló: 24 hónapig.
- Értesítések: 90 napig.
- Importnaplók: 90 napig.
- Asana-token: csak az import futásának idejére.
- AI-asszisztens kérésnaplója (tartalom nélkül): 13 hónapig.
- Nyilvános űrlap beküldőjének neve és e-mail-címe: 12 hónapig.
- Böngésző-értesítés feliratkozása: kijelentkezésig (az adott eszközé), illetve amíg ki nem kapcsolod vagy a fiókodat nem törlöd.
- Google Drive-kapcsolat: amíg le nem választod, vagy a fiókodat nem törlöd; leválasztáskor a hozzáférést a Google-nél is visszavonjuk.
- Törölt munkaterület: 30 napig még exportálható, utána véglegesen töröljük, a tárolt fájlokkal együtt.
- Kimenő webhookok: a kiküldött adat 7 napig, a kézbesítési napló (tartalom nélkül) 30 napig.
- Napi adatbázis-mentések: 30 napig, módosítás és törlés ellen védett (object lock) tárolóban; a mentéseket csak helyreállításra használjuk.
- Számviteli bizonylatok (fizetős csomagok esetén): a számviteli jogszabályok szerinti ideig. [ellenőrizendő a fizetős csomagok bevezetésekor.]

## 6. Kinek adjuk át, ki segít a működtetésben?

Személyes adatot nem adunk el, és hirdetési célra nem használunk. Hatóságnak csak jogszabály alapján adunk adatot.

- A munkaterület többi tagja: a munkaterületen látják a nevedet, a monogramodat és a munkádat, a jogosultságaik szerint.
- The Constant Company, LLC (Vultr): szerverek és adatbázis, az Európai Unióban. [ellenőrizendő: pontos régió.]
- Wasabi Technologies LLC: fájlok és mentések tárolása az Európai Unióban. [ellenőrizendő: pontos régió.]
- A Venture CO Group Kft. saját szolgáltatásai: ventSSO (belépés), ventMail (e-mailek kiküldése), ventSec (a feltöltött fájlok kártevőszűrése), ventCookie (süti-hozzájárulás). Ezeket ugyanaz a cég üzemelteti, így nem külön címzettek. A ventMail tárhelyszolgáltatója: OVH, az Európai Unióban. [ellenőrizendő]

- Anthropic, PBC (Egyesült Államok): az AI-asszisztens kéréseinek feldolgozása (Claude), csak azokon a munkaterületeken, ahol az asszisztens be van kapcsolva. A kapott adatokat a vele kötött feltételek szerint nem használhatja modelljei tanítására. [ellenőrizendő: a tréning-tilalom szerződéses rögzítése, az Anthropic megőrzési ideje és a feldolgozás helye.]

A keresőmotort (Meilisearch) és a valós idejű kiszolgálót (Laravel Reverb) a saját szervereinken üzemeltetjük; ezek nem külső szolgáltatók.

Nem adatfeldolgozóink, de a te döntésed alapján kapcsolatba kerülnek a szolgáltatással: a Google (ha a Google-fiókodat összekapcsolod; a fiókodra a Google saját feltételei vonatkoznak, munkaterület-tartalmat nem küldünk neki), és a böngésződ értesítési szolgáltatója (például Google, Mozilla, Apple, Microsoft), amelyen csak tartalom nélküli jelzés megy át. Szintén nem adatfeldolgozónk az a külső rendszer, amelyet a munkaterület tulajdonosa vagy adminisztrátora webhook-végpontként beállít: oda az Ügyfél utasítására és felelősségére küldünk adatot (3. pont, „Kimenő webhookok”).

## 7. Adattovábbítás az EU-n kívülre

Az adatokat az Európai Unióban tároljuk. A Vultr és a Wasabi egyesült államokbeli cég; ha az anyavállalat hozzáférése adattovábbításnak minősül, annak garanciája: EU-USA adatvédelmi keret és/vagy az Európai Bizottság általános szerződési feltételei (SCC). [ellenőrizendő]

Az AI-asszisztens használatakor a 3. pontban leírt adatok az Anthropichoz, az Egyesült Államokba kerülhetnek. Ennek garanciája: az Európai Bizottság általános szerződési feltételei (SCC) és/vagy az EU-USA adatvédelmi keret. [ellenőrizendő: a mechanizmus és a feldolgozás helye.]

## 8. Hogyan védjük az adatokat?

- Titkosított kapcsolat (HTTPS, TLS) mindenhol.
- A munkaterületek adatai adatbázis-szinten el vannak választva; más munkaterület adatára a rendszer „nem található” választ ad.
- A privát projekteket és feladatokat csak a jogosultak látják.
- A feltöltött fájlokat kártevőszűrésen futtatjuk.
- Naponta titkosított mentés, hetente helyreállítási próbával.

A részletes intézkedéseket az adatfeldolgozói megállapodás 6. pontja írja le.

## 9. Sütik

Csak a működéshez feltétlenül szükséges sütiket használjuk (munkamenet, CSRF-védelem, nyelv), valamint azokat, amelyekhez a ventCookie süti-sávjában hozzájárulsz. Követő vagy hirdetési sütit nem használunk.

## 10. Milyen jogaid vannak?

- Hozzáférés: megkérdezheted, milyen adatot kezelünk rólad, és másolatot kérhetsz.
- Helyesbítés: a nevedet és az e-mail-címedet a Venture-fiókodban, a nyelvet és az időzónát a ventTaskban módosíthatod.
- Törlés: a Venture-fiókod törlésével; a munkaterület tartalmára vonatkozó kérést az Ügyfélhez továbbítjuk.
- Korlátozás és tiltakozás: a jogos érdeken alapuló adatkezelés ellen tiltakozhatsz.
- Adathordozhatóság: az adataidat géppel olvasható formában kérheted; a munkaterület adatai exportálhatók.

Kérésedet a support@ventureco.app címen fogadjuk, és legkésőbb egy hónapon belül válaszolunk. Ezt a határidőt a GDPR 12. cikke szerint indokolt esetben további két hónappal meghosszabbíthatjuk; erről tájékoztatunk.

## 11. Panasz és jogorvoslat

Ha úgy gondolod, hogy megsértettük az adatvédelmi jogaidat, először írj nekünk. Panaszt tehetsz a Nemzeti Adatvédelmi és Információszabadság Hatóságnál (NAIH; 1055 Budapest, Falk Miksa utca 9–11.; www.naih.hu), és bírósághoz is fordulhatsz; a pert a lakóhelyed vagy tartózkodási helyed szerinti törvényszék előtt is megindíthatod.

## 12. A tájékoztató módosítása

A tájékoztató lényeges módosításáról előre, e-mailben és a felületen értesítünk. A korábbi változatok elérhetők maradnak.
