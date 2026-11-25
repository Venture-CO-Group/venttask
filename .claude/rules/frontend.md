---
paths:
  - "resources/js/**"
  - "resources/css/**"
  - "resources/views/**"
---
# Frontend

- Tokenek és komponensek csak a `@venture/design` és `@venture/ui` csomagból. Saját szín, méret,
  árnyék token tilos. Hiányzó komponens a `venture-ui` repóban készül, külön PR-ben.
- Vizuális kérdésben a Figma dönt: `docs/design/README.md` node-térképe szerint.
- Optimista felület: azonnal mutat, hibánál visszaugrik és hibatoastot ad. Néma hiba tilos.
- Destruktív művelet után toast **Visszavonás** gombbal (8 s). Megerősítő dialógus csak a négy
  visszafordíthatatlan műveletnél (ADR-0005).
- Mozgás csak `transform` és `opacity`; `prefers-reduced-motion` mellett áttűnés vagy semmi.
- Billentyűzetről minden elérhető; a húzásnak billentyűs megfelelője van.
- A szöveg a DE és RU hosszt is elbírja: nincs fix szélességű feliratdoboz.
