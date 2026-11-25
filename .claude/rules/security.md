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
- Auth, jogosultság, fájl, import, webhook PR: aikido + nightvision; RLS, szerep-mátrix, token:
  venture-security 2. reviewer.
