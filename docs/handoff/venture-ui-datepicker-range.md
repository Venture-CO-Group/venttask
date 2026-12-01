# venture-ui: `VtDatePicker` range highlight (ventTask M6.2 T4)

**Kérés (tervezet, nem PR):** a `VtDatePicker` kapjon két opcionális propot — `rangeStart` és
`rangeEnd` (`YYYY-MM-DD`) —, és a köztük lévő napokat jelölje a Figma 138:19620 („Due-date popover”)
szerint: a két vég `accent/default` kitöltéssel és `text/on-accent` szöveggel, a közbülső napok
`accent/soft` háttérrel. A kijelölt (`modelValue`) nap viselkedése nem változik.

**Miért:** a ventTask feladat-panelje (M6.2 T4) Start / Due kapcsolóval állítja a tartományt; a
naptárban a tartomány most nem látszik, csak a kapcsoló két chipje mutatja a két dátumot. A ventTask
saját naptár-komponenst nem épít (TILOS: lokális párhuzam a design-rendszer mellett).

**Elfogadás:** Vitest a csomagban (a tartomány napjai `data-in-range`, a végek `data-range-end`
attribútumot kapnak), Storybook-állapot, sötét és világos (javaslat) témán.

**ventTask oldal:** a `resources/js/project/cells/DuePicker.vue` a prop megjelenése után átadja a
`start_on`-t és a határidőt — egy sor. Addig: HUMAN-QUEUE H51 (4).

**Állapot (2026-11-30, M6.10 2. rész):** a ventTask a Figma `153:25953` szerinti kiemelést a komponens köré
építette meg (`resources/js/project/cells/rangeHighlight.ts`: a napok `data-iso`-ja alapján `data-range` /
`data-preview` attribútum, a megjelenés a `DuePicker.vue` tokenes stílusa) — a `@venture-co-group/ui`
változatlan, PR nem kellett. Ha a `VtDatePicker` egyszer saját `rangeStart` / `rangeEnd` propot kap, a
ventTask-oldali réteg törölhető. Megfigyelés a csomagnak: a hét napjainak fejléce (`th`) `text/tertiary` a
`surface/1`-en — sötét témán 3,5:1 (a H34-es párral egy tőről).
