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
