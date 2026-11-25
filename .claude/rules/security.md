---
paths:
  - "app/**"
  - "routes/**"
  - "config/**"
---
# Biztonság

- Titok csak env-ben; logba személyes adat helyett azonosító.
- Formázott szöveg Tiptap JSON allowlisttel; nyers HTML-t nem tárolunk és nem renderelünk.
- Webhook csak aláírás-ellenőrzéssel, idempotensen.
- Üzleti logika csak Action osztályban; kontroller vékony.
- `*_LIVE` flaget a runner soha nem billent át; Null-driver élesre cserélése emberi döntés
  (HUMAN-QUEUE).
- Minden PR: venture-reviewer (más kontextus); RLS, szerep-mátrix, token, auth:
  venture-security 2. reviewer.
